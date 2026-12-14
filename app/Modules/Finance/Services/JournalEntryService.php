<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Core\Context\TenantContext;
use App\Core\Contracts\TenantActorInterface;
use App\Modules\Finance\DataTransferObjects\JournalLineDto;
use App\Modules\Finance\DataTransferObjects\ManualJournalDto;
use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Enums\JournalTypeEnum;
use App\Modules\Finance\Enums\NormalBalanceEnum;
use App\Modules\Finance\Exceptions\UnbalancedJournalException;
use App\Modules\Finance\Models\AccountPeriodBalance;
use App\Modules\Finance\Models\ChartOfAccount;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Models\JournalLine;
use App\Platform\Documents\DocumentSequenceService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

class JournalEntryService
{
    public function __construct(
        protected TenantContext $tenantContext,
        protected AccountingPeriodService $periodService,
        protected DocumentSequenceService $sequenceService
    ) {}

    /**
     * Memposting kumpulan baris jurnal ke buku besar umum secara atomik dan konkuren-aman.
     *
     * @param  array<JournalLineDto>  $lines
     */
    public function createAndPostJournal(
        int $tenantId,
        ?int $storeId,
        string|CarbonInterface $postingDate,
        string $idempotencyKey,
        array $lines,
        string $sourceModule = 'FINANCE',
        string $sourceType = 'MANUAL',
        ?int $sourceId = null,
        ?string $sourceNumber = null,
        JournalTypeEnum $journalType = JournalTypeEnum::SYSTEM_AUTO,
        ?int $postingRuleVersionId = null,
        ?int $reversalOfJournalId = null,
        string $notes = '',
        string $currencyCode = 'IDR',
        ?TenantActorInterface $actor = null,
        ?int $companyId = null,
        ?int $approvedById = null,
    ): JournalEntry {
        return $this->tenantContext->runAs($tenantId, $storeId, function () use (
            $tenantId, $storeId, $postingDate, $idempotencyKey, $lines,
            $sourceModule, $sourceType, $sourceId, $sourceNumber, $journalType,
            $postingRuleVersionId, $reversalOfJournalId, $notes, $currencyCode, $actor, $companyId, $approvedById
        ): JournalEntry {
            // 1. Cek Idempotency: Jika idempotency_key sudah diposting, kembalikan record existing (no-op idempoten)
            $existing = JournalEntry::where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $existing;
            }

            if (count($lines) < 2) {
                throw new DomainException('FIN-M7-01: Jurnal akuntansi wajib memiliki minimal 2 baris (1 Debit dan 1 Credit).');
            }

            $dateStr = $postingDate instanceof CarbonInterface ? $postingDate->toDateString() : Carbon::parse($postingDate)->toDateString();

            // 2. Resolve & Validasi Periode Akuntansi (Wajib OPEN / SOFT_CLOSED, kecuali CLOSING_ENTRY pada penutupan akhir tahun)
            $period = ($journalType === JournalTypeEnum::CLOSING_ENTRY)
                ? $this->periodService->resolvePeriodForDate($dateStr, $tenantId)
                : $this->periodService->resolveOpenPeriodForDate($dateStr, $tenantId);

            // 3. Validasi Invarian Baris: Debit >= 0, Credit >= 0, Single-Sided, dan Akun Aktif Postable
            $totalDebit = '0.00';
            $totalCredit = '0.00';
            $accountIds = [];

            foreach ($lines as $index => $line) {
                $debit = bcadd(bc_num($line->debitAmount), '0', 2);
                $credit = bcadd(bc_num($line->creditAmount), '0', 2);

                if (bccomp($debit, '0.00', 2) < 0 || bccomp($credit, '0.00', 2) < 0) {
                    throw new DomainException("FIN-M7-03: Baris jurnal #{$index} memiliki nominal negatif. Nilai debit dan credit wajib >= 0.00.");
                }

                $isDebit = bccomp($debit, '0.00', 2) > 0;
                $isCredit = bccomp($credit, '0.00', 2) > 0;

                if (($isDebit && $isCredit) || (! $isDebit && ! $isCredit)) {
                    throw new DomainException("FIN-M7-02: Baris jurnal #{$index} wajib single-sided (hanya boleh memiliki nilai pada salah satu sisi Debit atau Credit).");
                }

                $totalDebit = bcadd($totalDebit, $debit, 2);
                $totalCredit = bcadd($totalCredit, $credit, 2);
                $accountIds[] = $line->accountId;
            }

            // 4. Validasi Invarian Keseimbangan FIN-M7-01: Sum(Debit) === Sum(Credit) > 0
            if (bccomp($totalDebit, $totalCredit, 2) !== 0 || bccomp($totalDebit, '0.00', 2) === 0) {
                $diff = bcsub($totalDebit, $totalCredit, 2);
                throw UnbalancedJournalException::withAmounts($totalDebit, $totalCredit, $diff);
            }

            // 5. Validasi Akun Aktif & Postable
            $uniqueAccountIds = array_unique($accountIds);
            $accounts = ChartOfAccount::where('tenant_id', $tenantId)
                ->whereIn('id', $uniqueAccountIds)
                ->get()
                ->keyBy('id');

            foreach ($uniqueAccountIds as $accId) {
                if (! isset($accounts[$accId])) {
                    throw new DomainException("FIN-M7-07: Akun #{$accId} tidak ditemukan pada tenant #{$tenantId}.");
                }
                $acc = $accounts[$accId];
                if (! $acc->is_active) {
                    throw new DomainException("FIN-M7-07: Akun '{$acc->account_code} - {$acc->account_name}' tidak aktif.");
                }
                if (! $acc->is_postable) {
                    throw new DomainException("FIN-M7-07: Akun '{$acc->account_code} - {$acc->account_name}' adalah akun induk summary (is_postable = false) dan dilarang menerima posting jurnal langsung.");
                }
            }

            // 6. DB Transaction dengan Deterministic Lock Acquisition Order
            return DB::transaction(function () use (
                $tenantId, $storeId, $period, $dateStr, $idempotencyKey, $lines,
                $sourceModule, $sourceType, $sourceId, $sourceNumber, $journalType,
                $postingRuleVersionId, $reversalOfJournalId, $notes, $currencyCode,
                $actor, $totalDebit, $totalCredit, $uniqueAccountIds, $accounts, $companyId, $approvedById
            ) {
                // Urutan Kunci Kanonis: ORDER BY account_id ASC
                sort($uniqueAccountIds, SORT_NUMERIC);

                foreach ($uniqueAccountIds as $accId) {
                    $scopeKey = $storeId ?? 0;
                    AccountPeriodBalance::where('tenant_id', $tenantId)
                        ->where('accounting_period_id', $period->id)
                        ->where('account_id', $accId)
                        ->where('store_scope_key', $scopeKey)
                        ->lockForUpdate()
                        ->first();
                }

                // Alokasikan nomor dokumen jurnal
                $prefix = ($journalType === JournalTypeEnum::REVERSAL) ? 'REV' : 'JE';
                $journalNumber = $this->sequenceService->nextNumber($tenantId, $prefix, $storeId);

                // Insert Header Jurnal
                $journal = JournalEntry::create([
                    'tenant_id' => $tenantId,
                    'store_id' => $storeId,
                    'company_id' => $companyId,
                    'journal_number' => $journalNumber,
                    'accounting_period_id' => $period->id,
                    'posting_date' => $dateStr,
                    'journal_type' => $journalType,
                    'status' => JournalStatusEnum::POSTED,
                    'source_module' => $sourceModule,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'source_number' => $sourceNumber,
                    'idempotency_key' => $idempotencyKey,
                    'posting_rule_version_id' => $postingRuleVersionId,
                    'reversal_of_journal_id' => $reversalOfJournalId,
                    'currency_code' => $currencyCode,
                    'total_debit' => $totalDebit,
                    'total_credit' => $totalCredit,
                    'notes' => $notes,
                    'created_by_user_id' => $actor?->getId(),
                    'approved_by_user_id' => $approvedById,
                    'posted_by_user_id' => $approvedById ?? $actor?->getId(),
                    'posted_at' => now(),
                ]);

                // Insert Lines & Update Account Period Balances
                foreach ($lines as $index => $line) {
                    $lineDebit = bcadd(bc_num($line->debitAmount), '0', 2);
                    $lineCredit = bcadd(bc_num($line->creditAmount), '0', 2);

                    JournalLine::create([
                        'tenant_id' => $tenantId,
                        'journal_entry_id' => $journal->id,
                        'line_number' => $index + 1,
                        'account_id' => $line->accountId,
                        'store_id' => $line->storeId ?? $storeId,
                        'debit_amount' => $lineDebit,
                        'credit_amount' => $lineCredit,
                        'foreign_currency_code' => $line->foreignCurrencyCode,
                        'foreign_debit_amount' => $line->foreignDebitAmount,
                        'foreign_credit_amount' => $line->foreignCreditAmount,
                        'exchange_rate' => $line->exchangeRate,
                        'description' => $line->description,
                        'customer_id' => $line->customerId,
                        'supplier_id' => $line->supplierId,
                        'tax_code_id' => $line->taxCodeId,
                    ]);

                    /** @var ChartOfAccount $account */
                    $account = $accounts[$line->accountId];

                    // Update saldo teragregasi account_period_balances
                    $this->applyBalanceMovement(
                        $tenantId,
                        $period->id,
                        $line->accountId,
                        $line->storeId ?? $storeId,
                        $lineDebit,
                        $lineCredit,
                        $account->normal_balance
                    );
                }

                return $journal;
            });
        });
    }

    protected function applyBalanceMovement(
        int $tenantId,
        int $periodId,
        int $accountId,
        ?int $storeId,
        string $debitAmount,
        string $creditAmount,
        NormalBalanceEnum $normalBalance
    ): void {
        $scopeKey = $storeId ?? 0;

        $balance = $this->tenantContext->runAs(
            $tenantId,
            $storeId,
            fn (): AccountPeriodBalance => AccountPeriodBalance::firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'accounting_period_id' => $periodId,
                    'account_id' => $accountId,
                    'store_scope_key' => $scopeKey,
                ],
                [
                    'store_id' => $storeId,
                    'opening_debit' => '0.00',
                    'opening_credit' => '0.00',
                    'period_debit' => '0.00',
                    'period_credit' => '0.00',
                    'closing_debit' => '0.00',
                    'closing_credit' => '0.00',
                    'net_movement' => '0.00',
                ]
            )
        );

        $newPeriodDebit = bcadd(bc_num($balance->period_debit), bc_num($debitAmount), 2);
        $newPeriodCredit = bcadd(bc_num($balance->period_credit), bc_num($creditAmount), 2);

        // Net movement disesuaikan dengan saldo normal
        $movement = ($normalBalance === NormalBalanceEnum::DEBIT)
            ? bcsub(bc_num($debitAmount), bc_num($creditAmount), 2)
            : bcsub(bc_num($creditAmount), bc_num($debitAmount), 2);

        $newNetMovement = bcadd((string) $balance->net_movement, $movement, 2);

        $newClosingDebit = bcadd((string) $balance->opening_debit, $newPeriodDebit, 2);
        $newClosingCredit = bcadd((string) $balance->opening_credit, $newPeriodCredit, 2);

        $balance->period_debit = $newPeriodDebit;
        $balance->period_credit = $newPeriodCredit;
        $balance->closing_debit = $newClosingDebit;
        $balance->closing_credit = $newClosingCredit;
        $balance->net_movement = $newNetMovement;
        $balance->save();
    }

    /**
     * Memposting jurnal manual dari DTO.
     */
    public function postManualJournal(ManualJournalDto $dto, ?TenantActorInterface $actor = null, ?string $checkerPin = null): JournalEntry
    {
        $journalType = match ($dto->journalType) {
            'OPENING_BALANCE' => JournalTypeEnum::OPENING_BALANCE,
            'GENERAL' => JournalTypeEnum::GENERAL,
            default => JournalTypeEnum::MANUAL_ADJUSTMENT,
        };

        return $this->tenantContext->runAs($dto->tenantId, $dto->storeId, fn () => DB::transaction(function () use ($dto, $actor, $checkerPin, $journalType): JournalEntry {
            $guard = app(\App\Platform\Workflow\MakerCheckerGuard::class);
            $approvedBy = null;
            if ($guard->isEnforcedFor($dto->tenantId)) {
                if ($actor === null || $actor->getTenantId() !== $dto->tenantId) {
                    throw new DomainException('An authenticated journal maker is required.');
                }
                $existing = JournalEntry::query()->where('tenant_id', $dto->tenantId)->where('idempotency_key', $dto->idempotencyKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    if ($existing->created_by_user_id !== $actor->getId() || $existing->source_type !== 'MANUAL') {
                        throw new DomainException('The idempotency key belongs to a different journal.');
                    }

                    return $existing;
                }
                $approvedBy = blank($checkerPin) ? $actor->getId() : app(\App\Modules\Organization\Contracts\OrganizationLookupInterface::class)
                    ->resolveSupervisorApproverUserId($actor->getId(), $dto->tenantId, (string) $checkerPin, ['finance.journal.post'], $dto->storeId);
                $guard->assertFinancialApproval($dto->tenantId, $dto->storeId, $actor->getId(), $approvedBy, 'finance.journal.post', 'manual_journal');
            }

            return $this->createAndPostJournal(
                tenantId: $dto->tenantId,
                storeId: $dto->storeId,
                postingDate: $dto->postingDate,
                idempotencyKey: $dto->idempotencyKey,
                lines: $dto->lines,
                sourceModule: 'FINANCE',
                sourceType: 'MANUAL',
                journalType: $journalType,
                notes: $dto->notes,
                currencyCode: $dto->currencyCode,
                actor: $actor,
                approvedById: $approvedBy,
            );
        }));
    }

    /**
     * Membalikkan (reverse) jurnal yang sudah POSTED secara aman dan atomik.
     * FIN-M7-08: Dilarang mengubah nilai langsung; buat jurnal pembalik berpasangan.
     */
    public function reverseJournal(
        JournalEntry $originalJournal,
        string|CarbonInterface $reversalDate,
        string $reason,
        ?TenantActorInterface $actor = null
    ): JournalEntry {
        return DB::transaction(function () use ($originalJournal, $reversalDate, $reason, $actor): JournalEntry {
            $originalJournal = $this->lockJournalForReversal($originalJournal);
            $originalLines = $originalJournal->lines()->orderBy('line_number')->get();
            if ($originalLines->isEmpty()) {
                throw new DomainException('FIN-M7-01: Jurnal asal tidak memiliki baris untuk dibalikkan.');
            }

            $reversalLines = [];
            foreach ($originalLines as $line) {
                $reversalLines[] = new JournalLineDto(
                    accountId: $line->account_id,
                    debitAmount: (string) $line->credit_amount,
                    creditAmount: (string) $line->debit_amount,
                    description: "Reversal: {$line->description}",
                    storeId: $line->store_id,
                    customerId: $line->customer_id,
                    supplierId: $line->supplier_id,
                    taxCodeId: $line->tax_code_id
                );
            }

            $reversalJournal = $this->createAndPostJournal(
                tenantId: $originalJournal->tenant_id,
                storeId: $originalJournal->store_id,
                postingDate: $reversalDate,
                idempotencyKey: "REV-{$originalJournal->id}-".Carbon::parse($reversalDate)->format('YmdHis'),
                lines: $reversalLines,
                sourceModule: 'FINANCE',
                sourceType: 'REVERSAL',
                sourceId: $originalJournal->id,
                sourceNumber: $originalJournal->journal_number,
                journalType: JournalTypeEnum::REVERSAL,
                reversalOfJournalId: $originalJournal->id,
                notes: "Reversal of {$originalJournal->journal_number}. Alasan: {$reason}",
                currencyCode: $originalJournal->currency_code,
                actor: $actor,
                companyId: $originalJournal->company_id,
            );

            // Update status jurnal asli menjadi REVERSED dan tandai pembaliknya
            $originalJournal->update([
                'status' => JournalStatusEnum::REVERSED,
                'reversed_by_journal_id' => $reversalJournal->id,
                'reversed_at' => now(),
                'reversal_reason' => $reason,
            ]);

            return $reversalJournal;
        }, attempts: 3);
    }

    /** Both reversal entry points call this inside the posting transaction. */
    public function lockJournalForReversal(JournalEntry $original): JournalEntry
    {
        $locked = JournalEntry::query()->where('tenant_id', $original->tenant_id)
            ->whereKey($original->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== JournalStatusEnum::POSTED || $locked->reversed_by_journal_id !== null) {
            throw new DomainException('FIN-M7-08: Jurnal harus berstatus POSTED dan belum dibalik.');
        }

        $period = $locked->period()->where('tenant_id', $locked->tenant_id)->lockForUpdate()->first();
        if ($period === null || ! $period->isPostingAllowed()
            || ! $locked->posting_date->betweenIncluded($period->start_date, $period->end_date)) {
            throw new DomainException('FIN-M7-08: Reversal ditahan karena periode asal tertutup atau belum terverifikasi. Diperlukan keputusan Finance.');
        }

        return $locked;
    }
}
