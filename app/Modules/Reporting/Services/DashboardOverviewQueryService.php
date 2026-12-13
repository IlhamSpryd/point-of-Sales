<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Core\Context\TenantContext;
use App\Modules\Reporting\Services\Providers\SalesAndPosMetricProvider;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DashboardOverviewQueryService
 *
 * Layanan kueri ringkasan finansial & analitik dasbor eksekutif (< 500 lines).
 * Mencakup Section A (KPI Grid & Sparklines), Section B (Revenue Series),
 * Section C1 (Payment Breakdown & Combo), Section C2 (Waterfall & Sales Mix).
 */
class DashboardOverviewQueryService
{
    public function __construct(
        protected TenantContext $tenantContext,
        protected MetricRegistry $metricRegistry,
    ) {}

    /**
     * Section A: 12-col Asymmetric KPI Grid with previous period deltas & 7-day sparklines.
     *
     * @return array<string, mixed>
     */
    public function getKpis(
        int $tenantId,
        int|array|null $storeId,
        string $period = '30d',
        bool $hasMarginPermission = true,
        ?int $companyId = null,
        ?array $precomputedDailySales = null,
        ?array $precomputedPrevSales = null,
        ?string $precomputedCogs = null,
        bool $includeSparklines = true,
        ?array $precomputedDailyCogs = null,
    ): array {
        $range = $this->resolveDateRange($period);
        $dailySales = $precomputedDailySales ?? $this->metricRegistry->computeAccrualDailySales(
            $range['start'], $range['end'], $storeId, $tenantId, $companyId
        );

        $grossSales = '0.00';
        $totalDiscounts = '0.00';
        $salesReturns = '0.00';
        $netSales = '0.00';
        $totalOrders = 0;

        foreach ($dailySales as $day) {
            $grossSales = bcadd($grossSales, (string) $day['gross_sales'], 2);
            $totalDiscounts = bcadd($totalDiscounts, (string) $day['discounts'], 2);
            $salesReturns = bcadd($salesReturns, (string) $day['returns'], 2);
            $netSales = bcadd($netSales, (string) $day['net_sales'], 2);
            $totalOrders += (int) $day['order_count'];
        }

        $aov = $this->metricRegistry->calculateAverageOrderValue($netSales, $totalOrders);
        $cashCollected = $this->computeCashCollected($tenantId, $range['start'], $range['end'], $storeId, $companyId);

        $cogs = '0.00';
        $grossProfit = '0.00';
        $grossMarginPct = '0.00';
        if ($hasMarginPermission) {
            $cogs = $precomputedCogs ?? HistoricalCogsQuery::sum(
                $precomputedDailyCogs ?? $this->computeDailyCogsMap($tenantId, $range['start'], $range['end'], $storeId, $companyId),
            );
            $grossProfit = $cogs === null ? null : $this->metricRegistry->calculateGrossProfit($netSales, $cogs);
            $grossMarginPct = $grossProfit !== null && bccomp($netSales, '0', 2) > 0
                ? $this->metricRegistry->calculateGrossMarginPct($grossProfit, $netSales) : null;
        }

        $prevRange = $this->resolvePreviousDateRange($range['start'], $range['end']);
        $prevSales = $precomputedPrevSales ?? $this->metricRegistry->computeAccrualDailySales(
            $prevRange['start'], $prevRange['end'], $storeId, $tenantId, $companyId
        );
        $prevNetSales = '0.00';
        $prevOrders = 0;
        foreach ($prevSales as $day) {
            $prevNetSales = bcadd($prevNetSales, (string) $day['net_sales'], 2);
            $prevOrders += (int) $day['order_count'];
        }

        $netDelta = (float) $this->metricRegistry->calculateGrowthPct($netSales, $prevNetSales);
        $ordDelta = (float) ($prevOrders > 0 ? round((($totalOrders - $prevOrders) / $prevOrders) * 100, 1) : ($totalOrders > 0 ? 100.0 : 0.0));

        $result = [
            'gross_revenue' => (float) $grossSales,
            'gross_revenue_formatted' => 'Rp '.number_format((float) $grossSales, 0, ',', '.'),
            'gross_sales' => $grossSales,
            'total_discounts' => $totalDiscounts,
            'discounts_formatted' => 'Rp '.number_format((float) $totalDiscounts, 0, ',', '.'),
            'sales_returns' => $salesReturns,
            'sales_returns_formatted' => 'Rp '.number_format((float) $salesReturns, 0, ',', '.'),
            'net_revenue' => (float) $netSales,
            'net_revenue_formatted' => 'Rp '.number_format((float) $netSales, 0, ',', '.'),
            'net_sales' => $netSales,
            'net_sales_formatted' => 'Rp '.number_format((float) $netSales, 0, ',', '.'),
            'net_sales_delta' => ($netDelta >= 0 ? '+' : '').$netDelta.'%',
            'net_sales_delta_variant' => $netDelta >= 0 ? 'positive' : 'negative',
            'net_revenue_delta_pct' => $netDelta,
            'total_orders' => $totalOrders,
            'transactions' => $totalOrders,
            'orders_delta' => ($ordDelta >= 0 ? '+' : '').$ordDelta.'%',
            'orders_delta_variant' => $ordDelta >= 0 ? 'positive' : 'negative',
            'orders_delta_pct' => $ordDelta,
            'aov' => $aov,
            'aov_formatted' => 'Rp '.number_format((float) $aov, 0, ',', '.'),
            'cash_collected' => $cashCollected,
            'cash_collected_formatted' => 'Rp '.number_format((float) $cashCollected, 0, ',', '.'),
            'active_orders' => $this->computeActiveOrdersCount($tenantId, $storeId, $companyId),
            'sparklines' => $includeSparklines ? $this->computeSparklines($tenantId, $storeId, $hasMarginPermission, $companyId) : [],
        ];

        if ($hasMarginPermission) {
            $result['cogs'] = $cogs;
            $result['cogs_formatted'] = $cogs === null ? '—' : 'Rp '.number_format((float) $cogs, 0, ',', '.');
            $result['gross_profit'] = $grossProfit;
            $result['gross_profit_formatted'] = $grossProfit === null ? '—' : 'Rp '.number_format((float) $grossProfit, 0, ',', '.');
            $result['gross_margin_pct'] = $grossMarginPct;
            $result['gross_margin_formatted'] = $grossMarginPct === null ? '—' : $grossMarginPct.'%';
        }

        return $result;
    }

