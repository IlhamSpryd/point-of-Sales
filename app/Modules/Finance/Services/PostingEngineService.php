<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Core\Context\TenantContext;
use App\Core\Contracts\TenantActorInterface;
use App\Modules\Finance\Contracts\PostingEngineContract;
use App\Modules\Finance\DataTransferObjects\FinancialEventDto;
use App\Modules\Finance\DataTransferObjects\JournalLineDto;
use App\Modules\Finance\DataTransferObjects\ManualJournalDto;
use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Enums\JournalTypeEnum;
use App\Modules\Finance\Enums\OutboxStatusEnum;
use App\Modules\Finance\Models\ChartOfAccount;
use App\Modules\Finance\Models\FinancialEventOutbox;
use App\Modules\Finance\Models\JournalEntry;
use DomainException;
use Illuminate\Support\Facades\DB;

class PostingEngineService implements PostingEngineContract
{
    public function __construct(
        protected TenantContext $tenantContext,
        protected PostingRuleResolverService $ruleResolver,
        protected AccountMappingResolverService $accountMapper,
        protected JournalEntryService $journalEntryService,
    ) {}

    public function postEvent(FinancialEventDto $event): JournalEntry
    {
        // 1. Cek Idempotency langsung: Jika sudah diposting, kembalikan yang ada
        $existing = $this->tenantContext->runAs(
            $event->tenantId,
            $event->storeId,
            fn () => JournalEntry::where('tenant_id', $event->tenantId)
                ->where('idempotency_key', $event->idempotencyKey)
                ->first()
        );

        if ($existing) {
            return $existing;
        }

        if ($event->eventCode === 'sales.return.refunded' && ! empty($event->payload['posting_hold_reason'])) {
            throw new DomainException((string) $event->payload['posting_hold_reason']);
        }

        // 2. Resolve Active Rule Version
        $ruleVersion = $this->ruleResolver->resolveActiveRuleVersion(
            $event->tenantId,
            $event->eventCode,
            $event->accountingDate
        );

        // 3. Generate Lines from Rule Version & Payload
        $lines = [];
        $totalDebit = '0.00';
        $totalCredit = '0.00';

        foreach ($ruleVersion->lines as $ruleLine) {
            $amountKey = $ruleLine->amount_source_key;
            $amount = $event->payload[$amountKey] ?? '0.00';
            $amountDec = bcadd(bc_num($amount), '0', 2);

            // Lewati baris 0 jika zero_amount_behavior = SKIP_LINE
            if (bccomp($amountDec, '0.00', 2) === 0) {
                if ($ruleLine->zero_amount_behavior === 'FAIL_POSTING') {
                    throw new DomainException("FIN-M7-01: Nilai untuk '{$amountKey}' tidak boleh 0.00 pada aturan posting #{$ruleVersion->posting_rule_id}.");
                }

                continue;
            }

            $accountId = $this->accountMapper->resolveAccountId(
                $ruleLine,
                $event->tenantId,
                $event->payload
            );

            $debit = $ruleLine->isDebit() ? $amountDec : '0.00';
            $credit = $ruleLine->isCredit() ? $amountDec : '0.00';

            $totalDebit = bcadd($totalDebit, $debit, 2);
            $totalCredit = bcadd($totalCredit, $credit, 2);

            $lines[] = new JournalLineDto(
                accountId: $accountId,
                debitAmount: $debit,
                creditAmount: $credit,
                description: $ruleLine->description_template ?? $event->eventCode,
                storeId: $event->storeId,
                customerId: $event->payload['customer_id'] ?? null,
                supplierId: $event->payload['supplier_id'] ?? null,
                taxCodeId: $event->payload['tax_code_id'] ?? null,
            );
        }

        // 4. Cent Residual Rounding Handling (jika ada selisih sen kecil karena prorata)
        $diff = bcsub($totalDebit, $totalCredit, 2);
        if (bccomp($diff, '0.00', 2) !== 0 && abs((float) $diff) <= 0.05 && count($lines) > 0) {
            // Alokasikan selisih sen ke baris terbesar
            $adjustedLines = [];
            $maxIndex = 0;
            $maxAmount = '0.00';

            foreach ($lines as $i => $l) {
                $cur = bccomp(bc_num($l->debitAmount), '0.00', 2) > 0 ? $l->debitAmount : $l->creditAmount;
                if (bccomp(bc_num($cur), bc_num($maxAmount), 2) > 0) {
                    $maxAmount = $cur;
                    $maxIndex = $i;
                }
            }

            foreach ($lines as $i => $l) {
                if ($i === $maxIndex) {
                    if (bccomp($diff, '0.00', 2) > 0) {
                        // Debit lebih besar, tambahkan credit pada baris kredit terbesar
                        $adjustedLines[] = new JournalLineDto(
                            accountId: $l->accountId,
                            debitAmount: $l->debitAmount,
                            creditAmount: bccomp(bc_num($l->creditAmount), '0.00', 2) > 0 ? bcadd(bc_num($l->creditAmount), bc_num($diff), 2) : $l->creditAmount,
                            description: $l->description,
                            storeId: $l->storeId,
                            customerId: $l->customerId,
                            supplierId: $l->supplierId,
                            taxCodeId: $l->taxCodeId,
                        );
                    } else {
                        // Credit lebih besar, tambahkan debit
                        $absDiff = bcmul($diff, '-1', 2);
                        $adjustedLines[] = new JournalLineDto(
                            accountId: $l->accountId,
                            debitAmount: bccomp(bc_num($l->debitAmount), '0.00', 2) > 0 ? bcadd(bc_num($l->debitAmount), bc_num($absDiff), 2) : $l->debitAmount,
                            creditAmount: $l->creditAmount,
                            description: $l->description,
                            storeId: $l->storeId,
                            customerId: $l->customerId,
                            supplierId: $l->supplierId,
                            taxCodeId: $l->taxCodeId,
                        );
                    }
                } else {
                    $adjustedLines[] = $l;
                }
            }
            $lines = $adjustedLines;
        }

        // 5. Delegate ke JournalEntryService untuk persistensi & balance update
        return $this->journalEntryService->createAndPostJournal(
            tenantId: $event->tenantId,
            storeId: $event->storeId,
            postingDate: $event->accountingDate,
            idempotencyKey: $event->idempotencyKey,
            lines: $lines,
            sourceModule: $event->sourceModule,
            sourceType: $event->sourceType,
            sourceId: $event->sourceId,
            sourceNumber: $event->sourceDocumentNumber,
            journalType: JournalTypeEnum::SYSTEM_AUTO,
            postingRuleVersionId: $ruleVersion->id,
            notes: "Auto-posted for {$event->eventCode} #{$event->sourceDocumentNumber}",
            currencyCode: $event->currencyCode,
            companyId: $event->companyId,
        );
    }

