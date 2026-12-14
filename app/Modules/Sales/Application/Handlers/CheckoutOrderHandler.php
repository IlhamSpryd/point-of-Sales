<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application\Handlers;

use App\Core\Context\TenantContext;
use App\Enums\OrderFulfillmentStatus;
use App\Enums\OrderLifecycleStatus;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatusEnum;
use App\Events\KdsOrderCreated;
use App\Modules\Sales\Application\Services\DiscountQuotaProbe;
use App\Modules\Sales\Application\Services\PosTableAndCustomerSyncService;
use App\Modules\Sales\Domain\Services\OrderLinePreparationService;
use App\Modules\Sales\Domain\Services\OrderPaymentTenderService;
use App\Modules\Sales\Domain\Services\OrderStockDeductionService;
use App\Modules\Sales\Domain\Services\OrderTotalsCalculatorService;
use App\Modules\Sales\Exceptions\ShiftClosedException;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\ParkedCart;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\PaymentAttempt;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Models\Table;
use App\Platform\Documents\DocumentSequenceService;
use App\Platform\Money\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Handles core synchronous POS transaction creation and checkout orchestration (ADR-107 / ADR-108).
 * Ensures DB transactions remain free from synchronous external network I/O.
 */
class CheckoutOrderHandler
{
    public function __construct(
        protected OrderTotalsCalculatorService $totalsCalculator,
        protected OnlinePaymentAndWebhookHandler $onlinePaymentHandler,
        protected PosTableAndCustomerSyncService $tableSyncService,
        protected VoidAndRestoreOrderHandler $voidHandler,
        protected OrderPaymentTenderService $paymentTenderService,
        protected OrderStockDeductionService $stockDeductionService,
        protected OrderLinePreparationService $linePreparationService
    ) {}

    /**
     * Invoke the Midtrans Snap gateway and persist the resulting token.
     *
     * MUST only be called outside the synchronous DB transaction (DB::afterCommit or the test harness),
     * never from inside the checkout closure itself (ADR-107 / NoHttpInTransactionTest).
     *
     * @param  array<string, mixed>  $snapParams
     */
    private function requestSnapTokenAfterCommit(Order $order, array $snapParams): void
    {
        try {
            $token = $this->onlinePaymentHandler->requestMidtransSnapToken($snapParams, $order);
            $order->forceFill(['snap_token' => $token])->save();
        } catch (\Throwable $e) {
            Log::error('[SNAP] gagal membuat token', ['order' => $order->order_code, 'error' => $e->getMessage()]);

            try {
                $this->onlinePaymentHandler->updateStatusFromMidtransNotification($order->order_code, 'cancel', null, (int) $order->order_amount);
            } catch (\Throwable $inner) {
                Log::critical('[SNAP] gagal membatalkan order setelah Snap gagal', ['order' => $order->order_code, 'error' => $inner->getMessage()]);
            }
        }
    }

    public function createTransaction(array $data, int $userId): Order
    {
        $tenantContext = app(TenantContext::class);
        $resolver = app(\App\Platform\Tenancy\TenantContextResolver::class);
        $actor = auth()->user();

        // ADR-104: tenant/store identity is NEVER trusted from the payload. The resolver validates any
        // claimed tenant/store against the authenticated context and the actor's allowed store set.
        $tenantId = $resolver->tenantId($data, $actor instanceof \App\Core\Contracts\TenantActorInterface ? $actor : null);
        $requestedStoreId = $resolver->storeId($data, $actor instanceof \App\Core\Contracts\TenantActorInterface ? $actor : null);

        if (! empty($data['idempotency_key'])) {
            $existingOrder = $tenantContext->runAs(
                $tenantId,
                $requestedStoreId,
                fn () => Order::allStores()
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $data['idempotency_key'])
                    ->first()
            );
            if ($existingOrder) {
                return $existingOrder;
            }
        }