    /**
     * Section B: Revenue Analytics series (Gross, Net, Prior, Target, Margin).
     *
     * @return array<string, mixed>
     */
    public function getRevenueSeries(
        int $tenantId,
        int|array|null $storeId,
        string $period = '30d',
        string $granularity = 'daily',
        bool $hasMarginPermission = true,
        ?int $companyId = null,
        ?array $precomputedDailySales = null,
        ?array $precomputedPrevSales = null,
        ?array $precomputedDailyCogs = null
    ): array {
        $range = $this->resolveDateRange($period);
        $dailySales = $precomputedDailySales ?? $this->metricRegistry->computeAccrualDailySales(
            $range['start'], $range['end'], $storeId, $tenantId, $companyId
        );
        $prevRange = $this->resolvePreviousDateRange($range['start'], $range['end']);
        $prevSales = $precomputedPrevSales ?? $this->metricRegistry->computeAccrualDailySales(
            $prevRange['start'], $prevRange['end'], $storeId, $tenantId, $companyId
        );
        $cogsMap = $hasMarginPermission
            ? ($precomputedDailyCogs ?? $this->computeDailyCogsMap($tenantId, $range['start'], $range['end'], $storeId, $companyId))
            : [];

        $priorByDate = array_column($prevSales, 'net_sales', 'date');
        $salesByDate = array_column($dailySales, null, 'date');
        $targetsByMonth = $granularity === 'monthly' ? DB::table('store_targets')->where('tenant_id', $tenantId)
            ->whereBetween('target_period', [$range['start']->format('Y-m'), $range['end']->format('Y-m')])
            ->when($storeId !== null, fn ($query) => $query->whereIn('store_id', (array) $storeId))
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->selectRaw('target_period, SUM(target_net_sales) as total')->groupBy('target_period')
            ->pluck('total', 'target_period')->all() : [];
        $priorDay = $prevRange['start']->copy();
        $data = [];
        foreach ($this->calendarBuckets($range['start'], $range['end'], $granularity) as $bucket) {
            $gross = $net = $prior = '0.00';
            $costs = [];
            $orders = 0;
            foreach ($bucket['days'] as $day) {
                $date = $day->toDateString();
                $sales = $salesByDate[$date] ?? [];
                $gross = bcadd($gross, (string) ($sales['gross_sales'] ?? '0'), 2);
                $net = bcadd($net, (string) ($sales['net_sales'] ?? '0'), 2);
                $prior = bcadd($prior, (string) ($priorByDate[$priorDay->toDateString()] ?? '0'), 2);
                if (array_key_exists($date, $cogsMap)) {
                    $costs[] = $cogsMap[$date];
                }
                $orders += (int) ($sales['order_count'] ?? 0);
                $priorDay->addDay();

            }
            $firstDay = $bucket['days'][0];
            $completeMonth = $firstDay->day === 1 && count($bucket['days']) === $firstDay->daysInMonth;
            $target = $completeMonth ? ($targetsByMonth[$firstDay->format('Y-m')] ?? null) : null;

            $point = [
                'date' => $bucket['date'], 'end_date' => $bucket['end_date'], 'label' => $bucket['label'],
                'gross' => (float) $gross, 'net' => (float) $net, 'prev' => (float) $prior,
                'target' => $target === null ? null : (float) $target, 'tx' => $orders,
            ];
            if ($hasMarginPermission) {
                $cogs = HistoricalCogsQuery::sum($costs);
                $profit = $cogs === null ? null : $this->metricRegistry->calculateGrossProfit($net, $cogs);
                $point['profit'] = $profit === null ? null : (float) $profit;
                $point['margin'] = $profit === null ? null : $this->marginForChart($profit, $net);
            }
            $data[] = $point;
        }

        return [
            'labels' => array_column($data, 'label'),
            'data' => $data,
            'gross_series' => array_column($data, 'gross'),
            'net_series' => array_column($data, 'net'),
            'prior_series' => array_column($data, 'prev'),
            'target_series' => array_column($data, 'target'),
            'margin_series' => array_column($data, 'margin'),
        ];
    }

