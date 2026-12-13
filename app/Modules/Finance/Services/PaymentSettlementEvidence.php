<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Platform\Money\Money;

/**
 * Compare normalized evidence for one IDR payment leg. Source authenticity, tenant/account
 * linkage and journal classification must be verified before adapting rows to this contract.
 */
final class PaymentSettlementEvidence
{
    private const TOTALS = ['capture', 'provider_capture', 'refund', 'chargeback', 'fee'];

    /**
     * The adjustment rows contain evidenced totals at the same reporting cutoff, including explicit zero.
     * Payout amounts must be amounts attributed to this leg, never whole batch amounts.
     *
     * @param  list<array{kind: string, reference: string, amount: Money, payout_reference: ?string}>  $events
     * @return array{status: string, remaining: ?string, missing: list<string>, payouts: array<array-key, array{bank: string, gl: string}>}
     */
    public function evaluate(array $events): array
    {
        $totals = [];
        $payouts = [];
        $proofs = [];
        $seen = [];
        foreach ($events as $event) {
            ['kind' => $kind, 'reference' => $reference, 'amount' => $amount, 'payout_reference' => $payoutReference] = $event;
            $identity = "{$kind}:{$reference}";
            $fingerprint = [$amount->minor, $amount->currency, $payoutReference];
            if (isset($seen[$identity])) {
                if ($seen[$identity] !== $fingerprint) {
                    return self::failed();
                }

                continue;
            }
            $seen[$identity] = $fingerprint;

            if ($reference === '' || $amount->currency !== 'IDR' || $amount->isNegative()) {
                return self::failed();
            }
            if (in_array($kind, self::TOTALS, true) && $payoutReference === null && ! isset($totals[$kind])) {
                $totals[$kind] = $amount;
            } elseif ($kind === 'payout' && $payoutReference === null && ! $amount->isZero()) {
                $payouts[$reference] = $amount;
            } elseif (in_array($kind, ['bank', 'gl'], true) && $payoutReference !== null && $payoutReference !== ''
                && ! isset($proofs[$payoutReference][$kind])) {
                $proofs[$payoutReference][$kind] = $amount;
            } else {
                return self::failed();
            }
        }

        $missing = array_values(array_diff(self::TOTALS, array_keys($totals)));
        $variance = isset($totals['capture'], $totals['provider_capture']) && ! $totals['capture']->equals($totals['provider_capture']);
        $remaining = $missing === []
            ? $totals['provider_capture']->subtract($totals['refund'])->subtract($totals['chargeback'])->subtract($totals['fee'])
            : null;

        $payoutStatus = [];
        ksort($payouts);
        foreach ($payouts as $reference => $amount) {
            $bank = self::proofStatus($proofs[$reference]['bank'] ?? null, $amount);
            $gl = self::proofStatus($proofs[$reference]['gl'] ?? null, $amount);
            $payoutStatus[$reference] = ['bank' => $bank, 'gl' => $gl];
            $variance = $variance || $bank === 'variance' || $gl === 'variance';
            if ($bank === 'unknown' || $gl === 'unknown') {
                $missing[] = "bank_or_gl:{$reference}";
            }
            $remaining = $remaining?->subtract($amount);
        }
        foreach (array_diff_key($proofs, $payouts) as $reference => $_) {
            $missing[] = "payout:{$reference}";
        }
        sort($missing);
        $status = match (true) {
            $variance || $remaining?->isNegative() => 'variance',
            $missing !== [] || $remaining?->isZero() !== true => 'incomplete',
            default => 'complete',
        };

        return ['status' => $status, 'remaining' => $remaining?->toDecimal(), 'missing' => $missing, 'payouts' => $payoutStatus];
    }

    private static function proofStatus(?Money $proof, Money $expected): string
    {
        return match (true) {
            $proof === null => 'unknown',
            $proof->equals($expected) => 'consistent',
            default => 'variance',
        };
    }

    /** @return array{status: string, remaining: null, missing: list<string>, payouts: array{}} */
    private static function failed(): array
    {
        return ['status' => 'failed', 'remaining' => null, 'missing' => [], 'payouts' => []];
    }
}
