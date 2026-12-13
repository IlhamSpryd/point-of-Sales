<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Modules\Catalog\Services\StoreAssortmentService;
use App\Modules\Finance\Services\PosReceiptJournalQuery;
use App\Modules\Reporting\Services\Providers\SalesAndPosMetricProvider;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * DashboardOperationsQueryService
 *
 * Layanan kueri operasional dasbor eksekutif (< 500 lines).
 * Heatmap, Outlet Comparison, Unit Economics, Inventory, Transactions, Drawers, Alerts.
 */
class DashboardOperationsQueryService
{
    public function __construct(
        protected MetricRegistry $metricRegistry,
        protected StoreAssortmentService $storeAssortment,
        protected DashboardOverviewQueryService $overviewService,
        protected PosReceiptJournalQuery $receiptJournals,
    ) {}

    /**
     * Section C2: Interactive Demand Heatmap matrix (7 hari Mon–Sun x 15 jam 07:00–21:00 = 105 sel).
     *
     * @return array<string, mixed>
     */
    public function getDemandHeatmap(int $tenantId, int|array|null $storeId, string $period = '30d', string $metric = 'transactions', ?int $companyId = null): array
    {
        $range = $this->overviewService->resolveDateRange($period);
        $q = DB::table('orders as o')->where('tenant_id', $tenantId)->whereIn('order_status', ['paid', 'completed'])
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))
            ->whereBetween('order_date', [$range['start']->toDateString(), $range['end']->toDateString()]);
        if ($storeId !== null) {
            $q->whereIn('store_id', (array) $storeId);
        }

        [$dayExpr, $hourExpr] = $this->overviewService->orderWeekdayAndHourSql();

        $raw = $q->whereRaw("{$hourExpr} BETWEEN ? AND ?", [7, 21])->select(
            DB::raw("{$dayExpr} as d_idx"),
            DB::raw("{$hourExpr} as h_idx"),
            DB::raw('COUNT(*) as cnt'),
            DB::raw('COALESCE(SUM(order_amount), 0) as rev')
        )->groupBy(DB::raw($dayExpr), DB::raw($hourExpr))->get();

        $grid = [];
        $gridRev = [];
        $max = 0.0;
        foreach ($raw as $r) {
            $txCount = (float) $r->cnt;
            $revAmount = (float) $r->rev;
            $grid[(int) $r->d_idx][(int) $r->h_idx] = $txCount;
            $gridRev[(int) $r->d_idx][(int) $r->h_idx] = $revAmount;
            $val = $metric === 'revenue' ? $revAmount : $txCount;
            $max = max($max, $val);
        }

        $dayNames = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
        $cells = [];
        $peak = ['day' => 'Senin', 'hour' => '12:00', 'value' => 0.0, 'formatted' => '0 tx'];
        $quiet = ['day' => 'Minggu', 'hour' => '07:00', 'value' => 99999999.0, 'formatted' => '0 tx'];

        $dp = [
            'breakfast' => ['label' => 'Breakfast (07:00–11:00)', 'transactions' => 0, 'revenue' => 0.0],
            'lunch' => ['label' => 'Lunch (11:00–15:00)', 'transactions' => 0, 'revenue' => 0.0],
            'afternoon' => ['label' => 'Afternoon (15:00–18:00)', 'transactions' => 0, 'revenue' => 0.0],
            'dinner' => ['label' => 'Dinner (18:00–22:00)', 'transactions' => 0, 'revenue' => 0.0],
        ];

        $hasAnyNonZero = false;

        for ($d = 0; $d < 7; $d++) {
            for ($h = 7; $h <= 21; $h++) {
                $txVal = $grid[$d][$h] ?? 0.0;
                $revVal = $gridRev[$d][$h] ?? 0.0;
                $activeVal = $metric === 'revenue' ? $revVal : $txVal;
                $hLabel = sprintf('%02d:00', $h);

                $cells[] = [
                    'day_index' => $d,
                    'day_name' => $dayNames[$d],
                    'hour' => $h,
                    'hour_label' => $hLabel,
                    'value' => $txVal,
                    'revenue' => $revVal,
                    'intensity' => $max > 0 ? round($activeVal / $max, 2) : 0.0,
                ];

                if ($activeVal > $peak['value']) {
                    $peak = [
                        'day' => $dayNames[$d],
                        'hour' => $hLabel,
                        'value' => $activeVal,
                        'formatted' => $metric === 'revenue' ? 'Rp '.number_format($activeVal, 0, ',', '.') : number_format($activeVal).' tx',
                    ];
                }

                if ($activeVal > 0 && $activeVal < $quiet['value']) {
                    $quiet = [
                        'day' => $dayNames[$d],
                        'hour' => $hLabel,
                        'value' => $activeVal,
                        'formatted' => $metric === 'revenue' ? 'Rp '.number_format($activeVal, 0, ',', '.') : number_format($activeVal).' tx',
                    ];
                    $hasAnyNonZero = true;
                }

                $k = ($h < 11) ? 'breakfast' : (($h < 15) ? 'lunch' : (($h < 18) ? 'afternoon' : 'dinner'));
                $dp[$k]['transactions'] += (int) $txVal;
                $dp[$k]['revenue'] += $revVal;
            }
        }

        if (! $hasAnyNonZero || $quiet['value'] === 99999999.0) {
            $quiet = ['day' => 'Minggu', 'hour' => '07:00', 'value' => 0.0, 'formatted' => '0 tx'];
        }

        $totTx = array_sum(array_column($dp, 'transactions'));
        $totRev = array_sum(array_column($dp, 'revenue'));

        foreach ($dp as &$item) {
            $item['share_pct'] = $totTx > 0 ? round(($item['transactions'] / $totTx) * 100, 1) : 0.0;
            $item['revenue_share_pct'] = $totRev > 0 ? round(($item['revenue'] / $totRev) * 100, 1) : 0.0;
            $item['revenue_formatted'] = 'Rp '.number_format($item['revenue'], 0, ',', '.');
        }
        unset($item);

        return [
            'cells' => $cells,
            'peak' => $peak,
            'peak_hour' => $peak,
            'quiet' => $quiet,
            'quietest_hour' => $quiet,
            'dayparts' => array_values($dp),
        ];
    }

    /**
     * Section C3: Sortable Outlet Comparison Table.
     *
     * @param  list<int>|null  $allowedStoreIds
     * @return array<int, array<string, mixed>>
     */
    public function getOutletComparison(int $tenantId, string $period = '30d', bool $hasMarginPermission = true, ?array $allowedStoreIds = null, ?int $companyId = null): array
    {
        $range = $this->overviewService->resolveDateRange($period);
        $start = $range['start'];
        $end = $range['end'];
        $days = $range['days'];
        $startStr = $start->toDateString();
        $endStr = $end->toDateString();
        $stores = DB::table('stores')->where('tenant_id', $tenantId)->where('is_active', true)
            ->when($allowedStoreIds !== null, fn ($query) => $query->whereIn('id', $allowedStoreIds))
            ->select('id', 'name', 'code', DB::raw("COALESCE(address, 'Jakarta') as district"))->get();
        $storeIds = $stores->pluck('id')->all();

        // Set-based Query 1: Daily net sales & transaction counts per store (replaces 3N queries)
        $saleDate = SalesAndPosMetricProvider::saleBusinessDateSql();
        $orders = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->whereIn('store_id', $storeIds)
            ->whereBetween(DB::raw($saleDate), [$startStr, $endStr])
            ->selectRaw("store_id, {$saleDate} as report_day, COUNT(*) as orders_count, SUM(subtotal_amount - discount_amount) as day_net, SUM(subtotal_amount) as day_gross")
            ->groupBy('store_id', 'report_day');

        $returnDate = SalesAndPosMetricProvider::returnBusinessDateSql();
        $returns = DB::table('order_returns')->where('tenant_id', $tenantId)->whereIn('store_id', $storeIds)
            ->when($companyId !== null, fn ($q) => $q->whereExists(fn ($order) => $order->selectRaw('1')->from('orders')
                ->whereColumn('orders.id', 'order_returns.order_id')->whereColumn('orders.tenant_id', 'order_returns.tenant_id')
                ->whereColumn('orders.store_id', 'order_returns.store_id')->where('orders.company_id', $companyId)))
            ->where('status', 'completed')
            ->whereBetween(DB::raw($returnDate), [$startStr, $endStr])
            ->selectRaw("store_id, {$returnDate} as report_day, 0 as orders_count, SUM(COALESCE(discount_reversed, 0) - subtotal_returned) as day_net, 0 as day_gross")
            ->groupBy('store_id', 'report_day');
        $salesRows = DB::query()->fromSub($orders->unionAll($returns), 'outlet_sales')
            ->selectRaw('store_id, report_day, SUM(orders_count) as orders_count, SUM(day_net) as day_net, SUM(day_gross) as day_gross')
            ->groupBy('store_id', 'report_day')->get();

        $salesByStore = [];
        $grossByStore = [];
        $ordersCountByStore = [];
        $dailyByStore = [];
        foreach ($salesRows as $row) {
            $sid = (int) $row->store_id;
            $dayNet = (string) $row->day_net;
            $salesByStore[$sid] = bcadd($salesByStore[$sid] ?? '0', $dayNet, 2);
            $grossByStore[$sid] = bcadd($grossByStore[$sid] ?? '0', (string) $row->day_gross, 2);
            $ordersCountByStore[$sid] = ($ordersCountByStore[$sid] ?? 0) + (int) $row->orders_count;
            $dailyByStore[$sid][(string) $row->report_day] = $dayNet;
        }

        // Compare against the full stored target only when the range starts at the beginning of that month.
        $targetsByStore = DB::table('store_targets')
            ->where('tenant_id', $tenantId)
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->whereIn('store_id', $storeIds)
            ->whereBetween('target_period', [$start->format('Y-m'), $end->format('Y-m')])
            ->selectRaw('store_id, target_period, SUM(target_net_sales) as target_net_sales')
            ->groupBy('store_id', 'target_period')->get()->groupBy('store_id');

        // Set-based Query 3: COGS per store (tenant-isolated product join)
        $cogsByStore = $hasMarginPermission
            ? HistoricalCogsQuery::totals($tenantId, $storeIds, $start, $end, $companyId, byStore: true)
            : [];

        $rows = [];
        $totalAll = 0.0;
        $stepDays = max(1, (int) round($days / 7));

        foreach ($stores as $s) {
            $sid = (int) $s->id;
            $sales = (float) ($salesByStore[$sid] ?? 0.0);
            $orders = (int) ($ordersCountByStore[$sid] ?? 0);
            $totalAll += $sales;
            $monthlyTargets = $targetsByStore->get($sid, collect())->pluck('target_net_sales', 'target_period');
            $target = $start->day === 1 && $start->isSameMonth($end)
                ? $monthlyTargets->get($start->format('Y-m')) : null;
            $outletDaily = $dailyByStore[$sid] ?? [];
            $outletSpark = [];
            $dayIndex = 0;
            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                $bucket = intdiv($dayIndex++, $stepDays);
                $outletSpark[$bucket] = bcadd($outletSpark[$bucket] ?? '0', $outletDaily[$day->toDateString()] ?? '0', 2);
            }
            $tgt = $target === null ? null : (float) $target;
            $attainment = $tgt > 0 ? round(($sales / $tgt) * 100, 1) : null;

            $districtLabel = ! empty($s->district) && $s->district !== 'Jakarta' ? $s->district : ($s->code ?? "Store #{$s->id}");

            $item = [
                'id' => $s->id,
                'store_id' => $s->id,
                'name' => $s->name,
                'code' => $s->code ?? "STR-{$s->id}",
                'district' => $districtLabel,
                'gross_sales' => $grossByStore[$sid] ?? '0.00',
                'net_sales_decimal' => $salesByStore[$sid] ?? '0.00',
                'net_sales' => $sales,
                'revenue' => $sales,
                'net_sales_formatted' => 'Rp '.number_format($sales, 0, ',', '.'),
                'orders_count' => $orders,
                'transactions' => $orders,
                'aov' => $orders > 0 ? round($sales / $orders, 2) : 0.0,
                'aov_formatted' => 'Rp '.number_format($orders > 0 ? round($sales / $orders, 2) : 0.0, 0, ',', '.'),
                'target_net_sales' => $tgt,
                'target_revenue' => $tgt,
                'target_formatted' => $tgt === null ? '—' : 'Rp '.number_format($tgt, 0, ',', '.'),
                'attainment_pct' => $attainment,
                'target_attainment_pct' => $attainment,
                'attainment_formatted' => $attainment === null ? '—' : $attainment.'%',
                'sparkline' => array_map(static fn (string $value): float => (float) $value, $outletSpark),
            ];

            if ($hasMarginPermission) {
                $cogs = array_key_exists($sid, $cogsByStore) ? $cogsByStore[$sid] : '0.00';
                $profit = $cogs === null ? null : $this->metricRegistry->calculateGrossProfit($sales, $cogs);
                $margin = $profit !== null && $sales > 0 ? (float) $this->metricRegistry->calculateGrossMarginPct($profit, $sales) : null;
                $item['cogs'] = $cogs === null ? null : (float) $cogs;
                $item['gross_profit'] = $profit === null ? null : (float) $profit;
                $item['gross_profit_formatted'] = $profit === null ? '—' : 'Rp '.number_format((float) $profit, 0, ',', '.');
                $item['margin_pct'] = $margin;
                $item['gross_margin_pct'] = $margin;
                $item['gross_margin_formatted'] = $margin === null ? '—' : $margin.'%';
            }
            $rows[] = $item;
        }

        foreach ($rows as &$r) {
            $r['share_pct'] = $totalAll > 0 ? round(($r['net_sales'] / $totalAll) * 100, 1) : 0.0;
        }
        unset($r);
        usort($rows, fn ($a, $b) => $b['net_sales'] <=> $a['net_sales']);

        return $rows;
    }

    /**
     * Section D: Product Unit Economics & Performance Table.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getProductUnitEconomics(
        int $tenantId,
        int|array|null $storeId,
        string $period = '30d',
        array $filters = [],
        int $limit = 10,
        int $page = 1,
        bool $hasMarginPermission = true,
        ?int $companyId = null,
        bool $includeStock = true,
    ): array {
        $range = $this->overviewService->resolveDateRange($period);
        $saleDate = SalesAndPosMetricProvider::saleBusinessDateSql('o.');
        $q = DB::table('order_items as oi')->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id')->on('oi.store_id', '=', 'o.store_id'))
            ->leftJoin('products as p', fn ($j) => $j->on('oi.product_id', '=', 'p.id')->on('oi.tenant_id', '=', 'p.tenant_id'))
            ->leftJoin('categories as c', fn ($j) => $j->on('p.category_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->where('o.tenant_id', $tenantId)->whereBetween(DB::raw($saleDate), [$range['start']->toDateString(), $range['end']->toDateString()])
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId));

        if ($storeId !== null) {
            $q->whereIn('o.store_id', (array) $storeId);
        }
        if (! empty($filters['search'])) {
            $q->where(fn ($sub) => $sub->where('p.product_name', 'like', '%'.$filters['search'].'%')->orWhere('p.product_code', 'like', '%'.$filters['search'].'%'));
        }

        $totals = (clone $q)->distinct('oi.product_id')->count('oi.product_id');
        $q->select(
            'oi.product_id', 'p.product_name as name', 'p.product_code as sku', DB::raw("COALESCE(c.category_name, 'Uncategorized') as cat_name"),
            DB::raw('SUM(oi.qty) as units_sold'), DB::raw('COALESCE(SUM(oi.order_subtotal - COALESCE(oi.item_discount_amount, 0) - COALESCE(oi.allocated_order_discount_amount, 0)), 0) as rev'),
        );
        if ($hasMarginPermission) {
            $cost = HistoricalCogsQuery::UNIT_COST_SQL;
            $q->selectRaw("CASE WHEN COUNT(*) = COUNT({$cost}) THEN SUM(oi.qty * ({$cost})) END AS tot_cogs");
        }
        $records = $q->groupBy('oi.product_id', 'p.product_name', 'p.product_code', 'c.category_name')
            ->orderByDesc('rev')->offset(max(0, ($page - 1) * $limit))->limit($limit)->get();

        // Batch-load real 7-day daily sales sparklines only for the paginated <= 10 product IDs
        $productIds = $records->pluck('product_id')->filter()->unique()->values()->all();
        $stockByProduct = $includeStock ? $this->getProductStockBalances($tenantId, (array) $storeId, $productIds) : [];
        $sparkEnd = $range['end']->copy();
        $sparkStart = $sparkEnd->copy()->subDays(6)->startOfDay();
        $dailyProdMap = [];
        if ($productIds !== []) {
            $sparkQ = DB::table('order_items as oi')
                ->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id'))
                ->where('o.tenant_id', $tenantId)
                ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))
                ->whereIn('oi.product_id', $productIds)
                ->whereBetween(DB::raw($saleDate), [$sparkStart->toDateString(), $sparkEnd->toDateString()]);
            if ($storeId !== null) {
                $sparkQ->whereIn('o.store_id', (array) $storeId);
            }
            $dailyProdRows = $sparkQ
                ->selectRaw("oi.product_id, {$saleDate} AS report_day, COALESCE(SUM(oi.order_subtotal - COALESCE(oi.item_discount_amount, 0) - COALESCE(oi.allocated_order_discount_amount, 0)), 0) as day_rev")
                ->groupBy('oi.product_id', 'report_day')
                ->get();
            foreach ($dailyProdRows as $dp) {
                $dailyProdMap[(int) $dp->product_id][(string) $dp->report_day] = (float) $dp->day_rev;
            }
        }

        $items = [];
        foreach ($records as $r) {
            $rev = (float) $r->rev;
            $sold = (int) $r->units_sold;

            $sparkline = [];
            for ($d = 6; $d >= 0; $d--) {
                $dKey = $sparkEnd->copy()->subDays($d)->format('Y-m-d');
                $sparkline[] = (float) ($dailyProdMap[(int) $r->product_id][$dKey] ?? 0.0);
            }

            $item = [
                'product_id' => (int) $r->product_id, 'name' => $r->name ?? 'Produk #'.$r->product_id, 'sku' => $r->sku ?? 'SKU-'.$r->product_id,
                'category' => $r->cat_name, 'category_name' => $r->cat_name, 'units_sold' => $sold, 'revenue' => $rev,
                'revenue_formatted' => 'Rp '.number_format($rev, 0, ',', '.'), 'stock_balance' => $stockByProduct[$r->product_id] ?? null,
                'sparkline' => $sparkline,
            ];
            if ($hasMarginPermission) {
                $avgCogs = $r->tot_cogs === null || $sold <= 0 ? null : (float) bcdiv((string) $r->tot_cogs, (string) $sold, 2);
                $profit = $r->tot_cogs === null ? null : $this->metricRegistry->calculateGrossProfit($r->rev, $r->tot_cogs);
                $margin = $profit !== null && $rev > 0 ? (float) $this->metricRegistry->calculateGrossMarginPct($profit, $r->rev) : null;
                $item += [
                    'unit_cogs' => $avgCogs, 'unit_cogs_formatted' => $avgCogs === null ? '—' : 'Rp '.number_format($avgCogs, 0, ',', '.'),
                    'gross_profit' => $profit === null ? null : (float) $profit, 'gross_profit_formatted' => $profit === null ? '—' : 'Rp '.number_format((float) $profit, 0, ',', '.'),
                    'margin_pct' => $margin, 'gross_margin_pct' => $margin, 'gross_margin_formatted' => $margin === null ? '—' : $margin.'%',
                ];
            }
            $items[] = $item;
        }

        return ['items' => $items, 'total' => $totals, 'per_page' => $limit, 'current_page' => $page, 'last_page' => (int) ceil($totals / max(1, $limit))];
    }

    /**
     * Section D Drawer Loader: Slide-over Product Recipe BOM Data.
     *
     * @param  list<int>|null  $allowedStoreIds
     * @return array<string, mixed>
     */
    public function getProductRecipeBom(int $tenantId, int $productId, ?array $allowedStoreIds = null, bool $hasMarginPermission = true): array
    {
        if ($allowedStoreIds !== null) {
            $allowedStoreIds = array_filter($allowedStoreIds, fn (int $storeId): bool => $this->storeAssortment->isProductAvailable($tenantId, $storeId, $productId));
            if ($allowedStoreIds === []) {
                return ['product' => null, 'ingredients' => [], 'store_distribution' => []];
            }
        }

        $p = DB::table('products as p')->leftJoin('categories as c', fn ($j) => $j->on('p.category_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->where('p.tenant_id', $tenantId)->where('p.id', $productId)
            ->select('p.id', 'p.product_name', 'p.product_code', 'p.product_price', DB::raw("COALESCE(c.category_name, 'Umum') as cat_name"))
            ->when($hasMarginPermission, fn ($query) => $query->addSelect('p.standard_cost'))
            ->first();
        if (! $p) {
            return ['product' => null, 'ingredients' => [], 'store_distribution' => []];
        }

        $rawIng = DB::table('product_ingredients as pi')->join('ingredients as i', fn ($j) => $j->on('pi.ingredient_id', '=', 'i.id')->on('pi.tenant_id', '=', 'i.tenant_id'))
            ->where('pi.tenant_id', $tenantId)->where('pi.product_id', $productId)
            ->select('i.id', 'i.name', 'i.ingredient_code as sku', 'pi.quantity_required as quantity', DB::raw("COALESCE(i.unit, 'gr') as uom"))
            ->when($hasMarginPermission, fn ($query) => $query->selectRaw('COALESCE(i.cost_per_unit, 0) as unit_cost'))
            ->get();

        $totCost = 0.0;
        $ingRows = [];
        foreach ($rawIng as $ing) {
            $row = ['id' => $ing->id, 'name' => $ing->name, 'sku' => $ing->sku, 'quantity' => (float) $ing->quantity, 'unit' => $ing->uom, 'uom' => $ing->uom];
            if ($hasMarginPermission) {
                $c = (float) $ing->quantity * (float) $ing->unit_cost;
                $totCost += $c;
                $row += ['unit_cost' => (float) $ing->unit_cost, 'total_cost' => $c, 'total_cost_formatted' => 'Rp '.number_format($c, 0, ',', '.')];
            }
            $ingRows[] = $row;
        }
        if ($hasMarginPermission) {
            foreach ($ingRows as &$ir) {
                $ir['cost_share_pct'] = $totCost > 0 ? round(($ir['total_cost'] / $totCost) * 100, 1) : 0.0;
            }
            unset($ir);
        }

        $price = (float) ($p->product_price ?? 0);
        if ($totCost <= 0) {
            $totCost = (float) ($p->standard_cost ?? 0);
        }
        $dist = [];
        $balances = DB::table('product_stock_balances as psb')->join('stores as s', fn ($j) => $j->on('psb.store_id', '=', 's.id')->on('psb.tenant_id', '=', 's.tenant_id'))
            ->where('psb.tenant_id', $tenantId)->where('psb.product_id', $productId)
            ->when($allowedStoreIds !== null, fn ($query) => $query->whereIn('psb.store_id', $allowedStoreIds))
            ->select('s.id as s_id', 's.name as s_name', 'psb.quantity as qty', DB::raw('COALESCE(psb.min_stock_level, 10) as min_qty'))->get();
        foreach ($balances as $b) {
            $dist[] = ['store_id' => $b->s_id, 'store_name' => $b->s_name, 'current_stock' => (float) $b->qty, 'min_stock' => (float) $b->min_qty, 'status' => (float) $b->qty <= 0 ? 'out_of_stock' : ((float) $b->qty <= (float) $b->min_qty ? 'low' : 'healthy')];
        }

        return [
            'product' => [
                'id' => $p->id, 'name' => $p->product_name, 'sku' => $p->product_code, 'category_name' => $p->cat_name, 'selling_price' => $price,
                'selling_price_formatted' => 'Rp '.number_format($price, 0, ',', '.'),
                ...($hasMarginPermission ? [
                    'cogs' => $totCost, 'cogs_formatted' => 'Rp '.number_format($totCost, 0, ',', '.'),
                    'margin_pct' => $price > 0 ? round((($price - $totCost) / $price) * 100, 1) : 0.0,
                ] : []),
            ],
            'ingredients' => $ingRows, 'store_distribution' => $dist,
        ];
    }

    /**
     * Section E: Inventory Intelligence Summary & Stock Control Table.
     *
     * A null scope does not authorize a consolidated inventory read.
     *
     * @return array<string, mixed>
     */
    public function getInventoryIntelligence(int $tenantId, int|array|null $storeId): array
    {
        $base = $this->inventoryRows($tenantId, (array) $storeId);
        $agg = (clone $base)->selectRaw(
            'COUNT(*) as total_skus, '.
            'SUM(CASE WHEN balance.stock = 0 THEN 1 ELSE 0 END) as out_of_stock_count, '.
            'SUM(CASE WHEN balance.stock > 0 AND balance.stock <= balance.min_stock THEN 1 ELSE 0 END) as low_stock_count, '.
            'SUM(balance.valuation) as valuation, COUNT(balance.valuation) as valued_skus'
        )->first();

        $total = (int) $agg->total_skus ?: null;
        $out = $total === null ? null : (int) $agg->out_of_stock_count;
        $low = $total === null ? null : (int) $agg->low_stock_count;
        $val = $agg->valuation === null ? null : (float) $agg->valuation;

        $ctrl = $base
            ->leftJoin('categories as c', fn ($j) => $j->on('p.category_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->whereColumn('balance.stock', '<=', 'balance.min_stock')
            ->select(
                'p.id',
                'p.product_code as sku',
                'p.product_name as name',
                DB::raw("COALESCE(c.category_name, 'Umum') as cat_name"),
                'balance.stock',
                'balance.min_stock',
            )
            ->orderBy('balance.stock')->orderBy('p.id')
            ->limit(8)
            ->get();

        $table = [];
        foreach ($ctrl as $it) {
            $stock = (float) $it->stock;
            $st = $stock === 0.0 ? 'out_of_stock' : 'low_stock';
            $table[] = [
                'product_id' => $it->id, 'sku' => $it->sku, 'name' => $it->name, 'category' => $it->cat_name,
                'current_stock' => $stock, 'min_stock' => (float) $it->min_stock, 'status' => $st,
                'action' => $st === 'out_of_stock' ? 'Buat PO Segera' : 'Restock Cabang', 'deep_link' => '/inventory/opnames',
            ];
        }

        return [
            'summary' => [
                'total_skus' => $total, 'low_stock_count' => $low, 'out_of_stock_count' => $out, 'valuation' => $val,
                'valuation_formatted' => $val === null ? '—' : 'Rp '.number_format($val, 0, ',', '.'),
                'valuation_is_partial' => $val !== null && (int) $agg->valued_skus < $total,
                'fast_moving_count' => $total === null ? null : $total - $low - $out,
                'slow_moving_count' => $low,
            ],
            'stock_control_table' => $table,
        ];
    }

    /**
     * @param  list<int>  $storeIds  Authorized current inventory scope.
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    public function getProductStockBalances(int $tenantId, array $storeIds, array $productIds): array
    {
        if ($storeIds === [] || $productIds === []) {
            return [];
        }

        return $this->scopedProductBalances($tenantId, $storeIds)
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, SUM(quantity) as stock')
            ->pluck('stock', 'product_id')
            ->map(static fn ($stock): float => (float) $stock)->all();
    }

    /** @param list<int> $storeIds */
    private function scopedProductBalances(int $tenantId, array $storeIds): Builder
    {
        $storeIds = array_unique($storeIds);

        return DB::table('product_stock_balances')
            ->where('tenant_id', $tenantId)->whereIn('store_id', $storeIds)
            ->groupBy('product_id')
            // One row per branch and product; an incomplete balance is not a known total.
            ->havingRaw('COUNT(*) = ?', [count($storeIds)]);
    }

    /** @param list<int> $storeIds */
    private function inventoryRows(int $tenantId, array $storeIds): Builder
    {
        $balances = $this->scopedProductBalances($tenantId, $storeIds)
            ->selectRaw('product_id, SUM(quantity) as stock, COALESCE(MAX(NULLIF(min_stock_level, 0)), 10) as min_stock')
            ->selectRaw('CASE WHEN COUNT(*) = COUNT(CASE WHEN quantity = 0 OR average_unit_cost > 0 THEN 1 END)
                THEN SUM(quantity * average_unit_cost) END as valuation');

        return DB::table('products as p')
            ->joinSub($balances, 'balance', 'balance.product_id', '=', 'p.id')
            ->where('p.tenant_id', $tenantId)->where('p.is_active', true)->whereNull('p.deleted_at');
    }

    /**
     * Section F: Recent Transactions Table.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getRecentTransactions(int $tenantId, int|array|null $storeId, array $filters = [], int $limit = 10, int $page = 1, ?int $companyId = null, bool $includeTotal = true, bool $includeCustomer = true): array
    {
        $baseOrders = DB::table('orders as o')
            ->where('o.tenant_id', $tenantId)
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId));
        if ($storeId !== null) {
            $baseOrders->whereIn('o.store_id', (array) $storeId);
        }

        $offset = max(0, ($page - 1) * $limit);
        $rawOrders = (clone $baseOrders)
            ->select('o.id', 'o.store_id', 'o.user_id', 'o.customer_id', 'o.order_code', 'o.order_date', 'o.created_at', 'o.order_amount', 'o.payment_method', 'o.order_status')
            ->orderByDesc('o.created_at')
            ->orderByDesc('o.id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        if (! $includeTotal || ($page === 1 && $rawOrders->count() < $limit)) {
            $total = $rawOrders->count();
        } else {
            $storeScope = $storeId === null ? 'all' : implode(',', (array) $storeId);
            $countScope = hash('sha256', ($companyId ?? 'all').':'.$storeScope);
            $countKey = "pos:dash:tx_total:{$tenantId}:{$countScope}";
            $total = (int) \Illuminate\Support\Facades\Cache::remember($countKey, 60, fn (): int => (int) (clone $baseOrders)->count());
        }

        $storeIds = $rawOrders->pluck('store_id')->filter()->unique()->all();
        $userIds = $rawOrders->pluck('user_id')->filter()->unique()->all();
        $customerIds = $includeCustomer ? $rawOrders->pluck('customer_id')->filter()->unique()->all() : [];

        $storesMap = $storeIds !== []
            ? DB::table('stores')->where('tenant_id', $tenantId)->whereIn('id', $storeIds)->pluck('name', 'id')->all()
            : [];
        $usersMap = $userIds !== []
            ? DB::table('users')->where('tenant_id', $tenantId)->whereIn('id', $userIds)->pluck('name', 'id')->all()
            : [];
        $customersMap = $customerIds !== []
            ? DB::table('customers')->where('tenant_id', $tenantId)->whereIn('id', $customerIds)->pluck('name', 'id')->all()
            : [];

        $items = [];
        foreach ($rawOrders as $r) {
            $amt = (float) $r->order_amount;
            $st = (string) $r->order_status;
            $items[] = [
                'id' => $r->id, 'order_code' => $r->order_code, 'order_date' => $r->order_date,
                'date_time' => Carbon::parse($r->created_at)->format('d M Y, H:i'),
                'store_name' => $storesMap[$r->store_id] ?? 'Cabang',
                'cashier_name' => $usersMap[$r->user_id] ?? 'Kasir',
                ...($includeCustomer ? ['customer_name' => $customersMap[$r->customer_id] ?? 'Pelanggan Umum'] : []),
                'payment_method' => strtoupper((string) ($r->payment_method ?? 'CASH')),
                'total' => $amt, 'total_amount' => $amt, 'total_formatted' => 'Rp '.number_format($amt, 0, ',', '.'),
                'order_status' => $st, 'status' => $st,
                'badge_variant' => match ($st) {
                    'paid', 'completed' => 'success', 'pending', 'processing' => 'warning', 'void', 'cancelled' => 'destructive', default => 'neutral',
                },
            ];
        }

        return ['items' => $items, 'total' => $total, 'per_page' => $limit, 'current_page' => $page, 'last_page' => (int) ceil($total / max(1, $limit))];
    }

    /**
     * Section F Drawer Loader: Digital Receipt & Double-Entry GL Ledger Postings.
     *
     * @return array<string, mixed>
     */
    public function getTransactionReceiptDetail(int $tenantId, int $orderId, ?array $allowedStoreIds = null, bool $includeJournal = true, ?int $companyId = null, bool $includeCustomer = true): array
    {
        $o = DB::table('orders as o')->leftJoin('stores as s', fn ($j) => $j->on('o.store_id', '=', 's.id')->on('o.tenant_id', '=', 's.tenant_id'))
            ->leftJoin('users as u', fn ($j) => $j->on('o.user_id', '=', 'u.id')->on('o.tenant_id', '=', 'u.tenant_id'))
            ->when($includeCustomer, fn ($query) => $query->leftJoin('customers as c', fn ($j) => $j->on('o.customer_id', '=', 'c.id')->on('o.tenant_id', '=', 'c.tenant_id')))
            ->where('o.tenant_id', $tenantId)->where('o.id', $orderId)
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))
            ->when($allowedStoreIds !== null, fn ($query) => $query->whereIn('o.store_id', $allowedStoreIds))
            ->select('o.*', 's.name as s_name', 'u.name as u_name')
            ->when($includeCustomer, fn ($query) => $query->addSelect('c.name as c_name'))->first();
        if (! $o) {
            return ['order' => null, 'items' => [], 'tenders' => [], 'gl_journal' => null];
        }

        $items = DB::table('order_items as oi')->leftJoin('products as p', fn ($j) => $j->on('oi.product_id', '=', 'p.id')->on('oi.tenant_id', '=', 'p.tenant_id'))
            ->where('oi.tenant_id', $tenantId)->where('oi.store_id', $o->store_id)->where('oi.order_id', $orderId)
            ->select('oi.product_id', 'oi.qty', 'oi.order_price', 'oi.order_subtotal', 'oi.item_discount_amount', 'p.product_name as p_name', 'p.product_code as sku')->get();

        $lines = [];
        foreach ($items as $it) {
            $uPrice = (float) ($it->order_price ?? 0);
            $subTot = (float) ($it->order_subtotal ?? 0);
            $lines[] = [
                'product_name' => $it->p_name ?? 'Produk #'.$it->product_id, 'sku' => $it->sku ?? 'SKU', 'quantity' => (int) $it->qty,
                'unit_price' => $uPrice, 'unit_price_formatted' => 'Rp '.number_format($uPrice, 0, ',', '.'),
                'discount' => (float) ($it->item_discount_amount ?? 0), 'subtotal' => $subTot,
                'subtotal_formatted' => 'Rp '.number_format($subTot, 0, ',', '.'),
            ];
        }

        $tenders = DB::table('payments')->where('tenant_id', $tenantId)->where('store_id', $o->store_id)->where('order_id', $orderId)
            ->whereIn('status', ['captured', 'settled', 'success'])->get(['payment_method', 'amount', 'status']);

        $journal = $includeJournal
            ? $this->receiptJournals->forOrder($tenantId, (int) $o->store_id, $orderId, $o->company_id === null ? null : (int) $o->company_id, $o->currency_code)
            : null;

        return [
            'order' => [
                'id' => $o->id, 'order_code' => $o->order_code, 'date_time' => Carbon::parse($o->created_at)->format('d M Y, H:i:s'),
                'store_name' => $o->s_name, 'cashier_name' => $o->u_name, 'table_number' => $o->table_number ?? '-',
                ...($includeCustomer ? ['customer_name' => $o->c_name] : []),
                'company_attribution' => $o->company_id === null ? 'unknown' : 'recorded',
                'subtotal' => (float) $o->subtotal_amount, 'subtotal_formatted' => 'Rp '.number_format((float) $o->subtotal_amount, 0, ',', '.'),
                'discount' => (float) ($o->discount_amount ?? 0), 'discount_formatted' => 'Rp '.number_format((float) ($o->discount_amount ?? 0), 0, ',', '.'),
                'total' => (float) $o->order_amount, 'total_formatted' => 'Rp '.number_format((float) $o->order_amount, 0, ',', '.'),
                'payment_method' => strtoupper((string) ($o->payment_method ?? 'CASH')),
            ],
            'items' => $lines, 'tenders' => $tenders->toArray(),
            ...($journal !== null ? ['gl_journal' => $journal['journal'], 'gl_journal_state' => $journal['state']] : []),
        ];
    }

    /**
     * Section G: Operational Alerts & Business Insights.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOperationalAlerts(int $tenantId, int|array|null $storeId, ?int $stockoutCount = null): array
    {
        $alerts = [];
        $stockoutCount ??= $this->inventoryRows($tenantId, (array) $storeId)->where('balance.stock', 0)->count();
        $stockoutAlert = $this->getStockoutAlert($stockoutCount);
        if ($stockoutAlert !== null) {
            $alerts[] = $stockoutAlert;
        }

        $shiftQ = DB::table('shifts')->where('tenant_id', $tenantId)->whereNull('closed_at');
        if ($storeId !== null) {
            $shiftQ->whereIn('store_id', (array) $storeId);
        }
        $shiftCount = (int) $shiftQ->count();
        if ($shiftCount > 0) {
            $alerts[] = [
                'id' => 'alert_shift',
                'severity' => 'warning',
                'type' => 'warning',
                'title' => "Shift Kasir Belum Ditutup: Rekonsiliasi Laci ({$shiftCount} Sesi Aktif)",
                'what' => "Terdapat {$shiftCount} sesi shift kasir aktif yang belum melakukan rekonsiliasi kas laci (cash drawer count).",
                'why' => 'Rekonsiliasi harian EOD diperlukan sebelum setoran bank dan tutup buku subledger POS.',
                'action_text' => 'Review Laci Kas & Tutup Shift',
                'action_label' => 'Review Laci Kas & Tutup Shift',
                'action_url' => '/shifts',
            ];
        }

        $pendingVoid = (int) DB::table('orders')->where('tenant_id', $tenantId)->where('order_status', 'void_pending')
            ->when($storeId !== null, fn ($query) => $query->whereIn('store_id', (array) $storeId))->count();
        if ($pendingVoid > 0) {
            $alerts[] = [
                'id' => 'alert_void',
                'severity' => 'warning',
                'type' => 'warning',
                'title' => "Otorisasi PIN: Pembatalan Pesanan Menunggu Persetujuan ({$pendingVoid} Pesanan)",
                'what' => "{$pendingVoid} tiket pesanan diajukan void oleh kasir dan membutuhkan verifikasi PIN supervisor.",
                'why' => 'Mencegah kebocoran pendapatan (shrinkage) dan menjaga integritas audit jejak rekam transaksi.',
                'action_text' => 'Otorisasi Void di Approval Queue',
                'action_label' => 'Otorisasi Void di Approval Queue',
                'action_url' => '/dashboard',
            ];
        }

        return $alerts;
    }

    /** @return array<string, mixed>|null */
    public function getStockoutAlert(int $outCount): ?array
    {
        if ($outCount === 0) {
            return null;
        }

        return [
            'id' => 'alert_stockout',
            'severity' => 'critical',
            'type' => 'critical',
            'title' => "Peringatan Stok Habis ({$outCount} SKU)",
            'what' => "Sebanyak {$outCount} produk aktif memiliki saldo tercatat 0 unit pada cakupan cabang ini.",
            'why' => 'Pesanan bisa tertunda jika stok belum diisi kembali.',
            'action_text' => 'Buka Purchase Order & Restock',
            'action_label' => 'Buka Purchase Order & Restock',
            'action_url' => '/inventory/opnames',
        ];
    }
}
