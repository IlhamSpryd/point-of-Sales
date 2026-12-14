<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application\Handlers;

use App\Core\Context\TenantContext;
use App\Enums\OrderFulfillmentStatus;
use App\Enums\OrderLifecycleStatus;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatusEnum;
use App\Modules\Finance\Services\FinancialOutboxDispatcherService;
use App\Modules\Integration\Contracts\PaymentGatewayInterface;
use App\Modules\Sales\Application\Services\PosTableAndCustomerSyncService;
use App\Modules\Sales\Domain\StateMachines\PaymentAttemptStateMachine;
use App\Modules\Sales\Models\CashDrawerMovement;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\PaymentAttempt;
use App\Modules\Sales\Models\Shift;
use App\Platform\Configuration\TypedConfigService;
use App\Platform\Money\Money;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Handles online payment attempts, gateway Snap tokens, settlement reconciliation, and webhooks (ADR-107 / ADR-108).
 * Completely decoupled from third-party vendor SDKs via PaymentGatewayInterface.
 */
class OnlinePaymentAndWebhookHandler
{
    public function __construct(
        protected PaymentGatewayInterface $paymentGateway,
        protected VoidAndRestoreOrderHandler $voidHandler,
        protected PosTableAndCustomerSyncService $tableSyncService
    ) {}

    public function updateStatusFromMidtransNotification(
        string $orderCode,
        string $transactionStatus,
        ?string $fraudStatus,
        ?int $grossAmount = null,
        ?int $originalAmount = null,
    ): Order {
        return DB::transaction(function () use ($orderCode, $transactionStatus, $fraudStatus, $grossAmount, $originalAmount) {
            $order = Order::withoutGlobalScopes()->where('order_code', $orderCode)->lockForUpdate()->firstOrFail(); // @tenant-bypass: cross_tenant_reconciliation

            if ($order->order_status->isFinal()) {
                return $order;
            }

            $expectedAmount = (int) $order->order_amount;
            if (! $this->isValidGatewayAmount($grossAmount, $expectedAmount, $originalAmount)) {
                Log::critical('Payment gateway notification GROSS AMOUNT MISMATCH -- status TIDAK diubah demi keamanan.', [
                    'order_code' => $orderCode,
                    'order_amount_di_database' => (int) $order->order_amount,
                    'gross_amount_dari_gateway' => $grossAmount,
                    'original_amount' => $originalAmount,
                    'transaction_status' => $transactionStatus,
                ]);

                return $order;
            }

            $newStatus = in_array($transactionStatus, ['capture', 'settlement'], true) && $fraudStatus !== 'challenge'
                ? OrderStatus::Paid
                : $this->gatewayFailureStatus($transactionStatus);

            if ($newStatus !== null) {
                if ($newStatus === OrderStatus::Paid && $order->order_status !== OrderStatus::Paid) {
                    $paymentMethod = $order->payment_method ?? PaymentMethod::Cash;

                    // Pay the pending order
                    $order->forceFill([
                        'order_status' => OrderStatus::Paid,
                        'order_lifecycle_status' => OrderLifecycleStatus::Confirmed->value,
                        'payment_status' => OrderPaymentStatus::Paid->value,
                        'fulfillment_status' => OrderFulfillmentStatus::InPreparation->value,
                    ])->save();

                    Payment::create([
                        'tenant_id' => $order->tenant_id,
                        'store_id' => $order->store_id,
                        'device_id' => $order->created_by_device_id,
                        'order_id' => $order->id,
                        'shift_id' => $order->shift_id,
                        'payment_method' => $paymentMethod,
                        'amount' => (int) $order->order_amount,
                        'amount_tendered' => (int) $order->order_amount,
                        'change_amount' => 0,
                        'reference_number' => 'GATEWAY-'.$transactionStatus,
                        'status' => PaymentStatusEnum::Captured,
                        'captured_at' => now(),
                        'processed_by' => null,
                        'idempotency_key' => 'payment:'.$order->order_code.':gateway',
                    ]);

                    if ($order->customer_id) {
                        $dppAmount = max(0, (float) $order->subtotal_amount - (float) ($order->discount_amount ?? 0));
                        $this->grantLoyaltyPoints((int) $order->customer_id, $order, $dppAmount);
                    }

                    app(FinancialOutboxDispatcherService::class)->dispatchPosOrderPaid($order);
                } else {
                    $this->applyGatewayFailure($order, $newStatus);
                }
            }

            return $order;
        }, attempts: 3);
    }

