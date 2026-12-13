<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Core\Context\TenantContext;
use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Enums\OutboxStatusEnum;
use App\Modules\Finance\Models\FinancialEventOutbox;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Organization\Models\User;
use App\Platform\Authorization\AbilityEvaluator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ExecutiveDashboardService
 *
 * Koordinator / Fasade Dasbor Eksekutif (< 500 lines).
 * Mengorkestrasi:
 * 1. Otorisasi multi-tenant fail-closed & branch scoping.
 * 2. Partisi cache per tenant, company, cabang, scope histori dan inventori, izin, dan periode.
 * 3. Plan vs Actual Attainment Engine (KPI-PLN-01 via store_targets).
 * 4. Perbandingan nominal penjualan POS dan GL pada periode yang sama.
 * 5. Delegasi kueri ke DashboardOverviewQueryService & DashboardOperationsQueryService.
 */
class ExecutiveDashboardService
{
    public function __construct(
        protected TenantContext $tenantContext,
        protected MetricRegistry $metricRegistry,
        protected ReportingAccess $reportingAccess,
        protected AbilityEvaluator $abilityEvaluator,
        protected DashboardOverviewQueryService $overviewService,
        protected DashboardOperationsQueryService $operationsService,
        protected PosGlPostingCoverage $postingCoverage,
    ) {}

    public function overview(): DashboardOverviewQueryService
    {
        return $this->overviewService;
    }

    public function operations(): DashboardOperationsQueryService
    {
        return $this->operationsService;
    }