    /**
     * Section C1: Payment Method Breakdown stacked bar series.
     *
     * @return array<string, mixed>
     */
    public function getPaymentMethodBreakdown(int $tenantId, int|array|null $storeId, string $period = '30d', string $metric = 'revenue', ?int $companyId = null): array
    {
        $range = $this->resolveDateRange($period);
        $countMode = in_array($metric, ['payments', 'transactions'], true);
        $captureDay = DashboardTenderQuery::captureDaySql();
        $tender = DashboardTenderQuery::query($tenantId, $storeId, $range['start'], $range['end'], companyId: $companyId);
        $dailyRecords = (clone $tender)
            ->selectRaw("{$captureDay} as capture_date, p.payment_method, COUNT(*) as day_payments, SUM(p.amount) as day_amount")
            ->groupByRaw("{$captureDay}, p.payment_method")->get();
        $categories = DashboardTenderQuery::labels();
        $agg = array_fill_keys(array_keys($categories), ['count' => 0, 'amount' => '0.00']);
        $dailyMap = [];
        $totalAmount = '0.00';
        $totalPayments = 0;

        foreach ($dailyRecords as $dr) {
            $channel = DashboardTenderQuery::channelFor(strtolower((string) $dr->payment_method));
            $amt = (string) $dr->day_amount;
            $payCount = (int) $dr->day_payments;

            $agg[$channel]['count'] += $payCount;
            $agg[$channel]['amount'] = bcadd($agg[$channel]['amount'], $amt, 2);
            $totalAmount = bcadd($totalAmount, $amt, 2);
            $totalPayments += $payCount;

            $dailyMap[$dr->capture_date][$channel] = [
                'amount' => bcadd($dailyMap[$dr->capture_date][$channel]['amount'] ?? '0', $amt, 2),
                'count' => ($dailyMap[$dr->capture_date][$channel]['count'] ?? 0) + $payCount,
            ];
        }

        $items = [];
        $total = $countMode ? $totalPayments : (float) $totalAmount;
        foreach ($categories as $key => $name) {
            $amount = (float) $agg[$key]['amount'];
            $count = $agg[$key]['count'];
            $items[] = [
                'key' => $key, 'method' => $name, 'name' => $name,
                'count' => $count, 'amount' => $amount,
                'amount_formatted' => 'Rp '.number_format($amount, 0, ',', '.'),
                'share_pct' => $total > 0 ? round((($countMode ? $count : $amount) / $total) * 100, 1) : 0.0,
            ];
        }

        $stackedLabels = [];
        $dates = [];
        $points = array_fill_keys(array_keys($categories), []);
        for ($day = $range['start']->copy(); $day->lte($range['end']); $day->addDay()) {
            $date = $day->toDateString();
            $dates[] = $date;
            $stackedLabels[] = $day->format('d M');
            foreach ($categories as $key => $name) {
                $points[$key][] = (float) ($dailyMap[$date][$key][$countMode ? 'count' : 'amount'] ?? 0);
            }
        }

        $series = [];
        foreach ($categories as $key => $name) {
            $series[] = ['key' => $key, 'name' => $name, 'values' => $points[$key], 'data' => $points[$key]];
        }

        return [
            'categories' => array_values($categories),
            'series' => array_column($items, $countMode ? 'count' : 'amount'),
            'items' => $items,
            'total_volume' => (float) $totalAmount,
            'total_volume_formatted' => 'Rp '.number_format((float) $totalAmount, 0, ',', '.'),
            'total_payments' => $totalPayments,
            'total_orders' => $tender->distinct()->count('p.order_id'),
            'total_label' => $countMode ? number_format($totalPayments, 0, ',', '.').' pembayaran' : 'Rp '.number_format((float) $totalAmount, 0, ',', '.'),
            'stacked_bar' => ['labels' => $stackedLabels, 'dates' => $dates, 'series' => $series],
        ];
    }

