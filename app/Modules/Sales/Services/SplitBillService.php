<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Platform\Audit\AuditLoggerInterface;
use App\Platform\Money\Money;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SplitBillService
{
    public function __construct(
        protected AuditLoggerInterface $auditTrail,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Pemecahan tagihan meja aktif menjadi sub-order terpisah berdasarkan pembagian item (Split By Item).
     *
     * @param  array<int, array{sub_order_label?: string, items: array<int, array{order_item_id: int, quantity: int}>}>  $splits
     * @return array<int, Order>
     *
     * @throws DomainException|InvalidArgumentException
     */
    public function splitByItem(Order $order, array $splits, int $userId): array
    {
        if (count($splits) < 2) {
            throw new InvalidArgumentException('Bill split requires at least 2 sub-orders.');
        }

        return $this->tenantContext->runAs((int) $order->tenant_id, (int) $order->store_id, fn () => DB::transaction(function () use ($order, $splits, $userId) {
            $lockedOrder = Order::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder) {
                throw new DomainException('Order not found.');
            }

            $this->assertUnrecognizedOrder($lockedOrder);
            if (in_array($lockedOrder->order_status, [OrderStatus::Paid, OrderStatus::Completed, OrderStatus::Void, OrderStatus::Cancelled], true)) {
                $statusVal = $lockedOrder->order_status->value;
                throw new DomainException("Order #{$lockedOrder->order_code} cannot be split because it is {$statusVal}.");
            }

            $orderItems = OrderItem::where('order_id', $lockedOrder->id)
                ->get()
                ->keyBy('id');

            // Validasi kuantitas item yang di-split
            $consumedQtyPerItem = [];
            foreach ($splits as $split) {
                foreach ($split['items'] as $it) {
                    $itemId = (int) $it['order_item_id'];
                    $qty = (int) $it['quantity'];

                    if ($qty <= 0) {
                        throw new InvalidArgumentException('Split item quantity must be greater than 0.');
                    }

                    if (! $orderItems->has($itemId)) {
                        throw new DomainException("Order item #{$itemId} is invalid or not part of this order.");
                    }

                    $consumedQtyPerItem[$itemId] = ($consumedQtyPerItem[$itemId] ?? 0) + $qty;
                }
            }

            foreach ($orderItems as $itemId => $item) {
                $requestedQty = $consumedQtyPerItem[$itemId] ?? 0;
                if ($requestedQty !== (int) $item->qty) {
                    throw new DomainException(
                        "Allocated quantity for item \"{$item->product_name_snapshot}\" ({$requestedQty}) ".
                        "does not match order quantity ({$item->qty}). All items must be fully allocated."
                    );
                }
            }

            if (! Money::fromDecimal((string) ($lockedOrder->tax_amount ?? 0))->isZero()
                || ! Money::fromDecimal((string) ($lockedOrder->service_charge_amount ?? 0))->isZero()
                || ! Money::fromDecimal((string) ($lockedOrder->rounding_adjustment ?? 0))->isZero()) {
                throw new DomainException('Alokasi pajak, biaya layanan, atau pembulatan belum tersedia untuk pecah pesanan. Gunakan beberapa pembayaran pada pesanan yang sama.');
            }

            $parentTotal = Money::fromDecimal((string) $lockedOrder->order_amount);
            $parentSubtotal = Money::fromDecimal((string) $lockedOrder->subtotal_amount);
            $parentDiscount = Money::fromDecimal((string) ($lockedOrder->discount_amount ?? 0));
            $createdSubOrders = [];
            $allocatedQuantities = [];
            $allocatedSubtotal = Money::zero();
            $allocatedDiscount = Money::zero();
            $allocatedTotal = Money::zero();

            foreach ($splits as $idx => $split) {
                $splitLabel = $split['sub_order_label'] ?? 'Sub-Order #'.($idx + 1);

                $splitSubtotal = Money::zero();
                $splitDiscount = Money::zero();
                $splitItemsData = [];

                foreach ($split['items'] as $it) {
                    $originalItem = $orderItems->get((int) $it['order_item_id']);
                    if (! $originalItem) {
                        throw new DomainException("Order item #{$it['order_item_id']} not found.");
                    }
                    $qty = (int) $it['quantity'];
                    $previousQuantity = $allocatedQuantities[$originalItem->id] ?? 0;
                    $newQuantity = $previousQuantity + $qty;
                    $allocatedQuantities[$originalItem->id] = $newQuantity;
                    $totalQuantity = (string) $originalItem->qty;
                    $from = bcdiv((string) $previousQuantity, $totalQuantity, 12);
                    $to = bcdiv((string) $newQuantity, $totalQuantity, 12);
                    $lineSubtotal = $this->allocateLineAmount((string) $originalItem->order_subtotal, $from, $to);
                    $itemDiscount = $this->allocateLineAmount((string) ($originalItem->item_discount_amount ?? 0), $from, $to);
                    $orderDiscount = $this->allocateLineAmount((string) ($originalItem->allocated_order_discount_amount ?? 0), $from, $to);
                    $lineDiscount = $itemDiscount->add($orderDiscount);
                    $lineNet = $lineSubtotal->subtract($lineDiscount);
                    if ($lineNet->isNegative()) {
                        throw new DomainException('Pembagian diskon tidak sesuai dengan nilai item pesanan asal.');
                    }
                    $splitSubtotal = $splitSubtotal->add($lineSubtotal);
                    $splitDiscount = $splitDiscount->add($lineDiscount);
                    $splitItemsData[] = [
                        'original_item' => $originalItem,
                        'qty' => $qty,
                        'line_subtotal' => $lineSubtotal->toDecimal(),
                        'item_discount' => $itemDiscount->toDecimal(),
                        'order_discount' => $orderDiscount->toDecimal(),
                        'line_net' => $lineNet->toDecimal(),
                    ];
                }

                if ($splitItemsData === []) {
                    throw new InvalidArgumentException('Setiap pesanan hasil pemisahan harus memiliki item.');
                }
                $splitOrderAmount = $splitSubtotal->subtract($splitDiscount);
                $allocatedSubtotal = $allocatedSubtotal->add($splitSubtotal);
                $allocatedDiscount = $allocatedDiscount->add($splitDiscount);
                $allocatedTotal = $allocatedTotal->add($splitOrderAmount);

                $subOrderCode = $lockedOrder->order_code.'-S'.($idx + 1);

                $subOrder = Order::forceCreate([
                    'tenant_id' => $lockedOrder->tenant_id,
                    'store_id' => $lockedOrder->store_id,
                    'company_id' => $lockedOrder->company_id,
                    'currency_code' => $lockedOrder->currency_code,
                    'recognition_requires_handover' => (bool) $lockedOrder->recognition_requires_handover,
                    'business_date' => $lockedOrder->business_date,
                    'control_transferred_at' => $lockedOrder->control_transferred_at,
                    'business_timezone' => $lockedOrder->business_timezone,
                    'business_cutoff' => $lockedOrder->business_cutoff,
                    'user_id' => $userId,
                    'customer_id' => $lockedOrder->customer_id,
                    'table_id' => $lockedOrder->table_id,
                    'table_number' => $lockedOrder->table_number,
                    'order_type' => $lockedOrder->order_type,
                    'origin_channel' => $lockedOrder->origin_channel,
                    'source_reference' => $lockedOrder->order_code,
                    'order_code' => $subOrderCode,
                    'idempotency_key' => (string) Str::uuid(),
                    'order_date' => $lockedOrder->order_date ?? now()->toDateString(),
                    'subtotal_amount' => $splitSubtotal->toDecimal(),
                    'discount_amount' => $splitDiscount->toDecimal(),
                    'order_amount' => $splitOrderAmount->toDecimal(),
                    'order_status' => 'pending',
                ]);

                foreach ($splitItemsData as $itData) {
                    OrderItem::forceCreate([
                        'tenant_id' => $lockedOrder->tenant_id,
                        'store_id' => $lockedOrder->store_id,
                        'order_id' => $subOrder->id,
                        'product_id' => $itData['original_item']->product_id,
                        'product_variant_id' => $itData['original_item']->product_variant_id,
                        'product_name_snapshot' => $itData['original_item']->product_name_snapshot,
                        'sku_snapshot' => $itData['original_item']->sku_snapshot,
                        'qty' => $itData['qty'],
                        'order_price' => $itData['original_item']->order_price,
                        'order_subtotal' => $itData['line_subtotal'],
                        'item_discount_amount' => $itData['item_discount'],
                        'allocated_order_discount_amount' => $itData['order_discount'],
                        'net_line_total' => $itData['line_net'],
                        'hpp_snapshot' => $itData['original_item']->hpp_snapshot,
                        'hpp_snapshot_confirmed' => (bool) $itData['original_item']->hpp_snapshot_confirmed,
                        'preparation_status' => 'pending',
                    ]);
                }

                $createdSubOrders[] = $subOrder;
            }

            if (! $allocatedSubtotal->equals($parentSubtotal) || ! $allocatedDiscount->equals($parentDiscount)
                || ! $allocatedTotal->equals($parentTotal)) {
                throw new DomainException('Subtotal, diskon, dan total pesanan asal tidak dapat direkonsiliasi dengan itemnya.');
            }

            // Tandai pesanan induk sebagai cancelled karena telah dipecah
            $lockedOrder->forceFill([
                'order_status' => OrderStatus::Cancelled,
            ])->save();

            $this->auditTrail->log(
                tenantId: (int) $lockedOrder->tenant_id,
                action: 'fnb.order_split_by_item',
                userId: $userId,
                storeId: (int) $lockedOrder->store_id,
                subjectType: Order::class,
                subjectId: $lockedOrder->id,
                description: "Order {$lockedOrder->order_code} split (by item) into ".count($createdSubOrders).' sub-orders.',
                metadata: [
                    'parent_order_id' => $lockedOrder->id,
                    'parent_order_amount' => $parentTotal,
                    'sub_orders_count' => count($createdSubOrders),
                ]
            );

            return $createdSubOrders;
        }));
    }

    /**
     * Pemecahan tagihan meja aktif menjadi sub-order terpisah berdasarkan nominal (Split By Amount / Equal Split).
     *
     * @param  array<int, int|float|string>  $amounts
     * @return array<int, Order>
     *
     * @throws DomainException|InvalidArgumentException
     */
    public function splitByAmount(Order $order, array $amounts, int $userId): array
    {
        if (count($amounts) < 2) {
            throw new InvalidArgumentException('Amount split requires at least 2 parts.');
        }

        return $this->tenantContext->runAs((int) $order->tenant_id, (int) $order->store_id, fn () => DB::transaction(function () use ($order, $amounts, $userId) {
            $lockedOrder = Order::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder) {
                throw new DomainException('Order not found.');
            }

            $this->assertUnrecognizedOrder($lockedOrder);
            if (in_array($lockedOrder->order_status, [OrderStatus::Paid, OrderStatus::Completed, OrderStatus::Void, OrderStatus::Cancelled], true)) {
                $statusVal = $lockedOrder->order_status->value;
                throw new DomainException("Order #{$lockedOrder->order_code} cannot be split because it is {$statusVal}.");
            }

            $subtotal = Money::fromDecimal((string) $lockedOrder->subtotal_amount);
            if ($lockedOrder->orderItems()->exists()
                || ! $subtotal->equals(Money::fromDecimal((string) $lockedOrder->order_amount))
                || ! Money::fromDecimal((string) ($lockedOrder->discount_amount ?? 0))->isZero()
                || ! Money::fromDecimal((string) ($lockedOrder->tax_amount ?? 0))->isZero()
                || ! Money::fromDecimal((string) ($lockedOrder->service_charge_amount ?? 0))->isZero()) {
                throw new DomainException('Pemisahan berdasarkan nominal tidak membawa rincian penjualan asal. Gunakan beberapa pembayaran pada pesanan yang sama.');
            }

            $parentTotal = (int) $lockedOrder->order_amount;
            $intAmounts = [];
            $sumSplit = 0;

            foreach ($amounts as $amt) {
                $val = (int) round((float) $amt);
                if ($val <= 0) {
                    throw new InvalidArgumentException('Split bill amount must be greater than 0.');
                }
                $intAmounts[] = $val;
                $sumSplit += $val;
            }

            // Penegakan Paritas Total (T-FNB-02)
            if ($sumSplit !== $parentTotal) {
                throw new DomainException(
                    'Total split bill amount (Rp '.number_format($sumSplit, 0, ',', '.').
                    ') does not equal parent order total (Rp '.number_format($parentTotal, 0, ',', '.').').'
                );
            }

            $createdSubOrders = [];
            foreach ($intAmounts as $idx => $amt) {
                $subOrderCode = $lockedOrder->order_code.'-A'.($idx + 1);

                $subOrder = Order::forceCreate([
                    'tenant_id' => $lockedOrder->tenant_id,
                    'store_id' => $lockedOrder->store_id,
                    'company_id' => $lockedOrder->company_id,
                    'currency_code' => $lockedOrder->currency_code,
                    'recognition_requires_handover' => (bool) $lockedOrder->recognition_requires_handover,
                    'business_date' => $lockedOrder->business_date,
                    'control_transferred_at' => $lockedOrder->control_transferred_at,
                    'business_timezone' => $lockedOrder->business_timezone,
                    'business_cutoff' => $lockedOrder->business_cutoff,
                    'user_id' => $userId,
                    'customer_id' => $lockedOrder->customer_id,
                    'table_id' => $lockedOrder->table_id,
                    'table_number' => $lockedOrder->table_number,
                    'order_type' => $lockedOrder->order_type,
                    'origin_channel' => $lockedOrder->origin_channel,
                    'source_reference' => $lockedOrder->order_code,
                    'order_code' => $subOrderCode,
                    'idempotency_key' => (string) Str::uuid(),
                    'order_date' => $lockedOrder->order_date ?? now()->toDateString(),
                    'subtotal_amount' => $amt,
                    'order_amount' => $amt,
                    'order_status' => 'pending',
                ]);

                $createdSubOrders[] = $subOrder;
            }

            $lockedOrder->forceFill([
                'order_status' => OrderStatus::Cancelled,
            ])->save();

            $this->auditTrail->log(
                tenantId: (int) $lockedOrder->tenant_id,
                action: 'fnb.order_split_by_amount',
                userId: $userId,
                storeId: (int) $lockedOrder->store_id,
                subjectType: Order::class,
                subjectId: $lockedOrder->id,
                description: "Order {$lockedOrder->order_code} split (by amount) into ".count($createdSubOrders).' sub-orders.',
                metadata: [
                    'parent_order_id' => $lockedOrder->id,
                    'parent_order_amount' => $parentTotal,
                    'splits' => $intAmounts,
                ]
            );

            return $createdSubOrders;
        }));
    }

    private function assertUnrecognizedOrder(Order $order): void
    {
        if ($order->control_transferred_at !== null || $order->business_date !== null) {
            throw new DomainException('Pesanan sudah serah terima. Gunakan beberapa pembayaran pada pesanan yang sama.');
        }

        if ($order->payments()->whereIn('status', ['pending', 'authorized', 'captured', 'settled', 'success'])->exists()) {
            throw new DomainException('Pesanan sudah memiliki pembayaran yang aktif. Lanjutkan pembayaran pada pesanan yang sama.');
        }
    }

    private function allocateLineAmount(string $amount, string $from, string $to): Money
    {
        $lineAmount = Money::fromDecimal($amount);

        return $lineAmount->multiply($to)->subtract($lineAmount->multiply($from));
    }
}