    private function gatewayFailureStatus(string $transactionStatus): ?OrderStatus
    {
        return match ($transactionStatus) {
            'deny' => OrderStatus::Failed,
            'cancel' => OrderStatus::Cancelled,
            'expire' => OrderStatus::Expired,
            default => null,
        };
    }

    private function applyGatewayFailure(Order $order, OrderStatus $status): void
    {
        if ($order->payments()->whereIn('status', [PaymentStatusEnum::Captured, 'settled'])->exists()
            || $order->paymentAttempts()->whereIn('status', [
                PaymentAttemptStatus::Initiated, PaymentAttemptStatus::PendingProvider,
                PaymentAttemptStatus::UnknownTimeout, PaymentAttemptStatus::Succeeded,
            ])->exists()) {
            return;
        }
        if ($status === OrderStatus::Expired) {
            app(\App\Modules\Sales\Services\SalesOrderCreditExposure::class)->releaseBeforeGatewayExpiry($order);
        }
        $order->forceFill([
            'order_status' => $status,
            'order_lifecycle_status' => OrderLifecycleStatus::Cancelled->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
        ])->save();
        $this->voidHandler->restoreStockForOrder($order);
        $this->tableSyncService->syncTableStatusOnOrderFinalized($order);

        if ($order->discount_id) {
            \App\Modules\Pricing\Models\DiscountRedemption::where('order_id', $order->id)
                ->where('status', \App\Modules\Pricing\Models\DiscountRedemption::STATUS_APPLIED)
                ->update([
                    'status' => \App\Modules\Pricing\Models\DiscountRedemption::STATUS_VOIDED_REVERSED,
                    'reversed_at' => now(),
                ]);
        }

        try {
            app(\App\Modules\Pricing\Services\VoucherService::class)->restoreVoucherForOrder($order->id);
        } catch (\Throwable $e) {
            Log::warning("[VOUCHER] Gagal restore voucher untuk order #{$order->id}: ".$e->getMessage());
        }
    }

    public function initiatePaymentAttempt(
        Order $order,
        PaymentMethod|string $method,
        string|int $amount,
        string $idempotencyKey,
        ?int $deviceId = null,
        ?int $shiftId = null,
        ?int $userId = null,
        ?string $provider = null,
    ): PaymentAttempt {
        $tenantContext = app(TenantContext::class);
        $tenantId = (int) ($order->tenant_id ?? $tenantContext->requireTenantId());
        $storeId = (int) ($order->store_id ?? $tenantContext->requireStoreId());

        $existing = PaymentAttempt::withoutGlobalScopes() // @tenant-bypass: cross_tenant_reconciliation
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $existing;
        }

        $rawMethod = $method instanceof PaymentMethod ? $method->value : (string) $method;
        $numAmount = (int) $amount;