    /**
     * @return array<array-key, string|null>
     */
    public function computeDailyCogsMap(int $tenantId, Carbon $start, Carbon $end, int|array|null $storeId, ?int $companyId = null): array
    {
        return HistoricalCogsQuery::totals($tenantId, $storeId, $start, $end, $companyId);
    }

    /**
     * Section C1: Profitability & Margin % Dual-Axis Combo Chart Data.
     *
     * @return array<string, mixed>
     */
    public function getProfitabilityCombo(
        int $tenantId,
        int|array|null $storeId,
        string $period = '30d',
        bool $hasMarginPermission = true,
        ?int $companyId = null,
        ?array $precomputedDailySales = null,
        ?array $precomputedDailyCogs = null,
        string $granularity = 'daily',
    ): array {
        if (! $hasMarginPermission) {
            return ['labels' => [], 'gross_profit_series' => [], 'margin_pct_series' => []];
        }

        $range = $this->resolveDateRange($period);
        $dailySales = $precomputedDailySales ?? $this->metricRegistry->computeAccrualDailySales(
            $range['start'], $range['end'], $storeId, $tenantId, $companyId
        );

        $idxMap = [];
        foreach ($dailySales as $day) {
            $idxMap[$day['date']] = $day;
        }

        $cogsMap = $precomputedDailyCogs ?? $this->computeDailyCogsMap($tenantId, $range['start'], $range['end'], $storeId, $companyId);

        $data = [];
        foreach ($this->calendarBuckets($range['start'], $range['end'], $granularity) as $bucket) {
            $net = '0.00';
            $costs = [];
            foreach ($bucket['days'] as $day) {
                $date = $day->toDateString();
                $net = bcadd($net, (string) ($idxMap[$date]['net_sales'] ?? '0'), 2);
                if (array_key_exists($date, $cogsMap)) {
                    $costs[] = $cogsMap[$date];
                }
            }
            $cogs = HistoricalCogsQuery::sum($costs);
            $profit = $cogs === null ? null : $this->metricRegistry->calculateGrossProfit($net, $cogs);
            $data[] = [
                'date' => $bucket['date'], 'end_date' => $bucket['end_date'], 'label' => $bucket['label'],
                'profit' => $profit === null ? null : (float) $profit, 'margin' => $profit === null ? null : $this->marginForChart($profit, $net),
            ];
        }

        $profitSeries = array_column($data, 'profit');
        $marginSeries = array_column($data, 'margin');

        return [
            'labels' => array_column($data, 'label'),
            'data' => $data,
            'gross_profit_series' => $profitSeries,
            'margin_pct_series' => $marginSeries,
            'barSeries' => [
                'name' => 'Gross Profit (IDR)',
                'colorToken' => 'var(--chart-accent)',
                'values' => $profitSeries,
                'data' => $profitSeries,
            ],
            'lineSeries' => [
                'name' => 'Margin %',
                'colorToken' => 'var(--foreground)',
                'values' => $marginSeries,
                'data' => $marginSeries,
            ],
        ];
    }

