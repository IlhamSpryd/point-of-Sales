<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReturnDispositionEnum;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerCreditAccount;
use App\Modules\Organization\Contracts\OrganizationLookupInterface;
use App\Modules\Sales\Application\Handlers\Refund\RestockAndReverseRefundLedgerHandler;
use App\Modules\Sales\Domain\Services\ReturnProportionCalculatorService;
use App\Modules\Sales\Domain\StateMachines\CustomerInvoiceStateMachine;
use App\Modules\Sales\Enums\ArLedgerEntryTypeEnum;
use App\Modules\Sales\Enums\CreditNoteStatusEnum;
use App\Modules\Sales\Enums\CustomerInvoiceStatusEnum;
use App\Modules\Sales\Models\AccountingReceivableOutbox;
use App\Modules\Sales\Models\ArLedgerEntry;
use App\Modules\Sales\Models\CustomerInvoice;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\OrderReturn;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\SalesCreditNoteApplication;
use App\Modules\Sales\Models\Shift;
use App\Platform\Audit\AuditLoggerInterface;
use App\Platform\Documents\DocumentSequenceService;
use App\Platform\Money\Money;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SalesCreditNoteService
{
    public function __construct(
        private OrganizationLookupInterface $orgLookup,
        private AuditLoggerInterface $auditTrail,
        private RestockAndReverseRefundLedgerHandler $refundLedger,
        private DocumentSequenceService $sequences,
    ) {}

    /**
     * Memproses retur barang dan menerbitkan Nota Kredit (SalesCreditNote).
     * Jika diarahkan ke faktur piutang (CustomerInvoice) yang belum lunas,
     * nota kredit dapat langsung diaplikasikan untuk mengurangi balance_due dan invoiced_exposure.
     *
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
        bool $restockInventory = true
    ): array {
        $tenantContext = app(TenantContext::class);
        $tenantId = (int) $tenantContext->requireTenantId();

        if ((int) $order->tenant_id !== $tenantId) {
            throw new DomainException('Cross-tenant access denied.');
        }

        return $tenantContext->runAs((int) $order->tenant_id, $order->store_id, function () use (
            $order,
            $returnItemsWithDisposition,
            $actorUserId,
            $supervisorPin,
            $reason,
            $idempotencyKey,
            $customerInvoiceId,
            $autoApplyToInvoice,
            $shiftId,
            $deviceId,
            $restockInventory
        ) {
            $actorUser = $this->orgLookup->findOrFailActorById($actorUserId);
            abort_unless($actorUser->can('requestReturn', $order), 403);
            $approvedByUserId = $this->orgLookup->resolveSupervisorApproverUserId(
                actorUserId: $actorUser->getId(), tenantId: $order->tenant_id, supervisorPin: $supervisorPin, storeId: $order->store_id,
            );

            // 3. Eksekusi Atomik dengan Penguncian Baris Kanonis (A0/A8)
            return DB::transaction(function () use ($order, $returnItemsWithDisposition, $actorUserId, $actorUser, $approvedByUserId, $reason, $idempotencyKey, $customerInvoiceId, $autoApplyToInvoice, $shiftId, $deviceId, $restockInventory) {
                $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                abort_unless($actorUser->can('requestReturn', $lockedOrder), 403);
                $existingReturn = $this->refundLedger->lockedReplay($lockedOrder, $actorUserId, $idempotencyKey, $returnItemsWithDisposition, $reason, true, $restockInventory);
                if ($existingReturn !== null) {
                    $creditNote = SalesCreditNote::query()->where('order_return_id', $existingReturn->id)->firstOrFail();
                    if ($existingReturn->customer_invoice_id !== $customerInvoiceId) {
                        throw new DomainException('Kunci idempotensi sudah digunakan dengan faktur yang berbeda.');
                    }

                    $application = SalesCreditNoteApplication::query()->where('sales_credit_note_id', $creditNote->id)
                        ->where('idempotency_key', "{$idempotencyKey}-auto-apply")->first();
                    if (! $autoApplyToInvoice && $application !== null) {
                        throw new DomainException('Kunci idempotensi sudah digunakan untuk aplikasi nota kredit otomatis.');
                    }

                    return [
                        'return' => $existingReturn,
                        'credit_note' => $creditNote,
                        'application' => $application,
                    ];
                }

                app(\App\Platform\Workflow\MakerCheckerGuard::class)->assertFinancialApproval(
                    $lockedOrder->tenant_id, $lockedOrder->store_id, $actorUserId, $approvedByUserId, 'sales.refund', 'credit_note_order', $lockedOrder->id,
                );

                $resolvedShiftId = $shiftId ?: ($order->shift_id
                    ?: Shift::allStores()->where('tenant_id', $order->tenant_id)->where('store_id', $order->store_id)->where('status', 'open')->value('id')
                    ?: Shift::allStores()->where('tenant_id', $order->tenant_id)->where('store_id', $order->store_id)->value('id'));

                $resolvedDeviceId = $deviceId ?: ($order->created_by_device_id ?: ($order->device_id
                    ?: $this->orgLookup->getDefaultDeviceIdForStore((int) $order->tenant_id, (int) $order->store_id)));

                if (! $resolvedShiftId || ! $resolvedDeviceId) {
                    throw new DomainException('Active shift and device are required to process returns.');
                }

                // 3.1 Lock Order & Shift
                $lockedShift = Shift::allStores()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('store_id', $lockedOrder->store_id)
                    ->where('id', $resolvedShiftId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $isCashLinked = $customerInvoiceId === null && (
                    $lockedOrder->payment_method === PaymentMethod::Cash
                    || Payment::allStores()->where('tenant_id', $lockedOrder->tenant_id)->where('order_id', $lockedOrder->id)->where('payment_method', 'cash')->exists()
                );
                if ($isCashLinked && $lockedShift->status !== 'open') {
                    throw new DomainException("Shift #{$resolvedShiftId} is not in open status.");
                }

                // 3.2 Lock Target Invoice jika disertakan
                $lockedInvoice = null;
                if ($customerInvoiceId) {
                    $lockedInvoice = CustomerInvoice::query()
                        ->where('tenant_id', $lockedOrder->tenant_id)
                        ->where('id', $customerInvoiceId)
                        ->lockForUpdate()
                        ->firstOrFail();
                    if (($lockedOrder->company_id !== null || $lockedInvoice->company_id !== null)
                        && $lockedOrder->company_id !== $lockedInvoice->company_id) {
                        throw new DomainException('Company faktur tidak dapat dipastikan sama dengan company penjualan asli.');
                    }
                    if ($lockedOrder->sales_order_id !== null && $lockedOrder->sales_order_id !== $lockedInvoice->sales_order_id) {
                        throw new DomainException('Faktur tidak berasal dari pesanan penjualan yang sama.');
                    }
                }
                if (! in_array($lockedOrder->order_status, [OrderStatus::Paid, OrderStatus::Completed], true)
                    && ! ($lockedOrder->order_status === OrderStatus::Pending && $lockedOrder->control_transferred_at !== null
                        && $lockedOrder->sales_order_id !== null && $lockedInvoice !== null)) {
                    throw new DomainException('Penjualan belum dapat diretur melalui nota kredit.');
                }
                $calculator = app(ReturnProportionCalculatorService::class);
                if ($lockedOrder->sales_order_id === null) {
                    $calculator->assertCapturedPaymentTotal($lockedOrder, $lockedOrder->payments()->orderBy('id')->lockForUpdate()->get());
                }

                // Resolusi Customer
                $customerId = $lockedOrder->customer_id ?: ($lockedInvoice?->customer_id);
                if (! $customerId) {
                    throw new DomainException('Returns with Credit Note require registered customer data (B2B/B2C).');
                }
                if ($lockedInvoice !== null && (int) $lockedInvoice->customer_id !== (int) $customerId) {
                    throw new DomainException('Faktur retur harus milik pelanggan penjualan asli.');
                }

                // 3.3 Lock Customer Credit Account jika ada
                $creditAccount = CustomerCreditAccount::query()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('customer_id', $customerId)
                    ->lockForUpdate()
                    ->first();

                // 3.4 Lock Order Items & Products (ORDER BY id ASC)
                $orderItemIds = collect($returnItemsWithDisposition)->pluck('order_item_id')->unique()->sort()->values()->all();
                $lockedOrderItems = OrderItem::allStores()
                    ->where('order_id', $lockedOrder->id)
                    ->where('store_id', $lockedOrder->store_id)
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $productIds = $lockedOrderItems->only($orderItemIds)->pluck('product_id')->unique()->sort()->values()->all();
                $lockedProducts = $this->refundLedger->lockProductsForReturn($productIds);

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

                $validatedReturnItems = $this->refundLedger->validateReturnItems($lockedOrder, $returnItemsWithDisposition, $lockedOrderItems, $lockedProducts, $restockInventory);

                // 5. Buat Record OrderReturn
                $returnNumber = $this->sequences->nextNumber($lockedOrder->tenant_id, 'RET', $lockedOrder->store_id);
                $cnNumber = $this->sequences->nextNumber($lockedOrder->tenant_id, 'SCN', $lockedOrder->store_id);

                $proportions = $calculator->calculateReturnProportions(
                    $lockedOrder, $lockedOrderItems, array_map(static fn (array $item): int => $item['quantity'], $validatedReturnItems),
                );
                $subtotalReturned = $proportions['subtotal_returned'];
                $returnType = $proportions['return_type'];
                $taxReturned = $proportions['tax_returned'];
                $totalRefundableAmount = $proportions['net_refund_amount'];
                $orderReturn = OrderReturn::forceCreate([
                    'tenant_id' => $lockedOrder->tenant_id,
                    'store_id' => $lockedOrder->store_id,
                    'order_id' => $lockedOrder->id,
                    'customer_id' => $customerId,
                    'customer_invoice_id' => $customerInvoiceId,
                    'shift_id' => $resolvedShiftId,
                    'device_id' => $resolvedDeviceId,
                    'return_number' => $returnNumber,
                    'idempotency_key' => $idempotencyKey,
                    'status' => OrderReturn::STATUS_COMPLETED,
                    'return_type' => $returnType,
                    'subtotal_returned' => $subtotalReturned,
                    'discount_reversed' => $proportions['discount_reversed'],
                    'tax_returned' => $taxReturned,
                    'service_charge_returned' => $proportions['service_charge_returned'],
                    'total_refundable_amount' => $totalRefundableAmount,
                    'reason' => $reason,
                    'requested_by_user_id' => $actorUserId,
                    'approved_by_user_id' => $approvedByUserId,
                    ...$this->refundLedger->receivedReturnEvidence($lockedOrder),
                ]);

                $this->refundLedger->recordReturnItems($lockedOrder, $orderReturn, $validatedReturnItems, $proportions['lines'], $balancesAuthoritative, $lockedProductBalances);

                // 7. Buat SalesCreditNote
                $creditNote = SalesCreditNote::forceCreate([
                    'tenant_id' => $lockedOrder->tenant_id,
                    'store_id' => $lockedOrder->store_id,
                    'credit_note_number' => $cnNumber,
                    'customer_id' => $customerId,
                    'order_return_id' => $orderReturn->id,
                    'origin_customer_invoice_id' => $customerInvoiceId,
                    'origin_order_id' => $lockedOrder->id,
                    'status' => CreditNoteStatusEnum::ISSUED,
                    'issue_date' => now()->toDateString(),
                    'reason_code' => 'RETURN',
                    'subtotal' => bcsub($totalRefundableAmount, $taxReturned, 2),
                    'tax_amount' => $taxReturned,
                    'total_amount' => $totalRefundableAmount,
                    'applied_amount' => '0.00',
                    'remaining_amount' => $totalRefundableAmount,
                    'notes' => $reason,
                    'idempotency_key' => "{$idempotencyKey}-cn",
                    'issued_by_user_id' => $approvedByUserId,
                    'issued_at' => now(),
                ]);

                // 8. Auto-apply ke Invoice jika diinstruksikan dan target invoice memiliki balance_due > 0
                $application = null;
                if ($autoApplyToInvoice && $lockedInvoice && bccomp((string) $lockedInvoice->balance_due, '0.00', 2) > 0) {
                    $applyAmount = bccomp((string) $creditNote->remaining_amount, (string) $lockedInvoice->balance_due, 2) >= 0
                        ? (string) $lockedInvoice->balance_due
                        : (string) $creditNote->remaining_amount;

                    if (bccomp($applyAmount, '0.00', 2) > 0) {
                        $application = $this->applyCreditNoteToInvoiceInternal(
                            $creditNote,
                            $lockedInvoice,
                            $applyAmount,
                            $actorUserId,
                            "{$idempotencyKey}-auto-apply"
                        );
                    }
                }

                $this->auditTrail->log(
                    tenantId: (int) $lockedOrder->tenant_id,
                    action: 'order.return_and_credit_note',
                    userId: $actorUserId,
                    storeId: (int) $lockedOrder->store_id,
                    subjectType: SalesCreditNote::class,
                    subjectId: (int) $creditNote->id,
                    description: "Return #{$returnNumber} and Credit Note #{$cnNumber} of ".number_format((float) $totalRefundableAmount, 2)." approved for order #{$lockedOrder->order_code}.",
                    metadata: [
                        'order_id' => $lockedOrder->id,
                        'return_number' => $returnNumber,
                        'credit_note_number' => $cnNumber,
                        'total_amount' => $totalRefundableAmount,
                        'customer_invoice_id' => $customerInvoiceId,
                        'application_id' => $application?->id,
                        'pricing_evidence' => $proportions['pricing_evidence'],
                    ]
                );

                return [
                    'return' => $orderReturn,
                    'credit_note' => $creditNote,
                    'application' => $application,
                ];
            }, attempts: 3);
        }, $tenantContext->getCompanyId());
    }

    /**
     * Restore the existing manual issuance API. Legacy return cases must use the evidence-checked
     * return writer; attaching a manual note to a held or completed return would bypass that check.
     */
    public function issueCreditNote(
        int $tenantId,
        int $storeId,
        int $customerId,
        string $amount,
        string $reasonCode,
        ?int $originOrderId,
        ?int $originInvoiceId,
        ?int $orderReturnId,
        ?int $actorUserId,
        ?string $notes,
        ?string $idempotencyKey,
    ): SalesCreditNote {
        $context = app(TenantContext::class);
        abort_unless($tenantId === $context->getTenantId() && $storeId === $context->getStoreId() && $actorUserId !== null, 403);
        $actor = $this->orgLookup->findOrFailActorById($actorUserId);
        abort_unless($actor->getTenantId() === $tenantId && $actor->can('create', SalesCreditNote::class), 403);

        if ($orderReturnId !== null || $originOrderId !== null) {
            throw new DomainException('Nota kredit atas transaksi POS harus melalui evaluasi bukti pada alur retur.');
        }
        $money = Money::fromDecimal($amount);
        if ($money->isNegative() || $money->isZero()) {
            throw new DomainException('Credit note amount must be greater than zero.');
        }

        return DB::transaction(function () use ($tenantId, $storeId, $customerId, $money, $reasonCode, $originInvoiceId, $actor, $notes, $idempotencyKey, $context): SalesCreditNote {
            Customer::query()->where('tenant_id', $tenantId)->whereKey($customerId)->lockForUpdate()->firstOrFail();
            if ($originInvoiceId !== null) {
                $invoice = CustomerInvoice::query()->where('tenant_id', $tenantId)->where('store_id', $storeId)
                    ->where('customer_id', $customerId)->whereKey($originInvoiceId)->lockForUpdate()->firstOrFail();
                abort_if($invoice->company_id !== null && $invoice->company_id !== $context->getCompanyId(), 403);
            }

            $existing = $idempotencyKey === null ? null : SalesCreditNote::query()->where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->customer_id !== $customerId || $existing->origin_customer_invoice_id !== $originInvoiceId
                    || $existing->reason_code !== $reasonCode || $existing->notes !== $notes
                    || ! $money->equals(Money::fromDecimal($existing->total_amount))) {
                    throw new DomainException('Kunci idempotensi sudah dipakai untuk nota kredit berbeda.');
                }

                return $existing;
            }

            $creditNote = SalesCreditNote::query()->create([
                'tenant_id' => $tenantId, 'store_id' => $storeId, 'customer_id' => $customerId,
                'credit_note_number' => $this->sequences->nextNumber($tenantId, 'SCN', $storeId),
                'origin_customer_invoice_id' => $originInvoiceId, 'status' => CreditNoteStatusEnum::ISSUED,
                'issue_date' => now()->toDateString(), 'reason_code' => $reasonCode, 'subtotal' => $money->toDecimal(),
                'tax_amount' => '0.00', 'total_amount' => $money->toDecimal(), 'applied_amount' => '0.00',
                'remaining_amount' => $money->toDecimal(), 'notes' => $notes, 'idempotency_key' => $idempotencyKey,
                'issued_by_user_id' => $actor->getId(), 'issued_at' => now(),
            ]);
            $this->auditTrail->log(
                tenantId: $tenantId,
                action: 'credit_note.issued',
                userId: $actor->getId(),
                storeId: $storeId,
                subjectType: SalesCreditNote::class,
                subjectId: $creditNote->id,
                description: "Nota kredit {$creditNote->credit_note_number} diterbitkan.",
                metadata: ['amount' => $money->toDecimal(), 'origin_invoice_id' => $originInvoiceId],
            );

            return $creditNote;
        }, attempts: 3);
    }

    /**
     * Menerapkan SalesCreditNote ke Faktur Piutang (CustomerInvoice).
     */
    public function applyCreditNoteToInvoice(
        SalesCreditNote $creditNote,
        CustomerInvoice $invoice,
        string $amount,
        int $actorUserId,
        ?string $idempotencyKey = null
    ): SalesCreditNoteApplication {
        $tenantContext = app(TenantContext::class);
        $tenantId = (int) $tenantContext->requireTenantId();

        if ((int) $creditNote->tenant_id !== $tenantId || (int) $invoice->tenant_id !== $tenantId) {
            throw new DomainException('Cross-tenant access denied.');
        }

        $actor = $this->orgLookup->findOrFailActorById($actorUserId);
        abort_unless($tenantContext->getStoreId() === $creditNote->store_id && $actor->can('apply', $creditNote), 403);

        if ($creditNote->customer_id !== $invoice->customer_id || $creditNote->store_id !== $invoice->store_id) {
            throw new DomainException('Credit note and invoice must belong to the same customer and branch.');
        }

        return $tenantContext->runAs($creditNote->tenant_id, $creditNote->store_id, function () use (
            $creditNote,
            $invoice,
            $amount,
            $actorUserId,
            $idempotencyKey
        ) {
            return DB::transaction(function () use (
                $creditNote,
                $invoice,
                $amount,
                $actorUserId,
                $idempotencyKey
            ) {
                return $this->applyCreditNoteToInvoiceInternal(
                    $creditNote,
                    $invoice,
                    $amount,
                    $actorUserId,
                    $idempotencyKey
                );
            }, attempts: 3);
        }, $tenantContext->getCompanyId());
    }

    /**
     * Helper internal aplikasi Credit Note dengan penguncian deterministik A0/A8.
     */
    private function applyCreditNoteToInvoiceInternal(
        SalesCreditNote $creditNote,
        CustomerInvoice $invoice,
        string $amount,
        int $actorUserId,
        ?string $idempotencyKey = null
    ): SalesCreditNoteApplication {
        $amount = bcadd(bc_num($amount), '0.00', 2);
        if (bccomp($amount, '0.00', 2) <= 0) {
            throw new DomainException('Credit note application amount must be greater than zero.');
        }

        $idempotencyKey = $idempotencyKey ?: 'cn_app:'.Str::uuid();

        // 2. Lock kanonikal A0/A8: Customer Credit Account -> CustomerInvoice -> SalesCreditNote
        $creditAccount = CustomerCreditAccount::query()
            ->where('tenant_id', $creditNote->tenant_id)
            ->where('customer_id', $creditNote->customer_id)
            ->lockForUpdate()
            ->first();

        $lockedInvoice = CustomerInvoice::allStores()
            ->where('tenant_id', $invoice->tenant_id)
            ->where('id', $invoice->id)
            ->lockForUpdate()
            ->firstOrFail();

        $lockedCreditNote = SalesCreditNote::allStores()
            ->where('tenant_id', $creditNote->tenant_id)
            ->where('id', $creditNote->id)
            ->lockForUpdate()
            ->firstOrFail();

        $legalCompanyId = $lockedCreditNote->origin_order_id !== null
            ? Order::query()->whereKey($lockedCreditNote->origin_order_id)->firstOrFail()->company_id
            : CustomerInvoice::query()->whereKey($lockedCreditNote->origin_customer_invoice_id)->value('company_id');
        $activeCompanyId = app(TenantContext::class)->getCompanyId();
        if ($lockedCreditNote->store_id !== $lockedInvoice->store_id || $lockedCreditNote->customer_id !== $lockedInvoice->customer_id
            || $legalCompanyId !== $lockedInvoice->company_id
            || ($activeCompanyId !== null && $legalCompanyId !== null && $activeCompanyId !== $legalCompanyId)) {
            throw new DomainException('Nota kredit dan faktur harus memiliki pelanggan, cabang, dan cakupan perusahaan yang sama.');
        }

        $existing = SalesCreditNoteApplication::query()->where('tenant_id', $creditNote->tenant_id)
            ->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
        if ($existing !== null) {
            if ($existing->sales_credit_note_id !== $creditNote->id || $existing->customer_invoice_id !== $invoice->id
                || bccomp((string) $existing->applied_amount, $amount, 2) !== 0) {
                throw new DomainException('Kunci idempotensi sudah dipakai untuk aplikasi nota kredit berbeda.');
            }

            return $existing;
        }

        if ($lockedCreditNote->order_return_id !== null && bccomp((string) $lockedCreditNote->tax_amount, '0', 2) > 0) {
            throw new DomainException('Aplikasi nota kredit retur berpajak memerlukan penanganan Finance untuk alokasi pajak ke jurnal piutang.');
        }

        CustomerInvoiceStateMachine::assertTransition(
            $lockedInvoice->status, CustomerInvoiceStatusEnum::PAID, "Invoice {$lockedInvoice->invoice_number} cannot receive credit note allocation.", allowReplay: false,
        );

        if (in_array($lockedCreditNote->status, [CreditNoteStatusEnum::VOIDED, CreditNoteStatusEnum::APPLIED, CreditNoteStatusEnum::CONVERTED_TO_STORE_CREDIT], true)) {
            throw new DomainException("Credit note {$lockedCreditNote->credit_note_number} is inactive or already fully applied.");
        }

        if (bccomp($amount, (string) $lockedCreditNote->remaining_amount, 2) > 0) {
            throw new DomainException('Application amount ('.number_format((float) $amount, 2).') exceeds remaining credit note balance ('.number_format((float) $lockedCreditNote->remaining_amount, 2).').');
        }

        if (bccomp($amount, (string) $lockedInvoice->balance_due, 2) > 0) {
            throw new DomainException('Application amount ('.number_format((float) $amount, 2).') exceeds invoice balance due ('.number_format((float) $lockedInvoice->balance_due, 2).').');
        }

        // 3. Mutasi Invoice
        $newCreditApplied = bcadd((string) $lockedInvoice->credit_applied_amount, $amount, 2);
        $newBalanceDue = bcsub((string) $lockedInvoice->balance_due, $amount, 2);

        $lockedInvoice->credit_applied_amount = $newCreditApplied;
        $lockedInvoice->balance_due = $newBalanceDue;
        $lockedInvoice->status = bccomp($newBalanceDue, '0.00', 2) === 0
            ? CustomerInvoiceStatusEnum::PAID
            : CustomerInvoiceStatusEnum::PARTIALLY_PAID;
        $lockedInvoice->save();

        // 4. Mutasi Credit Note
        $newAppliedCn = bcadd((string) $lockedCreditNote->applied_amount, $amount, 2);
        $newRemainingCn = bcsub((string) $lockedCreditNote->remaining_amount, $amount, 2);

        $lockedCreditNote->applied_amount = $newAppliedCn;
        $lockedCreditNote->remaining_amount = $newRemainingCn;
        $lockedCreditNote->status = bccomp($newRemainingCn, '0.00', 2) === 0
            ? CreditNoteStatusEnum::APPLIED
            : CreditNoteStatusEnum::PARTIALLY_APPLIED;
        $lockedCreditNote->save();

        // 5. Kurangi Invoiced Exposure pada CustomerCreditAccount
        if ($creditAccount) {
            $curInvoiced = (string) $creditAccount->invoiced_exposure;
            $creditAccount->invoiced_exposure = bccomp($curInvoiced, $amount, 2) >= 0
                ? bcsub($curInvoiced, $amount, 2)
                : '0.00';
            $creditAccount->save();
        }

        // 6. Buat Record SalesCreditNoteApplication
        $application = SalesCreditNoteApplication::create([
            'tenant_id' => $lockedCreditNote->tenant_id,
            'sales_credit_note_id' => $lockedCreditNote->id,
            'customer_invoice_id' => $lockedInvoice->id,
            'applied_amount' => $amount,
            'applied_by_user_id' => $actorUserId,
            'applied_at' => Carbon::now(),
            'idempotency_key' => $idempotencyKey,
        ]);

        // 7. Tulis ArLedgerEntry (CREDIT_NOTE)
        $runningBalance = $creditAccount ? $creditAccount->getTotalExposure() : '0.00';
        ArLedgerEntry::create([
            'tenant_id' => $lockedCreditNote->tenant_id,
            'store_id' => $lockedInvoice->store_id,
            'customer_id' => $lockedCreditNote->customer_id,
            'customer_invoice_id' => $lockedInvoice->id,
            'entry_date' => Carbon::now(),
            'entry_type' => ArLedgerEntryTypeEnum::CREDIT_NOTE,
            'reference_type' => SalesCreditNote::class,
            'reference_id' => $lockedCreditNote->id,
            'reference_number' => $lockedCreditNote->credit_note_number,
            'debit_amount' => '0.00',
            'credit_amount' => $amount,
            'running_balance_snapshot' => $runningBalance,
            'idempotency_key' => $idempotencyKey.':ar_ledger',
            'actor_user_id' => $actorUserId,
            'notes' => "Aplikasi Nota Kredit #{$lockedCreditNote->credit_note_number} ke Faktur #{$lockedInvoice->invoice_number}",
        ]);

        // 8. Tulis AccountingReceivableOutbox
        AccountingReceivableOutbox::create([
            'event_id' => (string) Str::uuid(),
            'tenant_id' => $lockedCreditNote->tenant_id,
            'store_id' => $lockedInvoice->store_id,
            'event_type' => 'CREDIT_NOTE_APPLIED',
            'idempotency_key' => $idempotencyKey.':outbox',
            'source_document_type' => 'CUSTOMER_INVOICE',
            'source_document_id' => $lockedInvoice->id,
            'source_document_number' => $lockedInvoice->invoice_number,
            'status' => 'pending',
            'payload' => [
                'credit_note_id' => $lockedCreditNote->id,
                'credit_note_number' => $lockedCreditNote->credit_note_number,
                'customer_invoice_id' => $lockedInvoice->id,
                'invoice_number' => $lockedInvoice->invoice_number,
                'customer_id' => $lockedCreditNote->customer_id,
                'applied_amount' => $amount,
                'invoice_balance_due_remaining' => $newBalanceDue,
                'credit_note_remaining' => $newRemainingCn,
                'applied_by_user_id' => $actorUserId,
                'timestamp' => Carbon::now()->toIso8601String(),
            ],
        ]);

        $this->auditTrail->log(
            tenantId: (int) $lockedCreditNote->tenant_id,
            action: 'credit_note.applied',
            userId: $actorUserId,
            storeId: (int) $lockedInvoice->store_id,
            subjectType: SalesCreditNote::class,
            subjectId: (int) $lockedCreditNote->id,
            description: "Credit Note #{$lockedCreditNote->credit_note_number} applied for ".number_format((float) $amount, 2)." to Invoice #{$lockedInvoice->invoice_number}.",
            metadata: [
                'invoice_id' => $lockedInvoice->id,
                'applied_amount' => $amount,
                'application_id' => $application->id,
            ]
        );

        return $application;
    }
}
