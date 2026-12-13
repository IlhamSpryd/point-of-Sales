<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

/**
 * Allocates a transaction-level discount across order lines using the Largest Remainder Method
 * (Hare-Niemeyer) in integer minor units — no IEEE-754 arithmetic (ADR-106).
 */
class DiscountAllocationService
{
    /**
     * Mengalokasikan diskon transaksi ke baris-baris item secara proporsional
     * menggunakan Largest Remainder Method (Hare-Niemeyer Method).
     *
     * @param  int  $totalDiscount  Total diskon transaksi dalam satuan minor (2 desimal, mis. 10000 = Rp 100,00)
     * @param  array<int|string, int|string|array<string, mixed>>  $lineNets  Nilai bersih subtotal tiap baris (minor units / decimal string)
     * @return array<int|string, int> Alokasi diskon per baris dalam satuan minor
     */
    public function allocate(int $totalDiscount, array $lineNets): array
    {
        $normalizedLineNets = [];
        foreach ($lineNets as $k => $val) {
            if (is_array($val)) {
                $idx = $val['id'] ?? $val['line_index'] ?? $k;
                $amount = $this->toMinor($val['effective_subtotal'] ?? $val['net_subtotal'] ?? $val['amount'] ?? 0);
            } else {
                $idx = $k;
                $amount = $this->toMinor($val);
            }

            $normalizedLineNets[$idx] = $amount;
        }
        $lineNets = $normalizedLineNets;

        $allocated = array_fill_keys(array_keys($lineNets), 0);

        if ($totalDiscount <= 0 || $lineNets === []) {
            return $allocated;
        }

        $totalNet = array_sum($lineNets);
        if ($totalNet <= 0) {
            return $allocated;
        }

        // Tidak boleh mendiskon melebihi total net barang
        $effectiveDiscount = min($totalDiscount, $totalNet);

        $lineCents = [];
        $remainders = [];
        $sumBaseCents = 0;

        foreach ($lineNets as $idx => $net) {
            // exact = effectiveDiscount * net / totalNet, computed with integer numerator/denominator
            $numerator = $effectiveDiscount * $net;
            $baseCents = intdiv($numerator, $totalNet);
            $remainder = $numerator % $totalNet;

            $lineCents[$idx] = $baseCents;
            $remainders[$idx] = [
                'index' => $idx,
                'remainder' => $remainder,
                'net' => $net,
            ];
            $sumBaseCents += $baseCents;
        }

        $centsLeft = $effectiveDiscount - $sumBaseCents;

        if ($centsLeft > 0) {
            // Urutkan sisa desimal terbesar ke terkecil. Tie breaker: net terbesar, lalu index terkecil.
            uasort($remainders, function ($a, $b) {
                if ($a['remainder'] !== $b['remainder']) {
                    return $a['remainder'] < $b['remainder'] ? 1 : -1;
                }
                if ($a['net'] !== $b['net']) {
                    return $a['net'] < $b['net'] ? 1 : -1;
                }

                return $a['index'] <=> $b['index'];
            });

            foreach ($remainders as $item) {
                if ($centsLeft <= 0) {
                    break;
                }
                $lineCents[$item['index']]++;
                $centsLeft--;
            }
        }

        return $lineCents;
    }

    /**
     * Normalise a decimal (major-unit) value into integer minor units using string arithmetic.
     */
    private function toMinor(int|string|float $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        $decimal = (string) $value;
        $scaled = bcadd($decimal, '0', 2);
        $negative = str_starts_with($scaled, '-');
        $abs = $negative ? substr($scaled, 1) : $scaled;

        $minor = (int) str_replace('.', '', $abs);

        return $negative ? -$minor : $minor;
    }
}
