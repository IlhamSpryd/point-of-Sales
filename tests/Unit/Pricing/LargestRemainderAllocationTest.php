<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing;

use App\Modules\Pricing\Services\DiscountAllocationService;
use Tests\TestCase;

class LargestRemainderAllocationTest extends TestCase
{
    private DiscountAllocationService $service;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();
        $this->service = new DiscountAllocationService;
    }

    public function test_proportional_allocation_across_three_items(): void
    {
        // Rp 50.000 / Rp 30.000 / Rp 20.000 in minor units (x100)
        $lineNets = [
            0 => 5_000_000,
            1 => 3_000_000,
            2 => 2_000_000,
        ];
        $totalDiscount = 1_000_000; // Rp 10.000

        $allocated = $this->service->allocate($totalDiscount, $lineNets);

        $this->assertSame(500_000, $allocated[0]);
        $this->assertSame(300_000, $allocated[1]);
        $this->assertSame(200_000, $allocated[2]);
        $this->assertSame($totalDiscount, array_sum($allocated));
    }

    public function test_largest_remainder_absorbs_rounding_cents_drift_across_seven_items(): void
    {
        $lineNets = array_fill(0, 7, 1_000_000); // 7 x Rp 10.000
        $totalDiscount = 1_000_000; // Rp 10.000

        $allocated = $this->service->allocate($totalDiscount, $lineNets);

        // Invariant: the sum is EXACT — the residual cent cannot be lost.
        $this->assertSame($totalDiscount, array_sum($allocated));
        $this->assertCount(7, $allocated);
    }

    public function test_allocation_capped_at_total_net(): void
    {
        $lineNets = [
            0 => 1_500_000,
            1 => 500_000,
        ];
        $totalDiscount = 2_500_000;

        $allocated = $this->service->allocate($totalDiscount, $lineNets);

        $this->assertSame(1_500_000, $allocated[0]);
        $this->assertSame(500_000, $allocated[1]);
        $this->assertSame(2_000_000, array_sum($allocated));
    }

    public function test_allocation_with_zero_or_negative_inputs(): void
    {
        $allocated = $this->service->allocate(0, [0 => 1_000_000]);
        $this->assertSame([0 => 0], $allocated);

        $allocatedEmpty = $this->service->allocate(500_000, []);
        $this->assertEmpty($allocatedEmpty);
    }

    public function test_decimal_string_line_nets_are_normalised_to_minor_units(): void
    {
        $allocated = $this->service->allocate(100_000, [
            0 => '50000.00',
            1 => '30000.00',
            2 => '20000.00',
        ]);

        $this->assertSame(50_000, $allocated[0]);
        $this->assertSame(30_000, $allocated[1]);
        $this->assertSame(20_000, $allocated[2]);
    }
}
