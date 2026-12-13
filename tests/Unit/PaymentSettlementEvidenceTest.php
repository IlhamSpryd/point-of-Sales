<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Finance\Services\PaymentSettlementEvidence;
use App\Platform\Money\Money;
use PHPUnit\Framework\TestCase;

final class PaymentSettlementEvidenceTest extends TestCase
{
    public function test_late_evidence_reconciles_partial_and_final_payouts_without_double_counting(): void
    {
        $evidence = new PaymentSettlementEvidence;
        $rows = [
            $this->event('bank', 'STMT-1', 5700, 'PO-1'),
            $this->event('gl', 'GL-1', 5700, 'PO-1'),
            $this->event('payout', 'PO-1', 5700),
            $this->event('capture', 'POS-LEG-1', 11000),
            $this->event('provider_capture', 'PROVIDER-1', 11000),
            $this->event('refund', 'REFUND-1', 900),
            $this->event('chargeback', 'PERIOD-1-CHARGEBACK', 100),
            $this->event('fee', 'PERIOD-1-MDR', 500),
        ];
        $partial = $evidence->evaluate($rows);
        self::assertSame('incomplete', $partial['status']);
        self::assertSame('3800.00', $partial['remaining']);
        self::assertSame(['bank' => 'consistent', 'gl' => 'consistent'], $partial['payouts']['PO-1']);

        $rows[] = $this->event('gl', 'GL-2', 3800, 'PO-2');
        $rows[] = $this->event('payout', 'PO-2', 3800);
        $rows[] = $this->event('bank', 'STMT-2', 3800, 'PO-2');
        $rows[] = $rows[0];
        $complete = $evidence->evaluate($rows);
        self::assertSame('complete', $complete['status']);
        self::assertSame('0.00', $complete['remaining']);
        self::assertSame($complete, $evidence->evaluate(array_reverse($rows)));

        $rows[0]['amount'] = Money::idr(5690);
        self::assertSame('failed', $evidence->evaluate($rows)['status']);
        array_pop($rows);
        self::assertSame('variance', $evidence->evaluate($rows)['status']);
    }

    public function test_missing_adjustment_evidence_is_not_an_attested_zero(): void
    {
        $evidence = new PaymentSettlementEvidence;
        $rows = [
            $this->event('capture', 'POS-LEG-2', 5000),
            $this->event('provider_capture', 'PROVIDER-2', 5000),
            $this->event('payout', 'PO-3', 5000),
            $this->event('bank', 'STMT-3', 5000, 'PO-3'),
            $this->event('gl', 'GL-3', 5000, 'PO-3'),
        ];
        self::assertSame('incomplete', $evidence->evaluate($rows)['status']);
        self::assertNull($evidence->evaluate($rows)['remaining']);

        foreach (['refund', 'chargeback', 'fee'] as $kind) {
            $rows[] = $this->event($kind, 'ZERO-'.$kind, 0);
        }
        self::assertSame('complete', $evidence->evaluate($rows)['status']);
    }

    /** @return array{kind: string, reference: string, amount: Money, payout_reference: ?string} */
    private function event(string $kind, string $reference, int $rupiah, ?string $payoutReference = null): array
    {
        return ['kind' => $kind, 'reference' => $reference, 'amount' => Money::idr($rupiah), 'payout_reference' => $payoutReference];
    }
}