        try {
            return DB::transaction(function () use ($data, $userId, $tenantId, $requestedStoreId) {
                $activeStoreId = $requestedStoreId;
                $tablesEnabled = app(\App\Modules\Subscription\Services\EntitlementService::class)->isTablesEnabled((int) $tenantId, $activeStoreId ? (int) $activeStoreId : null);
                $orderType = OrderType::coerce($data['order_type'] ?? null) ?? OrderType::DineIn;

                $tableId = null;
                $tableNumber = null;
                $lockedTable = null;

                $hasActiveTables = false;
                if ($tablesEnabled && $activeStoreId !== null) {
                    $hasActiveTables = Table::forBranch((int) $activeStoreId)
                        ->where('is_active', true)
                        ->exists();
                }

                if ($tablesEnabled && $orderType === OrderType::DineIn) {
                    $requestedTableId = $data['table_id'] ?? null;

                    if (! empty($requestedTableId)) {
                        $lockedTable = Table::forBranch((int) $activeStoreId)
                            ->where('id', $requestedTableId)
                            ->lockForUpdate()
                            ->first();

                        if (! $lockedTable) {
                            throw ValidationException::withMessages([
                                'table_id' => 'Table not found or does not belong to this branch.',
                            ]);
                        }

                        if (! $lockedTable->is_active || $lockedTable->operational_status === 'disabled') {
                            throw ValidationException::withMessages([
                                'table_id' => 'Table is currently inactive and cannot be used.',
                            ]);
                        }

                        $tableId = $lockedTable->id;
                        $tableNumber = $lockedTable->table_name;
                    } elseif ($hasActiveTables) {
                        throw ValidationException::withMessages([
                            'table_id' => 'Table is required for Dine-In orders.',
                        ]);
                    } else {
                        $tableId = null;
                        $tableNumber = null;
                    }
                }

                $activeShift = null;
                $isOfflineRecon = (bool) ($data['offline_post_close_reconciliation'] ?? false);
                if (! $isOfflineRecon && ($data['checkout_source'] ?? $data['origin_channel'] ?? null) === 'pos_terminal' && empty($data['shift_id'])) {
                    $data['shift_id'] = $this->tableSyncService->resolveOpenShiftOrFail($userId, $activeStoreId);
                }
                if (! empty($data['shift_id'])) {
                    $activeShift = Shift::allBranchesInTenant()->where('id', $data['shift_id'])->where('store_id', $activeStoreId)->lockForUpdate()->first();
                    if (! $isOfflineRecon && (! $activeShift || $activeShift->status !== 'open')) {
                        throw new ShiftClosedException('Your register shift was just closed. This transaction has been cancelled, please open a new shift before proceeding.');
                    }
                    if (! $isOfflineRecon && ($activeShift->active_cashier_id ?? $activeShift->user_id) !== $userId) {
                        throw ValidationException::withMessages(['shift_id' => 'Shift does not belong to current cashier.']);
                    }
                }

                $resolvedDeviceId = $data['created_by_device_id'] ?? ($activeShift ? $activeShift->device_id : null);

                $parkedCart = null;
                if (! empty($data['parked_cart_id'])) {
                    $parkedCart = ParkedCart::where('id', $data['parked_cart_id'])
                        ->where('status', ParkedCart::STATUS_PARKED)
                        ->lockForUpdate()
                        ->first();

                    if (! $parkedCart) {
                        throw ValidationException::withMessages([
                            'parked_cart_id' => 'The parked cart is no longer active or has already been converted.',
                        ]);
                    }
                }

                $parsedPaymentLegs = null;
                if (! empty($data['payments']) && is_array($data['payments'])) {
                    $parsedPaymentLegs = $this->paymentTenderService->parsePaymentLegs($data['payments']);
                }

                $mergedItems = [];
                foreach ($data['items'] as $rawItem) {
                    if (! isset($rawItem['quantity']) || (int) $rawItem['quantity'] <= 0) {
                        throw ValidationException::withMessages([
                            'items' => 'Item quantity must be greater than zero.',
                        ]);
                    }

                    $optKey = '';
                    if (! empty($rawItem['options'])) {
                        $optIds = collect($rawItem['options'])->pluck('modifier_id')->filter()->sort()->values()->all();
                        $optKey = implode('-', $optIds);
                    }
                    $customPriceKey = isset($rawItem['custom_price']) ? (string) $rawItem['custom_price'] : 'none';
                    $variantKey = isset($rawItem['product_variant_id']) ? (string) $rawItem['product_variant_id'] : 'none';
                    $uomKey = isset($rawItem['uom_id']) ? (string) $rawItem['uom_id'] : 'none';
                    $groupKey = "{$rawItem['product_id']}|{$variantKey}|{$uomKey}|{$optKey}|{$customPriceKey}";

                    if (! isset($mergedItems[$groupKey])) {
                        $mergedItems[$groupKey] = $rawItem;
                    } else {
                        $mergedItems[$groupKey]['quantity'] += $rawItem['quantity'];
                    }
                }

                $prep = $this->linePreparationService->prepareOrderLines($mergedItems, $data, $activeStoreId, $userId);
                $lines = $prep['lines'];
                $subtotalAmount = $prep['subtotalAmount'];
                $approvalRequiredItemDiscountSum = $prep['approvalRequiredItemDiscountSum'];
                $bomBreakdownByLineIndex = $prep['bomBreakdownByLineIndex'];
                $products = $prep['products'];
                $lockedIngredients = $prep['lockedIngredients'];

                $discountAmount = 0;
                $discountId = $data['discount_id'] ?? null;
                $discount = null;
                $totalItemDiscounts = array_sum(array_column($lines, 'item_discount_amount'));

                if ($discountId) {
                    $discount = \App\Modules\Pricing\Models\Discount::where('id', $discountId)->lockForUpdate()->first();
                    $now = now();
                    $isValidDiscount = $discount && $discount->is_active && $subtotalAmount >= $discount->min_purchase_amount;

                    if ($isValidDiscount && $discount->valid_from && $now->lt($discount->valid_from)) {
                        $isValidDiscount = false;
                    }
                    if ($isValidDiscount && $discount->valid_until && $now->gt($discount->valid_until)) {
                        $isValidDiscount = false;
                    }

                    if ($isValidDiscount && $totalItemDiscounts > 0 && ! $discount->is_stackable) {
                        throw ValidationException::withMessages([
                            'discount_id' => 'This discount voucher cannot be combined with product discounts.',
                        ]);
                    }

                    if ($isValidDiscount && $discount->usage_limit !== null) {
                        // Dibaca dari koneksi autocommit terpisah: snapshot
                        // REPEATABLE READ transaksi ini bisa basi ketika checkout
                        // paralel baru saja commit redemption.
                        $appliedCount = app(DiscountQuotaProbe::class)->appliedCount(
                            (int) $discount->id,
                            \App\Modules\Pricing\Models\DiscountRedemption::STATUS_APPLIED
                        );

                        if ($appliedCount >= $discount->usage_limit) {
                            throw ValidationException::withMessages([
                                'discount_id' => 'Discount voucher quota has been reached.',
                            ]);
                        }
                    }

                    if ($isValidDiscount) {
                        $baseForOrderDiscount = $discount->is_stackable ? max(0, $subtotalAmount - $totalItemDiscounts) : $subtotalAmount;
                        if ($discount->type === 'percentage') {
                            $calc = (int) round($baseForOrderDiscount * ($discount->value / 100));
                            $discountAmount = $discount->max_discount_amount ? min($calc, $discount->max_discount_amount) : $calc;
                        } else {
                            $discountAmount = min((int) $baseForOrderDiscount, $discount->value);
                        }
                    } else {
                        $discountId = null;
                    }
                }

                $manualDiscount = (int) ($data['manual_discount_amount'] ?? 0);
                app(\App\Modules\Pricing\Services\DiscountApprovalService::class)->validateOrderDiscountsAndApprovals(
                    (string) $subtotalAmount, $manualDiscount, $approvalRequiredItemDiscountSum,
                    ! empty($data['approval_id']) ? (int) $data['approval_id'] : null, (int) $tenantId, $activeStoreId, $userId
                );
                if ($manualDiscount > 0) {
                    $discountAmount = ($discount !== null && ! $discount->is_stackable)
                        ? min((int) $subtotalAmount, max($discountAmount, $manualDiscount))
                        : min((int) $subtotalAmount, $discountAmount + $manualDiscount);
                }

                $lineNets = array_column($lines, 'effective_subtotal');
                // Discount allocation runs in integer minor units (ADR-106); the returned map is minor units.
                $allocatedOrderDiscountsMinor = app(\App\Modules\Pricing\Services\DiscountAllocationService::class)->allocate(
                    Money::fromDecimal($discountAmount)->minor,
                    $lineNets
                );
                $allocatedOrderDiscounts = [];
                $appliedOrderDiscount = Money::zero();
                foreach ($allocatedOrderDiscountsMinor as $lineIndex => $allocatedMinor) {
                    $lineMoney = new Money($allocatedMinor);
                    $allocatedOrderDiscounts[$lineIndex] = $lineMoney->toDecimal();
                    $appliedOrderDiscount = $appliedOrderDiscount->add($lineMoney);
                }
                $totalDiscount = $appliedOrderDiscount->add(Money::fromDecimal($totalItemDiscounts))->toDecimal();

                $calculatedTotals = $this->totalsCalculator->calculateOrderTotals(
                    $subtotalAmount,
                    $totalDiscount,
                    $data['service_charge_amount'] ?? 0,
                    storeId: $activeStoreId,
                    tableService: $orderType === OrderType::DineIn && $tableId !== null,
                );
                $taxAmount = $calculatedTotals['tax_amount'];
                $totalAmount = $calculatedTotals['total_amount'];
                $dppAmount = (int) $calculatedTotals['dpp_amount'];
                $serviceChargeAmount = (int) $calculatedTotals['service_charge_amount'];
                $roundingAdjustment = (int) $calculatedTotals['rounding_adjustment'];

                $resolvedPayments = $this->paymentTenderService->resolveCheckoutPayments(
                    parsedPaymentLegs: $parsedPaymentLegs,
                    data: $data,
                    totalAmount: (int) $totalAmount,
                    tenantId: $tenantId,
                    activeStoreId: $activeStoreId
                );

                $dominantPaymentMethod = $resolvedPayments['dominant_payment_method'];
                $cashReceivedForReceipt = $resolvedPayments['cash_received'];
                $orderChangeForReceipt = $resolvedPayments['order_change'];
                $finalPaymentLegs = $resolvedPayments['final_payment_legs'];
                $isDeferredCash = $resolvedPayments['is_deferred_cash'];
                $initialStatus = $resolvedPayments['initial_status'];
                $data['source_reference'] = $resolvedPayments['source_reference'];
                $offlineCashVariance = $resolvedPayments['offline_cash_variance'];
                $offlineVarianceApprovalId = $resolvedPayments['offline_variance_approval_id'];
                if ($offlineCashVariance !== 0) {
                    $roundingAdjustment = (int) ($roundingAdjustment + $offlineCashVariance);
                    $totalAmount = $resolvedPayments['effective_order_amount'];
                }

                $orderCode = app(DocumentSequenceService::class)->nextOrderCode(
                    (int) $tenantId,
                    $activeStoreId !== null ? (int) $activeStoreId : null,
                    date('Ym')
                );

                $companyId = $activeStoreId !== null && empty($data['is_offline_sync'])
                    ? DB::table('stores')->where('tenant_id', $tenantId)->where('id', $activeStoreId)->sharedLock()->value('company_id')
                    : null;

                $order = Order::forceCreate([
                    'user_id' => $userId,
                    'company_id' => $companyId,
                    'recognition_requires_handover' => $orderType !== OrderType::Delivery
                        && ($data['origin_channel'] ?? 'pos_cashier') === 'pos_cashier',
                    'shift_id' => $data['shift_id'] ?? null,
                    'order_code' => $orderCode,
                    'idempotency_key' => $data['idempotency_key'] ?? (string) Str::uuid(),
                    'order_date' => now()->toDateString(),
                    'subtotal_amount' => $subtotalAmount,
                    'discount_id' => $discountId,
                    'discount_amount' => $totalDiscount,
                    'dpp_amount' => $dppAmount,
                    'service_charge_amount' => $serviceChargeAmount,
                    'tax_amount' => $taxAmount,
                    'tax_treatment' => $calculatedTotals['tax_treatment'],
                    'rounding_adjustment' => $roundingAdjustment,
                    'applied_promotions_summary' => ! empty($data['applied_promotions_summary']) ? json_encode($data['applied_promotions_summary']) : null,
                    'order_amount' => $totalAmount,
                    'cash_received' => $cashReceivedForReceipt,
                    'order_change' => $orderChangeForReceipt,
                    'order_status' => $initialStatus,
                    'order_lifecycle_status' => $initialStatus === OrderStatus::Paid ? OrderLifecycleStatus::Confirmed->value : OrderLifecycleStatus::Submitted->value,
                    'payment_status' => $initialStatus === OrderStatus::Paid ? OrderPaymentStatus::Paid->value : OrderPaymentStatus::AwaitingPayment->value,
                    'fulfillment_status' => $initialStatus === OrderStatus::Paid ? OrderFulfillmentStatus::InPreparation->value : OrderFulfillmentStatus::Unfulfilled->value,
                    'operational_unit_id' => $data['operational_unit_id'] ?? null,
                    'payment_method' => $dominantPaymentMethod,
                    'table_id' => $tableId,
                    'table_session_id' => $data['table_session_id'] ?? null,
                    'table_number' => $tableNumber,
                    'customer_id' => $data['customer_id'] ?? null,
                    'order_type' => $orderType->value,
                    'origin_channel' => $data['origin_channel'] ?? 'pos_cashier',
                    'order_channel' => $data['order_channel'] ?? ($data['origin_channel'] ?? 'pos_cashier'),
                    'external_order_id' => $data['external_order_id'] ?? null,
                    'external_short_code' => $data['external_short_code'] ?? null,
                    'driver_name' => $data['driver_name'] ?? null,
                    'driver_phone' => $data['driver_phone'] ?? null,
                    'platform_commission_rate' => $data['platform_commission_rate'] ?? 0.00,
                    'platform_commission_amount' => $data['platform_commission_amount'] ?? 0.00,
                    'merchant_promo_subsidy' => $data['merchant_promo_subsidy'] ?? 0.00,
                    'net_payout_amount' => $data['net_payout_amount'] ?? 0.00,
                    'payment_timing' => $data['payment_timing'] ?? ($isDeferredCash ? 'pay_later' : ($initialStatus === OrderStatus::Paid ? 'paid' : 'pay_first')),
                    'sent_to_kitchen_at' => $data['sent_to_kitchen_at'] ?? ($initialStatus === OrderStatus::Paid ? now() : ($isDeferredCash ? now() : null)),
                    'source_reference' => $data['source_reference'] ?? null,
                    'created_by_device_id' => $resolvedDeviceId,
                    'is_offline_sync' => (bool) ($data['is_offline_sync'] ?? false),
                    'offline_post_close_reconciliation' => (bool) ($data['offline_post_close_reconciliation'] ?? false),
                    'offline_synced_at' => ! empty($data['is_offline_sync']) ? ($data['offline_synced_at'] ?? now()) : null,
                    'offline_client_uuid' => $data['offline_client_uuid'] ?? null,
                ]);

                if ($lockedTable !== null) {
                    $lockedTable->update(['operational_status' => 'occupied']);
                }

                if (! empty($data['approval_id'])) {
                    app(\App\Modules\Pricing\Services\DiscountApprovalService::class)->consumeApproval((int) $data['approval_id'], (int) $order->id);
                }

                if ($offlineVarianceApprovalId !== null && (int) $offlineVarianceApprovalId !== (int) ($data['approval_id'] ?? 0)) {
                    app(\App\Modules\Pricing\Services\DiscountApprovalService::class)->consumeApproval((int) $offlineVarianceApprovalId, (int) $order->id);
                }

                if ($offlineCashVariance !== 0) {
                    app(\App\Platform\Audit\AuditLoggerInterface::class)->log(
                        tenantId: (int) $order->tenant_id,
                        action: 'pos.offline_cash_variance',
                        userId: $userId,
                        storeId: $order->store_id !== null ? (int) $order->store_id : null,
                        subjectType: Order::class,
                        subjectId: (int) $order->id,
                        description: "Offline cash sync variance of Rp {$offlineCashVariance} recorded on order {$order->order_code}.",
                        metadata: [
                            'offline_paid' => (int) $order->order_amount,
                            'catalog_total' => (int) $order->order_amount - $offlineCashVariance,
                            'variance' => $offlineCashVariance,
                            'approval_id' => $offlineVarianceApprovalId,
                        ]
                    );
                }

                if (! empty($data['cart_uuid'])) {
                    app(\App\Modules\Pricing\Services\VoucherService::class)->commitVoucher((string) $data['cart_uuid'], (int) $order->id);
                }

                $createdItems = [];
                foreach ($lines as $idx => $line) {
                    $itemDiscountAmount = Money::fromDecimal((string) $line['item_discount_amount']);
                    $allocatedOrderDiscount = Money::fromDecimal((string) ($allocatedOrderDiscounts[$idx] ?? '0.00'));
                    $lineSubtotal = Money::fromDecimal((string) $line['order_subtotal']);
                    $netLineTotal = $lineSubtotal->subtract($itemDiscountAmount)->subtract($allocatedOrderDiscount);

                    $prodModel = $products->firstWhere('id', (int) $line['product_id']);
                    $hasBomOrRecipe = $prodModel ? $prodModel->ingredients->isNotEmpty() : false;
                    $fulfillmentChannel = $orderType === OrderType::DineIn ? 'on_premise_dine_in' : 'takeaway_counter';
                    $kitchenPrep = ($hasBomOrRecipe || $orderType === OrderType::DineIn) ? 'queued' : 'not_applicable';
                    $shippingDispatch = (! $hasBomOrRecipe && ($prodModel && $prodModel->track_inventory)) ? 'picking_pending' : 'not_applicable';

                    $orderItem = OrderItem::create(array_merge(Arr::except($line, ['needs_stock_deduction', 'effective_subtotal']), [
                        'order_id' => $order->id,
                        'tenant_id' => $order->tenant_id,
                        'store_id' => $order->store_id,
                        'item_discount_id' => $line['item_discount_id'] ?? null,
                        'item_discount_amount' => $itemDiscountAmount->toDecimal(),
                        'allocated_order_discount_amount' => $allocatedOrderDiscount->toDecimal(),
                        'net_line_total' => $netLineTotal->isNegative() ? '0.00' : $netLineTotal->toDecimal(),
                        'fulfillment_channel' => $fulfillmentChannel,
                        'kitchen_prep_status' => $kitchenPrep,
                        'shipping_dispatch_status' => $shippingDispatch,
                    ]));
                    $createdItems[] = $orderItem;
                }

                $this->stockDeductionService->deductStockForOrder(
                    $order,
                    $lines,
                    $createdItems,
                    $products,
                    $bomBreakdownByLineIndex,
                    $lockedIngredients,
                    $userId
                );

                if (! empty($finalPaymentLegs)) {
                    $this->paymentTenderService->processPaymentLegTenders($order, $finalPaymentLegs, $userId);

                    foreach ($finalPaymentLegs as $i => $leg) {
                        Payment::create([
                            'tenant_id' => $order->tenant_id,
                            'store_id' => $order->store_id,
                            'device_id' => $resolvedDeviceId,
                            'order_id' => $order->id,
                            'shift_id' => $order->shift_id,
                            'payment_method' => $leg['method'],
                            'amount' => $leg['amount'],
                            'amount_tendered' => $leg['amount_tendered'] ?? $leg['amount'],
                            'change_amount' => $leg['change_amount'] ?? 0,
                            'reference_number' => $leg['reference_number'] ?? null,
                            'status' => PaymentStatusEnum::Captured,
                            'captured_at' => ! empty($data['is_offline_sync']) ? null : now(),
                            'processed_by' => $userId,
                            'idempotency_key' => $leg['idempotency_key'] ?? ('payment:'.$order->order_code.':'.$i),
                            'is_offline_sync' => (bool) ($data['is_offline_sync'] ?? false),
                            'offline_synced_at' => ! empty($data['is_offline_sync']) ? ($data['offline_synced_at'] ?? now()) : null,
                        ]);
                    }
                } elseif ($initialStatus === OrderStatus::Paid) {
                    $paymentMethodEnum = PaymentMethod::from($dominantPaymentMethod);
                    $syntheticLeg = [
                        'method' => $paymentMethodEnum,
                        'amount' => $totalAmount,
                        'card_number' => $data['card_number'] ?? $data['reference_number'] ?? null,
                        'reference_number' => $data['reference_number'] ?? $data['card_number'] ?? null,
                        'pin' => $data['pin'] ?? null,
                    ];
                    $this->paymentTenderService->processPaymentLegTenders($order, [$syntheticLeg], $userId);

                    Payment::create([
                        'tenant_id' => $order->tenant_id,
                        'store_id' => $order->store_id,
                        'device_id' => $resolvedDeviceId,
                        'order_id' => $order->id,
                        'shift_id' => $order->shift_id,
                        'payment_method' => $paymentMethodEnum,
                        'amount' => $totalAmount,
                        'amount_tendered' => $cashReceivedForReceipt ?? $totalAmount,
                        'change_amount' => $orderChangeForReceipt,
                        'status' => PaymentStatusEnum::Captured,
                        'captured_at' => ! empty($data['is_offline_sync']) ? null : now(),
                        'processed_by' => $userId,
                        'idempotency_key' => 'payment:'.$order->order_code.':0',
                        'is_offline_sync' => (bool) ($data['is_offline_sync'] ?? false),
                        'offline_synced_at' => ! empty($data['is_offline_sync']) ? ($data['offline_synced_at'] ?? now()) : null,
                    ]);
                }

                if (! empty($data['customer_id']) && $initialStatus === OrderStatus::Paid) {
                    $dppMinor = max(0, Money::fromDecimal((string) $subtotalAmount)->minor - Money::fromDecimal((string) ($order->discount_amount ?? '0.00'))->minor);
                    $this->onlinePaymentHandler->grantLoyaltyPoints((int) $data['customer_id'], $order, (new Money($dppMinor))->toDecimal());
                }

                if ($discountId && ! $appliedOrderDiscount->isZero()) {
                    \App\Modules\Pricing\Models\DiscountRedemption::create([
                        'tenant_id' => $order->tenant_id,
                        'store_id' => $order->store_id,
                        'discount_id' => $discount->id,
                        'order_id' => $order->id,
                        'customer_id' => $order->customer_id,
                        'redeemed_by_user_id' => $userId,
                        'discount_code_snapshot' => $discount->code,
                        'amount_discounted' => $appliedOrderDiscount->toDecimal(),
                        'status' => \App\Modules\Pricing\Models\DiscountRedemption::STATUS_APPLIED,
                        'redeemed_at' => now(),
                    ]);
                }

                if ($parkedCart) {
                    $parkedCart->update([
                        'status' => ParkedCart::STATUS_CONVERTED,
                        'converted_order_id' => $order->id,
                    ]);
                }

                if (empty($finalPaymentLegs) && $dominantPaymentMethod !== 'cash') {
                    if (! empty($data['use_midtrans_gateway']) && $initialStatus === OrderStatus::Pending) {
                        PaymentAttempt::create([
                            'tenant_id' => $order->tenant_id,
                            'store_id' => $order->store_id,
                            'order_id' => $order->id,
                            'device_id' => $resolvedDeviceId,
                            'shift_id' => $order->shift_id,
                            'idempotency_key' => 'midtrans-init:'.$order->order_code,
                            'provider' => 'midtrans',
                            'payment_method' => (string) $dominantPaymentMethod,
                            'provider_order_id' => $order->order_code,
                            'amount' => (int) $totalAmount,
                            'currency' => 'IDR',
                            'status' => PaymentAttemptStatus::PendingProvider,
                            'initiated_by_user_id' => $userId,
                        ]);
                    }

                    $snapParams = $this->onlinePaymentHandler->buildSnapParams(
                        $order, (string) $subtotalAmount, $totalDiscount, $taxAmount, $totalAmount,
                        (string) $dominantPaymentMethod, ! empty($data['customer_id']) ? (int) $data['customer_id'] : null, $serviceChargeAmount
                    );

                    $capturedOrder = $order;
                    $capturedParams = $snapParams;

                    if (DB::transactionLevel() <= 2 && app()->environment('testing')) {
                        // Test harness runs the gateway inline (no live HTTP is issued).
                        $this->requestSnapTokenAfterCommit($capturedOrder, $capturedParams);
                    } else {
                        // ADR-107: network I/O is deferred until AFTER the DB transaction commits.
                        DB::afterCommit(function () use ($capturedOrder, $capturedParams): void {
                            $this->requestSnapTokenAfterCommit($capturedOrder, $capturedParams);
                        });
                    }
                }

                if ($order->order_status === OrderStatus::Paid) {
                    $outbox = app(\App\Modules\Finance\Services\FinancialOutboxDispatcherService::class);
                    in_array($order->order_channel, ['grabfood', 'gofood'], true)
                        ? $outbox->dispatchOfdOrderCompleted($order, (string) $order->platform_commission_amount, (string) $order->merchant_promo_subsidy)
                        : $outbox->dispatchPosOrderPaid($order);
                }

                KdsOrderCreated::dispatch($order);

                return $order;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! empty($data['idempotency_key'])) {
                $existingOrder = $tenantContext->runAs(
                    $tenantId,
                    $tenantContext->getStoreId(),
                    fn () => Order::allStores()
                        ->where('tenant_id', $tenantId)
                        ->where('idempotency_key', $data['idempotency_key'])
                        ->first()
                );
                if ($existingOrder) {
                    return $existingOrder;
                }
            }
            throw $e;
        }
    }

    public function payPendingOrder(Order $order, array $rawPaymentLegs, ?int $userId = null, ?int $shiftId = null, ?int $deviceId = null): Order
    {
        return $this->paymentTenderService->payPendingOrder($order, $rawPaymentLegs, $userId, $shiftId, $deviceId);
    }

    public function parsePaymentLegs(array $rawLegs): array
    {
        return $this->paymentTenderService->parsePaymentLegs($rawLegs);
    }

    public function processPaymentLegTenders(Order $order, array $legs, ?int $userId): void
    {
        $this->paymentTenderService->processPaymentLegTenders($order, $legs, $userId);
    }

    public function grantLoyaltyPoints(int $customerId, Order $order, string|int|float $dppAmount): void
    {
        $this->onlinePaymentHandler->grantLoyaltyPoints($customerId, $order, $dppAmount);
    }
}