    /**
     * Mengambil metrik eksekutif lengkap dengan partisi cache.
     *
     * @return array<string, mixed>
     */
    public function getMetrics(
        User $user,
        string $period = '30d',
        ?int $storeId = null,
        ?int $companyId = null,
        bool $bypassCache = false
    ): array {
        $tenantId = $this->tenantContext->requireTenantId();

        $rankingStoreIds = $this->reportingAccess->storeIds($user, $tenantId);
        abort_if($rankingStoreIds === [], 403);
        abort_if($storeId !== null && ! in_array($storeId, $rankingStoreIds, true), 403);
        if ($storeId === null && ! $user->canViewConsolidatedStores()) {
            $activeStoreId = $this->tenantContext->getStoreId();
            $storeId = in_array($activeStoreId, $rankingStoreIds, true) ? $activeStoreId : $rankingStoreIds[0];
        }
        if ($companyId !== null) {
            $rankingStoreIds = $this->reportingAccess->companyStoreIds($tenantId, $companyId, $rankingStoreIds);
            abort_if($storeId !== null && ! in_array($storeId, $rankingStoreIds, true), 403);
        }
        $storeScopeId = $storeId ?? ($companyId !== null ? $rankingStoreIds : null);
        $inventoryStoreIds = $storeId === null ? $rankingStoreIds : [$storeId];
        if ($companyId !== null) {
            $inventoryStoreIds = $this->reportingAccess->companyStoreIds($tenantId, $companyId, $inventoryStoreIds, includeHistory: false);
        }
        $inventoryStoreIds = array_values(array_unique($inventoryStoreIds));
        sort($inventoryStoreIds, SORT_NUMERIC);

        $hasMarginPermission = $this->abilityEvaluator->can($user, 'dashboard.metric.profit_margin', ['tenant_id' => $tenantId]);
        $canViewLedger = $this->abilityEvaluator->can($user, 'dashboard.metric.finance_gl', ['tenant_id' => $tenantId]);
        $canViewCustomer = $this->abilityEvaluator->can($user, 'customers.view', ['tenant_id' => $tenantId]);

        $cacheScope = hash('sha256', json_encode([
            'version' => Cache::get("pos:dash_ver:{$tenantId}", 'initial'),
            'company' => $companyId,
            'store' => $storeId,
            'ranking_stores' => $rankingStoreIds,
            'inventory_stores' => $inventoryStoreIds,
            'role' => (int) ($user->role_id ?? 0),
            'margin' => $hasMarginPermission,
            'revenue' => $user->hasPermission('dashboard.metric.revenue'),
            'gl' => $canViewLedger,
            'customers' => $canViewCustomer,
            'period' => $period,
            'day' => Carbon::today('Asia/Jakarta')->toDateString(),
        ], JSON_THROW_ON_ERROR));
        $cacheKey = "pos:dash:{$tenantId}:metrics6:{$cacheScope}";

        $cached = $bypassCache ? null : Cache::get($cacheKey);
        if (is_array($cached)) {
            return $this->withCurrentInventory($cached, $tenantId, $inventoryStoreIds);
        }

        $range = $this->overviewService->resolveDateRange($period);
        $start = $range['start'];
        $end = $range['end'];
        $prevRange = $this->overviewService->resolvePreviousDateRange($start, $end);

        // Compute core daily accrual series & daily COGS once per request to avoid duplicate full scans
        $dailySales = $this->metricRegistry->computeAccrualDailySales($start, $end, $storeScopeId, $tenantId, $companyId);
        $prevDailySales = $this->metricRegistry->computeAccrualDailySales($prevRange['start'], $prevRange['end'], $storeScopeId, $tenantId, $companyId);

        $dailyCogsMap = $hasMarginPermission
            ? $this->overviewService->computeDailyCogsMap($tenantId, $start, $end, $storeScopeId, $companyId)
            : [];
        // 1. Delegasi ke DashboardOverviewQueryService untuk KPI Akrual (menggunakan data precomputed)
        $kpis = $this->overviewService->getKpis(
            $tenantId, $storeScopeId, $period, $hasMarginPermission, $companyId,
            $dailySales, $prevDailySales, includeSparklines: false, precomputedDailyCogs: $dailyCogsMap,
        );

        $accrualSales = [
            'net_sales' => $kpis['net_sales'],
            'net_sales_formatted' => $kpis['net_sales_formatted'],
            'net_sales_delta' => $kpis['net_sales_delta'],
            'net_sales_delta_variant' => $kpis['net_sales_delta_variant'],
            'gross_sales' => $kpis['gross_sales'],
            'total_discounts' => $kpis['total_discounts'],
            'sales_returns' => $kpis['sales_returns'],
            'total_orders' => $kpis['total_orders'],
            'orders_delta' => $kpis['orders_delta'],
            'orders_delta_variant' => $kpis['orders_delta_variant'],
            'aov' => $kpis['aov'],
            'aov_formatted' => $kpis['aov_formatted'],
            'cash_collected' => $kpis['cash_collected'],
            'cash_collected_formatted' => $kpis['cash_collected_formatted'],
            'active_orders' => $kpis['active_orders'],
        ];

        if ($hasMarginPermission) {
            $accrualSales['cogs'] = $kpis['cogs'];
            $accrualSales['gross_profit'] = $kpis['gross_profit'];
            $accrualSales['gross_margin_pct'] = $kpis['gross_margin_pct'];
            $accrualSales['gross_margin_formatted'] = $kpis['gross_margin_formatted'];
        }

        // 2. Plan vs Actual Target Attainment & Run-Rate
        $today = Carbon::today('Asia/Jakarta');
        $monthStart = $today->copy()->startOfMonth();
        $monthSales = $start->lte($monthStart) && $end->gte($today)
            ? array_filter($dailySales, fn (array $day): bool => $day['date'] >= $monthStart->toDateString() && $day['date'] <= $today->toDateString())
            : $this->metricRegistry->computeAccrualDailySales($monthStart, $today->copy()->endOfDay(), $storeScopeId, $tenantId, $companyId);
        $monthNetSales = array_reduce($monthSales, static fn (string $sum, array $day): string => bcadd($sum, $day['net_sales'], 2), '0.00');
        $targetData = $this->computePlanVsActual($tenantId, $storeScopeId, $companyId, $monthNetSales);

        // 3. General Ledger Accounting Trust Indicator
        $glTrustIndicator = $canViewLedger
            ? $this->computeGlTrustIndicator($tenantId, $storeScopeId, $start, $end, $kpis['net_sales'], $companyId)
            : null;

        // 4. Delegasi ke DashboardOperationsQueryService untuk ranking cabang
        $branchRanking = $this->operationsService->getOutletComparison($tenantId, $period, $hasMarginPermission, $rankingStoreIds, $companyId);

        // 5. Compute single-pass payloads & ECharts options (hindari re-query duplikat)
        $revenueSeries = $this->overviewService->getRevenueSeries(
            $tenantId, $storeScopeId, $period, 'daily', $hasMarginPermission, $companyId,
            $dailySales, $prevDailySales, $dailyCogsMap
        );
        $paymentMethods = $this->overviewService->getPaymentMethodBreakdown($tenantId, $storeScopeId, $period, companyId: $companyId);
        $profitabilityCombo = $this->overviewService->getProfitabilityCombo(
            $tenantId, $storeScopeId, $period, $hasMarginPermission, $companyId,
            $dailySales, $dailyCogsMap
        );
        $waterfallBridge = $this->overviewService->getRevenueWaterfallBridge(
            $tenantId, $storeScopeId, $period, $hasMarginPermission, $companyId, $kpis
        );
        $salesMix = $this->overviewService->getSalesMix($tenantId, $storeScopeId, $period, 5, $paymentMethods, $companyId);

        $salesTrendChartOptions = $this->buildSalesTrendChartOptions(
            $tenantId, $storeId, $period, $hasMarginPermission, $companyId, $revenueSeries
        );

        $chartOptionsStructure = [
            'is_dual_axis' => $hasMarginPermission,
            'echarts_option' => $salesTrendChartOptions,
        ];

        $data = [
            'period' => $period,
            'date_range_label' => $start->translatedFormat('d M Y').' - '.$end->translatedFormat('d M Y'),
            'generated_at' => Carbon::now('Asia/Jakarta')->toIso8601String(),
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'store_id' => $storeId,
            'is_consolidated' => $storeId === null,
            'has_profit_margin_permission' => $hasMarginPermission,
            'kpi' => $accrualSales,
            'accrual_sales' => $accrualSales,
            'accrualSales' => $accrualSales,
            'plan_vs_actual' => $targetData,
            'planVsActual' => $targetData,
            'gl_trust' => $glTrustIndicator,
            'glTrustIndicator' => $glTrustIndicator,
            'branch_ranking' => $branchRanking,
            'branchRanking' => $branchRanking,
            'kpi_branch_contributions' => $this->branchContributions($branchRanking, $storeId, $accrualSales),
            'sales_chart_options' => $chartOptionsStructure,
            'chartOptions' => $chartOptionsStructure,
            'revenue_series' => $revenueSeries,
            'payment_methods' => $paymentMethods,
            'profitability_combo' => $profitabilityCombo,
            'waterfall_bridge' => $waterfallBridge,
            'sales_mix' => $salesMix,
            'demand_heatmap' => $this->operationsService->getDemandHeatmap($tenantId, $storeScopeId, $period, companyId: $companyId),
            'outlet_comparison' => $branchRanking,
            'product_unit_economics' => $this->operationsService->getProductUnitEconomics($tenantId, $storeScopeId, $period, hasMarginPermission: $hasMarginPermission, companyId: $companyId, includeStock: false),
            'recent_transactions' => $this->operationsService->getRecentTransactions(
                $tenantId, $storeScopeId, limit: 100, companyId: $companyId, includeTotal: false, includeCustomer: $canViewCustomer,
            ),
            'operational_alerts' => $this->operationsService->getOperationalAlerts($tenantId, $companyId === null ? $storeScopeId : $inventoryStoreIds, stockoutCount: 0),
        ];

        Cache::put($cacheKey, $data, 180);

        return $this->withCurrentInventory($data, $tenantId, $inventoryStoreIds);
    }

