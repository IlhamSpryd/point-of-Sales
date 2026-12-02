<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Core\Context\TenantContext;
use App\Modules\Finance\Models\JournalEntry;
use Carbon\Carbon;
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
        protected TenantContext $tenantContext,
        protected MetricRegistry $metricRegistry,
    ) {}

    /**
     * Section C2: Interactive Demand Heatmap matrix (7 hari Mon–Sun x 15 jam 07:00–21:00 = 105 sel).
     *
     * @return array<string, mixed>
     */
    public function getDemandHeatmap(int $tenantId, ?int $storeId, string $period = '30d', string $metric = 'transactions'): array
    {
        $range = $this->resolvePeriodDateRange($period);
        $q = DB::table('orders')->where('tenant_id', $tenantId)->whereIn('order_status', ['paid', 'completed'])
            ->whereBetween('order_date', [$range['start']->toDateString(), $range['end']->toDateString()]);
        if ($storeId !== null) {
            $q->where('store_id', $storeId);
        }

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            $timeExpr = "CONVERT_TZ(created_at, '+00:00', '+07:00')";
            $dayExpr = "WEEKDAY({$timeExpr})";
            $hourExpr = "HOUR({$timeExpr})";
        } elseif ($driver === 'sqlite') {
            $timeExpr = "datetime(created_at, '+7 hours')";
            $dayExpr = "((CAST(strftime('%w', {$timeExpr}) AS INTEGER) + 6) % 7)";
            $hourExpr = "CAST(strftime('%H', {$timeExpr}) AS INTEGER)";
        } else {
            $dayExpr = 'EXTRACT(DOW FROM created_at)';
            $hourExpr = 'EXTRACT(HOUR FROM created_at)';
        }

        $raw = $q->select(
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
     * @return array<int, array<string, mixed>>
     */
    public function getOutletComparison(int $tenantId, string $period = '30d', bool $hasMarginPermission = true): array
    {
        $now = Carbon::now('Asia/Jakarta');
        $range = match ($period) {
            'today' => ['start' => $now->copy()->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 1],
            '7d' => ['start' => $now->copy()->subDays(6)->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 7],
            '14d' => ['start' => $now->copy()->subDays(13)->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 14],
            default => ['start' => $now->copy()->subDays(29)->startOfDay(), 'end' => $now->copy()->endOfDay(), 'days' => 30],
        };
        $start = $range['start'];
        $end = $range['end'];
        $days = $range['days'];
        $startStr = $start->toDateString();
        $endStr = $end->toDateString();
        $stores = DB::table('stores')->where('tenant_id', $tenantId)->where('is_active', true)
            ->select('id', 'name', 'code', DB::raw("COALESCE(address, 'Jakarta') as district"))->get();

        // Set-based Query 1: Daily net sales & transaction counts per store (replaces 3N queries)
        $orderDailyRows = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereBetween('order_date', [$startStr, $endStr])
            ->whereIn('order_status', ['paid', 'completed'])
            ->selectRaw('store_id, order_date, COUNT(*) as orders_count, COALESCE(SUM(subtotal_amount - discount_amount), 0) as day_net')
            ->groupBy('store_id', 'order_date')
            ->get();

        $salesByStore = [];
        $ordersCountByStore = [];
        $dailyByStore = [];
        foreach ($orderDailyRows as $orderRow) {
            $sid = (int) $orderRow->store_id;
            $dayNet = (float) $orderRow->day_net;
            $salesByStore[$sid] = ($salesByStore[$sid] ?? 0.0) + $dayNet;
            $ordersCountByStore[$sid] = ($ordersCountByStore[$sid] ?? 0) + (int) $orderRow->orders_count;
            $dateKey = substr((string) $orderRow->order_date, 0, 10);
            $dailyByStore[$sid][$dateKey] = ($dailyByStore[$sid][$dateKey] ?? 0.0) + $dayNet;
        }

        // Set-based Query 2: Targets per store for active period
        $targetsByStore = DB::table('store_targets')
            ->where('tenant_id', $tenantId)
            ->where('target_period', $now->format('Y-m'))
            ->selectRaw('store_id, COALESCE(SUM(target_net_sales), 0) as target_net_sales')
            ->groupBy('store_id')
            ->pluck('target_net_sales', 'store_id')
            ->all();

        // Set-based Query 3: COGS per store (tenant-isolated product join)
        $cogsByStore = $hasMarginPermission
            ? DB::table('order_items as oi')
                ->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id'))
                ->leftJoin('products as p', fn ($j) => $j->on('oi.product_id', '=', 'p.id')->on('oi.tenant_id', '=', 'p.tenant_id'))
                ->where('o.tenant_id', $tenantId)
                ->whereBetween('o.order_date', [$startStr, $endStr])
                ->whereIn('o.order_status', ['paid', 'completed'])
                ->selectRaw('o.store_id, COALESCE(SUM(oi.qty * COALESCE(NULLIF(oi.hpp_snapshot, 0), p.standard_cost, 0)), 0) as total_cogs')
                ->groupBy('o.store_id')
                ->pluck('total_cogs', 'o.store_id')
                ->all()
            : [];

        $rows = [];
        $totalAll = 0.0;
        $stepDays = max(1, (int) round($days / 7));

        foreach ($stores as $s) {
            $sid = (int) $s->id;
            $sales = (float) ($salesByStore[$sid] ?? 0.0);
            $orders = (int) ($ordersCountByStore[$sid] ?? 0);
            $totalAll += $sales;
            $tgt = (float) ($targetsByStore[$sid] ?? 0.0);
            $attainment = $tgt > 0 ? round(($sales / $tgt) * 100, 1) : 0.0;

            $outletDaily = $dailyByStore[$sid] ?? [];
            $outletSpark = [];
            $curDate = $start->copy();
            while ($curDate->lte($end)) {
                $dStr = $curDate->toDateString();
                $outletSpark[] = (float) ($outletDaily[$dStr] ?? 0.0);
                $curDate->addDays($stepDays);
            }

            $districtLabel = ! empty($s->district) && $s->district !== 'Jakarta' ? $s->district : ($s->code ?? "Store #{$s->id}");

            $item = [
                'id' => $s->id,
                'store_id' => $s->id,
                'name' => $s->name,
                'code' => $s->code ?? "STR-{$s->id}",
                'district' => $districtLabel,
                'net_sales' => $sales,
                'revenue' => $sales,
                'net_sales_formatted' => 'Rp '.number_format($sales, 0, ',', '.'),
                'orders_count' => $orders,
                'transactions' => $orders,
                'aov' => $orders > 0 ? round($sales / $orders, 2) : 0.0,
                'aov_formatted' => 'Rp '.number_format($orders > 0 ? round($sales / $orders, 2) : 0.0, 0, ',', '.'),
                'target_net_sales' => $tgt,
                'target_revenue' => $tgt,
                'target_formatted' => 'Rp '.number_format($tgt, 0, ',', '.'),
                'attainment_pct' => $attainment,
                'target_attainment_pct' => $attainment,
                'attainment_formatted' => $attainment.'%',
                'sparkline' => $outletSpark,
            ];

            if ($hasMarginPermission) {
                $cogs = (float) ($cogsByStore[$sid] ?? 0.0);
                $profit = max(0.0, $sales - $cogs);
                $margin = $sales > 0 ? round(($profit / $sales) * 100, 1) : 0.0;
                $item['cogs'] = $cogs;
                $item['gross_profit'] = $profit;
                $item['gross_profit_formatted'] = 'Rp '.number_format($profit, 0, ',', '.');
                $item['margin_pct'] = $margin;
                $item['gross_margin_pct'] = $margin;
                $item['gross_margin_formatted'] = $margin.'%';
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
        ?int $storeId,
        string $period = '30d',
        array $filters = [],
        int $limit = 10,
        int $page = 1,
        bool $hasMarginPermission = true
    ): array {
        $range = $this->resolvePeriodDateRange($period);
        $q = DB::table('order_items as oi')->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id'))
            ->leftJoin('products as p', fn ($j) => $j->on('oi.product_id', '=', 'p.id')->on('oi.tenant_id', '=', 'p.tenant_id'))
            ->leftJoin('categories as c', fn ($j) => $j->on('p.category_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->where('o.tenant_id', $tenantId)->whereBetween('o.order_date', [$range['start']->toDateString(), $range['end']->toDateString()])
            ->whereIn('o.order_status', ['paid', 'completed']);

        if ($storeId !== null) {
            $q->where('o.store_id', $storeId);
        }
        if (! empty($filters['search'])) {
            $q->where(fn ($sub) => $sub->where('p.product_name', 'like', '%'.$filters['search'].'%')->orWhere('p.product_code', 'like', '%'.$filters['search'].'%'));
        }

        $totals = (clone $q)->distinct('oi.product_id')->count('oi.product_id');
        $records = $q->select(
            'oi.product_id', 'p.product_name as name', 'p.product_code as sku', DB::raw("COALESCE(c.category_name, 'Uncategorized') as cat_name"),
            DB::raw('SUM(oi.qty) as units_sold'), DB::raw('COALESCE(SUM(oi.order_subtotal - COALESCE(oi.item_discount_amount, 0)), 0) as rev'),
            DB::raw('COALESCE(SUM(oi.qty * COALESCE(NULLIF(oi.hpp_snapshot, 0), p.standard_cost, 0)) / NULLIF(SUM(oi.qty), 0), 0) as avg_cogs'),
            DB::raw('COALESCE(SUM(oi.qty * COALESCE(NULLIF(oi.hpp_snapshot, 0), p.standard_cost, 0)), 0) as tot_cogs'),
            DB::raw('COALESCE(p.stock, 0) as stock_balance')
        )->groupBy('oi.product_id', 'p.product_name', 'p.product_code', 'c.category_name', 'p.stock')->orderByDesc('rev')->offset(max(0, ($page - 1) * $limit))->limit($limit)->get();

        // Batch-load real 7-day daily sales sparklines only for the paginated <= 10 product IDs
        $productIds = $records->pluck('product_id')->filter()->unique()->values()->all();
        $sparkEnd = $range['end']->copy();
        $sparkStart = $sparkEnd->copy()->subDays(6)->startOfDay();
        $dailyProdMap = [];
        if ($productIds !== []) {
            $sparkQ = DB::table('order_items as oi')
                ->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id'))
                ->where('o.tenant_id', $tenantId)
                ->whereIn('oi.product_id', $productIds)
                ->whereBetween('o.order_date', [$sparkStart->toDateString(), $sparkEnd->toDateString()])
                ->whereIn('o.order_status', ['paid', 'completed']);
            if ($storeId !== null) {
                $sparkQ->where('o.store_id', $storeId);
            }
            $dailyProdRows = $sparkQ
                ->selectRaw('oi.product_id, o.order_date, COALESCE(SUM(oi.order_subtotal - COALESCE(oi.item_discount_amount, 0)), 0) as day_rev')
                ->groupBy('oi.product_id', 'o.order_date')
                ->get();
            foreach ($dailyProdRows as $dp) {
                $dailyProdMap[(int) $dp->product_id][substr((string) $dp->order_date, 0, 10)] = (float) $dp->day_rev;
            }
        }

        $items = [];
        foreach ($records as $r) {
            $rev = (float) $r->rev;
            $totCogs = (float) $r->tot_cogs;
            $avgCogs = (float) $r->avg_cogs;
            $sold = (int) $r->units_sold;

            $profit = max(0.0, $rev - $totCogs);
            $margin = $rev > 0 ? round(($profit / $rev) * 100, 1) : 0.0;

            $sparkline = [];
            for ($d = 6; $d >= 0; $d--) {
                $dKey = $sparkEnd->copy()->subDays($d)->format('Y-m-d');
                $sparkline[] = (float) ($dailyProdMap[(int) $r->product_id][$dKey] ?? 0.0);
            }

            $items[] = [
                'product_id' => (int) $r->product_id, 'name' => $r->name ?? 'Produk #'.$r->product_id, 'sku' => $r->sku ?? 'SKU-'.$r->product_id,
                'category' => $r->cat_name, 'category_name' => $r->cat_name, 'units_sold' => $sold, 'revenue' => $rev,
                'revenue_formatted' => 'Rp '.number_format($rev, 0, ',', '.'), 'unit_cogs' => $avgCogs,
                'unit_cogs_formatted' => 'Rp '.number_format($avgCogs, 0, ',', '.'), 'gross_profit' => $profit,
                'gross_profit_formatted' => 'Rp '.number_format($profit, 0, ',', '.'), 'margin_pct' => $margin, 'gross_margin_pct' => $margin,
                'gross_margin_formatted' => $margin.'%', 'stock_balance' => (int) $r->stock_balance,
                'sparkline' => $sparkline,
            ];
        }

        return ['items' => $items, 'total' => $totals, 'per_page' => $limit, 'current_page' => $page, 'last_page' => (int) ceil($totals / max(1, $limit))];
    }

    /**
     * Section D Drawer Loader: Slide-over Product Recipe BOM Data.
     *
     * @return array<string, mixed>
     */
    public function getProductRecipeBom(int $tenantId, int $productId): array
    {
        $p = DB::table('products as p')->leftJoin('categories as c', fn ($j) => $j->on('p.category_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->where('p.tenant_id', $tenantId)->where('p.id', $productId)->select('p.*', DB::raw("COALESCE(c.category_name, 'Umum') as cat_name"))->first();
        if (! $p) {
            return ['product' => null, 'ingredients' => [], 'store_distribution' => []];
        }

        $rawIng = DB::table('product_ingredients as pi')->join('ingredients as i', fn ($j) => $j->on('pi.ingredient_id', '=', 'i.id')->on('pi.tenant_id', '=', 'i.tenant_id'))
            ->where('pi.tenant_id', $tenantId)->where('pi.product_id', $productId)
            ->select('i.id', 'i.name', 'i.ingredient_code as sku', 'pi.quantity_required as quantity', DB::raw("COALESCE(i.unit, 'gr') as uom"), DB::raw('COALESCE(i.cost_per_unit, 0) as unit_cost'))->get();

        $totCost = 0.0;
        $ingRows = [];
        foreach ($rawIng as $ing) {
            $c = (float) $ing->quantity * (float) $ing->unit_cost;
            $totCost += $c;
            $ingRows[] = ['id' => $ing->id, 'name' => $ing->name, 'sku' => $ing->sku, 'quantity' => (float) $ing->quantity, 'unit' => $ing->uom, 'uom' => $ing->uom, 'unit_cost' => (float) $ing->unit_cost, 'total_cost' => $c, 'total_cost_formatted' => 'Rp '.number_format($c, 0, ',', '.')];
        }
        foreach ($ingRows as &$ir) {
            $ir['cost_share_pct'] = $totCost > 0 ? round(($ir['total_cost'] / $totCost) * 100, 1) : 0.0;
        }
        unset($ir);

        $price = (float) ($p->product_price ?? 0);
        if ($totCost <= 0) {
            $totCost = (float) ($p->standard_cost ?? 0);
        }
        $dist = [];
        $balances = DB::table('product_stock_balances as psb')->join('stores as s', fn ($j) => $j->on('psb.store_id', '=', 's.id')->on('psb.tenant_id', '=', 's.tenant_id'))
            ->where('psb.tenant_id', $tenantId)->where('psb.product_id', $productId)->select('s.id as s_id', 's.name as s_name', 'psb.quantity as qty', DB::raw('COALESCE(psb.min_stock_level, 10) as min_qty'))->get();
        foreach ($balances as $b) {
            $dist[] = ['store_id' => $b->s_id, 'store_name' => $b->s_name, 'current_stock' => (float) $b->qty, 'min_stock' => (float) $b->min_qty, 'status' => (float) $b->qty <= 0 ? 'out_of_stock' : ((float) $b->qty <= (float) $b->min_qty ? 'low' : 'healthy')];
        }

        return [
            'product' => [
                'id' => $p->id, 'name' => $p->product_name, 'sku' => $p->product_code, 'category_name' => $p->cat_name, 'selling_price' => $price,
                'selling_price_formatted' => 'Rp '.number_format($price, 0, ',', '.'), 'cogs' => $totCost, 'cogs_formatted' => 'Rp '.number_format($totCost, 0, ',', '.'),
                'margin_pct' => $price > 0 ? round((($price - $totCost) / $price) * 100, 1) : 0.0,
            ],
            'ingredients' => $ingRows, 'store_distribution' => $dist,
        ];
    }

    /**
     * Section E: Inventory Intelligence Summary & Stock Control Table.
     *
     * @return array<string, mixed>
     */
    public function getInventoryIntelligence(int $tenantId, ?int $storeId): array
    {
        if ($storeId !== null) {
            $stockExpr = 'COALESCE(psb.quantity, p.stock, 0)';
            $minExpr = 'COALESCE(NULLIF(psb.min_stock_level, 0), 10)';
            $costExpr = 'COALESCE(NULLIF(psb.average_unit_cost, 0), p.standard_cost, 0)';

            $base = DB::table('products as p')
                ->leftJoin('product_stock_balances as psb', function ($join) use ($tenantId, $storeId): void {
                    $join->on('psb.product_id', '=', 'p.id')
                        ->where('psb.tenant_id', '=', $tenantId)
                        ->where('psb.store_id', '=', $storeId);
                })
                ->where('p.tenant_id', $tenantId)
                ->where('p.is_active', true);
        } else {
            $psbAgg = DB::table('product_stock_balances')
                ->where('tenant_id', $tenantId)
                ->selectRaw('product_id, SUM(quantity) as qty, MAX(NULLIF(min_stock_level, 0)) as min_s, AVG(NULLIF(average_unit_cost, 0)) as avg_cost')
                ->groupBy('product_id');

            $stockExpr = 'COALESCE(psb_agg.qty, p.stock, 0)';
            $minExpr = 'COALESCE(psb_agg.min_s, 10)';
            $costExpr = 'COALESCE(psb_agg.avg_cost, p.standard_cost, 0)';

            $base = DB::table('products as p')
                ->leftJoinSub($psbAgg, 'psb_agg', fn ($join) => $join->on('psb_agg.product_id', '=', 'p.id'))
                ->where('p.tenant_id', $tenantId)
                ->where('p.is_active', true);
        }

        $agg = (clone $base)->selectRaw(
            'COUNT(*) as total_skus, '.
            "COALESCE(SUM(CASE WHEN {$stockExpr} <= 0 THEN 1 ELSE 0 END), 0) as out_of_stock_count, ".
            "COALESCE(SUM(CASE WHEN {$stockExpr} > 0 AND {$stockExpr} <= {$minExpr} THEN 1 ELSE 0 END), 0) as low_stock_count, ".
            "COALESCE(SUM({$stockExpr} * {$costExpr}), 0) as valuation"
        )->first();

        $total = (int) ($agg->total_skus ?? 0);
        $out = (int) ($agg->out_of_stock_count ?? 0);
        $low = (int) ($agg->low_stock_count ?? 0);
        $val = (float) ($agg->valuation ?? 0);

        $ctrl = (clone $base)
            ->leftJoin('categories as c', fn ($j) => $j->on('p.category_id', '=', 'c.id')->on('p.tenant_id', '=', 'c.tenant_id'))
            ->whereRaw("{$stockExpr} <= {$minExpr}")
            ->select(
                'p.id',
                'p.product_code as sku',
                'p.product_name as name',
                DB::raw("COALESCE(c.category_name, 'Umum') as cat_name"),
                DB::raw("{$stockExpr} as stock"),
                DB::raw("{$minExpr} as min_s")
            )
            ->limit(8)
            ->get();

        $table = [];
        foreach ($ctrl as $it) {
            $st = (int) $it->stock <= 0 ? 'out_of_stock' : 'low_stock';
            $table[] = [
                'product_id' => $it->id, 'sku' => $it->sku, 'name' => $it->name, 'category' => $it->cat_name,
                'current_stock' => (int) $it->stock, 'min_stock' => (int) $it->min_s, 'status' => $st,
                'action' => $st === 'out_of_stock' ? 'Buat PO Segera' : 'Restock Cabang', 'deep_link' => '/inventory/opnames',
            ];
        }

        return [
            'summary' => [
                'total_skus' => $total, 'low_stock_count' => $low, 'out_of_stock_count' => $out, 'valuation' => $val,
                'valuation_formatted' => 'Rp '.number_format($val, 0, ',', '.'), 'fast_moving_count' => max(0, $total - $low - $out), 'slow_moving_count' => $low,
            ],
            'stock_control_table' => $table,
        ];
    }

    /**
     * Section F: Recent Transactions Table.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getRecentTransactions(int $tenantId, ?int $storeId, array $filters = [], int $limit = 10, int $page = 1): array
    {
        $baseOrders = DB::table('orders as o')
            ->where('o.tenant_id', $tenantId);
        if ($storeId !== null) {
            $baseOrders->where('o.store_id', $storeId);
        }

        $offset = max(0, ($page - 1) * $limit);
        $rawOrders = (clone $baseOrders)
            ->select('o.id', 'o.store_id', 'o.user_id', 'o.customer_id', 'o.order_code', 'o.order_date', 'o.created_at', 'o.order_amount', 'o.payment_method', 'o.order_status')
            ->orderByDesc('o.created_at')
            ->orderByDesc('o.id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        if ($page === 1 && $rawOrders->count() < $limit) {
            $total = $rawOrders->count();
        } else {
            $countKey = "pos:dash:tx_total:{$tenantId}:".($storeId ?? 'all');
            $total = (int) \Illuminate\Support\Facades\Cache::remember($countKey, 60, fn (): int => (int) (clone $baseOrders)->count());
        }

        $storeIds = $rawOrders->pluck('store_id')->filter()->unique()->all();
        $userIds = $rawOrders->pluck('user_id')->filter()->unique()->all();
        $customerIds = $rawOrders->pluck('customer_id')->filter()->unique()->all();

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
                'customer_name' => $r->customer_id ? ($customersMap[$r->customer_id] ?? 'Pelanggan Umum') : 'Pelanggan Umum',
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
    public function getTransactionReceiptDetail(int $tenantId, int $orderId): array
    {
        $o = DB::table('orders as o')->leftJoin('stores as s', fn ($j) => $j->on('o.store_id', '=', 's.id')->on('o.tenant_id', '=', 's.tenant_id'))
            ->leftJoin('users as u', fn ($j) => $j->on('o.user_id', '=', 'u.id')->on('o.tenant_id', '=', 'u.tenant_id'))
            ->leftJoin('customers as c', fn ($j) => $j->on('o.customer_id', '=', 'c.id')->on('o.tenant_id', '=', 'c.tenant_id'))
            ->where('o.tenant_id', $tenantId)->where('o.id', $orderId)
            ->select('o.*', 's.name as s_name', 'u.name as u_name', 'c.name as c_name')->first();
        if (! $o) {
            return ['order' => null, 'items' => [], 'tenders' => [], 'gl_journal' => null];
        }

        $items = DB::table('order_items as oi')->leftJoin('products as p', fn ($j) => $j->on('oi.product_id', '=', 'p.id')->on('oi.tenant_id', '=', 'p.tenant_id'))
            ->where('oi.tenant_id', $tenantId)->where('oi.order_id', $orderId)->select('oi.*', 'p.product_name as p_name', 'p.product_code as sku')->get();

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

        $tenders = DB::table('payments')->where('tenant_id', $tenantId)->where('order_id', $orderId)->whereIn('status', ['captured', 'settled', 'success'])->get();

        $j = $this->tenantContext->runAs(
            $tenantId,
            $this->tenantContext->getStoreId(),
            fn (): ?JournalEntry => JournalEntry::where('tenant_id', $tenantId)
                ->where(fn ($sub) => $sub->where('source_id', $orderId)->orWhere('source_number', $o->order_code))
                ->with('lines.account')
                ->first()
        );

        $journalData = null;
        if ($j) {
            $jLines = [];
            foreach ($j->lines as $jl) {
                $jLines[] = ['account_code' => $jl->account->code ?? '1000', 'account_name' => $jl->account->name ?? 'Kas / Kasir', 'debit' => (float) $jl->debit_amount, 'credit' => (float) $jl->credit_amount];
            }
            $journalData = ['journal_number' => $j->journal_number, 'status' => $j->status->value ?? 'POSTED', 'total_debit' => (float) $j->total_debit, 'total_credit' => (float) $j->total_credit, 'lines' => $jLines];
        }

        return [
            'order' => [
                'id' => $o->id, 'order_code' => $o->order_code, 'date_time' => Carbon::parse($o->created_at)->format('d M Y, H:i:s'),
                'store_name' => $o->s_name, 'cashier_name' => $o->u_name, 'customer_name' => $o->c_name, 'table_number' => $o->table_number ?? '-',
                'subtotal' => (float) $o->subtotal_amount, 'subtotal_formatted' => 'Rp '.number_format((float) $o->subtotal_amount, 0, ',', '.'),
                'discount' => (float) ($o->discount_amount ?? 0), 'discount_formatted' => 'Rp '.number_format((float) ($o->discount_amount ?? 0), 0, ',', '.'),
                'total' => (float) $o->order_amount, 'total_formatted' => 'Rp '.number_format((float) $o->order_amount, 0, ',', '.'),
                'payment_method' => strtoupper((string) ($o->payment_method ?? 'CASH')),
            ],
            'items' => $lines, 'tenders' => $tenders->toArray(), 'gl_journal' => $journalData,
        ];
    }

    /**
     * Section G: Operational Alerts & Business Insights.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOperationalAlerts(int $tenantId, ?int $storeId): array
    {
        $alerts = [];
        $outCount = (int) DB::table('products')->where('tenant_id', $tenantId)->where('is_active', true)->where('stock', '<=', 0)->count();
        if ($outCount > 0) {
            $alerts[] = [
                'id' => 'alert_stockout',
                'severity' => 'critical',
                'type' => 'critical',
                'title' => "Peringatan Stok Habis: Central Kitchen & Warehouse ({$outCount} SKUs Stockout)",
                'what' => "Sebanyak {$outCount} produk aktif mencatat sisa stok 0 unit di gudang dan outlet cabang.",
                'why' => 'Lead time supplier 48 jam. Berisiko menyebabkan pesanan menu tidak dapat dipenuhi kasir.',
                'action_text' => 'Buka Purchase Order & Restock',
                'action_label' => 'Buka Purchase Order & Restock',
                'action_url' => '/inventory/opnames',
            ];
        }

        $shiftQ = DB::table('shifts')->where('tenant_id', $tenantId)->whereNull('closed_at');
        if ($storeId !== null) {
            $shiftQ->where('store_id', $storeId);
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

        $pendingVoid = (int) DB::table('orders')->where('tenant_id', $tenantId)->where('order_status', 'void_pending')->count();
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

        // Strategic telemetry insights matching Canvas
        $now = Carbon::now('Asia/Jakarta');
        $targetQ = DB::table('store_targets')->where('tenant_id', $tenantId)->where('target_period', $now->format('Y-m'));
        if ($storeId !== null) {
            $targetQ->where('store_id', $storeId);
        }
        $targetAmt = (float) $targetQ->sum('target_net_sales');
        if ($targetAmt > 0) {
            $actualQ = DB::table('orders')->where('tenant_id', $tenantId)->whereBetween('order_date', [$now->copy()->startOfMonth()->toDateString(), $now->toDateString()])->whereIn('order_status', ['paid', 'completed']);
            if ($storeId !== null) {
                $actualQ->where('store_id', $storeId);
            }
            $actualNet = (float) $actualQ->sum(DB::raw('subtotal_amount - discount_amount'));
            $pacePct = round(($actualNet / $targetAmt) * 100, 1);
            if ($pacePct < 85.0) {
                $alerts[] = [
                    'id' => 'insight_pace',
                    'severity' => 'warning',
                    'type' => 'warning',
                    'title' => 'Pencapaian Target Penjualan Bulan Berjalan (MTD) Membutuhkan Akselerasi Promo',
                    'what' => "Capaian penjualan bulan berjalan (MTD) berada di {$pacePct}% dari target bulanan (Rp ".number_format($actualNet, 0, ',', '.').' dari Rp '.number_format($targetAmt, 0, ',', '.').').',
                    'why' => 'Diperlukan optimasi promosi jam sepi (afternoon & dinner) untuk mengejar run-rate akhir bulan.',
                    'action_text' => 'Atur Target & Strategi Promo',
                    'action_label' => 'Atur Target & Strategi Promo',
                    'action_url' => '/discounts',
                ];
            }
        }

        return $alerts;
    }

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    protected function resolvePeriodDateRange(string $period): array
    {
        $now = Carbon::now('Asia/Jakarta');

        return match ($period) {
            'today' => ['start' => $now->copy()->startOfDay(), 'end' => $now->copy()->endOfDay()],
            '7d' => ['start' => $now->copy()->subDays(6)->startOfDay(), 'end' => $now->copy()->endOfDay()],
            '14d' => ['start' => $now->copy()->subDays(13)->startOfDay(), 'end' => $now->copy()->endOfDay()],
            'this_month' => ['start' => $now->copy()->startOfMonth(), 'end' => $now->copy()->endOfMonth()],
            'last_month' => ['start' => $now->copy()->subMonth()->startOfMonth(), 'end' => $now->copy()->subMonth()->endOfMonth()],
            'this_year' => ['start' => $now->copy()->startOfYear(), 'end' => $now->copy()->endOfYear()],
            default => ['start' => $now->copy()->subDays(29)->startOfDay(), 'end' => $now->copy()->endOfDay()],
        };
    }
}