    /**
     * Section C2: Profitability Waterfall Bridge.
     *
     * @return array<string, mixed>
     */
    public function getRevenueWaterfallBridge(
        int $tenantId,
        int|array|null $storeId,
        string $period = '30d',
        bool $hasMarginPermission = true,
        ?int $companyId = null,
        ?array $precomputedKpis = null
    ): array {
        $k = $precomputedKpis ?? $this->getKpis($tenantId, $storeId, $period, $hasMarginPermission, $companyId, includeSparklines: false);
        $gross = (float) ($k['gross_revenue'] ?? 0.0);
        $disc = (float) ($k['total_discounts'] ?? 0.0);
        $ret = (float) ($k['sales_returns'] ?? 0.0);
        $net = (float) ($k['net_revenue'] ?? 0.0);
        $cogs = isset($k['cogs']) ? (float) $k['cogs'] : null;
        $profit = isset($k['gross_profit']) ? (float) $k['gross_profit'] : null;

        $steps = [
            ['step' => 'gross_sales', 'label' => 'Gross Sales', 'amount' => $gross, 'amount_formatted' => 'Rp '.number_format($gross, 0, ',', '.'), 'type' => 'start'],
            ['step' => 'discounts', 'label' => 'Total Diskon', 'amount' => -1 * abs($disc), 'amount_formatted' => '-Rp '.number_format(abs($disc), 0, ',', '.'), 'type' => 'deduction'],
            ['step' => 'voids_returns', 'label' => 'Retur Penjualan', 'amount' => -$ret, 'amount_formatted' => 'Rp '.number_format(-$ret, 0, ',', '.'), 'type' => 'deduction'],
            ['step' => 'net_sales', 'label' => 'Net Sales', 'amount' => $net, 'amount_formatted' => 'Rp '.number_format($net, 0, ',', '.'), 'type' => 'subtotal'],
        ];

        if ($hasMarginPermission) {
            $steps[] = ['step' => 'cogs', 'label' => 'Beban Pokok (HPP)', 'amount' => $cogs === null ? null : -$cogs, 'amount_formatted' => $cogs === null ? 'Belum tersedia' : 'Rp '.number_format(-$cogs, 0, ',', '.'), 'type' => 'deduction'];
            $steps[] = ['step' => 'gross_profit', 'label' => 'Gross Profit', 'amount' => $profit, 'amount_formatted' => $profit === null ? 'Belum tersedia' : 'Rp '.number_format($profit, 0, ',', '.'), 'type' => 'final'];
        }

        return ['steps' => $steps, 'has_margin_permission' => $hasMarginPermission];
    }