    /**
     * @param  array<int, array<string, mixed>>  $ranking
     * @param  array<string, mixed>  $sales
     * @return list<array<string, mixed>>
     */
    private function branchContributions(array $ranking, ?int $storeId, array $sales): array
    {
        $remainingGross = (string) $sales['gross_sales'];
        $remainingNet = (string) $sales['net_sales'];
        $remainingOrders = (int) $sales['total_orders'];
        $rows = [];
        foreach ($ranking as $branch) {
            if ($storeId !== null && (int) $branch['store_id'] !== $storeId) {
                continue;
            }
            $rows[] = [
                'store_id' => (int) $branch['store_id'], 'name' => $branch['name'],
                'gross_sales' => $branch['gross_sales'], 'net_sales' => $branch['net_sales_decimal'],
                'orders_count' => $branch['orders_count'],
            ];
            $remainingGross = bcsub($remainingGross, $branch['gross_sales'], 2);
            $remainingNet = bcsub($remainingNet, $branch['net_sales_decimal'], 2);
            $remainingOrders -= $branch['orders_count'];
        }
        if ($remainingGross !== '0.00' || $remainingNet !== '0.00' || $remainingOrders !== 0) {
            $rows[] = [
                'store_id' => null, 'name' => 'Penjualan di luar daftar cabang',
                'gross_sales' => $remainingGross, 'net_sales' => $remainingNet, 'orders_count' => $remainingOrders,
            ];
        }
        foreach ($rows as &$row) {
            $row['gross_share'] = bccomp($sales['gross_sales'], '0', 2) > 0
                ? $this->metricRegistry->calculateContributionPct($row['gross_sales'], $sales['gross_sales']) : null;
            $row['net_share'] = bccomp($sales['net_sales'], '0', 2) > 0
                ? $this->metricRegistry->calculateContributionPct($row['net_sales'], $sales['net_sales']) : null;
        }
        unset($row);

        return $rows;
    }

