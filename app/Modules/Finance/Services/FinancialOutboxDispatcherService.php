<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Core\Context\TenantContext;
use App\Modules\Finance\Jobs\ProcessFinancialOutboxJob;
use App\Modules\Finance\Models\FinancialEventOutbox;
use App\Modules\Inventory\Models\IngredientStockMovement;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Sales\Contracts\OrderReturnReaderInterface;
use App\Modules\Sales\Contracts\PosOrderReaderInterface;
use App\Modules\Sales\Contracts\ShiftReaderInterface;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FinancialOutboxDispatcherService
{
    /**
     * Menulis rekaman outbox finansial ke tabel financial_event_outboxes di dalam transaksi yang sama.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordOutboxEvent(
        int $tenantId,
        ?int $storeId,
        string $eventType,
        string $sourceModule,
        string $sourceType,
        int $sourceId,
        ?string $sourceNumber,
        string $idempotencyKey,
        array $payload,
        ?CarbonInterface $occurredAt = null
    ): FinancialEventOutbox {
        $occurred = $occurredAt ?? now();

        $outbox = FinancialEventOutbox::firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'idempotency_key' => $idempotencyKey,
            ],
            [
                'store_id' => $storeId,
                'event_id' => 'EVT-'.strtoupper(str_replace('.', '-', $eventType)).'-'.$sourceId.'-'.time(),
                'event_type' => $eventType,
                'source_module' => $sourceModule,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_number' => $sourceNumber,
                'payload' => $payload,
                'status' => 'PENDING',
                'occurred_at' => $occurred,
                'retry_count' => 0,
            ]
        );

        // Jika baru dibuat dan queue / sync diizinkan, dispatch job
        if ($outbox->wasRecentlyCreated) {
            if (config('finance.sync_posting', false)) {
                try {
                    app(PostingEngineService::class)->processOutboxEvent($outbox);
                } catch (\Throwable $e) {
                    Log::warning("Posting sync outbox #{$outbox->id} tertunda: ".$e->getMessage());
                }
            } else {
                $job = ProcessFinancialOutboxJob::dispatch($outbox->id);
                if ($eventType === 'sales.return.refunded') {
                    $job->afterCommit();
                }
            }
        }

        return $outbox;
    }

    /**
     * Emisi event outbox saat Order POS berstatus Paid (pos.order.paid).
     */
    public function dispatchPosOrderPaid(PosOrderReaderInterface $order): FinancialEventOutbox
    {
        return app(TenantContext::class)->runAs($order->getTenantId(), $order->getStoreId(), function () use ($order): FinancialEventOutbox {
            // 1. Ekstraksi COGS Retail (stock_movements sale_deduction)
            $retailMovements = StockMovement::allStores()
                ->where('tenant_id', $order->getTenantId())
                ->where('order_id', $order->getId())
                ->where('type', 'sale_deduction')
                ->get();

            $cogsRetail = '0.00';
            foreach ($retailMovements as $mov) {
                $qty = abs((float) $mov->quantity);
                // Ambil standard_cost atau moving average cost dari product
                $cost = (string) ($mov->product?->standard_cost ?? $mov->product?->cost_price ?? $mov->unit_cost ?? '0.00');
                $lineCost = bcmul(bc_num($qty), bc_num($cost), 2);
                $cogsRetail = bcadd($cogsRetail, $lineCost, 2);
            }

            // 2. Ekstraksi COGS F&B (ingredient_stock_movements)
            $fnbMovements = IngredientStockMovement::allStores()
                ->where('tenant_id', $order->getTenantId())
                ->where('order_id', $order->getId())
                ->get();

            $cogsFood = '0.00';
            foreach ($fnbMovements as $fnb) {
                $qty = abs((float) $fnb->quantity);
                $cost = (string) ($fnb->unit_cost ?? '0.00');
                $lineCost = bcmul((string) $qty, $cost, 2);
                $cogsFood = bcadd($cogsFood, $lineCost, 2);
            }

            $totalCogs = bcadd($cogsRetail, $cogsFood, 2);

            // 3. Ekstraksi Pembayaran
            $payments = DB::table('payments')
                ->where('order_id', $order->getId())
                ->get();

            $paymentDetails = [];
            $cashAmount = '0.00';
            $pgClearingAmount = '0.00';
            $storeCreditAmount = '0.00';
            $loyaltyRedemptionAmount = '0.00';

            foreach ($payments as $p) {
                $amt = bcadd((string) $p->amount, '0', 2);
                $rawPm = $p->payment_method ?? null;
                $method = (string) $rawPm;
                $paymentDetails[] = [
                    'payment_id' => $p->id,
                    'method' => $method,
                    'amount' => $amt,
                    'reference' => $p->reference_number ?? null,
                ];

                if ($method === 'cash') {
                    $cashAmount = bcadd($cashAmount, $amt, 2);
                } elseif ($method === 'store_credit') {
                    $storeCreditAmount = bcadd($storeCreditAmount, $amt, 2);
                } elseif (in_array($method, ['gift_card', 'loyalty_point', 'loyalty_points', 'loyalty'], true)) {
                    $loyaltyRedemptionAmount = bcadd($loyaltyRedemptionAmount, $amt, 2);
                } else {
                    $pgClearingAmount = bcadd($pgClearingAmount, $amt, 2);
                }
            }

            $toBc = fn ($val) => (is_numeric($val) ? bcadd((string) $val, '0', 2) : '0.00');

            $subtotal = $toBc($order->getSubtotal());
            $tax = $toBc($order->getTaxAmount());
            $total = $toBc($order->getTotalAmount());
            $discount = $toBc($order->getDiscountAmount());
            $serviceCharge = $toBc($order->getServiceChargeAmount());
            $roundingRaw = $order->getRoundingAdjustment();
            $roundingVal = is_numeric($roundingRaw) ? (float) $roundingRaw : 0.0;

            $roundingGainAmount = '0.00';
            $roundingLossAmount = '0.00';
            if ($roundingVal > 0) {
                $roundingGainAmount = bcadd((string) $roundingVal, '0', 2);
            } elseif ($roundingVal < 0) {
                $roundingLossAmount = bcadd((string) abs($roundingVal), '0', 2);
            }

            $payload = [
                'order_id' => $order->getId(),
                'company_id' => $order->getCompanyId(),
                'currency_code' => $order->getCurrencyCode(),
                'order_number' => $order->getOrderNumber(),
                'accounting_date' => Carbon::parse($order->getCreatedAt() ?? now())->toDateString(),
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'service_charge_amount' => $serviceCharge,
                'discount_amount' => $discount,
                'total_amount' => $total,
                'cash_amount' => $cashAmount,
                'pg_clearing_amount' => $pgClearingAmount,
                'store_credit_amount' => $storeCreditAmount,
                'loyalty_redemption_amount' => $loyaltyRedemptionAmount,
                'rounding_gain_amount' => $roundingGainAmount,
                'rounding_loss_amount' => $roundingLossAmount,
                'cogs_retail' => $cogsRetail,
                'cogs_food' => $cogsFood,
                'total_cogs' => $totalCogs,
                'payments' => $paymentDetails,
            ];

            return $this->recordOutboxEvent(
                tenantId: $order->getTenantId(),
                storeId: $order->getStoreId(),
                eventType: 'pos.order.paid',
                sourceModule: 'POS',
                sourceType: 'ORDER',
                sourceId: $order->getId(),
                sourceNumber: $order->getOrderNumber(),
                idempotencyKey: "pos:order:paid:{$order->getId()}",
                payload: $payload,
                occurredAt: $order->getCreatedAt() ? Carbon::parse($order->getCreatedAt()) : now()
            );
        });
    }

    /**
     * Emisi event outbox saat Retur & Refund POS selesai (sales.return.refunded).
     */
    public function dispatchSalesReturnRefunded(OrderReturnReaderInterface $orderReturn): FinancialEventOutbox
    {
        $tenantId = $orderReturn->getTenantId();
        $storeId = $orderReturn->getStoreId();
        $orderId = $orderReturn->getOrderId();
        $returnItems = DB::table('order_return_items as ri')
            ->leftJoin('order_items as oi', fn (JoinClause $join) => $join
                ->on('oi.tenant_id', '=', 'ri.tenant_id')->on('oi.store_id', '=', 'ri.store_id')
                ->on('oi.id', '=', 'ri.order_item_id')->on('oi.product_id', '=', 'ri.product_id')->where('oi.order_id', $orderId))
            ->leftJoin('stock_movements as sm', fn (JoinClause $join) => $join
                ->on('sm.tenant_id', '=', 'ri.tenant_id')->on('sm.store_id', '=', 'ri.store_id')
                ->on('sm.id', '=', 'ri.stock_movement_id')->on('sm.order_item_id', '=', 'ri.order_item_id')
                ->on('sm.product_id', '=', 'ri.product_id')
                ->on('sm.quantity', '=', 'ri.quantity_returned')->where('sm.type', 'restore_compensation')
                ->where('sm.order_id', $orderId))
            ->where('ri.tenant_id', $tenantId)->where('ri.store_id', $storeId)->where('ri.order_return_id', $orderReturn->getId())
            ->get(['ri.order_item_id', 'ri.quantity_returned', 'ri.disposition', 'oi.qty', 'oi.hpp_snapshot',
                'oi.hpp_snapshot_confirmed', 'sm.id as restock_movement_id']);
        $originalRecipeCosts = DB::table('ingredient_stock_movements')
            ->where('tenant_id', $tenantId)->where('store_id', $storeId)->where('order_id', $orderId)
            ->where('type', 'sale_deduction')->where('quantity', '<', 0)->groupBy('order_item_id')
            ->selectRaw('order_item_id, CASE WHEN COUNT(*) = COUNT(unit_cost) THEN SUM(-quantity * unit_cost) END AS cost')
            ->pluck('cost', 'order_item_id');

        $restockCogs = '0.00';
        $wasteCogs = '0.00';
        $missingRestockCost = false;
        $wasteNotReclassified = false;

        foreach ($returnItems as $item) {
            $cost = (string) ($item->hpp_snapshot ?? '0');
            $knownCost = $item->hpp_snapshot !== null && (bccomp($cost, '0', 4) > 0
                || (bccomp($cost, '0', 4) === 0 && $item->hpp_snapshot_confirmed));
            $lineCost = bcmul((string) $item->quantity_returned, $cost, 4);

            if ($item->disposition === 'restock') {
                if ($item->restock_movement_id === null || ! $knownCost) {
                    $missingRestockCost = true;
                } else {
                    $restockCogs = bcadd($restockCogs, $lineCost, 4);
                }
            } elseif ($item->disposition === 'write_off_waste') {
                $recipeCost = $originalRecipeCosts->get($item->order_item_id);
                if ($knownCost && $recipeCost !== null && bccomp((string) $recipeCost, bcmul($cost, (string) $item->qty, 4), 2) === 0) {
                    $wasteCogs = bcadd($wasteCogs, $lineCost, 4);
                } else {
                    $wasteNotReclassified = true;
                }
            }
        }

        $orderRow = DB::table('orders')->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)->where('id', $orderId)
            ->first(['order_code', 'company_id', 'currency_code']);

        $discReversed = $orderReturn->getDiscountReversed();
        $scReturned = $orderReturn->getServiceChargeReturned();
        $accountingDate = Carbon::parse($orderReturn->getCompletedAt() ?? now())->toDateString();
        $tenders = DB::table('payment_refunds')->where('tenant_id', $tenantId)->where('store_id', $storeId)
            ->where('order_return_id', $orderReturn->getId())->where('financial_status', 'settled')->where('request_status', 'completed')
            ->selectRaw('refund_method, SUM(amount) AS amount')->groupBy('refund_method')->pluck('amount', 'refund_method');
        $settledRefund = $tenders->reduce(static fn (string $sum, mixed $amount): string => bcadd($sum, (string) $amount, 2), '0.00');
        $expectedRefund = bcsub(bcadd(bcadd((string) $orderReturn->getSubtotalReturned(),
            (string) $orderReturn->getTaxReturned(), 2), (string) $scReturned, 2), (string) $discReversed, 2);
        $postingHold = match (true) {
            $missingRestockCost => 'HPP atau mutasi restock historis tidak dapat dibuktikan.',
            bccomp((string) $tenders->get('cash', '0'), $expectedRefund, 2) !== 0,
            $tenders->count() !== 1 => 'Aturan jurnal retur saat ini memerlukan refund tunai lunas sesuai nilai retur.',
            default => null,
        };

        $payload = [
            'order_return_id' => $orderReturn->getId(),
            'return_number' => $orderReturn->getReturnNumber(),
            'order_id' => $orderReturn->getOrderId(),
            'order_number' => $orderRow->order_code ?? null,
            'company_id' => $orderRow->company_id ?? null,
            'currency_code' => $orderRow->currency_code ?? 'IDR',
            'accounting_date' => $accountingDate,
            'return_value' => $expectedRefund,
            'refund_allocated_amount' => bcadd((string) $orderReturn->getRefundAmount(), '0', 2),
            'total_refund_amount' => $settledRefund,
            'subtotal_returned' => bcadd((string) $orderReturn->getSubtotalReturned(), '0', 2),
            'tax_returned' => bcadd((string) $orderReturn->getTaxReturned(), '0', 2),
            'discount_reversed' => bcadd((string) $discReversed, '0', 2),
            'service_charge_returned' => bcadd((string) $scReturned, '0', 2),
            'restock_cogs' => bcadd($restockCogs, '0', 2),
            'waste_cogs' => bcadd($wasteCogs, '0', 2),
            'waste_not_reclassified' => $wasteNotReclassified,
            'refund_tenders' => $tenders->all(),
            'posting_hold_reason' => $postingHold,
        ];

        return $this->recordOutboxEvent(
            tenantId: $orderReturn->getTenantId(),
            storeId: $orderReturn->getStoreId(),
            eventType: 'sales.return.refunded',
            sourceModule: 'SALES',
            sourceType: 'ORDER_RETURN',
            sourceId: $orderReturn->getId(),
            sourceNumber: $orderReturn->getReturnNumber(),
            idempotencyKey: "sales:return:refunded:{$orderReturn->getId()}",
            payload: $payload,
            occurredAt: $orderReturn->getCreatedAt() ? Carbon::parse($orderReturn->getCreatedAt()) : now()
        );
    }

    /**
     * Emisi event outbox saat Order POS dibatalkan/void (pos.order.voided).
     */
    public function dispatchPosOrderVoided(PosOrderReaderInterface $order, ?string $accountingDate = null): FinancialEventOutbox
    {
        $orderId = $order->getId();
        $tenantId = $order->getTenantId();
        $storeId = $order->getStoreId();
        $orderNumber = $order->getOrderNumber();

        // 1. Ekstraksi COGS Retail & F&B
        [$retailMovements, $fnbMovements] = app(TenantContext::class)->runAs($tenantId, $storeId, function () use ($tenantId, $orderId): array {
            return [
                StockMovement::allStores()
                    ->where('tenant_id', $tenantId)
                    ->where('order_id', $orderId)
                    ->where('type', 'sale_deduction')
                    ->get(),
                IngredientStockMovement::allStores()
                    ->where('tenant_id', $tenantId)
                    ->where('order_id', $orderId)
                    ->get(),
            ];
        });

        $cogsRetail = '0.00';
        foreach ($retailMovements as $mov) {
            $qty = abs((float) $mov->quantity);
            $cost = (string) ($mov->product->standard_cost ?? $mov->product->cost_price ?? $mov->unit_cost ?? '0.00');
            $lineCost = bcmul(bc_num($qty), bc_num($cost), 2);
            $cogsRetail = bcadd($cogsRetail, $lineCost, 2);
        }

        $cogsFood = '0.00';
        foreach ($fnbMovements as $fnb) {
            $qty = abs((float) $fnb->quantity);
            $cost = (string) ($fnb->unit_cost ?? '0.00');
            $lineCost = bcmul((string) $qty, $cost, 2);
            $cogsFood = bcadd($cogsFood, $lineCost, 2);
        }

        $totalCogs = bcadd($cogsRetail, $cogsFood, 2);

        // 2. Ekstraksi Pembayaran
        $payments = DB::table('payments')
            ->where('order_id', $orderId)
            ->whereIn('status', ['captured', \App\Enums\PaymentStatusEnum::Captured->value])
            ->get();

        if ($payments->isEmpty()) {
            $payments = DB::table('payments')
                ->where('order_id', $orderId)
                ->whereIn('status', ['voided', \App\Enums\PaymentStatusEnum::Voided->value])
                ->get();
        }

        if ($payments->isEmpty()) {
            $payments = DB::table('payments')
                ->where('order_id', $orderId)
                ->get();
        }

        $paymentDetails = [];
        $cashAmount = '0.00';
        $pgClearingAmount = '0.00';
        $storeCreditAmount = '0.00';
        $loyaltyRedemptionAmount = '0.00';

        foreach ($payments as $p) {
            $amt = bcadd((string) $p->amount, '0', 2);
            $rawPm = $p->payment_method ?? null;
            $method = (string) $rawPm;
            $paymentDetails[] = [
                'payment_id' => $p->id,
                'method' => $method,
                'amount' => $amt,
                'reference' => $p->reference_number ?? null,
            ];

            if ($method === 'cash') {
                $cashAmount = bcadd($cashAmount, $amt, 2);
            } elseif ($method === 'store_credit') {
                $storeCreditAmount = bcadd($storeCreditAmount, $amt, 2);
            } elseif (in_array($method, ['gift_card', 'loyalty_point', 'loyalty_points', 'loyalty'], true)) {
                $loyaltyRedemptionAmount = bcadd($loyaltyRedemptionAmount, $amt, 2);
            } else {
                $pgClearingAmount = bcadd($pgClearingAmount, $amt, 2);
            }
        }

        $toBc = fn ($val) => (is_numeric($val) ? bcadd((string) $val, '0', 2) : '0.00');

        $subtotal = $toBc($order->getSubtotal());
        $tax = $toBc($order->getTaxAmount());
        $total = $toBc($order->getTotalAmount());
        $discount = $toBc($order->getDiscountAmount());
        $serviceCharge = $toBc($order->getServiceChargeAmount());
        $roundingRaw = $order->getRoundingAdjustment();
        $roundingVal = is_numeric($roundingRaw) ? (float) $roundingRaw : 0.0;
        $roundingGainAmount = '0.00';
        $roundingLossAmount = '0.00';
        if ($roundingVal > 0) {
            $roundingGainAmount = bcadd((string) $roundingVal, '0', 2);
        } elseif ($roundingVal < 0) {
            $roundingLossAmount = bcadd((string) abs($roundingVal), '0', 2);
        }

        // 3. Tentukan accounting_date reversal (Koreksi #4)
        $resolvedDate = $accountingDate;
        if (! $resolvedDate) {
            $createdAt = $order->getCreatedAt();
            $origOrderDate = Carbon::parse($createdAt ?? now())->toDateString();
            try {
                app(AccountingPeriodService::class)->resolveOpenPeriodForDate($origOrderDate, $tenantId);
                $resolvedDate = $origOrderDate;
            } catch (\Throwable) {
                // Periode asal sudah HARD_CLOSED: gunakan tanggal kejadian reversal hari ini
                $resolvedDate = now()->toDateString();
            }
        }

        $payload = [
            'order_id' => $orderId,
            'company_id' => $order->getCompanyId(),
            'currency_code' => $order->getCurrencyCode(),
            'order_number' => $orderNumber,
            'accounting_date' => $resolvedDate,
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'service_charge_amount' => $serviceCharge,
            'discount_amount' => $discount,
            'total_amount' => $total,
            'cash_amount' => $cashAmount,
            'pg_clearing_amount' => $pgClearingAmount,
            'store_credit_amount' => $storeCreditAmount,
            'loyalty_redemption_amount' => $loyaltyRedemptionAmount,
            'rounding_gain_amount' => $roundingGainAmount,
            'rounding_loss_amount' => $roundingLossAmount,
            'cogs_retail' => $cogsRetail,
            'cogs_food' => $cogsFood,
            'total_cogs' => $totalCogs,
            'payments' => $paymentDetails,
        ];

        return $this->recordOutboxEvent(
            tenantId: $tenantId,
            storeId: $storeId,
            eventType: 'pos.order.voided',
            sourceModule: 'POS',
            sourceType: 'ORDER',
            sourceId: $orderId,
            sourceNumber: $orderNumber,
            idempotencyKey: "pos:order:voided:{$orderId}",
            payload: $payload,
            occurredAt: now()
        );
    }

    /**
     * Emisi event outbox saat Shift Kasir ditutup dengan selisih kas (pos.shift.closed).
     */
    public function dispatchShiftClosed(ShiftReaderInterface $shift): ?FinancialEventOutbox
    {
        $cashDifference = (int) $shift->getCashDifference();

        // Jika selisih kas 0.00, tidak memerlukan jurnal selisih kas (no-op)
        if ($cashDifference === 0) {
            return null;
        }

        $diffDec = bcadd((string) abs($cashDifference), '0', 2);
        $isOver = $cashDifference > 0;
        $overageAmount = $isOver ? $diffDec : '0.00';
        $shortageAmount = ! $isOver ? $diffDec : '0.00';

        $payload = [
            'shift_id' => $shift->getId(),
            'accounting_date' => Carbon::parse($shift->getClosedAt() ?? now())->toDateString(),
            'expected_cash' => bcadd((string) $shift->getExpectedCash(), '0', 2),
            'closing_balance' => bcadd((string) $shift->getClosingBalance(), '0', 2),
            'cash_difference' => (string) $cashDifference,
            'difference_amount' => $diffDec,
            'overage_amount' => $overageAmount,
            'shortage_amount' => $shortageAmount,
            'is_over' => $isOver,
        ];

        return $this->recordOutboxEvent(
            tenantId: $shift->getTenantId(),
            storeId: $shift->getStoreId(),
            eventType: 'pos.shift.closed',
            sourceModule: 'POS',
            sourceType: 'SHIFT',
            sourceId: $shift->getId(),
            sourceNumber: $shift->getShiftNumber() ?? ('SHIFT-'.$shift->getId()),
            idempotencyKey: "pos:shift:closed:{$shift->getId()}",
            payload: $payload,
            occurredAt: $shift->getClosedAt() ? Carbon::parse($shift->getClosedAt()) : now()
        );
    }

    /**
     * Emisi event outbox saat Pesanan OFD (GrabFood/GoFood) selesai (ofd.order.completed).
     * Jurnal seimbang Rp 0,00:
     * Dr 1125 Piutang Kliring OFD = Gross + Tax - MerchantPromoSubsidy
     * Dr 4195 Subsidi Promo Merchant OFD = MerchantPromoSubsidy
     * Cr 4100 Pendapatan Penjualan = Gross
     * Cr 2200 Utang Pajak PB1/PPN = Tax
     * Dr 5200 Beban Komisi Platform OFD = Commission
     * Cr 1125 Piutang Kliring OFD = Commission
     */
    public function dispatchOfdOrderCompleted(
        PosOrderReaderInterface $order,
        string|int|float $commissionAmount = '0.00',
        string|int|float $merchantPromoSubsidy = '0.00'
    ): FinancialEventOutbox {
        $gross = bcadd((string) $order->getSubtotal(), '0', 2);
        $tax = bcadd((string) $order->getTaxAmount(), '0', 2);
        $promoSubsidy = bcadd((string) $merchantPromoSubsidy, '0', 2);
        $commission = bcadd((string) $commissionAmount, '0', 2);

        // Net piutang kliring sebelum komisi = Gross + Tax - PromoSubsidy
        $netReceivable = bcsub(bcadd($gross, $tax, 2), $promoSubsidy, 2);
        // Net payout yang akan dicairkan ke bank = NetReceivable - Commission
        $netPayout = bcsub($netReceivable, $commission, 2);

        $payload = [
            'order_id' => $order->getId(),
            'company_id' => $order->getCompanyId(),
            'currency_code' => $order->getCurrencyCode(),
            'order_code' => $order->getOrderNumber(),
            'subtotal' => $gross,
            'tax_amount' => $tax,
            'merchant_promo_subsidy' => $promoSubsidy,
            'net_receivable_amount' => $netReceivable,
            'commission_amount' => $commission,
            'net_payout_amount' => $netPayout,
            'accounting_date' => Carbon::parse($order->getCreatedAt() ?? now())->toDateString(),
        ];

        return $this->recordOutboxEvent(
            tenantId: $order->getTenantId(),
            storeId: $order->getStoreId(),
            eventType: 'ofd.order.completed',
            sourceModule: 'OFD',
            sourceType: 'ORDER',
            sourceId: $order->getId(),
            sourceNumber: $order->getOrderNumber(),
            idempotencyKey: "ofd:order:completed:{$order->getId()}",
            payload: $payload,
            occurredAt: $order->getCreatedAt() ? Carbon::parse($order->getCreatedAt()) : now()
        );
    }

    /**
     * Emisi event outbox saat dana settlement OFD dicairkan ke rekening bank (ofd.payout.settled).
     * Jurnal:
     * Dr 1110 Bank Utama = settled_amount
     * Cr 1125 Piutang Kliring OFD = settled_amount
     * (Menolkan saldo akun 1125 tepat Rp 0,00!)
     */
    public function dispatchOfdPayoutSettled(
        int $tenantId,
        int $storeId,
        string $payoutReference,
        string|int|float $settledAmount
    ): FinancialEventOutbox {
        $amount = bcadd((string) $settledAmount, '0', 2);

        $payload = [
            'settled_amount' => $amount,
            'payout_reference' => $payoutReference,
            'accounting_date' => now()->toDateString(),
        ];

        return $this->recordOutboxEvent(
            tenantId: $tenantId,
            storeId: $storeId,
            eventType: 'ofd.payout.settled',
            sourceModule: 'OFD',
            sourceType: 'PAYOUT',
            sourceId: (int) crc32($payoutReference),
            sourceNumber: $payoutReference,
            idempotencyKey: "ofd:payout:settled:{$tenantId}:{$payoutReference}",
            payload: $payload,
            occurredAt: now()
        );
    }
}