    /**
     * Section C2: Sales Mix Ranked Bars.
     *
     * @return array<string, mixed>
     */
    public function getSalesMix(int $tenantId, int|array|null $storeId, string $period = '30d', int $limit = 5, ?array $precomputedPaymentMethods = null, ?int $companyId = null): array
    {
        $range = $this->resolveDateRange($period);
        $saleDate = SalesAndPosMetricProvider::saleBusinessDateSql('o.');
        $catQ = DB::table('order_items as oi')
            ->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id'))
            ->leftJoin('products as p', fn ($j) => $j->on('oi.product_id', '=', 'p.id')->on('oi.tenant_id', '=', 'p.tenant_id'))
            ->leftJoin('categories as c', fn ($j) => $j->on('p.category_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->where('o.tenant_id', $tenantId)
            ->whereBetween(DB::raw($saleDate), [$range['start']->toDateString(), $range['end']->toDateString()]);

        if ($storeId !== null) {
            $catQ->whereIn('o.store_id', (array) $storeId);
        }

        $rawCats = $catQ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))->select(
            'c.id',
            DB::raw("COALESCE(c.category_name, 'Uncategorized') as category_name"),
            DB::raw('COALESCE(SUM(oi.order_subtotal - COALESCE(oi.item_discount_amount, 0) - COALESCE(oi.allocated_order_discount_amount, 0)), 0) as revenue'),
            DB::raw('SUM(oi.qty) as units_sold')
        )->groupBy('c.id', 'c.category_name')->orderByDesc('revenue')->orderBy('c.id')->get();

        $totalCatRev = (float) $rawCats->sum('revenue');
        $visibleCategories = $rawCats->take($limit);
        if ($rawCats->count() > $limit) {
            $remaining = $rawCats->slice($limit);
            $visibleCategories->push((object) [
                'category_name' => 'Other categories',
                'revenue' => $remaining->sum('revenue'),
                'units_sold' => $remaining->sum('units_sold'),
            ]);
        }
        $byCategory = [];
        foreach ($visibleCategories as $rc) {
            $rev = (float) $rc->revenue;
            $byCategory[] = [
                'name' => $rc->category_name, 'revenue' => $rev,
                'revenue_formatted' => 'Rp '.number_format($rev, 0, ',', '.'),
                'units_sold' => (int) $rc->units_sold,
                'share_pct' => $totalCatRev > 0 ? round(($rev / $totalCatRev) * 100, 1) : 0.0,
            ];
        }

        $paymentData = $precomputedPaymentMethods ?? $this->getPaymentMethodBreakdown($tenantId, $storeId, $period, companyId: $companyId);

        return ['by_category' => $byCategory, 'by_payment_method' => $paymentData['items'] ?? []];
    }

    protected function computeCashCollected(int $tenantId, Carbon $start, Carbon $end, int|array|null $storeId, ?int $companyId = null): string
    {
        $amount = DashboardTenderQuery::query($tenantId, $storeId, $start, $end, 'cash', $companyId)->sum('p.amount');

        return $this->metricRegistry->toNumericString($amount, 2);
    }

    /**
     * @return array<string, array<int, float>>
     */
    protected function computeSparklines(int $tenantId, int|array|null $storeId, bool $hasMarginPermission, ?int $companyId): array
    {
        $now = Carbon::now('Asia/Jakarta');
        $sparkStart = $now->copy()->subDays(6)->startOfDay();
        $sparkEnd = $now->copy()->endOfDay();

        $daily7 = $this->metricRegistry->computeAccrualDailySales(
            $sparkStart, $sparkEnd, $storeId, $tenantId, $companyId
        );

        $idxMap = [];
        foreach ($daily7 as $d) {
            $idxMap[$d['date']] = $d;
        }

        $cogsMap7 = $hasMarginPermission
            ? $this->computeDailyCogsMap($tenantId, $sparkStart, $sparkEnd, $storeId, $companyId)
            : [];

        $captureDay = DashboardTenderQuery::captureDaySql();
        $cashByDate = DashboardTenderQuery::query($tenantId, $storeId, $sparkStart, $sparkEnd, 'cash', $companyId)
            ->selectRaw("{$captureDay} as pay_date, SUM(p.amount) as total_cash")
            ->groupByRaw($captureDay)
            ->pluck('total_cash', 'pay_date')
            ->all();

        $gross = [];
        $net = [];
        $orders = [];
        $aov = [];
        $margin = [];
        $cash = [];

        for ($i = 6; $i >= 0; $i--) {
            $dt = $now->copy()->subDays($i)->format('Y-m-d');
            $d = $idxMap[$dt] ?? null;
            $n = $d ? (float) $d['net_sales'] : 0.0;
            $cnt = $d ? (int) $d['order_count'] : 0;
            $dayCogs = array_key_exists($dt, $cogsMap7) ? $cogsMap7[$dt] : '0.00';
            $gross[] = $d ? (float) $d['gross_sales'] : 0.0;
            $net[] = $n;
            $orders[] = (float) $cnt;
            $aov[] = $cnt > 0 ? round($n / $cnt, 2) : 0.0;
            $margin[] = $hasMarginPermission && $n > 0 && $dayCogs !== null
                ? (float) $this->metricRegistry->calculateGrossMarginPct(
                    $this->metricRegistry->calculateGrossProfit($n, $dayCogs), $n,
                ) : null;
            $cash[] = (float) ($cashByDate[$dt] ?? 0.0);
        }

        return [
            'gross_revenue' => $gross, 'net_revenue' => $net, 'orders' => $orders,
            'aov' => $aov, 'margin_pct' => $margin, 'cash_collected' => $cash,
        ];
    }

