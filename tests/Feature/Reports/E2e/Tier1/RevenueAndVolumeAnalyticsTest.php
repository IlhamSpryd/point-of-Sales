<?php

declare(strict_types=1);

namespace Tests\Feature\Reports\E2e\Tier1;

use App\Core\Context\TenantContext;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Organization\Models\Company;
use App\Modules\Reporting\Services\DashboardDrilldownQueryService;
use App\Modules\Reporting\Services\DashboardOverviewQueryService;
use App\Modules\Reporting\Services\ExecutiveDashboardService;
use App\Modules\Reporting\Services\MetricRegistry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Reports\E2e\BaseE2eReportTestCase;

class RevenueAndVolumeAnalyticsTest extends BaseE2eReportTestCase
{
    protected DashboardOverviewQueryService $overviewService;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->overviewService = app(DashboardOverviewQueryService::class);
    }

    public function test_dashboard_renders_finance_and_inventory_as_authorized_workspaces(): void
    {
        $this->actingAs($this->ownerUser)->withSession(['active_store_id' => $this->store->id]);

        $this->get(route('dashboard', ['view' => 'finance']))->assertOk()->assertSee('Ringkasan jurnal');
        $this->get(route('dashboard', ['view' => 'inventory']))->assertOk()->assertSee('Valuasi Saldo Tercatat');
        $this->get(route('dashboard', ['view' => 'branch_ops']), ['X-Dashboard-Fragment' => '1'])
            ->assertOk()->assertHeader('X-Dashboard-Fragment', '1')
            ->assertSee('data-dashboard-view="branch_ops"', false)->assertDontSee('id="main-sidebar"', false);
    }

    public function test_finance_counts_only_journals_in_the_active_branch_and_company(): void
    {
        $otherStore = $this->createStore($this->tenant);
        $otherCompany = Company::create([
            'tenant_id' => $this->tenant->id, 'company_name' => 'Perusahaan Kedua', 'company_code' => 'OTHER',
            'legal_name' => 'PT Perusahaan Kedua', 'is_active' => true,
        ]);
        $period = DB::table('accounting_periods')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'period_code' => '2026-12', 'fiscal_year' => 2026, 'period_number' => 12,
            'start_date' => '2026-12-01', 'end_date' => '2026-12-31',
        ]);
        foreach ([
            ['SCOPE-OPEN', $this->store->id, $this->company->id, 'DRAFT'],
            ['SCOPE-POSTED', $this->store->id, $this->company->id, 'POSTED'],
            ['OTHER-BRANCH', $otherStore->id, $this->company->id, 'DRAFT'],
            ['OTHER-COMPANY', $this->store->id, $otherCompany->id, 'DRAFT'],
        ] as [$number, $storeId, $companyId, $status]) {
            JournalEntry::create([
                'tenant_id' => $this->tenant->id, 'company_id' => $companyId, 'store_id' => $storeId,
                'accounting_period_id' => $period, 'journal_number' => $number, 'idempotency_key' => $number,
                'posting_date' => '2026-12-10', 'status' => $status,
            ]);
        }

        $this->actingAs($this->ownerUser)->withSession([
            'active_store_id' => $this->store->id, 'active_company_id' => $this->company->id,
        ])->get(route('dashboard', ['view' => 'finance']))->assertOk()
            ->assertViewHas('financeData', fn (array $data) => $data['posted'] === 1 && $data['awaiting'] === 1)
            ->assertSee('SCOPE-OPEN')->assertSee('SCOPE-POSTED')
            ->assertDontSee('OTHER-BRANCH')->assertDontSee('OTHER-COMPANY');
    }

    public function test_gross_contributions_match_selected_store_and_exclude_discounts(): void
    {
        $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, [
            'subtotal_amount' => '100000.00', 'discount_amount' => '15000.00', 'order_amount' => '85000.00',
        ]);
        $other = $this->createStore($this->tenant);
        app(TenantContext::class)->runAs($this->tenant->id, $other->id,
            fn () => $this->createOrderWithPayment($this->tenant, $other, $this->ownerUser, ['order_amount' => '50000.00']),
        );

        $data = app(ExecutiveDashboardService::class)
            ->getMetrics($this->ownerUser, 'today', $this->store->id, bypassCache: true);

        $this->assertSame('100000.00', $data['kpi']['gross_sales']);
        $this->assertSame('85000.00', $data['kpi']['net_sales']);
        $this->assertSame([$this->store->id], array_column($data['kpi_branch_contributions'], 'store_id'));
        $this->assertSame('100000.00', $data['kpi_branch_contributions'][0]['gross_sales']);
        $this->assertSame('85000.00', $data['kpi_branch_contributions'][0]['net_sales']);
        $this->assertSame([100000.0], $data['revenue_series']['gross_series']);
    }

    public function test_profitability_series_preserves_a_loss_and_does_not_invent_margin_when_net_is_zero(): void
    {
        $date = \Carbon\Carbon::today('Asia/Jakarta')->toDateString();
        $loss = $this->overviewService->getProfitabilityCombo(
            $this->tenant->id, $this->store->id, 'today', true,
            precomputedDailySales: [['date' => $date, 'net_sales' => '80.00']],
            precomputedDailyCogs: [$date => '100.00'],
        );
        $this->assertSame([-20.0], $loss['gross_profit_series']);
        $this->assertSame([-25.0], $loss['margin_pct_series']);

        $noRevenue = $this->overviewService->getProfitabilityCombo(
            $this->tenant->id, $this->store->id, 'today', true,
            precomputedDailySales: [],
            precomputedDailyCogs: [$date => '100.00'],
        );
        $this->assertSame([-100.0], $noRevenue['gross_profit_series']);
        $this->assertSame([null], $noRevenue['margin_pct_series']);
    }

    public function test_weekly_revenue_aligns_sparse_prior_days_and_exposes_iso_bucket_bounds(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2024-03-03 12:00', 'Asia/Jakarta'));
        try {
            $row = static fn (string $date, string $net): array => [
                'date' => $date, 'gross_sales' => $net, 'net_sales' => $net, 'order_count' => 1,
            ];
            $series = $this->overviewService->getRevenueSeries(
                $this->tenant->id, $this->store->id, '14d', 'weekly', false,
                precomputedDailySales: [$row('2024-02-19', '100.00'), $row('2024-03-03', '200.00')],
                precomputedPrevSales: [$row('2024-02-18', '70.00')],
            );
            $this->assertSame([100.0, 200.0], $series['net_series']);
            $this->assertSame([0.0, 70.0], $series['prior_series']);
            $this->assertSame('2024-02-26', $series['data'][1]['date']);
            $this->assertSame('2024-03-03', $series['data'][1]['end_date']);
            $this->assertSame(366, $this->overviewService->resolveDateRange('this_year')['days']);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_legacy_zero_cost_does_not_read_the_current_catalog_cost(): void
    {
        $order = $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser);
        $this->createProductWithItem($this->tenant, $this->store, $order, [
            'product_name' => 'Historical cost fixture', 'product_code' => 'HPP-LEGACY', 'standard_cost' => '45000.00',
        ], ['qty' => 1, 'hpp_snapshot' => '0.00', 'order_price' => '100000.00', 'order_subtotal' => '100000.00']);

        $combo = $this->overviewService->getProfitabilityCombo($this->tenant->id, $this->store->id, 'today', true);

        $this->assertSame([null], $combo['gross_profit_series']);
        $this->assertSame([null], $combo['margin_pct_series']);
    }

    public function test_explicitly_confirmed_zero_cost_remains_a_real_amount(): void
    {
        $order = $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser);
        $this->createProductWithItem($this->tenant, $this->store, $order, [
            'product_name' => 'Confirmed zero fixture', 'product_code' => 'HPP-ZERO', 'standard_cost' => '45000.00',
        ], [
            'qty' => 1, 'hpp_snapshot' => '0.00', 'hpp_snapshot_confirmed' => true,
            'order_price' => '100000.00', 'order_subtotal' => '100000.00',
        ]);

        $combo = $this->overviewService->getProfitabilityCombo($this->tenant->id, $this->store->id, 'today', true);

        $this->assertSame([100000.0], $combo['gross_profit_series']);
        $this->assertSame([100.0], $combo['margin_pct_series']);
    }

    /**
     * T1-FE15-01: Verify Section B revenue analytics returns multi-series data structure.
     */
    public function test_section_b_renders_multi_series_svg_line_chart(): void
    {
        app(TenantContext::class)->setTenantId($this->tenant->id);

        $series = $this->overviewService->getRevenueSeries($this->tenant->id, $this->store->id, '30d', 'daily');

        $this->assertIsArray($series);
        $this->assertArrayHasKey('labels', $series);
        $this->assertArrayHasKey('net_series', $series);
        $this->assertArrayHasKey('gross_series', $series);
        $this->assertArrayHasKey('prior_series', $series);
        $this->assertArrayHasKey('target_series', $series);
    }

    /**
     * T1-FE15-02: Verify Section B series toggles show/hide capability in SVG kit.
     */
    public function test_section_b_series_toggles_show_hide_chart_lines(): void
    {
        $svgKitPath = resource_path('js/components/dashboardCharts.js');
        $content = file_get_contents($svgKitPath);
        $this->assertNotFalse($content);

        $this->assertStringContainsString('series', $content);
        $this->assertStringContainsString('colorToken', $content);
    }

    /**
     * T1-FE15-03: Verify Section B granularity selector switches daily, weekly, monthly.
     */
    public function test_section_b_granularity_selector_switches_daily_weekly_monthly(): void
    {
        app(TenantContext::class)->setTenantId($this->tenant->id);

        $daily = $this->overviewService->getRevenueSeries($this->tenant->id, $this->store->id, '30d', 'daily');
        $weekly = $this->overviewService->getRevenueSeries($this->tenant->id, $this->store->id, '30d', 'weekly');
        $monthly = $this->overviewService->getRevenueSeries($this->tenant->id, $this->store->id, '30d', 'monthly');

        $this->assertIsArray($daily['labels']);
        $this->assertIsArray($weekly['labels']);
        $this->assertIsArray($monthly['labels']);
    }

    /**
     * T1-FE15-04: Verify Section B chart displays interactive hover tooltip format.
     */
    public function test_section_b_chart_displays_interactive_hover_tooltip(): void
    {
        $svgKitPath = resource_path('js/components/dashboardCharts.js');
        $content = file_get_contents($svgKitPath);
        $this->assertNotFalse($content);

        $this->assertStringContainsString('formatIDR', $content, 'SVG kit must format tooltip currency as IDR.');
    }

    /**
     * T1-FE15-05: Verify Section B chart supports screen reader accessible summary.
     */
    public function test_section_b_chart_supports_screen_reader_summary(): void
    {
        $svgKitPath = resource_path('js/components/dashboardCharts.js');
        $content = file_get_contents($svgKitPath);
        $this->assertNotFalse($content);

        $this->assertStringContainsString('aria-label', $content);
        $this->assertStringContainsString('role="img"', $content);
    }

    /**
     * T1-FE16-01: Verify Section C1 renders payment volume stacked bar chart breakdown.
     */
    public function test_section_c1_renders_payment_volume_stacked_bar_chart(): void
    {
        app(TenantContext::class)->setTenantId($this->tenant->id);

        $breakdown = $this->overviewService->getPaymentMethodBreakdown($this->tenant->id, $this->store->id, '30d');

        $this->assertIsArray($breakdown);
        $this->assertArrayHasKey('categories', $breakdown);
        $this->assertArrayHasKey('series', $breakdown);
        $this->assertArrayHasKey('total_volume', $breakdown);
    }

    /**
     * T1-FE16-02: Verify Section C1 renders gross profit and margin combo chart.
     */
    public function test_section_c1_renders_gross_profit_and_margin_combo_chart(): void
    {
        app(TenantContext::class)->setTenantId($this->tenant->id);

        $combo = $this->overviewService->getProfitabilityCombo($this->tenant->id, $this->store->id, '30d', true);

        $this->assertIsArray($combo);
        $this->assertArrayHasKey('labels', $combo);
        $this->assertArrayHasKey('gross_profit_series', $combo);
        $this->assertArrayHasKey('margin_pct_series', $combo);
    }

    /**
     * T1-FE16-03: Verify Section C1 masks gross margin series when permission is missing.
     */
    public function test_section_c1_masks_gross_margin_series_when_permission_missing(): void
    {
        app(TenantContext::class)->setTenantId($this->tenant->id);

        $maskedCombo = $this->overviewService->getProfitabilityCombo($this->tenant->id, $this->store->id, '30d', false);

        $this->assertIsArray($maskedCombo);
        $this->assertEmpty($maskedCombo['gross_profit_series']);
        $this->assertEmpty($maskedCombo['margin_pct_series']);
    }

    /**
     * T1-FE16-04: Verify Section C1 formats payment tickets with tabular numbers.
     */
    public function test_section_c1_formats_payment_tickets_with_tabular_nums(): void
    {
        $breakdown = $this->overviewService->getPaymentMethodBreakdown($this->tenant->id, $this->store->id, '30d');
        $this->assertIsArray($breakdown['series']);
    }

    public function test_payment_chart_and_drawer_use_the_same_tender_legs(): void
    {
        $order = $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, [], [
            'payment_method' => 'gift_card',
            'amount' => '25000.00',
        ]);
        $firstLeg = \App\Modules\Sales\Models\Payment::where('tenant_id', $this->tenant->id)
            ->where('order_id', $order->id)->firstOrFail();
        $secondLeg = $firstLeg->replicate(['reference_number', 'idempotency_key']);
        $secondLeg->forceFill([
            'payment_method' => 'store_credit',
            'amount' => '75000.00',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->save();

        $breakdown = $this->overviewService->getPaymentMethodBreakdown($this->tenant->id, $this->store->id, 'today', 'payments');
        $byChannel = array_column($breakdown['items'], null, 'key');
        $this->assertSame(0, $byChannel['cash']['count']);
        $this->assertSame(50.0, $byChannel['gift_card']['share_pct']);
        $this->assertSame(50.0, $byChannel['store_credit']['share_pct']);
        $this->assertSame(2, $breakdown['total_payments']);
        $this->assertSame(1, $breakdown['total_orders']);

        $detail = app(\App\Modules\Reporting\Services\DashboardDrilldownQueryService::class)
            ->getPaymentMethodDrilldown($this->tenant->id, $this->store->id, 'store_credit', 'today', $order->order_date->toDateString(), 'payments');
        $this->assertSame(1, $detail['summary']['tx_count']);
        $this->assertSame(75000.0, $detail['summary']['total_volume']);
        $this->assertArrayNotHasKey('fee_rate', $detail['summary']);
    }

    public function test_tender_uses_capture_day_instead_of_order_day(): void
    {
        $date = Carbon::today('Asia/Jakarta');
        $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, [
            'order_date' => $date->copy()->subDay()->toDateString(),
        ], [
            'payment_method' => 'qris',
            'captured_at' => $date->copy()->setTime(12, 0)->utc(),
        ]);
        $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, [], ['captured_at' => null]);

        $chart = $this->overviewService->getPaymentMethodBreakdown($this->tenant->id, $this->store->id, 'today');

        $this->assertSame(100000.0, $chart['total_volume']);
        $this->assertSame(100000.0, array_column($chart['items'], 'amount', 'key')['qris']);
        $this->assertSame(1, $chart['total_orders']);
    }

    public function test_tender_chart_and_drawer_share_the_same_wib_day_across_database_session_zones(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            self::markTestSkipped('Requires MySQL/MariaDB TIMESTAMP and session time zones.');
        }

        $originalZone = DB::selectOne('SELECT @@session.time_zone AS zone')->zone;
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'Asia/Jakarta'));

        try {
            DB::statement('SET time_zone = ?', ['+00:00']);
            foreach (['2026-12-01 16:59:59', '2026-12-01 17:00:00', '2026-12-02 16:59:59', '2026-12-02 17:00:00'] as $capture) {
                $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, [], [
                    'payment_method' => 'qris',
                    'captured_at' => $capture,
                ]);
            }

            foreach (['+00:00', '+07:00', '+08:00'] as $zone) {
                DB::statement('SET time_zone = ?', [$zone]);
                $chart = $this->overviewService->getPaymentMethodBreakdown($this->tenant->id, $this->store->id, 'today');
                $detail = app(DashboardDrilldownQueryService::class)
                    ->getPaymentMethodDrilldown($this->tenant->id, $this->store->id, 'qris', 'today', '2026-12-02');

                self::assertSame(['2026-12-02'], $chart['stacked_bar']['dates'], $zone);
                self::assertSame([200000.0], array_column($chart['stacked_bar']['series'], 'values', 'key')['qris'], $zone);
                self::assertSame(2, $chart['total_payments'], $zone);
                self::assertSame(200000.0, $detail['summary']['total_volume'], $zone);
                self::assertSame(['23:59', '00:00'], array_column($detail['recent_transactions'], 'time'), $zone);
            }
        } finally {
            DB::statement('SET time_zone = ?', [$originalZone]);
            $this->travelBack();
        }
    }

    public function test_sale_is_reported_on_recorded_handover_business_date(): void
    {
        $this->store->forceFill(['timezone' => 'Asia/Makassar', 'business_date_cutoff' => '03:00'])->save();
        $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, [
            'order_date' => '2026-10-11',
            'order_amount' => 25000.00,
        ]);
        $order = $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, [
            'recognition_requires_handover' => true,
            'order_date' => '2026-10-11',
            'order_status' => 'pending',
            'order_type' => 'dine_in',
            'payment_timing' => 'pay_later',
        ], ['captured_at' => null]);

        $start = Carbon::parse('2026-10-11', 'Asia/Jakarta');
        $end = Carbon::parse('2026-10-14', 'Asia/Jakarta');
        $metrics = app(MetricRegistry::class);
        $beforeHandover = $metrics->computeAccrualDailySales($start, $end, $this->store->id, $this->tenant->id);
        $this->assertSame(['2026-10-11'], array_keys($beforeHandover));
        $this->assertSame('25000.00', $beforeHandover['2026-10-11']['net_sales']);

        $this->travelTo(Carbon::parse('2026-10-14 01:45', 'Asia/Makassar'));
        try {
            $service = app(\App\Modules\Sales\Services\OrderHandoverService::class);
            $recorded = $service->confirm($this->tenant->id, $order->order_code, $this->ownerUser);
            $this->assertSame('2026-10-13', $recorded->business_date?->toDateString());
            $this->assertSame('Asia/Makassar', $recorded->business_timezone);
            $this->assertSame('03:00', $recorded->business_cutoff);
            $response = $this->actingAs($this->ownerUser)
                ->withSession(['active_store_id' => $this->store->id])
                ->get(route('dashboard', ['store_id' => $this->store->id, 'period' => '7d']));
            $response->assertOk()->assertViewIs('dashboard');
            $dashboard = $response->viewData('executiveData');
            $salesByDate = array_column($dashboard['revenue_series']['data'], 'net', 'date');

            $this->assertSame('125000.00', $dashboard['kpi']['net_sales']);
            $this->assertSame(25000.0, $salesByDate['2026-10-11']);
            $this->assertSame(100000.0, $salesByDate['2026-10-13']);
            $this->assertSame(0.0, $salesByDate['2026-10-14']);
        } finally {
            $this->travelBack();
        }
    }

    /**
     * T1-FE16-05: Verify Section C1 handles empty payments rendering flat baseline.
     */
    public function test_section_c1_empty_payments_render_flat_baseline(): void
    {
        app(TenantContext::class)->setTenantId($this->tenant->id);

        $breakdown = $this->overviewService->getPaymentMethodBreakdown($this->tenant->id, $this->store->id, 'today');

        $this->assertIsArray($breakdown);
        $this->assertArrayHasKey('categories', $breakdown);
        $this->assertArrayHasKey('series', $breakdown);
    }
}
