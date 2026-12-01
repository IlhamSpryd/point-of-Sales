<?php

declare(strict_types=1);

namespace App\Platform\Money;

/**
 * Parses stamped offline cash catalog variance metadata markers into shift/EOD totals (F-04).
 */
final class OfflineCashVarianceSummary
{
    /**
     * @param  iterable<int, string|null>  $references
     * @return array{offline_cash_variance: int, offline_variance_orders_count: int}
     */
    public static function fromReferences(iterable $references): array
    {
        $variance = 0;
        $count = 0;

        foreach ($references as $ref) {
            if (preg_match('/variance=([-+]?\d+)/', (string) $ref, $matches) === 1) {
                $variance += (int) $matches[1];
                $count++;
            }
        }

        return [
            'offline_cash_variance' => $variance,
            'offline_variance_orders_count' => $count,
        ];
    }
}
