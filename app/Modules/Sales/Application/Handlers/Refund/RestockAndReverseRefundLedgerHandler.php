<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application\Handlers\Refund;

use App\Enums\PaymentStatusEnum;
use App\Enums\ReturnDispositionEnum;
use App\Enums\StockMovementType;
use App\Modules\Catalog\Models\Product;
use App\Modules\Sales\Models\CashDrawerMovement;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\OrderReturn;
use App\Modules\Sales\Models\OrderReturnItem;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\PaymentRefund;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\Shift;
use App\Platform\Money\Money;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restock & inventory-ledger side of the refund workflow, extracted from the former 1,485-line
 * `ReturnRefundService` god class (ADR-108).
 *
 * Responsibilities:
 *  - Validate the requested return lines against the order (INV-08 upper bound, disposition rules).
 *  - Persist the restock ledger + authoritative product stock balance (INV-01 branch scoping).
 *  - Compute the physical cash drawer capacity for cash refunds.
 *  - Decide whether an order is fully refunded.
 *  - Freeze the business-date evidence used by the immutable ledger rows.
 */
class RestockAndReverseRefundLedgerHandler
{
    /**
     * @param  list<int>  $productIds
     * @return Collection<int, Product>
     */
    public function lockProductsForReturn(array $productIds): Collection
    {
        return Product::withTrashed()
            ->with('ingredients')
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  array<int, array{order_item_id?: int, quantity?: int, disposition?: string|ReturnDispositionEnum, disposition_reason?: ?string}>  $items
     * @param  Collection<int, OrderItem>  $orderItems
     * @param  Collection<int, \App\Modules\Catalog\Models\Product>  $products
     * @return array<int, array{order_item: OrderItem, product: ?\App\Modules\Catalog\Models\Product, quantity: int, disposition: ReturnDispositionEnum, disposition_reason: ?string}>
     */
    public function validateReturnItems(Order $order, array $items, Collection $orderItems, Collection $products, bool $restockInventory): array
    {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'At least one order item is required for the return request.']);
        }

        $recipeItemIds = DB::table('ingredient_stock_movements')->where('tenant_id', $order->tenant_id)
            ->where('store_id', $order->store_id)->where('order_id', $order->id)
            ->where('type', 'sale_deduction')->whereIn('order_item_id', array_column($items, 'order_item_id'))
            ->distinct()->pluck('order_item_id')->flip();
        $validated = [];
        foreach ($items as $input) {
            $itemId = (int) ($input['order_item_id'] ?? 0);
            $quantity = filter_var($input['quantity'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $orderItem = $orderItems->get($itemId);
            if ($orderItem === null) {
                throw ValidationException::withMessages(['items' => "Order item #{$itemId} not found on order #{$order->order_code}."]);
            }
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['items' => 'Return quantity per item must be greater than zero.']);
            }
            if (isset($validated[$itemId])) {
                throw ValidationException::withMessages(['items' => 'Each order item may appear only once per return.']);
            }

            $rawDisposition = $input['disposition'] ?? null;
            $disposition = $rawDisposition instanceof ReturnDispositionEnum ? $rawDisposition : ReturnDispositionEnum::tryFrom((string) $rawDisposition);
            if ($disposition === null) {
                throw ValidationException::withMessages(['disposition' => "Disposition '{$rawDisposition}' is invalid. Options: restock, quarantine, write_off_waste."]);
            }

            $dispositionReason = $input['disposition_reason'] ?? null;
            $product = $products->get($orderItem->product_id);
            if ($disposition->isRestock() && ($recipeItemIds->has($itemId) || $product?->ingredients->isNotEmpty())) {
                throw_if($restockInventory, DomainException::class, 'Restock Prohibited: Recipe-based F&B product cannot be restocked into sellable inventory.');
                $disposition = ReturnDispositionEnum::WriteOffWaste;
                $dispositionReason = ($dispositionReason ? $dispositionReason.' | ' : '').'Automatic write_off_waste';
            }
            if ($disposition->isRestock() && (! $product || $product->trashed() || ! $product->track_inventory || ! $product->isPhysical()
                || $orderItem->product_variant_id !== null || ($orderItem->uom_id !== null && $orderItem->uom_id !== $product->base_uom_id))) {
                throw new DomainException('Restock otomatis tidak didukung untuk item ini. Pilih disposition yang sesuai atau minta pemeriksaan Inventory.');
            }

            $validated[$itemId] = [
                'order_item' => $orderItem, 'product' => $product, 'quantity' => $quantity,
                'disposition' => $disposition, 'disposition_reason' => $dispositionReason,
            ];
        }

        return $validated;
    }

    /**
     * @param  array<int, array{order_item: OrderItem, product: ?\App\Modules\Catalog\Models\Product, quantity: int, disposition: ReturnDispositionEnum, disposition_reason: ?string}>  $items
     * @param  array<int, array{subtotal: string, discount: string}>  $values
     * @param  Collection<int, \stdClass>  $lockedBalances
     */
    public function recordReturnItems(Order $order, OrderReturn $return, array $items, array $values, bool $balancesAuthoritative, Collection $lockedBalances): void
    {
        foreach ($items as $itemId => $item) {
            $product = $item['product'];
            $quantity = $item['quantity'];
            $movementId = null;
            if ($item['disposition']->isRestock() && $product && $product->ingredients->isEmpty()) {
                $movement = \App\Modules\Inventory\Models\StockMovement::firstOrCreate(
                    ['idempotency_key' => "return_restock:{$return->return_number}:{$itemId}"],
                    [
                        'tenant_id' => $order->tenant_id, 'store_id' => $order->store_id, 'product_id' => $product->id,
                        'order_id' => $order->id, 'order_item_id' => $itemId, 'type' => StockMovementType::RestoreCompensation,
                        'quantity' => $quantity, 'reason' => "Restock retur item pesanan #{$order->order_code} (Retur #{$return->return_number})",
                    ],
                );
                $movementId = $movement->id;
                if ($movement->wasRecentlyCreated) {
                    if ($balancesAuthoritative) {
                        $scope = ['tenant_id' => $order->tenant_id, 'store_id' => $order->store_id, 'product_id' => $product->id];
                        if (! $lockedBalances->has($product->id)) {
                            DB::table('product_stock_balances')->insertOrIgnore($scope + [
                                'quantity' => 0, 'baseline_quantity' => 0, 'baseline_movement_id' => 0,
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                        DB::table('product_stock_balances')->where($scope)->increment('quantity', $quantity);
                    }

                    $product->stock += $quantity;
                    // The product hook would also update the already updated authoritative balance.
                    $balancesAuthoritative ? $product->saveQuietly() : $product->save();
                }
            }

            OrderReturnItem::forceCreate([
                'tenant_id' => $order->tenant_id,
                'store_id' => $order->store_id,
                'order_return_id' => $return->id,
                'order_item_id' => $itemId,
                'product_id' => $item['order_item']->product_id,
                'quantity_returned' => $quantity,
                'unit_price_snapshot' => $item['order_item']->order_price,
                'line_discount_reversed' => $values[$itemId]['discount'],
                'line_writeoff_or_refund_amount' => $values[$itemId]['subtotal'],
                'disposition' => $item['disposition'],
                'disposition_reason' => $item['disposition_reason'],
                'stock_movement_id' => $movementId,
            ]);
        }
    }

    public function availableDrawerCash(Shift $shift): Money
    {
        $movements = CashDrawerMovement::query()->where('shift_id', $shift->id);
        $cashIn = (clone $movements)->where('type', 'cash_in')->sum('amount');
        $cashOut = $movements->where('type', 'cash_out')->sum('amount');
        $payments = Payment::query()->where('shift_id', $shift->id)->where('payment_method', 'cash')
            ->where('status', PaymentStatusEnum::Captured)->sum('amount');

        return Money::fromDecimal((string) $shift->opening_balance)
            ->add(Money::fromDecimal((string) $cashIn))->add(Money::fromDecimal((string) $payments))
            ->subtract(Money::fromDecimal((string) $cashOut));
    }

    public function isFullyRefunded(Order $order): bool
    {
        $settled = PaymentRefund::query()->where('order_id', $order->id)
            ->where('request_status', PaymentRefund::REQUEST_COMPLETED)->where('financial_status', PaymentRefund::FINANCIAL_SETTLED)
            ->whereIn('refund_method', ['cash', 'gift_card', 'store_credit'])->sum('amount');

        return Money::fromDecimal((string) $settled)->equals(Money::fromDecimal((string) $order->order_amount));
    }

    /** @return array<string, string> */
    public function receivedReturnEvidence(Order $order): array
    {
        $at = now()->utc();
        $calendar = app(\App\Modules\Organization\Services\StoreBusinessCalendar::class)->snapshot((int) $order->tenant_id, (int) $order->store_id, $at);

        return [
            'completed_at' => $at->toDateTimeString(),
            'received_at' => $at->toDateTimeString(),
            'received_business_date' => $calendar['date'],
            'received_timezone' => $calendar['timezone'],
            'received_cutoff' => $calendar['cutoff'],
        ];
    }

    /**
     * Replay guard for `idempotency_key` on return creation (INV-11).
     *
     * @param  array<int, array{order_item_id: int, quantity: int, disposition: string|ReturnDispositionEnum, disposition_reason?: ?string}>  $items
     */
    public function lockedReplay(Order $order, int $actorId, string $key, array $items, string $reason, bool $creditNote, bool $restockInventory): ?OrderReturn
    {
        $existing = OrderReturn::allStores()->where('tenant_id', $order->tenant_id)
            ->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($existing === null) {
            return null;
        }

        if ($existing->order_id !== $order->id || $existing->store_id !== $order->store_id
            || $existing->requested_by_user_id !== $actorId || $existing->status !== OrderReturn::STATUS_COMPLETED
            || $existing->reason !== $reason
            || SalesCreditNote::query()->where('order_return_id', $existing->id)->exists() !== $creditNote) {
            throw new DomainException('Kunci idempotensi sudah digunakan untuk permintaan retur lain.');
        }

        $requested = array_column($items, null, 'order_item_id');
        $recorded = $existing->returnItems()->lockForUpdate()->get()->keyBy('order_item_id');
        if (count($items) !== count($requested) || count($requested) !== $recorded->count()) {
            throw new DomainException('Kunci idempotensi sudah digunakan untuk item atau jumlah yang berbeda.');
        }
        foreach ($requested as $itemId => $input) {
            $line = $recorded->get($itemId);
            $recordedDisposition = $line?->getRawOriginal('disposition');
            $disposition = $input['disposition'] instanceof ReturnDispositionEnum ? $input['disposition']->value : $input['disposition'];
            $dispositionReason = $input['disposition_reason'] ?? '';
            if (! $restockInventory && $disposition === 'restock' && $recordedDisposition === 'write_off_waste') {
                $disposition = 'write_off_waste';
                $dispositionReason = ($dispositionReason ? $dispositionReason.' | ' : '').'Automatic write_off_waste';
            }
            if ($line === null || $line->quantity_returned !== (filter_var($input['quantity'], FILTER_VALIDATE_INT) ?: 0)
                || $recordedDisposition !== $disposition || ($line->disposition_reason ?? '') !== $dispositionReason) {
                throw new DomainException('Kunci idempotensi sudah digunakan untuk item, jumlah, atau disposition yang berbeda.');
            }
        }

        return $existing;
    }

    /** @param array<int, array{payment_id: int, amount: string|int|float, refund_method?: ?string}> $allocations */
    public function assertSameRefundAllocations(OrderReturn $return, array $allocations): void
    {
        $recorded = $return->refunds()->orderBy('id')->lockForUpdate()->get();
        if ($recorded->count() !== count($allocations)) {
            throw new DomainException('Kunci idempotensi sudah digunakan untuk alokasi refund yang berbeda.');
        }

        foreach (array_values($allocations) as $index => $allocation) {
            $refund = $recorded[$index];
            if ((int) $allocation['payment_id'] !== $refund->payment_id
                || ! Money::fromDecimal($allocation['amount'])->equals(Money::fromDecimal($refund->amount))
                || ($allocation['refund_method'] ?? $refund->original_payment_method) !== $refund->refund_method) {
                throw new DomainException('Kunci idempotensi sudah digunakan untuk alokasi refund yang berbeda.');
            }
        }
    }
}