    protected function computeActiveOrdersCount(int $tenantId, int|array|null $storeId, ?int $companyId = null): int
    {
        $q = DB::table('orders')->where('tenant_id', $tenantId)->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->whereIn('order_status', ['pending', 'processing', 'in_progress', 'ready']);
        if ($storeId !== null) {
            $q->whereIn('store_id', (array) $storeId);
        }

        return (int) $q->count();
    }

    /**
     * @return array{start: Carbon, end: Carbon, days: int}
     */
    public function resolveDateRange(string $period): array
    {
        $now = Carbon::now('Asia/Jakarta');
        $previousMonth = $now->copy()->startOfMonth()->subMonth();

        return match ($period) {
            'today' => ['start' => $now->copy()->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 1],
            '7d' => ['start' => $now->copy()->subDays(6)->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 7],
            '14d' => ['start' => $now->copy()->subDays(13)->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 14],
            '30d' => ['start' => $now->copy()->subDays(29)->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 30],
            'this_month' => ['start' => $now->copy()->startOfMonth(), 'end' => $now->copy()->endOfMonth(), 'days' => $now->daysInMonth],
            'last_month' => ['start' => $previousMonth, 'end' => $previousMonth->copy()->endOfMonth(), 'days' => $previousMonth->daysInMonth],
            'this_year' => ['start' => $now->copy()->startOfYear(), 'end' => $now->copy()->endOfYear(), 'days' => $now->isLeapYear() ? 366 : 365],
            default => ['start' => $now->copy()->subDays(29)->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 30],
        };
    }

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    public function resolvePreviousDateRange(Carbon $start, Carbon $end): array
    {
        $days = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;

        return ['start' => $start->copy()->startOfDay()->subDays($days), 'end' => $start->copy()->subDay()->endOfDay()];
    }

    /** @return array{string, string} SQL expressions for WIB weekday (Monday = 0) and hour. */
    public function orderWeekdayAndHourSql(): array
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => [
                "((CAST(strftime('%w', datetime(o.created_at, '+7 hours')) AS INTEGER) + 6) % 7)",
                "CAST(strftime('%H', datetime(o.created_at, '+7 hours')) AS INTEGER)",
            ],
            'pgsql' => [
                "(EXTRACT(ISODOW FROM o.created_at + INTERVAL '7 hours') - 1)",
                "EXTRACT(HOUR FROM o.created_at + INTERVAL '7 hours')",
            ],
            default => [
                "WEEKDAY(CONVERT_TZ(o.created_at, '+00:00', '+07:00'))",
                "HOUR(CONVERT_TZ(o.created_at, '+00:00', '+07:00'))",
            ],
        };
    }

    /** @return list<array{date: string, end_date: string, label: string, days: list<Carbon>}> */
    private function calendarBuckets(Carbon $start, Carbon $end, string $granularity): array
    {
        $buckets = [];
        for ($day = $start->copy()->startOfDay(); $day->lte($end); $day->addDay()) {
            $key = match ($granularity) {
                'weekly' => $day->format('o-\WW'),
                'monthly' => $day->format('Y-m'),
                default => $day->toDateString(),
            };
            $buckets[$key] ??= [
                'date' => $day->toDateString(),
                'end_date' => $day->toDateString(),
                'label' => match ($granularity) {
                    'weekly' => $key,
                    'monthly' => $day->format('M Y'),
                    default => $day->format('d M'),
                },
                'days' => [],
            ];
            $buckets[$key]['end_date'] = $day->toDateString();
            $buckets[$key]['days'][] = $day->copy();
        }

        return array_values($buckets);
    }

    private function marginForChart(string $profit, string $net): ?float
    {
        return bccomp($net, '0.00', 2) > 0 ? (float) $this->metricRegistry->calculateGrossMarginPct($profit, $net) : null;
    }
}