    /**
     * Read current stock on every response: balance and threshold writers do not share a dashboard cache invalidator.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $storeIds
     * @return array<string, mixed>
     */
    private function withCurrentInventory(array $data, int $tenantId, array $storeIds): array
    {
        $inventory = $this->operationsService->getInventoryIntelligence($tenantId, $storeIds);
        $data['inventory_intelligence'] = $inventory;

        $productEconomics = $data['product_unit_economics'];
        $stockByProduct = $this->operationsService->getProductStockBalances(
            $tenantId, $storeIds, array_column($productEconomics['items'], 'product_id'),
        );
        foreach ($productEconomics['items'] as &$item) {
            $item['stock_balance'] = $stockByProduct[$item['product_id']] ?? null;
        }
        unset($item);
        $data['product_unit_economics'] = $productEconomics;

        $stockoutAlert = $this->operationsService->getStockoutAlert($inventory['summary']['out_of_stock_count'] ?? 0);
        if ($stockoutAlert !== null) {
            array_unshift($data['operational_alerts'], $stockoutAlert);
        }

        return $data;
    }

    /**
     * Plan vs Actual Engine berdasarkan store_targets (KPI-PLN-01).
     *
     * @return array<string, mixed>
     */
    public function computePlanVsActual(int $tenantId, int|array|null $storeId, ?int $companyId, string $actualNetSales): array
    {
        $now = Carbon::now('Asia/Jakarta');
        $periodKey = $now->format('Y-m');
        $elapsedDays = $now->day;
        $totalDaysInMonth = $now->daysInMonth;

        $targetQuery = DB::table('store_targets')
            ->where('tenant_id', $tenantId)
            ->where('target_period', $periodKey);

        if ($storeId !== null) {
            $targetQuery->whereIn('store_id', (array) $storeId);
        }
        if ($companyId !== null) {
            $targetQuery->where('company_id', $companyId);
        }

        $targetNetSales = (string) $targetQuery->sum('target_net_sales');
        $attainmentPct = '0.00';
        if (bccomp($targetNetSales, '0.00', 2) > 0) {
            $attainmentPct = $this->metricRegistry->calculateTargetAttainment($actualNetSales, $targetNetSales);
        }

        $targetFloat = (float) $targetNetSales;
        $attainmentFloat = (float) $attainmentPct;
        $actualFloat = (float) $actualNetSales;
        $status = 'in_progress';
        if ($targetFloat <= 0) {
            $status = 'no_target';
        } elseif ($attainmentFloat >= 100.0) {
            $status = 'exceeded';
        }

        return [
            'target_period' => $periodKey,
            'target_net_sales' => $targetNetSales,
            'target_revenue' => $targetFloat,
            'target_formatted' => 'Rp '.number_format($targetFloat, 0, ',', '.'),
            'actual_net_sales' => $actualNetSales,
            'actual_revenue' => $actualFloat,
            'actual_formatted' => 'Rp '.number_format($actualFloat, 0, ',', '.'),
            'attainment_pct' => $attainmentPct,
            'attainment_formatted' => $attainmentPct.'%',
            'run_rate_projection' => null,
            'projected_revenue' => null,
            'run_rate_formatted' => '—',
            'elapsed_days' => $elapsedDays,
            'total_days' => $totalDaysInMonth,
            'status' => $status,
        ];
    }