        if ($numAmount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        if (! $provider) {
            $provider = match (strtolower($rawMethod)) {
                'cash' => 'cash',
                'qris', 'midtrans', 'bank_transfer', 'ewallet' => 'midtrans',
                'card' => 'manual_edc',
                default => 'midtrans',
            };
        }

        $providerOrderId = null;
        if ($provider === 'midtrans') {
            $existingCount = PaymentAttempt::withoutGlobalScopes() // @tenant-bypass: cross_tenant_reconciliation
                ->where('tenant_id', $tenantId)
                ->where('order_id', $order->id)
                ->where('provider', 'midtrans')
                ->count();
            $providerOrderId = $order->order_code.($existingCount > 0 ? '-ATT'.($existingCount + 1) : '');
        }

        return DB::transaction(function () use (
            $order, $rawMethod, $numAmount, $idempotencyKey,
            $deviceId, $shiftId, $userId, $provider, $providerOrderId,
            $tenantId, $storeId
        ) {
            $lockedOrder = Order::withoutGlobalScopes()->where('id', $order->id)->lockForUpdate()->firstOrFail(); // @tenant-bypass: cross_tenant_reconciliation

            if ($lockedOrder->order_status->isFinal()) {
                throw ValidationException::withMessages(['order' => 'A final order cannot start another payment attempt.']);
            }

            $remaining = $lockedOrder->getRemainingBalance();
            if ($numAmount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => 'Payment amount (Rp'.number_format($numAmount, 0, ',', '.').') exceeds remaining balance (Rp'.number_format($remaining, 0, ',', '.').').',
                ]);
            }

            return PaymentAttempt::create([
                'tenant_id' => $tenantId,
                'store_id' => $storeId,
                'order_id' => $lockedOrder->id,
                'device_id' => $deviceId ?? $lockedOrder->created_by_device_id,
                'shift_id' => $shiftId ?? $lockedOrder->shift_id,
                'idempotency_key' => $idempotencyKey,
                'provider' => $provider,
                'payment_method' => $rawMethod,
                'provider_order_id' => $providerOrderId,
                'amount' => $numAmount,
                'currency' => 'IDR',
                'status' => PaymentAttemptStatus::Initiated,
                'initiated_by_user_id' => $userId ?? Auth::id() ?? $lockedOrder->user_id,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $providerMeta
     */
    public function settlePaymentAttempt(PaymentAttempt $attempt, array $providerMeta = []): Payment
    {
        $tenantContext = app(TenantContext::class);

        return $tenantContext->runAs($attempt->tenant_id, $attempt->store_id, function () use ($attempt, $providerMeta) {
            return DB::transaction(function () use ($attempt, $providerMeta) {
                $order = Order::withoutGlobalScopes()->where('id', $attempt->order_id)->lockForUpdate()->firstOrFail(); // @tenant-bypass: cross_tenant_reconciliation
                $lockedAttempt = PaymentAttempt::withoutGlobalScopes()->where('id', $attempt->id)->lockForUpdate()->firstOrFail();

                if ((int) $lockedAttempt->tenant_id !== (int) $order->tenant_id) {
                    throw new DomainException('Cross-tenant payment attempt settlement rejected.');
                }

                if ($lockedAttempt->status === PaymentAttemptStatus::Succeeded && $lockedAttempt->payment_id) {
                    return Payment::withoutGlobalScopes()->findOrFail($lockedAttempt->payment_id); // @tenant-bypass: cross_tenant_reconciliation
                }

                PaymentAttemptStateMachine::assertTransition($lockedAttempt->status, PaymentAttemptStatus::Succeeded);

                $tendered = isset($providerMeta['amount_tendered']) ? (int) $providerMeta['amount_tendered'] : (int) $lockedAttempt->amount;
                $change = isset($providerMeta['change_amount']) ? (int) $providerMeta['change_amount'] : 0;
                $appliedAmount = (int) $lockedAttempt->amount;

                $currentPaid = (int) Payment::withoutGlobalScopes() // @tenant-bypass: cross_tenant_reconciliation
                    ->where('order_id', $order->id)
                    ->whereIn('status', [PaymentStatusEnum::Captured, 'settled'])
                    ->sum('amount');

                if ($currentPaid + $appliedAmount > (int) $order->order_amount) {
                    throw new DomainException('Payment settlement of Rp'.number_format($appliedAmount, 0, ',', '.').' would exceed total order amount (Already paid: Rp'.number_format($currentPaid, 0, ',', '.').', Total due: Rp'.number_format((int) $order->order_amount, 0, ',', '.').').');
                }

                $pmEnum = PaymentMethod::tryFrom($lockedAttempt->payment_method) ?? PaymentMethod::Cash;

                $payment = Payment::forceCreate([
                    'tenant_id' => $order->tenant_id,
                    'store_id' => $order->store_id,
                    'order_id' => $order->id,
                    'shift_id' => $lockedAttempt->shift_id ?? $order->shift_id,
                    'device_id' => $lockedAttempt->device_id ?? $order->created_by_device_id,
                    'payment_method' => $pmEnum,
                    'amount' => $appliedAmount,
                    'amount_tendered' => $tendered,
                    'change_amount' => $change,
                    'reference_number' => $providerMeta['transaction_id'] ?? $lockedAttempt->provider_order_id ?? $lockedAttempt->idempotency_key,
                    'status' => PaymentStatusEnum::Captured,
                    'captured_at' => now(),
                    'processed_by' => $lockedAttempt->initiated_by_user_id,
                    'idempotency_key' => 'attempt-settle-'.$lockedAttempt->id,
                ]);

                $lockedAttempt->status = PaymentAttemptStatus::Succeeded;
                $lockedAttempt->payment_id = $payment->id;
                $lockedAttempt->provider_transaction_id = $providerMeta['transaction_id'] ?? $lockedAttempt->provider_transaction_id;
                $lockedAttempt->raw_response_meta = $providerMeta;
                $lockedAttempt->settled_at = now();
                $lockedAttempt->save();

                if ($pmEnum === PaymentMethod::Cash && ($lockedAttempt->shift_id ?? $order->shift_id)) {
                    $shiftId = (int) ($lockedAttempt->shift_id ?? $order->shift_id);
                    $netCash = $tendered - $change;
                    if ($netCash > 0) {
                        $activeShift = Shift::withoutGlobalScopes()->where('id', $shiftId)->lockForUpdate()->first(); // @tenant-bypass: cross_tenant_reconciliation
                        if ($activeShift && $activeShift->status === 'open') {
                            CashDrawerMovement::forceCreate([
                                'tenant_id' => $order->tenant_id,
                                'store_id' => $order->store_id,
                                'device_id' => $lockedAttempt->device_id ?? $order->created_by_device_id,
                                'shift_id' => $activeShift->id,
                                'created_by' => $lockedAttempt->initiated_by_user_id ?? $order->user_id,
                                'type' => 'cash_in',
                                'category' => 'restock_change',
                                'amount' => $netCash,
                                'reason' => "Payment for order #{$order->order_code}",
                            ]);
                        }
                    }
                }

                $totalCaptured = Payment::withoutGlobalScopes() // @tenant-bypass: cross_tenant_reconciliation
                    ->where('order_id', $order->id)
                    ->whereIn('status', [PaymentStatusEnum::Captured, 'settled'])
                    ->sum('amount');

                if ($totalCaptured >= (int) $order->order_amount) {
                    $wasAlreadyPaid = $order->order_status === OrderStatus::Paid;
                    $rawFulfillment = $order->getRawOriginal('fulfillment_status');

                    $order->forceFill([
                        'order_status' => OrderStatus::Paid,
                        'order_lifecycle_status' => OrderLifecycleStatus::Confirmed->value,
                        'payment_status' => OrderPaymentStatus::Paid->value,
                        'fulfillment_status' => (! $wasAlreadyPaid && ($rawFulfillment === null || $rawFulfillment === '' || $rawFulfillment === OrderFulfillmentStatus::Unfulfilled->value))
                            ? OrderFulfillmentStatus::InPreparation->value
                            : $order->fulfillment_status,
                        'payment_method' => $pmEnum,
                        'cash_received' => $pmEnum === PaymentMethod::Cash ? $tendered : $order->cash_received,
                        'order_change' => $pmEnum === PaymentMethod::Cash ? $change : $order->order_change,
                    ])->save();

                    if (! $wasAlreadyPaid) {
                        $order->orderItems()->update(['preparation_status' => 'pending']);

                        if ($order->customer_id) {
                            $dppAmount = max(0, (float) $order->subtotal_amount - (float) ($order->discount_amount ?? 0));
                            $this->grantLoyaltyPoints((int) $order->customer_id, $order, $dppAmount);
                        }

                        app(FinancialOutboxDispatcherService::class)->dispatchPosOrderPaid($order);
                    }
                }

                return $payment;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $verifiedPayload
     */
    public function handleMidtransWebhook(array $verifiedPayload): void
    {
        $orderId = (string) ($verifiedPayload['order_id'] ?? '');
        $transactionStatus = (string) ($verifiedPayload['transaction_status'] ?? '');
        $fraudStatus = $verifiedPayload['fraud_status'] ?? null;
        $grossAmount = isset($verifiedPayload['gross_amount']) ? (int) round((float) $verifiedPayload['gross_amount']) : null;
        $originalAmount = null;

        if (! empty($verifiedPayload['metadata'])) {
            $meta = is_object($verifiedPayload['metadata']) ? (array) $verifiedPayload['metadata'] : $verifiedPayload['metadata'];
            if (! empty($meta['extra_info'])) {
                $extraInfo = is_object($meta['extra_info']) ? (array) $meta['extra_info'] : $meta['extra_info'];
                if (! empty($extraInfo['gross_amount_info'])) {
                    $grossInfo = is_object($extraInfo['gross_amount_info']) ? (array) $extraInfo['gross_amount_info'] : $extraInfo['gross_amount_info'];
                    if (isset($grossInfo['original_amount'])) {
                        $originalAmount = (int) round((float) $grossInfo['original_amount']);
                    }
                }
            }
        }

        if ($originalAmount === null && isset($verifiedPayload['original_amount'])) {
            $originalAmount = (int) round((float) $verifiedPayload['original_amount']);
        }

        if (! $orderId || ! $transactionStatus) {
            return;
        }

        $attempt = PaymentAttempt::withoutGlobalScopes()->where('provider_order_id', $orderId)->first(); // @tenant-bypass: cross_tenant_reconciliation
        $order = null;

        if ($attempt) {
            $order = Order::withoutGlobalScopes()->where('id', $attempt->order_id)->first(); // @tenant-bypass: cross_tenant_reconciliation
        } else {
            $order = Order::withoutGlobalScopes()->where('order_code', $orderId)->first(); // @tenant-bypass: cross_tenant_reconciliation
        }

        if (! $order) {
            Log::warning('handleMidtransWebhook: Order tidak ditemukan untuk payload:', ['order_id' => $orderId]);

            return;
        }

        if ($attempt && (int) $attempt->tenant_id !== (int) $order->tenant_id) {
            Log::warning('handleMidtransWebhook: Cross-tenant mismatch antara attempt dan order.', [
                'attempt_tenant' => $attempt->tenant_id,
                'order_tenant' => $order->tenant_id,
            ]);

            return;
        }

        $tenantContext = app(TenantContext::class);
        $tenantContext->runAs((int) $order->tenant_id, $order->store_id, function () use ($order, $attempt, $transactionStatus, $fraudStatus, $grossAmount, $originalAmount, $verifiedPayload) {
            DB::transaction(function () use ($order, $attempt, $transactionStatus, $fraudStatus, $grossAmount, $originalAmount, $verifiedPayload) {
                $lockedOrder = Order::withoutGlobalScopes()->where('id', $order->id)->lockForUpdate()->firstOrFail(); // @tenant-bypass: cross_tenant_reconciliation

                if ($lockedOrder->order_status->isFinal()) {
                    return;
                }

                if ($attempt) {
                    $attempt = $lockedOrder->paymentAttempts()->lockForUpdate()->findOrFail($attempt->id);
                }

                $expectedAmount = $attempt ? (int) $attempt->amount : (int) $lockedOrder->order_amount;
                if (! $this->isValidGatewayAmount($grossAmount, $expectedAmount, $originalAmount)) {
                    Log::critical('handleMidtransWebhook: GROSS AMOUNT MISMATCH', [
                        'order_id' => $lockedOrder->id,
                        'expected' => $expectedAmount,
                        'got' => $grossAmount,
                        'original_amount' => $originalAmount,
                    ]);

                    return;
                }

                if (in_array($transactionStatus, ['capture', 'settlement'], true) && $fraudStatus !== 'challenge') {
                    if ($attempt) {
                        $this->settlePaymentAttempt($attempt, [
                            'transaction_id' => $verifiedPayload['transaction_id'] ?? null,
                            'transaction_status' => $transactionStatus,
                            'gross_amount' => $grossAmount,
                            'raw' => $verifiedPayload,
                        ]);
                    } else {
                        $this->updateStatusFromMidtransNotification(
                            orderCode: $lockedOrder->order_code,
                            transactionStatus: $transactionStatus,
                            fraudStatus: $fraudStatus,
                            grossAmount: $grossAmount
                        );
                    }
                } elseif (($failureStatus = $this->gatewayFailureStatus($transactionStatus)) !== null) {
                    if ($attempt) {
                        $nextStatus = match ($transactionStatus) {
                            'expire' => PaymentAttemptStatus::Expired,
                            'cancel' => PaymentAttemptStatus::Cancelled,
                            default => PaymentAttemptStatus::Failed,
                        };
                        if (! PaymentAttemptStateMachine::canTransition($attempt->status, $nextStatus)) {
                            return;
                        }
                        $attempt->status = $nextStatus;
                        $attempt->raw_response_meta = $verifiedPayload;
                        $attempt->save();
                    }

                    $this->applyGatewayFailure($lockedOrder, $failureStatus);
                }
            }, attempts: 3);
        });
    }

    public function buildSnapParams(
        Order $order,
        string|int $subtotalAmount,
        string|int $discountAmount,
        int $taxAmount,
        int $totalAmount,
        string $dominantPaymentMethod,
        ?int $customerId = null,
        string|int|null $serviceChargeAmount = null
    ): array {
        $resolvedServiceCharge = $serviceChargeAmount !== null
            ? ((int) Money::fromDecimal((string) $serviceChargeAmount)->minor / 100)
            : (int) ((int) Money::fromDecimal((string) ($order->service_charge_amount ?? '0.00'))->minor / 100);
        $subtotalMinor = (int) Money::fromDecimal((string) $subtotalAmount)->minor;
        $subtotalMajor = intdiv($subtotalMinor, 100);
        $discountMinor = (int) Money::fromDecimal((string) $discountAmount)->minor;
        $discountMajor = intdiv($discountMinor, 100);

        $itemDetails = [
            ['id' => 'ORDER-'.$order->id, 'price' => $subtotalMajor, 'quantity' => 1, 'name' => 'POS Order'],
        ];
        if ($resolvedServiceCharge > 0) {
            $itemDetails[] = ['id' => 'SERVICE-CHARGE', 'price' => $resolvedServiceCharge, 'quantity' => 1, 'name' => 'Service Charge'];
        }
        if ($taxAmount > 0) {
            $itemDetails[] = ['id' => 'TAX-PPN', 'price' => $taxAmount, 'quantity' => 1, 'name' => 'Tax'];
        }
        if ($discountMinor > 0) {
            $itemDetails[] = ['id' => 'DISCOUNT', 'price' => -$discountMajor, 'quantity' => 1, 'name' => 'Discount'];
        }
        $itemsSum = array_sum(array_map(static fn (array $item): int => $item['price'] * $item['quantity'], $itemDetails));
        $snapRounding = $totalAmount - $itemsSum;
        if ($snapRounding !== 0) {
            $itemDetails[] = ['id' => 'ROUNDING', 'price' => $snapRounding, 'quantity' => 1, 'name' => 'Rounding'];
        }

        $customerName = 'Walk-in Customer';
        if ($customerId) {
            $customer = \App\Modules\Customers\Models\Customer::find($customerId);
            if ($customer && ! empty($customer->name)) {
                $customerName = $customer->name;
            }
        }

        $snapParams = [
            'transaction_details' => [
                'order_id' => $order->order_code,
                'gross_amount' => (int) $totalAmount,
            ],
            'item_details' => $itemDetails,
            'customer_details' => [
                'first_name' => $customerName,
            ],
            'expiry' => [
                'unit' => 'minutes',
                'duration' => app(TypedConfigService::class)->reservationLifetimeMinutes((int) $order->tenant_id),
            ],
        ];

        $enabled = match ($dominantPaymentMethod) {
            'qris' => ['other_qris', 'gopay'],
            'ewallet' => ['gopay', 'shopeepay'],
            default => [],
        };

        if (! empty($enabled)) {
            $snapParams['enabled_payments'] = $enabled;
        }

        return $snapParams;
    }

    /**
     * Request a Snap token via PaymentGatewayInterface.
     *
     * @param  array<string, mixed>  $snapParams
     */
    public function requestMidtransSnapToken(array $snapParams, Order $order): string
    {
        return $this->paymentGateway->createSnapToken($snapParams, $order->order_code);
    }

    public function getMidtransTransactionStatus(string $orderId): object
    {
        return $this->paymentGateway->getTransactionStatus($orderId);
    }

    public function syncOrderWithMidtrans(Order $order): Order
    {
        if ($order->order_status !== OrderStatus::Pending) {
            return $order;
        }

        $attempt = PaymentAttempt::withoutGlobalScopes() // @tenant-bypass: cross_tenant_reconciliation
            ->where('order_id', $order->id)
            ->where('provider', 'midtrans')
            ->latest('id')
            ->first();

        $providerOrderId = $attempt !== null ? $attempt->provider_order_id : $order->order_code;

        $status = $this->getMidtransTransactionStatus((string) $providerOrderId);

        $statusArray = (array) $status;
        if (! empty($statusArray['transaction_status'])) {
            $this->handleMidtransWebhook(array_merge($statusArray, [
                'order_id' => $providerOrderId,
            ]));
        }

        return $order->fresh() ?? $order;
    }

    public function grantLoyaltyPoints(int $customerId, Order $order, string|int|float $dppAmount): void
    {
        $customer = \App\Modules\Customers\Models\Customer::where('id', $customerId)->lockForUpdate()->first();

        if (! $customer) {
            Log::warning('Loyalty skip: customer tidak ditemukan.', [
                'customer_id' => $customerId,
                'order_code' => $order->order_code,
            ]);

            return;
        }

        $loyaltyService = app(\App\Modules\Pricing\Services\LoyaltyService::class);
        $pointsEarned = $loyaltyService->calculateEarnablePoints($customer, (string) $dppAmount);

        if ($pointsEarned > 0) {
            $loyaltyService->earnPoints(
                customer: $customer,
                points: $pointsEarned,
                orderId: $order->id,
                reference: 'Perolehan poin otomatis dari order '.$order->order_code.'.'
            );
        }

        $upgradeCallback = function () use ($customer, $loyaltyService) {
            try {
                $loyaltyService->checkAndUpgradeTier($customer);
            } catch (\Throwable $e) {
                Log::warning("[LOYALTY] Gagal upgrade tier untuk customer #{$customer->id}: ".$e->getMessage());
            }
        };

        if (DB::transactionLevel() <= 1 && app()->environment('testing')) {
            $upgradeCallback();
        } else {
            DB::afterCommit($upgradeCallback);
        }
    }

    /**
     * Strict gateway gross_amount check allowing at most Rp 1 rounding tolerance (F-05).
     */
    private function isValidGatewayAmount(?int $grossAmount, int $expectedAmount, ?int $originalAmount): bool
    {
        if ($grossAmount === null) {
            return false;
        }

        if (abs($grossAmount - $expectedAmount) <= 1) {
            return true;
        }

        return $originalAmount !== null && abs($originalAmount - $expectedAmount) <= 1;
    }
}
