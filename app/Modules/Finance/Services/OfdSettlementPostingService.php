<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Core\Contracts\OfdCaptureReader;
use App\Core\Contracts\OfdSettlementPosting;
use App\Modules\Finance\Enums\BankStatementLineMatchStatusEnum;
use App\Modules\Finance\Models\BankStatementLine;
use App\Modules\Finance\Models\FinancialEventOutbox;
use App\Modules\Finance\Models\JournalEntry;
use App\Platform\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OfdSettlementPostingService implements OfdSettlementPosting
{
    public function __construct(
        private readonly OfdCaptureReader $captures,
        private readonly PaymentSettlementEvidence $evidence,
        private readonly FinancialOutboxDispatcherService $outbox,
        private readonly PostingEngineService $posting,
    ) {}

    public function settleVerified(int $tenantId, int $storeId, int $companyId, string $provider, array $data): bool
    {
        $payoutKey = hash('sha256', json_encode([$provider, $data['merchant_id'], $data['payout_reference']], JSON_THROW_ON_ERROR));
        $legs = collect($data['legs'])->sortBy('order_reference')->values();
        $fingerprint = hash('sha256', json_encode([
            $data['currency'], $data['amount'], $data['bank_reference'],
            $legs->map(fn (array $leg): array => array_replace(array_fill_keys(['order_reference', 'capture', 'fee', 'promotion', 'refund', 'chargeback', 'payout'], null), $leg))->all(),
        ], JSON_THROW_ON_ERROR));
        $payouts = FinancialEventOutbox::query()->where('tenant_id', $tenantId)->where('event_type', 'ofd.payout.settled');
        $existing = (clone $payouts)->where('idempotency_key', "ofd:payout:settled:{$tenantId}:{$payoutKey}")->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless(($existing->payload['evidence_fingerprint'] ?? null) === $fingerprint && $existing->store_id === $storeId, 409);

            return true;
        }

        $bankLines = BankStatementLine::query()->where('tenant_id', $tenantId)
            ->where('external_reference', $data['bank_reference'])
            ->whereHas('account', fn ($account) => $account->where('store_id', $storeId)
                ->where('currency_code', 'IDR')->where('is_active', true)
                ->whereHas('glAccount', fn ($gl) => $gl->where('account_code', '1110')))
            ->limit(2)->lockForUpdate()->get();
        $bank = $bankLines->first();
        if ($bankLines->count() !== 1 || $bank === null) {
            $this->invalid('A unique imported bank credit for this branch is required.');
        }
        abort_if((clone $payouts)->where('payload->bank_line_id', $bank->id)->lockForUpdate()->first() !== null, 409);
        $amount = Money::fromDecimal($data['amount']);
        if ($bank->match_status !== BankStatementLineMatchStatusEnum::UNMATCHED
            || ! Money::fromDecimal($bank->debit_amount)->isZero() || ! $amount->equals(Money::fromDecimal($bank->credit_amount))
            || $amount->isZero()) {
            $this->invalid('The bank credit and provider payout must match exactly.');
        }

        $orderIds = [];
        $total = Money::zero();
        foreach ($legs as $leg) {
            $order = $this->captures->lockCapture($tenantId, $storeId, $provider, $leg['order_reference']);
            if ($order === null || $order['company_id'] !== $companyId || $order['currency'] !== 'IDR') {
                $this->invalid('The provider leg does not match a captured order in the legal entity.');
            }
            abort_if((clone $payouts)->whereJsonContains('payload->order_ids', $order['id'])->lockForUpdate()->first() !== null, 409);
            $net = Money::fromDecimal($leg['payout']);
            $this->verifyLeg($order, $leg, $net, $bank, $storeId, $companyId);
            $total = $total->add($net);
            $orderIds[] = $order['id'];
        }
        if (! $total->equals($amount)) {
            $this->invalid('The sum of attributed legs must equal the bank credit and payout amount.');
        }

        $outbox = $this->outbox->dispatchOfdPayoutSettled(
            $tenantId, $storeId, $data['payout_reference'], $amount->toDecimal(),
            settlement: [
                'payout_key' => $payoutKey, 'provider' => $provider, 'merchant_id' => $data['merchant_id'],
                'evidence_fingerprint' => $fingerprint, 'order_ids' => $orderIds, 'bank_line_id' => $bank->id,
                'company_id' => $companyId, 'accounting_date' => $bank->value_date->toDateString(),
            ],
        );
        $journal = $this->posting->processOutboxEvent($outbox);
        if (! $journal->isPosted() || ! $journal->isBalanced()
            || ! $this->netForAccount($journal, '1110')->equals($amount)
            || ! $this->netForAccount($journal, '1125')->equals(Money::zero()->subtract($amount))) {
            $this->invalid('The payout posting did not exactly credit clearing and debit the bank.');
        }

        return false;
    }

    /**
     * @param  array{id: int, company_id: ?int, currency: string, order_code: string, captured_amount: string, fee: string, promotion: string, net: string, has_refund: bool}  $order
     * @param  array{order_reference: string, capture: string, fee: string, promotion: string, refund: string, chargeback: string, payout: string}  $leg
     */
    private function verifyLeg(array $order, array $leg, Money $net, BankStatementLine $bank, int $storeId, int $companyId): void
    {
        $capture = Money::fromDecimal($order['captured_amount']);
        $fee = Money::fromDecimal($leg['fee']);
        $promotion = Money::fromDecimal($leg['promotion']);
        if ($order['has_refund']
            || ! $fee->equals(Money::fromDecimal($order['fee']))
            || ! $promotion->equals(Money::fromDecimal($order['promotion']))
            || ! $net->equals(Money::fromDecimal($order['net']))
            || $leg['refund'] !== '0.00' || $leg['chargeback'] !== '0.00') {
            $this->invalid('Fees, promotions or credited amounts differ from the system evidence; adjusted legs require reconciliation.');
        }
        $recognition = FinancialEventOutbox::query()->where('tenant_id', $bank->tenant_id)
            ->where('store_id', $storeId)->where('event_type', 'ofd.order.completed')->where('source_id', $order['id'])->first();
        $journal = $recognition?->journal_entry_id === null ? null : JournalEntry::query()
            ->where('tenant_id', $bank->tenant_id)->where('store_id', $storeId)
            ->where('company_id', $companyId)->where('currency_code', 'IDR')
            ->lockForUpdate()->find($recognition->journal_entry_id);
        if ($journal === null || ! $journal->isPosted() || $journal->posting_date->gt($bank->value_date)) {
            $this->invalid('A posted recognition journal in the same company is required before payout.');
        }

        $payoutRef = $leg['order_reference'];
        $result = $this->evidence->evaluate([
            ['kind' => 'capture', 'reference' => $order['order_code'], 'amount' => $capture, 'payout_reference' => null],
            ['kind' => 'provider_capture', 'reference' => $payoutRef, 'amount' => Money::fromDecimal($leg['capture']), 'payout_reference' => null],
            ['kind' => 'fee', 'reference' => $payoutRef, 'amount' => $fee->add($promotion), 'payout_reference' => null],
            ['kind' => 'refund', 'reference' => $payoutRef, 'amount' => Money::zero(), 'payout_reference' => null],
            ['kind' => 'chargeback', 'reference' => $payoutRef, 'amount' => Money::zero(), 'payout_reference' => null],
            ['kind' => 'payout', 'reference' => $payoutRef, 'amount' => $net, 'payout_reference' => null],
            ['kind' => 'bank', 'reference' => (string) $bank->id, 'amount' => $net, 'payout_reference' => $payoutRef],
            ['kind' => 'gl', 'reference' => $journal->journal_number, 'amount' => $this->netForAccount($journal, '1125'), 'payout_reference' => $payoutRef],
        ]);
        if ($result['status'] !== 'complete') {
            $this->invalid('Capture, provider payout, bank credit and clearing journal do not reconcile.');
        }
    }

    private function netForAccount(JournalEntry $journal, string $accountCode): Money
    {
        $amount = DB::table('journal_lines as line')
            ->join('chart_of_accounts as account', fn ($join) => $join->on('account.id', 'line.account_id')->on('account.tenant_id', 'line.tenant_id'))
            ->where('line.tenant_id', $journal->tenant_id)->where('line.journal_entry_id', $journal->id)
            ->where('account.account_code', $accountCode)
            ->selectRaw('COALESCE(SUM(line.debit_amount - line.credit_amount), 0) AS net')
            ->value('net');

        return Money::fromDecimal((string) $amount);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['settlement' => $message]);
    }
}
