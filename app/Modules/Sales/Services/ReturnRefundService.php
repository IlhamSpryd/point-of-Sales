<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Enums\LoyaltyLedgerTypeEnum;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatusEnum;
use App\Enums\ReturnDispositionEnum;
use App\Modules\Customers\Models\Customer;
use App\Modules\Finance\Services\FinancialOutboxDispatcherService;
use App\Modules\Organization\Contracts\OrganizationLookupInterface;
use App\Modules\Pricing\Enums\StoreCreditLedgerTypeEnum;
use App\Modules\Pricing\Services\GiftCardService;
use App\Modules\Pricing\Services\LoyaltyService;
use App\Modules\Pricing\Services\StoreCreditService;
use App\Modules\Pricing\Services\VoucherService;
use App\Modules\Sales\Application\Handlers\Refund\RestockAndReverseRefundLedgerHandler;
use App\Modules\Sales\Domain\Services\ReturnProportionCalculatorService;
use App\Modules\Sales\Models\CashDrawerMovement;
use App\Modules\Sales\Models\CustomerInvoice;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\OrderReturn;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\PaymentRefund;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\SalesCreditNoteApplication;
use App\Modules\Sales\Models\Shift;
use App\Platform\Audit\AuditLoggerInterface;
use App\Platform\Documents\DocumentSequenceService;
use App\Platform\Money\Money;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ReturnRefundService: Layanan sentral untuk orkestrasi Retur Barang (OrderReturn),
 * Pengembalian Dana (PaymentRefund), Nota Kredit (SalesCreditNote), dan Disposisi Inventori.
 *
 * Menegakkan Invariant:
 * - INV-01: Multitenancy & Branch scoping
 * - INV-06: Total payment parity
 * - INV-07: Batas maksimum refund: SUM(refund_amount) <= payment.amount
 * - INV-08: Batas maksimum retur per item: SUM(quantity_returned) <= order_item.qty
 * - INV-10: Penguncian baris kanonis: Order -> Payments -> Shift (jika tunai) -> OrderItems
 * - INV-11: Idempotensi dan transisi status monotonik
 * - INV-12: Otorisasi Role, verifikasi PIN Supervisor/Manager, dan jejak AuditTrail
 */
class ReturnRefundService
{
    public function __construct(
        protected OrganizationLookupInterface $orgLookup,
        protected AuditLoggerInterface $auditTrail,
        protected ?DocumentSequenceService $sequenceService = null
    ) {}

