<?php

declare(strict_types=1);

namespace App\Livewire\Kasir\Concerns;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Organization\Models\Setting;
use App\Modules\Pricing\DataTransferObjects\CheckoutCalculationBreakdownDto;
use App\Modules\Pricing\Models\Discount;
use App\Modules\Pricing\Services\UnifiedPricingCalculationPipelineService;
use App\Modules\Sales\Application\Services\PosCartCoordinatorService;
use App\Modules\Sales\Application\Services\PosTableAndCustomerSyncService;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\Table;
use App\Modules\Sales\Services\TransactionService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Manages POS cashier checkout submission, multi-tender payments, and Midtrans polling (ADR-108).
 */
trait ManagesPosPaymentAndSplitBill
{
    use ManagesPosSplitBill;

    public float $cashReceived = 0;

    public string $paymentMethod = 'cash';

    /** @var array<int, array{method: string, amount: int, card_number?: string|null, reference_number?: string|null, pin?: string|null}> */
    public array $paymentLegs = [];

    public $paymentTendered = 0;

    public string $giftCardNumberInput = '';

    #[Locked]
    public string $giftCardPinInput = '';

    public float $storeCreditBalance = 0.0;

    public function addGiftCardPaymentLeg(string $cardNumber, int $amount, ?string $pin = null): void
    {
        $this->paymentLegs[] = [
            'method' => 'gift_card', 'amount' => $amount, 'card_number' => $cardNumber,
            'reference_number' => $cardNumber, 'pin' => $pin,
        ];
    }

    public function addStoreCreditPaymentLeg(int $amount): void
    {
        $this->paymentLegs[] = ['method' => 'store_credit', 'amount' => $amount];
    }

    public function getCalculationBreakdown(): CheckoutCalculationBreakdownDto
    {
        $tenantId = (int) app(TenantContext::class)->requireTenantId();
        $storeId = (int) (app(TenantContext::class)->getStoreId() ?? $this->activeStoreId ?? 1);

        $input = app(\App\Modules\Sales\Application\Services\PosCartCoordinatorService::class)->buildCalculationInput(
            tenantId: $tenantId,
            storeId: $storeId,
            cart: $this->cart,
            customerId: $this->customerId,
            voucherCode: $this->voucherCode ?? null,
            discountId: $this->selectedDiscountId,
            appliedManualDiscount: (float) $this->appliedManualDiscount,
            hasCashPayment: $this->paymentMethod === 'cash' || collect($this->paymentLegs)->contains('method', 'cash')
        );

        return app(UnifiedPricingCalculationPipelineService::class)->calculate($input);
    }

    public function addPaymentLeg(): void
    {
        $this->paymentLegs[] = ['method' => $this->paymentMethod, 'amount' => (int) $this->paymentTendered];
    }

    #[Computed]
    public function canCheckout(): bool
    {
        $shift = $this->activeShift();

        return $shift !== null && $shift->status === 'open' && count($this->cart) > 0;
    }

    #[Computed]
    public function orderTotals(): array
    {
        return $this->posCheckoutTotals($this->subtotal, $this->discountAmount);
    }

    #[Computed]
    public function taxAmount(): int
    {
        if ($this->pendingOrderId) {
            $order = Order::find($this->pendingOrderId);
            if ($order) {
                return (int) $order->tax_amount;
            }
        }

        return $this->orderTotals()['tax_amount'];
    }

    #[Computed]
    public function totalAmount(): int
    {
        if ($this->pendingOrderId) {
            $order = Order::find($this->pendingOrderId);
            if ($order) {
                return (int) $order->order_amount;
            }
        }

        return $this->orderTotals()['total_amount'];
    }

    #[Computed]
    public function taxRatePercent(): string
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        $rate = $tenantId !== null ? (float) Setting::get('tax_rate', config('pos.tax_rate', 0.11)) : (float) config('pos.tax_rate', 0.11);