    /**
     * Memproses single record outbox finansial secara aman dan idempoten.
     */
    public function processOutboxEvent(FinancialEventOutbox $outbox): JournalEntry
    {
        return $this->tenantContext->runAs((int) $outbox->tenant_id, $outbox->store_id, function () use ($outbox): JournalEntry {
            if ($outbox->journal_entry_id && ($outbox->status === OutboxStatusEnum::PROCESSED || $outbox->status === 'PROCESSED')) {
                $existing = JournalEntry::find($outbox->journal_entry_id);
                if ($existing) {
                    return $existing;
                }
            }

            $accountingDate = $outbox->payload['accounting_date'] ?? $outbox->occurred_at;

            $eventDto = new FinancialEventDto(
                tenantId: $outbox->tenant_id,
                storeId: $outbox->store_id,
                sourceModule: $outbox->source_module,
                sourceType: $outbox->source_type,
                sourceId: (int) $outbox->source_id,
                sourceDocumentNumber: $outbox->source_number,
                eventCode: $outbox->event_type,
                idempotencyKey: $outbox->idempotency_key,
                occurredAt: $outbox->occurred_at,
                accountingDate: $accountingDate,
                payload: $outbox->payload,
                currencyCode: (string) ($outbox->payload['currency_code'] ?? 'IDR'),
                companyId: isset($outbox->payload['company_id']) ? (int) $outbox->payload['company_id'] : null,
            );

            $journal = $this->postEvent($eventDto);

            $outbox->update([
                'status' => OutboxStatusEnum::PROCESSED,
                'journal_entry_id' => $journal->id,
                'processed_at' => now(),
            ]);

            return $journal;
        });
    }