    /**
     * Compare recorded POS revenue with posted GL and report the evidence available.
     *
     * @return array<string, mixed>
     */
    public function computeGlTrustIndicator(int $tenantId, int|array|null $storeId, ?Carbon $start = null, ?Carbon $end = null, ?string $netPosSales = null, ?int $companyId = null): array
    {
        $today = Carbon::now('Asia/Jakarta');
        $start ??= $today->copy()->startOfDay();
        $end ??= $today->copy()->endOfDay();
        if ($netPosSales === null) {
            $netPosSales = '0.00';
            foreach ($this->metricRegistry->computeAccrualDailySales($start, $end, $storeId, $tenantId, $companyId) as $day) {
                $netPosSales = bcadd($netPosSales, $day['net_sales'], 2);
            }
        }
        $unclosedShifts = DB::table('shifts')->where('tenant_id', $tenantId)
            ->whereNull('closed_at')->where('opened_at', '<=', $end->copy()->utc()->toDateTimeString())
            ->when($storeId !== null, fn ($query) => $query->whereIn('store_id', (array) $storeId))
            ->count();
        $draftJournals = JournalEntry::query()->where('tenant_id', $tenantId)
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->whereBetween('posting_date', [$start->toDateString(), $end->toDateString()])
            ->whereIn('status', [JournalStatusEnum::DRAFT->value, JournalStatusEnum::PENDING_APPROVAL->value])
            ->when($storeId !== null, fn ($query) => $query->whereIn('store_id', (array) $storeId))
            ->count();
        $outstandingPosting = FinancialEventOutbox::query()->where('tenant_id', $tenantId)
            ->whereIn('event_type', ['pos.order.paid', 'pos.order.voided', 'sales.return.refunded'])
            ->whereBetween('occurred_at', [$start->copy()->utc(), $end->copy()->utc()])
            ->where('status', '!=', OutboxStatusEnum::PROCESSED->value)
            ->when($storeId !== null, fn ($query) => $query->whereIn('store_id', (array) $storeId))
            ->count();
        $ledger = $this->metricRegistry->computeGlRevenueBreakdown($start, $end, $storeId, $tenantId, companyId: $companyId);
        $glNet = $ledger['journal_count'] > 0 ? $ledger['net_sales'] : null;
        $variance = $glNet !== null ? bcsub($netPosSales, $glNet, 2) : null;
        $complete = $variance !== null && $companyId !== null && is_int($storeId)
            && $unclosedShifts === 0 && $draftJournals === 0 && $outstandingPosting === 0
            && $this->postingCoverage->isComplete($tenantId, $companyId, $storeId, $start, $end);
        [$state, $label] = match (true) {
            $unclosedShifts > 0 || $draftJournals > 0 || $outstandingPosting > 0 => ['audit_pending', 'Belum lengkap'],
            $variance === null => ['unavailable', 'Belum tersedia'],
            bccomp($variance, '0.00', 2) !== 0 => ['variance_detected', $complete ? 'Selisih' : 'Selisih sementara'],
            $complete => ['matched', 'Cocok'],
            default => ['incomplete', 'Belum lengkap'],
        };

        return [
            'state' => $state,
            'status_state' => $state,
            'is_trusted' => $complete,
            'is_reconciled' => $state === 'matched',
            'posting_complete' => $complete,
            'status_badge' => $label,
            'status_text' => "{$unclosedShifts} shift belum ditutup · {$draftJournals} jurnal belum diposting · {$outstandingPosting} event belum diproses",
            'unclosed_shifts' => $unclosedShifts,
            'draft_journals' => $draftJournals,
            'reconciliation_variance' => $variance,
            'net_pos_sales' => $netPosSales,
            'sales_journal_balance' => $glNet,
        ];
    }

