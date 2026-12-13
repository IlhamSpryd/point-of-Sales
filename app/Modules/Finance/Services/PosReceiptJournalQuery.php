<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Enums\OutboxStatusEnum;
use App\Modules\Finance\Models\FinancialEventOutbox;
use App\Modules\Finance\Models\JournalEntry;

final class PosReceiptJournalQuery
{
    /** @return array{state: string, journal: array<string, mixed>|null} */
    public function forOrder(int $tenantId, int $storeId, int $orderId, ?int $companyId, ?string $currency): array
    {
        if ($companyId === null || $currency === null) {
            return ['state' => $companyId === null ? 'unknown_company' : 'unverified', 'journal' => null];
        }

        $eventKey = "pos:order:paid:{$orderId}";
        $event = FinancialEventOutbox::query()->where('tenant_id', $tenantId)->where('store_id', $storeId)
            ->where('event_type', 'pos.order.paid')->where('source_module', 'POS')->where('source_type', 'ORDER')
            ->where('source_id', $orderId)->where('idempotency_key', $eventKey)->first();
        $state = match ($event?->status) {
            OutboxStatusEnum::PENDING, OutboxStatusEnum::PROCESSING => 'pending',
            OutboxStatusEnum::FAILED, OutboxStatusEnum::DEAD_LETTER => 'failed',
            default => 'unverified',
        };
        if ($event?->status !== OutboxStatusEnum::PROCESSED || $event->journal_entry_id === null) {
            return ['state' => $state, 'journal' => null];
        }

        $journal = JournalEntry::query()->whereKey($event->journal_entry_id)->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)->where('company_id', $companyId)->where('currency_code', $currency)
            ->where('source_module', 'POS')->where('source_type', 'ORDER')->where('source_id', $orderId)
            ->where('idempotency_key', $eventKey)->whereNotNull('posted_at')->whereNull('reversal_of_journal_id')
            ->whereIn('status', [JournalStatusEnum::POSTED->value, JournalStatusEnum::REVERSED->value])
            ->whereHas('lines')
            ->whereDoesntHave('lines', fn ($line) => $line->whereNotNull('store_id')->where('store_id', '!=', $storeId))
            ->with(['lines' => fn ($lines) => $lines->orderBy('line_number'), 'lines.account'])->first();
        if ($journal === null || ! $this->hasBalancedJournal($journal)) {
            return ['state' => 'unverified', 'journal' => null];
        }

        return [
            'state' => $journal->status === JournalStatusEnum::REVERSED ? 'reversed' : 'posted',
            'journal' => [
                'journal_number' => $journal->journal_number, 'status' => $journal->status->value,
                'total_debit' => (float) $journal->total_debit, 'total_credit' => (float) $journal->total_credit,
                'lines' => $journal->lines->map(fn ($line): array => [
                    'account_code' => $line->account?->account_code, 'account_name' => $line->account?->account_name,
                    'debit' => (float) $line->debit_amount, 'credit' => (float) $line->credit_amount,
                ])->all(),
            ],
        ];
    }

    private function hasBalancedJournal(JournalEntry $journal): bool
    {
        $debit = '0.00';
        $credit = '0.00';
        foreach ($journal->lines as $line) {
            if ($line->account === null) {
                return false;
            }
            $debit = bcadd($debit, (string) $line->debit_amount, 2);
            $credit = bcadd($credit, (string) $line->credit_amount, 2);
        }

        return bccomp($debit, '0.00', 2) > 0 && bccomp($debit, $credit, 2) === 0
            && bccomp($debit, (string) $journal->total_debit, 2) === 0
            && bccomp($credit, (string) $journal->total_credit, 2) === 0;
    }
}
