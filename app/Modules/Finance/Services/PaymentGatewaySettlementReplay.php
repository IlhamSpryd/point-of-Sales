<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Enums\CashBankTransactionStatusEnum;
use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Models\CashBankAccount;
use App\Modules\Finance\Models\CashBankTransaction;
use App\Modules\Finance\Models\JournalEntry;
use App\Platform\Money\Money;
use DomainException;

final class PaymentGatewaySettlementReplay
{
    /**
     * Read the committed pair while the settlement writer holds both account locks.
     *
     * @return array{bank_transaction: CashBankTransaction, pg_transaction: CashBankTransaction, journal_entry: JournalEntry}|null
     */
    public function find(
        CashBankAccount $clearing,
        CashBankAccount $bank,
        string $key,
        string $gross,
        string $net,
        string $date,
        ?string $reference,
    ): ?array {
        $tenantId = $clearing->tenant_id;
        $sourceKey = "cbt:pg_settle:pg:{$tenantId}:{$key}";
        $bankKey = "cbt:pg_settle:bank:{$tenantId}:{$key}";
        $rows = CashBankTransaction::query()->where('tenant_id', $tenantId)
            ->whereIn('idempotency_key', [$sourceKey, $bankKey])->orderBy('id')->lockForUpdate()->get()->keyBy('idempotency_key');
        if ($rows->isEmpty()) {
            return null;
        }

        $source = $rows->get($sourceKey);
        $receipt = $rows->get($bankKey);
        if ($source === null || $receipt === null || $receipt->journal_entry_id === null
            || $source->journal_entry_id !== $receipt->journal_entry_id
            || $source->cash_bank_account_id !== $clearing->id || $receipt->cash_bank_account_id !== $bank->id
            || $source->status !== CashBankTransactionStatusEnum::POSTED || $receipt->status !== CashBankTransactionStatusEnum::POSTED
            || $source->reference_number !== $receipt->reference_number
            || ($reference !== null && $reference !== $receipt->reference_number)
            || $source->transaction_date->toDateString() !== $date || $receipt->transaction_date->toDateString() !== $date
            || ! Money::fromDecimal($source->amount)->equals(Money::fromDecimal($gross))
            || ! Money::fromDecimal($receipt->amount)->equals(Money::fromDecimal($net))) {
            throw new DomainException('Kunci idempotensi dipakai dengan bukti settlement berbeda atau belum lengkap.');
        }

        $journal = $receipt->journalEntry()->where('tenant_id', $tenantId)
            ->where('idempotency_key', "journal:pg_settle:{$tenantId}:{$key}")->first();
        if ($journal === null || $journal->status !== JournalStatusEnum::POSTED) {
            throw new DomainException('Posting GL settlement asal tidak tersedia atau sudah dibalik.');
        }

        return ['bank_transaction' => $receipt, 'pg_transaction' => $source, 'journal_entry' => $journal];
    }
}