    /**
     * Membangun payload opsi ECharts untuk kompatibilitas.
     *
     * @return array<string, mixed>
     */
    protected function buildSalesTrendChartOptions(
        int $tenantId,
        ?int $storeId,
        string $period,
        bool $hasMarginPermission,
        ?int $companyId,
        ?array $precomputedRevenueSeries = null
    ): array {
        $seriesData = $precomputedRevenueSeries ?? $this->overviewService->getRevenueSeries(
            $tenantId, $storeId, $period, 'daily', $hasMarginPermission, $companyId
        );

        $series = [
            [
                'name' => 'Net Sales',
                'type' => 'line',
                'smooth' => true,
                'data' => $seriesData['net_series'],
                'symbolSize' => 6,
                'itemStyle' => ['color' => '#18181B'],
                'areaStyle' => [
                    'color' => [
                        'type' => 'linear', 'x' => 0, 'y' => 0, 'x2' => 0, 'y2' => 1,
                        'colorStops' => [
                            ['offset' => 0, 'color' => 'rgba(24, 24, 27, 0.16)'],
                            ['offset' => 1, 'color' => 'rgba(24, 24, 27, 0.00)'],
                        ],
                    ],
                ],
            ],
        ];

        $yAxis = [
            ['type' => 'value', 'axisLabel' => ['formatter' => '{value}'], 'splitLine' => ['lineStyle' => ['color' => '#E4E4E7', 'type' => 'dashed']]],
        ];

        if ($hasMarginPermission && ! empty($seriesData['margin_series'])) {
            $yAxis[] = [
                'type' => 'value', 'name' => 'Margin %', 'min' => 0, 'max' => 100,
                'splitLine' => ['show' => false], 'axisLabel' => ['formatter' => '{value}%'],
            ];
            $series[] = [
                'name' => 'Gross Margin %', 'type' => 'line', 'yAxisIndex' => 1,
                'smooth' => true, 'data' => $seriesData['margin_series'],
                'itemStyle' => ['color' => '#10B981'], 'lineStyle' => ['width' => 2, 'type' => 'dashed'],
            ];
        }

        return [
            'tooltip' => ['trigger' => 'axis'],
            'legend' => ['data' => $hasMarginPermission ? ['Net Sales', 'Gross Margin %'] : ['Net Sales'], 'bottom' => 0],
            'xAxis' => ['type' => 'category', 'boundaryGap' => false, 'data' => $seriesData['labels'], 'axisLine' => ['lineStyle' => ['color' => '#E4E4E7']]],
            'yAxis' => $yAxis,
            'series' => $series,
        ];
    }

    /**
     * Menginvalidasi partisi cache dasbor untuk tenant dan cabang yang ditentukan.
     */
    public function invalidateCache(int $tenantId, ?int $storeId = null): void
    {
        Cache::forget("pos:dashboard:{$tenantId}:all:metrics_v3");
        Cache::forget("pos:dashboard:{$tenantId}:default:metrics_v3");
        if ($storeId !== null) {
            Cache::forget("pos:dashboard:{$tenantId}:{$storeId}:metrics_v3");
        }
        $verKey = "pos:dash_ver:{$tenantId}";
        Cache::put($verKey, (string) Str::uuid(), now()->addDays(30));
    }
}
