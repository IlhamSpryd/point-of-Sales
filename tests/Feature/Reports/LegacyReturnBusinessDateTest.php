<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Modules\Reporting\Services\Providers\SalesAndPosMetricProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Legacy return business-date basis.
 *
 * Stored evidence (received_business_date) always wins. A legacy return has no stored
 * timezone, so the fallback must not invent one: it uses the UTC calendar date of the
 * receipt timestamp. Guessing a WIB offset shifted WITA returns onto the wrong day and
 * also moved WIB returns after 17:00 UTC.
 */
class LegacyReturnBusinessDateTest extends TestCase
{
    use RefreshDatabase;

    protected bool $optOutFromDefaultTenant = true;

    private int $tenantId;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->tenantId = (int) DB::table('tenants')->insertGetId([
            'name' => 'Legacy TZ Tenant '.uniqid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function storedEvidenceCases(): array
    {
        return [
            'stored business date wins over a later UTC day' => ['2026-12-09', '2026-12-11 20:00:00', '2026-12-09'],
            'stored business date wins even when it is earlier than the UTC day' => ['2026-12-01', '2026-12-02 03:00:00', '2026-12-01'],
        ];
    }

    #[DataProvider('storedEvidenceCases')]
    public function test_stored_receipt_evidence_always_wins(string $stored, string $utcTimestamp, string $expected): void
    {
        $this->assertSame($expected, $this->reportDate($stored, $utcTimestamp));
    }

    /** @return array<string, array{0: string}> */
    public static function legacyTimestampCases(): array
    {
        return [
            '23:30 WIB on 2026-12-01 (16:30Z) stays on 2026-12-01' => ['2026-12-01 16:30:00', '2026-12-01'],
            '05:00 WIB on 2026-12-02 (22:00Z previous day) falls on 2026-12-01' => ['2026-12-01 22:00:00', '2026-12-01'],
            'a UTC evening return must not be pushed into the next day' => ['2026-12-01 20:00:00', '2026-12-01'],
        ];
    }

    #[DataProvider('legacyTimestampCases')]
    public function test_legacy_return_without_stored_evidence_uses_the_utc_calendar_date(string $utcTimestamp, string $expected): void
    {
        $this->assertSame($expected, $this->reportDate(null, $utcTimestamp));
    }

    public function test_legacy_fallback_does_not_depend_on_the_branch_current_timezone(): void
    {
        $jakarta = $this->createStore('Asia/Jakarta', '05:00');
        $makassar = $this->createStore('Asia/Makassar', '05:00');

        $jakartaDate = $this->reportDate(null, '2026-12-01 20:00:00', $jakarta);
        $makassarDate = $this->reportDate(null, '2026-12-01 20:00:00', $makassar);

        $this->assertSame($jakartaDate, $makassarDate, 'A legacy return has no historical timezone, so the branch current setting must not change its report day.');
    }

    public function test_legacy_fallback_stays_consistent_when_the_branch_configuration_changes_after_the_sale(): void
    {
        $storeId = $this->createStore('Asia/Jakarta', '05:00');
        $before = $this->reportDate(null, '2026-12-01 20:00:00', $storeId);

        DB::table('stores')->where('id', $storeId)->update(['timezone' => 'Asia/Makassar', 'business_date_cutoff' => '23:59']);

        $this->assertSame($before, $this->reportDate(null, '2026-12-01 20:00:00', $storeId));
    }

    public function test_handed_over_sale_uses_its_stored_business_date_not_the_order_date(): void
    {
        $this->assertStringContainsString('business_date IS NOT NULL', SalesAndPosMetricProvider::saleBusinessDateSql('o.'));
        $this->assertStringContainsString('recognition_requires_handover = 0', SalesAndPosMetricProvider::saleBusinessDateSql('o.'));
    }

    public function test_indexable_date_range_preserves_snapshot_precedence_and_legacy_eligibility(): void
    {
        $target = '2026-12-02';
        $cases = [
            [$target, '2026-12-01', 'pending', 1, true],
            ['2026-12-01', $target, 'paid', 0, false],
            [null, $target, 'completed', 0, true],
            [null, $target, 'paid', 1, false],
            [null, $target, 'pending', 0, false],
            [$target, $target, 'void', 0, false],
        ];

        foreach ($cases as [$snapshot, $orderDate, $status, $handoverRequired, $expected]) {
            $orders = DB::query()->fromRaw(
                '(SELECT DATE(?) AS business_date, DATE(?) AS order_date, ? AS order_status, ? AS recognition_requires_handover) AS evidence',
                [$snapshot, $orderDate, $status, $handoverRequired],
            );
            $projection = (clone $orders)->whereBetween(DB::raw(SalesAndPosMetricProvider::saleBusinessDateSql()), [$target, $target])->exists();
            $indexed = $orders->whereRaw(SalesAndPosMetricProvider::saleBusinessDateRangeSql(), array_fill(0, 4, $target))->exists();

            self::assertSame($expected, $projection);
            self::assertSame($expected, $indexed);
        }
    }

    public function test_legacy_return_day_does_not_follow_database_session_timezone(): void
    {
        $original = (string) DB::scalar('SELECT @@session.time_zone');
        $sql = SalesAndPosMetricProvider::returnBusinessDateSql('event.');
        DB::statement('CREATE TEMPORARY TABLE legacy_return_clock (received_business_date DATE NULL, completed_at TIMESTAMP NULL, created_at TIMESTAMP NULL)');

        try {
            DB::statement("SET SESSION time_zone = '+00:00'");
            DB::table('legacy_return_clock')->insert([
                'completed_at' => '2026-12-01 17:30:00',
                'created_at' => '2026-11-30 17:30:00',
            ]);
            $this->assertSame('2026-12-01', DB::scalar("SELECT {$sql} FROM legacy_return_clock event"));

            foreach (['+07:00', '+08:00'] as $timezone) {
                DB::statement('SET SESSION time_zone = ?', [$timezone]);
                $this->assertSame('2026-12-02', DB::scalar('SELECT DATE(completed_at) FROM legacy_return_clock'));
                $this->assertSame('2026-12-01', DB::scalar("SELECT {$sql} FROM legacy_return_clock event"));
            }
            DB::table('legacy_return_clock')->update(['completed_at' => null]);
            $this->assertSame('2026-11-30', DB::scalar("SELECT {$sql} FROM legacy_return_clock event"));
        } finally {
            DB::statement('SET SESSION time_zone = ?', [$original]);
            DB::statement('DROP TEMPORARY TABLE legacy_return_clock');
        }
    }

    private function reportDate(?string $storedBusinessDate, string $utcTimestamp, ?int $storeId = null): string
    {
        if ($storeId !== null) {
            // Recording the branch is what a stored snapshot would carry; the fallback ignores it.
            DB::table('stores')->where('id', $storeId)->value('timezone');
        }

        $sql = SalesAndPosMetricProvider::returnBusinessDateSql('r.');

        return (string) DB::selectOne(
            "SELECT {$sql} AS d FROM (SELECT ? AS received_business_date, CAST(? AS DATETIME) AS completed_at, CAST(? AS DATETIME) AS created_at) r",
            [$storedBusinessDate, $utcTimestamp, $utcTimestamp],
        )->d;
    }

    private function createStore(string $timezone, string $cutoff): int
    {
        return (int) DB::table('stores')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Legacy Store '.uniqid(),
            'timezone' => $timezone,
            'business_date_cutoff' => $cutoff,
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