    public function postManualJournal(ManualJournalDto $dto, TenantActorInterface $actor): JournalEntry
    {
        // Validasi: Jurnal manual dilarang memposting ke akun kontrol (AR, AP, Persediaan) kecuali tipe OPENING_BALANCE
        $isOpeningBalance = ($dto->journalType === 'OPENING_BALANCE');
        if (! $isOpeningBalance) {
            $accountIds = array_map(fn ($l) => $l->accountId, $dto->lines);
            $controlAccounts = $this->tenantContext->runAs(
                $dto->tenantId,
                $dto->storeId,
                fn () => ChartOfAccount::where('tenant_id', $dto->tenantId)
                    ->whereIn('id', $accountIds)
                    ->where('allow_manual_journal', false)
                    ->get()
            );

            if ($controlAccounts->isNotEmpty()) {
                $names = $controlAccounts->pluck('account_code')->implode(', ');
                throw new DomainException("FIN-M7-07: Posting manual ke akun kontrol ({$names}) dilarang. Transaksi harus melalui subledger terkait.");
            }
        }

        $type = match ($dto->journalType) {
            'OPENING_BALANCE' => JournalTypeEnum::OPENING_BALANCE,
            'GENERAL' => JournalTypeEnum::GENERAL,
            default => JournalTypeEnum::MANUAL_ADJUSTMENT,
        };

        return $this->journalEntryService->createAndPostJournal(
            tenantId: $dto->tenantId,
            storeId: $dto->storeId,
            postingDate: $dto->postingDate,
            idempotencyKey: $dto->idempotencyKey,
            lines: $dto->lines,
            sourceModule: 'FINANCE',
            sourceType: 'MANUAL',
            journalType: $type,
            notes: $dto->notes,
            currencyCode: $dto->currencyCode,
            actor: $actor
        );
    }

    public function reverseJournal(JournalEntry $original, string $reason, TenantActorInterface $actor, ?string $reversalDate = null): JournalEntry
    {
        $tenantId = $original->tenant_id;

        return $this->tenantContext->runAs($tenantId, $original->store_id, fn () => DB::transaction(function () use ($original, $reason, $actor, $reversalDate, $tenantId) {
            $lockedOriginal = $this->journalEntryService->lockJournalForReversal($original);
            $targetDate = $reversalDate ?? $lockedOriginal->posting_date->toDateString();

            // Buat baris jurnal pembalik simetris (debit <-> credit)
            $reversalLines = [];
            foreach ($lockedOriginal->lines as $line) {
                $reversalLines[] = new JournalLineDto(
                    accountId: $line->account_id,
                    debitAmount: $line->credit_amount, // Dibalik
                    creditAmount: $line->debit_amount, // Dibalik
                    description: 'Pembalik: '.($line->description ?? $lockedOriginal->journal_number),
                    storeId: $line->store_id,
                    customerId: $line->customer_id,
                    supplierId: $line->supplier_id,
                    taxCodeId: $line->tax_code_id
                );
            }

            $reversalIdempotencyKey = "reversal:{$tenantId}:{$lockedOriginal->id}:".uniqid();

            // Simpan jurnal reversal
            $reversalJournal = $this->journalEntryService->createAndPostJournal(
                tenantId: $tenantId,
                storeId: $lockedOriginal->store_id,
                postingDate: $targetDate,
                idempotencyKey: $reversalIdempotencyKey,
                lines: $reversalLines,
                sourceModule: $lockedOriginal->source_module,
                sourceType: $lockedOriginal->source_type,
                sourceId: $lockedOriginal->source_id,
                sourceNumber: $lockedOriginal->source_number,
                journalType: JournalTypeEnum::REVERSAL,
                reversalOfJournalId: $lockedOriginal->id,
                notes: "Reversal of {$lockedOriginal->journal_number}. Alasan: {$reason}",
                currencyCode: $lockedOriginal->currency_code,
                actor: $actor,
                companyId: $lockedOriginal->company_id,
            );

            // Update status jurnal asli menjadi REVERSED (diizinkan oleh trigger karena tidak merubah nominal finansial)
            $lockedOriginal->status = JournalStatusEnum::REVERSED;
            $lockedOriginal->reversed_by_journal_id = $reversalJournal->id;
            $lockedOriginal->reversed_at = now();
            $lockedOriginal->reversal_reason = $reason;
            $lockedOriginal->save();

            return $reversalJournal;
        }, attempts: 3));
    }
}