        return rtrim(rtrim(number_format($rate * 100, 1), '0'), '.');
    }

    #[Computed]
    public function changeAmount(): int
    {
        return max(0, (int) $this->cashReceived - $this->totalAmount);
    }

    public function fastCashPay(int $amountTendered = 0): void
    {
        if (! $this->canCheckout() || count($this->cart) === 0) {
            return;
        }
        if (! $this->orderType || ($this->orderType === 'dine_in' && ! $this->tableId)) {
            $this->orderType = 'takeaway';
        }

        $totalDue = $this->totalAmount();
        $tendered = $amountTendered > 0 ? max($amountTendered, $totalDue) : $totalDue;
        $change = max(0, $tendered - $totalDue);

        $legs = [[
            'method' => 'cash',
            'amount' => $totalDue,
            'amount_tendered' => $tendered,
            'change_amount' => $change,
        ]];

        $this->submitOrder($legs, (string) Str::uuid());
    }

    #[Computed]
    public function storeBankAccounts(): Collection
    {
        return app(PosTableAndCustomerSyncService::class)->getStoreBankAccounts(
            app(TenantContext::class)->getTenantId(),
            app(TenantContext::class)->getStoreId() ?? $this->activeStoreId
        );
    }

    #[Computed]
    public function storeEdcTerminals(): Collection
    {
        return app(PosTableAndCustomerSyncService::class)->getStoreEdcTerminals(
            app(TenantContext::class)->getTenantId(),
            app(TenantContext::class)->getStoreId() ?? $this->activeStoreId
        );
    }

    /**
     * @param  array<int, array{method: string, amount: int, amount_tendered?: int|null, change_amount?: int|null, card_number?: string|null, reference_number?: string|null, pin?: string|null, use_midtrans_gateway?: bool|null}>  $legs
     * @return array{ok: bool, message?: string}|\Illuminate\Http\RedirectResponse
     */
    public function submitOrder(array $legs = [], ?string $idempotencyKey = null, bool $useMidtransGateway = false)
    {
        $this->authorize('create', Order::class);
        if ($this->terminalIsLocked()) {
            return $this->failCheckoutSubmission('Buka kunci terminal dengan PIN terlebih dahulu.');
        }

        $authUser = Auth::user();
        if ($authUser?->role?->name === 'Waiter') {
            abort(403, 'Waiters operate in Order-Only mode and cannot process payments or complete checkout.');
        }

        $idempotencyKey = $idempotencyKey ?? $this->idempotencyKey;

        $rules = [
            'orderType' => ['required', 'in:dine_in,takeaway,counter_retail,delivery,grabfood,gofood'],
            'cart' => ['required', 'array', 'min:1'],
        ];

        if ($this->pendingOrderId) {
            $rules['cashReceived'] = ['required', 'numeric', 'min:'.$this->totalAmount];
        }

        $currentStoreId = app(TenantContext::class)->getStoreId();
        if ($this->activeStoreId !== null && $currentStoreId !== null && (int) $this->activeStoreId !== (int) $currentStoreId) {
            return $this->failCheckoutSubmission('Active branch has changed in your session. Please refresh the page before proceeding.');
        }

        if (! $this->tablesFeatureEnabled || $this->orderType !== 'dine_in') {
            $this->tableId = null;
        }

        try {
            if ($this->customerId) {
                Customer::findOrFail($this->customerId);
            }
            if ($this->selectedDiscountId) {
                Discount::findOrFail($this->selectedDiscountId);
            }
            if ($this->tableId) {
                Table::where('is_active', true)->findOrFail($this->tableId);
            }

            if (! $this->pendingOrderId && $this->orderType === 'dine_in' && $this->tablesFeatureEnabled) {
                $rules['tableId'] = ['required'];
            }

            $this->validate($rules);
        } catch (ValidationException $e) {
            return $this->failValidationSubmission($e);
        } catch (ModelNotFoundException) {
            return $this->failCheckoutSubmission('Selected customer, discount, or table is no longer available.');
        }

        if ($idempotencyKey && Order::where('idempotency_key', $idempotencyKey)->exists()) {
            return redirect()->route('transaction.receipt', Order::where('idempotency_key', $idempotencyKey)->value('order_code'));
        }

        $lock = null;
        if ($idempotencyKey) {
            $lock = Cache::lock('order_idempotency_'.$idempotencyKey, 10);
            if (! $lock->get()) {
                return $this->failCheckoutSubmission('A similar transaction is currently processing, please try again.');
            }
        }

        try {
            DB::beginTransaction();

            $transactionService = app(TransactionService::class);
            $shiftId = $transactionService->resolveOpenShiftOrFail((int) Auth::id());

            $normalizedLegs = app(\App\Modules\Sales\Application\Services\PosCartCoordinatorService::class)->normalizePaymentLegs(
                $legs,
                $this->pendingOrderId ? (int) $this->cashReceived : null,
                (int) $this->totalAmount(),
                $this->paymentMethod
            );

            $legSeed = $idempotencyKey ?: $this->idempotencyKey ?: (string) Str::uuid();
            foreach ($normalizedLegs as $index => $leg) {
                // F-09: Ignore any client-supplied idempotency_key and derive a server-side deterministic key per leg.
                $normalizedLegs[$index]['idempotency_key'] = 'pos-leg-'.substr(
                    hash('sha256', $legSeed.'|'.$index.'|'.$leg['method'].'|'.$leg['amount']),
                    0,
                    32
                );
            }
            $isMidtransGatewayOrder = $useMidtransGateway || collect($legs)->contains(fn ($l) => ! empty($l['use_midtrans_gateway']));

            $isOfd = in_array($this->orderType, ['grabfood', 'gofood'], true);
            if ($isOfd && empty(trim((string) $this->externalShortCode))) {
                throw ValidationException::withMessages([
                    'externalShortCode' => 'Kode Order / PIN Driver wajib diisi untuk pesanan '.ucfirst((string) $this->orderType).'.',
                ]);
            }

            if ($isOfd && empty($normalizedLegs)) {
                $normalizedLegs = [[
                    'method' => 'ewallet',
                    'amount' => (int) $this->totalAmount(),
                    'reference_number' => strtoupper((string) $this->orderType).'-'.($this->externalShortCode ?: 'POS'),
                ]];
            }

            if (empty($normalizedLegs)) {
                throw ValidationException::withMessages(['cart' => 'At least one payment method is required before processing the transaction.']);
            }

            $sumLegs = array_sum(array_column($normalizedLegs, 'amount'));
            if ($sumLegs !== (int) $this->totalAmount()) {
                throw ValidationException::withMessages([
                    'cart' => 'Total payments (Rp'.number_format($sumLegs, 0, ',', '.').') do not match the total due (Rp'.number_format($this->totalAmount(), 0, ',', '.').').',
                ]);
            }

            if ($this->pendingOrderId) {
                $tenantId = app(TenantContext::class)->requireTenantId();
                $storeId = app(TenantContext::class)->getStoreId();
                $orderQuery = Order::where('tenant_id', $tenantId);
                if ($storeId) {
                    $orderQuery->where('store_id', $storeId);
                }
                $order = $orderQuery->findOrFail($this->pendingOrderId);
                $transactionService->payPendingOrder($order, $normalizedLegs, (int) Auth::id(), $shiftId, $this->deviceId);
                $isMidtransGatewayOrder = false;
            } else {
                $isOfd = in_array($this->orderType, ['grabfood', 'gofood'], true);
                $built = app(PosCartCoordinatorService::class)->buildPosOrderPayload($this->cart, $normalizedLegs, [
                    'customer_id' => $this->customerId,
                    'table_id' => $this->tableId,
                    'order_type' => $this->orderType,
                    'external_short_code' => $this->externalShortCode ?? null,
                    'driver_name' => $this->driverName ?? null,
                    'driver_phone' => $this->driverPhone ?? null,
                    'platform_commission_rate' => $isOfd ? $this->ofdCommissionRate() : 0.00,
                    'platform_commission_amount' => $isOfd ? $this->estimatedOfdCommission() : 0.00,
                    'merchant_promo_subsidy' => $isOfd ? $this->merchantPromoSubsidy : 0.00,
                    'net_payout_amount' => $isOfd ? $this->estimatedOfdNetPayout() : (int) $this->totalAmount(),
                    'device_id' => $this->deviceId,
                    'shift_id' => $shiftId,
                    'checkout_source' => 'pos_terminal',
                    'discount_id' => $this->selectedDiscountId,
                    'manual_discount_amount' => (int) $this->appliedManualDiscount,
                    'approval_id' => $this->manualDiscountApprovalId,
                    'cart_uuid' => $this->voucherCode ? $this->idempotencyKey : null,
                    'idempotency_key' => $idempotencyKey,
                    'use_midtrans_gateway' => $isMidtransGatewayOrder,
                ]);
                $isMidtransGatewayOrder = $built['uses_midtrans_gateway'];
                $order = $transactionService->createTransaction($built['payload'], (int) Auth::id());
            }

            DB::commit();

            if ($isMidtransGatewayOrder) {
                $order->refresh();
                $this->dispatch(
                    'midtrans-payment-pending',
                    orderCode: $order->order_code,
                    snapToken: $order->snap_token,
                    totalAmount: (int) $order->order_amount,
                    syncUrl: route('api.order.sync-status', ['order_number' => $order->order_code])
                );
            } else {
                $paidAmount = (int) $order->payments()->sum('amount_tendered');
                $changeAmount = (int) $order->payments()->sum('change_amount');
                $this->dispatch(
                    'transaction-success',
                    orderCode: $order->order_code,
                    isCash: collect($normalizedLegs)->contains('method', 'cash'),
                    paidAmount: $paidAmount > 0 ? $paidAmount : (int) $order->order_amount,
                    changeAmount: $changeAmount
                );
            }

            $this->resetCheckoutCartState();

            return ['ok' => true];

        } catch (\Exception $e) {
            DB::rollBack();
            if ($e instanceof ValidationException) {
                return $this->failValidationSubmission($e);
            } elseif ($e instanceof \DomainException) {
                $message = $e->getMessage();
            } else {
                Log::error('CreateOrder submitOrder error: '.$e->getMessage(), ['exception' => $e]);
                $message = 'A system error occurred while processing the transaction. Please try again.';
            }

            return $this->failCheckoutSubmission($message);
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /** @return array{ok: false, message: string} */
    private function failValidationSubmission(ValidationException $e): array
    {
        $message = (string) (collect($e->errors())->flatten()->first() ?: $e->getMessage() ?: 'Order validation failed.');
        foreach ($e->errors() as $field => $messages) {
            $this->addError((string) $field, (string) ($messages[0] ?? $message));
        }
        if (empty($e->errors())) {
            $this->addError('cart', $message);
        }
        $this->dispatch('checkout-submit-failed', message: $message);

        return ['ok' => false, 'message' => $message];
    }

    /** @return array{ok: false, message: string} */
    private function failCheckoutSubmission(string $message, string $field = 'cart'): array
    {
        $this->addError($field, $message);
        $this->dispatch('checkout-submit-failed', message: $message);

        return ['ok' => false, 'message' => $message];
    }

    /**
     * Membersihkan state keranjang setelah transaksi TUNAI diantrekan secara luring (P0-03).
     * Tidak membuat order di server; server akan menerimanya via /pos/offline/sync.
     */
    public function clearCartAfterOfflineQueue(): void
    {
        $this->authorize('create', Order::class);
        $this->resetCheckoutCartState();
    }

    private function resetCheckoutCartState(): void
    {
        $this->cart = [];
        $this->dispatch('pos-cart-state-changed', dirty: false);
        $this->orderType = null;
        $this->tableId = null;
        $this->customerId = null;
        $this->customerName = null;
        $this->selectedDiscountId = null;
        $this->appliedManualDiscount = 0;
        $this->appliedManualDiscountReason = '';
        $this->manualDiscountApprovalId = null;
        $this->voucherCode = null;
        $this->voucherInput = '';
        $this->voucherError = null;
        $this->resumeWarnings = [];
        $this->pendingOrderId = null;
        $this->pendingOrderCode = null;
        $this->cashReceived = 0;
        $this->idempotencyKey = (string) Str::uuid();
    }

    public function verifyMidtransPayment(string $orderCode): void
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $storeId = app(TenantContext::class)->getStoreId();

        $query = Order::where('tenant_id', $tenantId)->where('order_code', $orderCode);
        if ($storeId) {
            $query->where('store_id', $storeId);
        }

        $order = $query->first();
        if (! $order) {
            $this->dispatch('toast', message: 'Order not found.', type: 'error');

            return;
        }

        if ($order->order_status === OrderStatus::Pending) {
            try {
                $order = app(TransactionService::class)->syncOrderWithMidtrans($order);
            } catch (\Throwable $e) {
                Log::warning('verifyMidtransPayment sync failed: '.$e->getMessage(), ['order_code' => $orderCode]);
            }
        }

        $order->refresh();

        if ($order->order_status === OrderStatus::Paid) {
            $this->cart = [];
            $this->customerId = null;
            $this->customerName = null;
            $this->selectedDiscountId = null;
            $this->dispatch('pos-cart-state-changed', dirty: false);
            $this->dispatch(
                'transaction-success',
                orderCode: $order->order_code,
                isCash: false,
                paidAmount: (int) $order->order_amount,
                changeAmount: 0
            );
            $this->dispatch('toast', message: "Payment confirmed for {$order->order_code}.", type: 'success');

            return;
        }

        if ($order->order_status->isFinal()) {
            $this->dispatch('midtrans-payment-failed', orderCode: $order->order_code, status: $order->order_status->value);
            $this->dispatch('toast', message: "Payment status is {$order->order_status->label()} for {$order->order_code}.", type: 'error');

            return;
        }

        $this->dispatch('midtrans-payment-still-pending', orderCode: $order->order_code);
    }
}