    /**
     * @param  array<int, int>  $quantities
     * @return array{amount: string, unallocated: string, pricing_evidence: string, payments: array<int, array{payment_id: int, orig_method: string, refund_method: string, amount: string, max_amount: string, method_override_reason: string}>}
     */
    public function quoteRefund(Order $order, array $quantities, int $actorId, ?string $method = null): array
    {
        $context = app(TenantContext::class);
        abort_unless((int) $order->tenant_id === $context->requireTenantId(), 403);
        $actor = $this->orgLookup->findOrFailActorById($actorId);
        abort_unless($actor->can('requestReturn', $order), 403);

        return $context->runAs((int) $order->tenant_id, $order->store_id, fn (): array => DB::transaction(function () use ($order, $actor, $quantities, $method) {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->can('requestReturn', $lockedOrder), 403);
            if (! in_array($lockedOrder->order_status, [OrderStatus::Paid, OrderStatus::Completed], true)) {
                throw new DomainException('Refund pembayaran hanya dapat dibuat untuk pesanan berstatus Paid atau Completed.');
            }
            $capturedPayments = $lockedOrder->payments()->where('status', PaymentStatusEnum::Captured)
                ->withSum(['refunds as reserved_refunds' => fn ($query) => $query->whereNotIn(
                    'request_status', [PaymentRefund::REQUEST_FAILED, PaymentRefund::REQUEST_CANCELLED],
                )], 'amount')->orderBy('id')->lockForUpdate()->get();
            $calculator = app(ReturnProportionCalculatorService::class);
            $calculator->assertCapturedPaymentTotal($lockedOrder, $capturedPayments);
            $proportions = $calculator->calculateReturnProportions(
                $lockedOrder, $lockedOrder->orderItems()->orderBy('id')->lockForUpdate()->get(), $quantities,
            );
            $amount = $proportions['net_refund_amount'];
            $unallocated = Money::fromDecimal($amount);
            $payments = [];

            foreach ($capturedPayments as $payment) {
                $originalMethod = $payment->payment_method->value;
                $targetMethod = $method ?? $originalMethod;
                $available = Money::fromDecimal((string) $payment->amount)
                    ->subtract(Money::fromDecimal((string) ($payment->getAttribute('reserved_refunds') ?? '0')));
                $suggested = max(0, min($unallocated->minor, $available->minor));
                if ($targetMethod === 'cash') {
                    $suggested -= $suggested % 100;
                }
                $allocation = new Money($suggested);
                $unallocated = $unallocated->subtract($allocation);
                $payments[$payment->id] = [
                    'payment_id' => $payment->id, 'orig_method' => $originalMethod, 'refund_method' => $targetMethod,
                    'amount' => $allocation->toDecimal(), 'max_amount' => (new Money(max(0, $available->minor)))->toDecimal(),
                    'method_override_reason' => '',
                ];
            }

            return ['amount' => $amount, 'unallocated' => $unallocated->toDecimal(), 'pricing_evidence' => $proportions['pricing_evidence'], 'payments' => $payments];
        }, attempts: 3), $context->getCompanyId());
    }

    /**
     * Memproses permohonan retur dan refund secara atomik dalam satu transaksi database.
     *
     * @param  array<int, array{order_item_id: int, quantity: int, disposition: string|ReturnDispositionEnum, disposition_reason?: ?string}>  $returnItemsWithDisposition
     * @param  array<int, array{payment_id: int, amount: string|int|float, refund_method?: ?string, is_method_override?: bool, method_override_reason?: ?string, card_number?: ?string}>  $refundAllocations
     *
     * @throws ValidationException|DomainException
     */
    public function createReturnAndRefund(
        Order $order,
        array $returnItemsWithDisposition,
        array $refundAllocations,
        int $shiftId,
        int $deviceId,
        int $actorUserId,
        string $supervisorPin,
        string $reason,
        string $idempotencyKey,
        bool $restockInventory = true,
        bool $requireFullValue = false,
        ?string $automaticRefundMethod = null,
    ): OrderReturn {
        $tenantContext = app(TenantContext::class);
        $tenantId = (int) $tenantContext->requireTenantId();

        if ((int) $order->tenant_id !== $tenantId) {
            throw new DomainException('Cross-tenant access denied.');
        }

        return $tenantContext->runAs((int) $order->tenant_id, $order->store_id, function () use (
            $order,
            $returnItemsWithDisposition,
            $refundAllocations,
            $shiftId,
            $deviceId,
            $actorUserId,
            $supervisorPin,
            $reason,
            $idempotencyKey,
            $restockInventory,
            $requireFullValue,
            $automaticRefundMethod
        ) {
            $actorUser = $this->orgLookup->findOrFailActorById($actorUserId);
            abort_unless($actorUser->can('requestReturn', $order), 403);
            $approvedByUserId = $this->orgLookup->resolveSupervisorApproverUserId(
                actorUserId: $actorUser->getId(),
                tenantId: $order->tenant_id,
                supervisorPin: $supervisorPin,
                storeId: $order->store_id,
            );

            // 3. Eksekusi Atomik dengan Penguncian Baris Kanonis (INV-10)
            return DB::transaction(function () use (
                $order,
                $returnItemsWithDisposition,
                $refundAllocations,
                $shiftId,
                $deviceId,
                $actorUserId,
                $actorUser,
                $approvedByUserId,
                $reason,
                $idempotencyKey,
                $restockInventory,
                $requireFullValue,
                $automaticRefundMethod
            ) {
                // 3.1 Lock Order
                $lockedOrder = Order::query()
                    ->where('id', $order->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_unless($actorUser->can('requestReturn', $lockedOrder), 403);

                $existingReturn = $this->lockedReplay($lockedOrder, $actorUserId, $idempotencyKey, $returnItemsWithDisposition, $reason, false, $restockInventory);
                if ($existingReturn !== null) {
                    if ($automaticRefundMethod === null) {
                        $this->assertSameRefundAllocations($existingReturn, $refundAllocations);
                    } elseif ($existingReturn->refunds()->where('refund_method', '!=', $automaticRefundMethod)->exists()) {
                        throw new DomainException('Kunci idempotensi sudah digunakan untuk metode refund yang berbeda.');
                    }

                    return $existingReturn;
                }
                app(\App\Platform\Workflow\MakerCheckerGuard::class)->assertFinancialApproval(
                    $lockedOrder->tenant_id, $lockedOrder->store_id, $actorUserId, $approvedByUserId, 'sales.refund', 'refund_order', $lockedOrder->id,
                );
                if (! in_array($lockedOrder->order_status, [OrderStatus::Paid, OrderStatus::Completed], true)) {
                    throw new DomainException('Refund pembayaran hanya dapat dibuat untuk pesanan berstatus Paid atau Completed.');
                }
                if ($automaticRefundMethod !== null) {
                    $quantities = array_column($returnItemsWithDisposition, 'quantity', 'order_item_id');
                    $quote = $this->quoteRefund($lockedOrder, $quantities, $actorUserId, $automaticRefundMethod);
                    if ($quote['unallocated'] !== '0.00') {
                        throw new DomainException('Pembayaran yang tersedia tidak dapat menutup nilai retur.');
                    }
                    $refundAllocations = array_values(array_filter($quote['payments'], static fn (array $payment): bool => $payment['amount'] !== '0.00'));
                }

                // 3.2 Lock Payment rows (ORDER BY id ASC untuk cegah deadlock)
                $paymentIds = collect($refundAllocations)->pluck('payment_id')->unique()->sort()->values()->all();
                $orderPayments = $lockedOrder->payments()
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();
                $calculator = app(ReturnProportionCalculatorService::class);
                $calculator->assertCapturedPaymentTotal($lockedOrder, $orderPayments);
                $lockedPayments = $orderPayments->only($paymentIds)->keyBy('id');
                $priorPaymentRefunds = PaymentRefund::query()->whereIn('payment_id', $paymentIds)
                    ->whereNotIn('request_status', [PaymentRefund::REQUEST_FAILED, PaymentRefund::REQUEST_CANCELLED])
                    ->lockForUpdate()->get(['payment_id', 'amount'])->groupBy('payment_id');

                // 3.3 Lock Shift sesuai tenant & store order
                $hasCashRefund = collect($refundAllocations)->contains(function ($alloc) use ($lockedPayments) {
                    $payment = $lockedPayments->get($alloc['payment_id']);
                    $origMethod = $payment ? (is_string($payment->payment_method) ? $payment->payment_method : $payment->payment_method->value) : null;
                    $targetMethod = $alloc['refund_method'] ?? $origMethod;

                    return $targetMethod === 'cash';
                });

                $lockedShift = Shift::allStores()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('store_id', $lockedOrder->store_id)
                    ->where('id', $shiftId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($hasCashRefund && $lockedShift->status !== 'open') {
                    throw new DomainException("Shift #{$shiftId} is not in open status.");
                }

                // 3.4 Lock Order Items & Products
                $orderItemIds = collect($returnItemsWithDisposition)->pluck('order_item_id')->unique()->sort()->values()->all();
                $lockedOrderItems = OrderItem::allStores()
                    ->where('order_id', $lockedOrder->id)
                    ->where('store_id', $lockedOrder->store_id)
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $productIds = $lockedOrderItems->only($orderItemIds)->pluck('product_id')->unique()->sort()->values()->all();
                $lockedProducts = $this->refundLedger()->lockProductsForReturn($productIds);

                $balancesAuthoritative = (bool) config('pos.stock_balances_authoritative', false);
                $lockedProductBalances = $balancesAuthoritative && ! empty($productIds)
                    ? DB::table('product_stock_balances')
                        ->where('tenant_id', $lockedOrder->tenant_id)
                        ->where('store_id', $lockedOrder->store_id)
                        ->whereIn('product_id', $productIds)
                        ->orderBy('product_id', 'asc')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('product_id')
                    : collect();

                $validatedReturnItems = $this->validateReturnItems($lockedOrder, $returnItemsWithDisposition, $lockedOrderItems, $lockedProducts, $restockInventory);

                // 5. Validasi Refund Finansial (INV-07, AC-3.2, AC-3.3)
                $validatedAllocations = [];
                $totalRefundMoney = Money::zero();
                $availableCash = $hasCashRefund ? $this->availableDrawerCash($lockedShift) : Money::zero();
                $remainingByPayment = [];

                foreach ($refundAllocations as $alloc) {
                    $paymentId = (int) $alloc['payment_id'];
                    $amountMoney = Money::fromDecimal((string) $alloc['amount']);

                    $payment = $lockedPayments->get($paymentId);
                    if (! $payment || $payment->status !== PaymentStatusEnum::Captured) {
                        throw ValidationException::withMessages([
                            'refunds' => "Payment #{$paymentId} is invalid for order #{$lockedOrder->order_code}.",
                        ]);
                    }

                    if ($amountMoney->minor <= 0) {
                        throw ValidationException::withMessages([
                            'refunds' => 'Refund amount must be greater than zero.',
                        ]);
                    }

                    // INV-07: SUM(refund_amount) <= payment.amount
                    $remainingRefundableMoney = $remainingByPayment[$paymentId] ?? Money::fromDecimal((string) $payment->amount);
                    if (! isset($remainingByPayment[$paymentId])) {
                        foreach ($priorPaymentRefunds->get($paymentId, []) as $priorRefund) {
                            $remainingRefundableMoney = $remainingRefundableMoney->subtract(Money::fromDecimal($priorRefund->amount));
                        }
                    }

                    if ($amountMoney->greaterThan($remainingRefundableMoney)) {
                        throw new DomainException('Refund amount ('.$amountMoney->toDecimal(2).') exceeds remaining refundable amount ('.$remainingRefundableMoney->toDecimal(2).") on payment #{$payment->id}.");
                    }
                    $remainingByPayment[$paymentId] = $remainingRefundableMoney->subtract($amountMoney);

                    $origMethod = is_string($payment->payment_method) ? $payment->payment_method : $payment->payment_method->value;
                    $targetMethod = $alloc['refund_method'] ?? $origMethod;
                    if (PaymentMethod::tryFrom($targetMethod) === null) {
                        throw ValidationException::withMessages(['refunds' => 'Metode refund tidak dikenali.']);
                    }
                    $isOverride = ($origMethod !== 'cash' && $targetMethod === 'cash');

                    if ($isOverride && empty($alloc['is_method_override'])) {
                        throw new DomainException("Cash refund exception for method {$origMethod} requires supervisor authorization.");
                    }

                    $cardNumber = $payment->reference_number ?: ($alloc['card_number'] ?? null);
                    if ($targetMethod === PaymentMethod::GiftCard->value && empty(trim((string) $cardNumber))) {
                        throw ValidationException::withMessages([
                            'card_number' => 'Gift card number is required for gift card refunds.',
                        ]);
                    }

                    // AC-3.3: Jika refund tunai, periksa kecukupan fisik kas di laci shift aktif
                    if ($targetMethod === 'cash') {
                        if ($amountMoney->minor % 100 !== 0) {
                            throw new DomainException('Laci kas hanya mendukung rupiah bulat. Gunakan tender yang mendukung pecahan atau nota kredit yang sah.');
                        }
                        if ($amountMoney->greaterThan($availableCash)) {
                            throw new DomainException("Physical cash in shift drawer #{$lockedShift->id} is insufficient for cash refund (Available: ".$availableCash->toDecimal().', Required: '.$amountMoney->toDecimal().').');
                        }
                        $availableCash = $availableCash->subtract($amountMoney);
                    }

                    $totalRefundMoney = $totalRefundMoney->add($amountMoney);

                    $validatedAllocations[] = [
                        'payment' => $payment,
                        'amount' => $amountMoney->toDecimal(2),
                        'original_method' => $origMethod,
                        'refund_method' => $targetMethod,
                        'card_number' => $cardNumber,
                        'is_override' => $isOverride,
                        'override_reason' => $alloc['method_override_reason'] ?? null,
                    ];
                }

                // 6. Kalkulasi Proporsi Retur & Tegakkan Plafon Refund <= Nilai Barang Diretur
                $returnNumber = 'RET-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
                $proportions = $calculator->calculateReturnProportions(
                    $lockedOrder, $lockedOrderItems, array_map(static fn (array $item): int => $item['quantity'], $validatedReturnItems),
                );
                $subtotalReturned = $proportions['subtotal_returned'];
                $returnType = $proportions['return_type'];
                $maxRefundableFromReturn = Money::fromDecimal((string) $proportions['net_refund_amount']);

                if ($refundAllocations === [] && ! $maxRefundableFromReturn->isZero()) {
                    throw ValidationException::withMessages([
                        'refunds' => 'At least one refund payment allocation is required.',
                    ]);
                }
                if ($totalRefundMoney->greaterThan($maxRefundableFromReturn)) {
                    throw new DomainException('Total refund allocations ('.$totalRefundMoney->toDecimal(2).') exceed returned item refundable total ('.$maxRefundableFromReturn->toDecimal(2).').');
                }
                if ($requireFullValue && ! $totalRefundMoney->equals($maxRefundableFromReturn)) {
                    throw new DomainException('Alokasi refund harus sama dengan nilai retur '.$maxRefundableFromReturn->toDecimal().'. Periksa kembali nominal setiap pembayaran.');
                }

                $totalRefundAmount = $totalRefundMoney->toDecimal(2);

                $orderReturn = OrderReturn::forceCreate([
                    'tenant_id' => $lockedOrder->tenant_id,
                    'store_id' => $lockedOrder->store_id,
                    'order_id' => $lockedOrder->id,
                    'shift_id' => $shiftId,
                    'device_id' => $deviceId,
                    'return_number' => $returnNumber,
                    'idempotency_key' => $idempotencyKey,
                    'status' => OrderReturn::STATUS_COMPLETED,
                    'return_type' => $returnType,
                    'subtotal_returned' => $subtotalReturned,
                    'discount_reversed' => $proportions['discount_reversed'],
                    'tax_returned' => $proportions['tax_returned'],
                    'service_charge_returned' => $proportions['service_charge_returned'],
                    'total_refundable_amount' => $totalRefundAmount,
                    'reason' => $reason,
                    'requested_by_user_id' => $actorUserId,
                    'approved_by_user_id' => $approvedByUserId,
                    ...$this->receivedReturnEvidence($lockedOrder),
                ]);

                $this->recordReturnItems($lockedOrder, $orderReturn, $validatedReturnItems, $proportions['lines'], $balancesAuthoritative, $lockedProductBalances);

                // 8. Proses Setiap Refund Finansial & Mutasi Cash Drawer (AC-3.3, AC-3.4)
                foreach ($validatedAllocations as $i => $vAlloc) {
                    $payment = $vAlloc['payment'];
                    $amount = $vAlloc['amount'];
                    $targetMethod = $vAlloc['refund_method'];
                    $settledLocally = in_array($targetMethod, ['cash', 'store_credit', 'gift_card'], true);
                    $refundNumber = 'REF-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

                    $cashDrawerMovementId = null;

                    // Refund tunai wajib memotong kas laci pada shift aktif (AC-3.3)
                    if ($targetMethod === 'cash') {
                        /** @var Shift $lockedShift */
                        $cdm = CashDrawerMovement::forceCreate([
                            'tenant_id' => $lockedOrder->tenant_id,
                            'store_id' => $lockedOrder->store_id,
                            'device_id' => $deviceId,
                            'shift_id' => $lockedShift->id,
                            'type' => 'cash_out',
                            'category' => 'refund',
                            'amount' => (int) $amount,
                            'reason' => "Refund tunai untuk order #{$lockedOrder->order_code} (Retur #{$returnNumber})",
                            'created_by' => $actorUserId,
                            'approved_by' => $approvedByUserId,
                            'idempotency_key' => "refund_cdm:{$refundNumber}",
                        ]);

                        $cashDrawerMovementId = $cdm->id;
                    }

                    // AC-3.3b: Refund ke Store Credit (Tender / Reversal)
                    if ($targetMethod === 'store_credit' || $targetMethod === PaymentMethod::StoreCredit->value) {
                        $cust = Customer::query()->find($lockedOrder->customer_id);
                        if (! $cust) {
                            throw new DomainException('Customer must be registered to receive refund as Store Credit.');
                        }
                        app(StoreCreditService::class)->issueStoreCredit(
                            customer: $cust,
                            amount: (string) $amount,
                            entryType: StoreCreditLedgerTypeEnum::REVERSAL,
                            storeId: (int) $lockedOrder->store_id,
                            referenceType: 'ORDER_RETURN',
                            referenceId: (int) $orderReturn->id,
                            actor: $actorUser,
                            idempotencyKey: "sc_refund:{$orderReturn->id}:{$i}"
                        );
                    }

                    // AC-3.3c: Refund ke Gift Card (Tender / Reversal)
                    if ($targetMethod === 'gift_card' || $targetMethod === PaymentMethod::GiftCard->value) {
                        $cardNumber = (string) ($vAlloc['card_number'] ?? $payment->reference_number);
                        app(GiftCardService::class)->refundToGiftCard(
                            cardNumber: $cardNumber,
                            amount: (string) $amount,
                            storeId: (int) $lockedOrder->store_id,
                            referenceType: 'ORDER_RETURN',
                            referenceId: (int) $orderReturn->id,
                            actor: $actorUser,
                            idempotencyKey: "gc_refund:{$orderReturn->id}:{$i}"
                        );
                    }

                    PaymentRefund::forceCreate([
                        'tenant_id' => $lockedOrder->tenant_id,
                        'store_id' => $lockedOrder->store_id,
                        'order_id' => $lockedOrder->id,
                        'payment_id' => $payment->id,
                        'order_return_id' => $orderReturn->id,
                        'shift_id' => $shiftId,
                        'device_id' => $deviceId,
                        'idempotency_key' => "{$idempotencyKey}-ref-{$i}",
                        'refund_number' => $refundNumber,
                        'amount' => $amount,
                        'currency' => 'IDR',
                        'original_payment_method' => $vAlloc['original_method'],
                        'refund_method' => $targetMethod,
                        'is_method_override' => $vAlloc['is_override'] ? 1 : 0,
                        'method_override_reason' => $vAlloc['override_reason'],
                        'request_status' => $settledLocally ? PaymentRefund::REQUEST_COMPLETED : PaymentRefund::REQUEST_APPROVED,
                        'provider_status' => $settledLocally ? PaymentRefund::PROVIDER_NOT_APPLICABLE : PaymentRefund::PROVIDER_PENDING,
                        'financial_status' => $settledLocally ? PaymentRefund::FINANCIAL_SETTLED : PaymentRefund::FINANCIAL_UNSETTLED,
                        'provider_refund_reference' => null,
                        'cash_drawer_movement_id' => $cashDrawerMovementId,
                        'reason' => $reason,
                        'requested_by_user_id' => $actorUserId,
                        'approved_by_user_id' => $approvedByUserId,
                        'settled_at' => $settledLocally ? now() : null,
                    ]);
                }

                // 9. Pembalikan Poin Loyalitas Proporsional (ADR-010, FASE 11)
                if ($lockedOrder->customer_id) {
                    $earnedPoints = (int) DB::table('loyalty_ledger')
                        ->where('tenant_id', $lockedOrder->tenant_id)
                        ->where('order_id', $lockedOrder->id)
                        ->where('type', LoyaltyLedgerTypeEnum::Earn->value)
                        ->sum('points');

                    if ($earnedPoints > 0) {
                        $alreadyReversed = (int) abs((float) DB::table('loyalty_ledger')
                            ->where('tenant_id', $lockedOrder->tenant_id)
                            ->where('order_id', $lockedOrder->id)
                            ->where('type', LoyaltyLedgerTypeEnum::Reversal->value)
                            ->sum('points'));

                        $remainingEarned = max(0, $earnedPoints - $alreadyReversed);

                        if ($remainingEarned > 0) {
                            $customer = Customer::query()->find($lockedOrder->customer_id);
                            if ($customer) {
                                $pointsToReverse = 0;
                                if ($returnType === OrderReturn::TYPE_FULL) {
                                    $pointsToReverse = $remainingEarned;
                                } else {
                                    $originalDpp = (float) ($lockedOrder->dpp_amount > 0 ? $lockedOrder->dpp_amount : ($lockedOrder->subtotal_amount - $lockedOrder->discount_amount));
                                    if ($originalDpp <= 0) {
                                        $originalDpp = (float) max(1.0, $lockedOrder->order_amount);
                                    }
                                    $refundDppMoney = Money::fromDecimal($subtotalReturned)
                                        ->subtract(Money::fromDecimal((string) ($orderReturn->discount_reversed ?? 0)));
                                    $ratio = min(1.0, max(0.0, (float) $refundDppMoney->toDecimal(2) / $originalDpp));
                                    $pointsToReverse = (int) round($earnedPoints * $ratio);
                                    $pointsToReverse = min($pointsToReverse, $remainingEarned);
                                }

                                if ($pointsToReverse > 0) {
                                    try {
                                        app(LoyaltyService::class)->reversePoints(
                                            customer: $customer,
                                            points: $pointsToReverse,
                                            orderId: (int) $lockedOrder->id,
                                            reason: "Pembalikan poin proporsional atas Retur #{$returnNumber}",
                                            actor: $actorUser,
                                            idempotencyKey: "ret_loyalty:{$orderReturn->id}"
                                        );
                                    } catch (\Throwable $e) {
                                        Log::warning("[LOYALTY REVERSAL] Gagal membalikkan poin retur #{$orderReturn->id}: {$e->getMessage()}");
                                    }
                                }
                            }
                        }
                    }
                }

                // 10. Pemulihan Voucher (Hanya jika Full Refund 100% dan Belum Expired) (ADR-010, FASE 11)
                if ($returnType === OrderReturn::TYPE_FULL && $this->isFullyRefunded($lockedOrder)) {
                    try {
                        app(VoucherService::class)->restoreVoucherForOrder((int) $lockedOrder->id);
                    } catch (\Throwable $e) {
                        Log::warning("[VOUCHER RESTORE] Gagal memulihkan voucher retur #{$orderReturn->id}: {$e->getMessage()}");
                    }
                }
                // 11. Pembalikan / Clawback Komisi Penjualan
                try {
                    app(\App\Modules\Workforce\Services\CommissionService::class)->clawbackCommission((int) $lockedOrder->id, $returnItemsWithDisposition, (float) $totalRefundAmount, 'ORDER_RETURN');
                } catch (\Throwable $e) {
                    Log::warning("[COMMISSION CLAWBACK] Gagal clawback komisi retur #{$orderReturn->id}: {$e->getMessage()}");
                }

                // AC-3.4: Baris orders dan payments ASLI TIDAK diubah nilai nominalnya
                // Nilai order_amount dan payment.amount historis dipertahankan utuh.

                // Audit Trail
                $this->auditTrail->log(
                    tenantId: (int) $lockedOrder->tenant_id,
                    action: 'order.return_and_refund',
                    userId: $actorUserId,
                    storeId: (int) $lockedOrder->store_id,
                    subjectType: OrderReturn::class,
                    subjectId: (int) $orderReturn->id,
                    description: "Return #{$returnNumber} and refund allocation of {$totalRefundAmount} approved for order #{$lockedOrder->order_code}.",
                    metadata: ['order_id' => $lockedOrder->id, 'return_number' => $returnNumber, 'total_refund' => $totalRefundAmount,
                        'approved_by' => $approvedByUserId, 'pricing_evidence' => $proportions['pricing_evidence']]
                );

                app(FinancialOutboxDispatcherService::class)->dispatchSalesReturnRefunded($orderReturn);

                return $orderReturn;
            }, attempts: 3);
        }, $tenantContext->getCompanyId());
    }

    // ─── Extracted collaborators (ADR-108 decomposition) ───────────────────────────────
    // Return-line validation, restock ledger persistence, drawer capacity, idempotent replay and
    // business-date evidence now live in RestockAndReverseRefundLedgerHandler.

    /**
     * @param  array<int, array{order_item_id: int, quantity: int, disposition: string|ReturnDispositionEnum, disposition_reason?: ?string}>  $returnItemsWithDisposition
     * @return array{return: OrderReturn, credit_note: SalesCreditNote, application: ?SalesCreditNoteApplication}
     */
    public function createReturnWithCreditNote(
        Order $order,
        array $returnItemsWithDisposition,
        int $actorUserId,
        string $supervisorPin,
        string $reason,
        string $idempotencyKey,
        ?int $customerInvoiceId = null,
        bool $autoApplyToInvoice = true,
        ?int $shiftId = null,
        ?int $deviceId = null,
        bool $restockInventory = true,
    ): array {
        return app(SalesCreditNoteService::class)->createReturnWithCreditNote(
            $order, $returnItemsWithDisposition, $actorUserId, $supervisorPin, $reason, $idempotencyKey,
            $customerInvoiceId, $autoApplyToInvoice, $shiftId, $deviceId, $restockInventory,
        );
    }

    public function applyCreditNoteToInvoice(
        SalesCreditNote $creditNote,
        CustomerInvoice $invoice,
        string $amount,
        int $actorUserId,
        ?string $idempotencyKey = null,
    ): SalesCreditNoteApplication {
        return app(SalesCreditNoteService::class)->applyCreditNoteToInvoice($creditNote, $invoice, $amount, $actorUserId, $idempotencyKey);
    }

    public function issueCreditNote(
        int $tenantId,
        int $storeId,
        int $customerId,
        string $amount,
        string $reasonCode,
        ?int $originOrderId = null,
        ?int $originInvoiceId = null,
        ?int $orderReturnId = null,
        ?int $actorUserId = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): SalesCreditNote {
        return app(SalesCreditNoteService::class)->issueCreditNote(
            $tenantId, $storeId, $customerId, $amount, $reasonCode, $originOrderId,
            $originInvoiceId, $orderReturnId, $actorUserId, $notes, $idempotencyKey,
        );
    }

    public function convertCreditNoteToStoreCredit(
        SalesCreditNote $creditNote,
        int $actorUserId,
        ?string $idempotencyKey = null,
    ): SalesCreditNote {
        throw new DomainException('Konversi ditahan sampai aturan penerbitan saldo dan jurnal Store Credit disetujui.');
    }

    private function refundLedger(): RestockAndReverseRefundLedgerHandler
    {
        return app(RestockAndReverseRefundLedgerHandler::class);
    }

    /**
     * @param  array<int, array{order_item_id: int, quantity: int, disposition: string|ReturnDispositionEnum, disposition_reason?: ?string}>  $items
     * @param  Collection<int, OrderItem>  $orderItems
     * @param  Collection<int, \App\Modules\Catalog\Models\Product>  $products
     * @return array<int, array{order_item: OrderItem, product: ?\App\Modules\Catalog\Models\Product, quantity: int, disposition: ReturnDispositionEnum, disposition_reason: ?string}>
     */
    private function validateReturnItems(Order $order, array $items, Collection $orderItems, Collection $products, bool $restockInventory): array
    {
        return $this->refundLedger()->validateReturnItems($order, $items, $orderItems, $products, $restockInventory);
    }

    /**
     * @param  array<int, array{order_item: OrderItem, product: ?\App\Modules\Catalog\Models\Product, quantity: int, disposition: ReturnDispositionEnum, disposition_reason: ?string}>  $items
     * @param  array<int, array{subtotal: string, discount: string}>  $values
     * @param  Collection<int, \stdClass>  $lockedBalances
     */
    private function recordReturnItems(Order $order, OrderReturn $return, array $items, array $values, bool $balancesAuthoritative, Collection $lockedBalances): void
    {
        $this->refundLedger()->recordReturnItems($order, $return, $items, $values, $balancesAuthoritative, $lockedBalances);
    }

    /** @param array<int, array{order_item_id: int, quantity: int, disposition: string|ReturnDispositionEnum, disposition_reason?: ?string}> $items */
    private function lockedReplay(Order $order, int $actorId, string $key, array $items, string $reason, bool $creditNote, bool $restockInventory): ?OrderReturn
    {
        return $this->refundLedger()->lockedReplay($order, $actorId, $key, $items, $reason, $creditNote, $restockInventory);
    }

    /** @param array<int, array{payment_id: int, amount: string|int|float, refund_method?: ?string}> $allocations */
    private function assertSameRefundAllocations(OrderReturn $return, array $allocations): void
    {
        $this->refundLedger()->assertSameRefundAllocations($return, $allocations);
    }

    private function availableDrawerCash(Shift $shift): Money
    {
        return $this->refundLedger()->availableDrawerCash($shift);
    }

    private function isFullyRefunded(Order $order): bool
    {
        return $this->refundLedger()->isFullyRefunded($order);
    }

    /** @return array<string, string> */
    private function receivedReturnEvidence(Order $order): array
    {
        return $this->refundLedger()->receivedReturnEvidence($order);
    }
}
