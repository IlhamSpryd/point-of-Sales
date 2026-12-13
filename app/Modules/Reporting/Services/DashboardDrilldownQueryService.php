<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Modules\Reporting\Services\Providers\SalesAndPosMetricProvider;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Service untuk menangani query data drilldown interaktif (slide-over drawers)
 * pada Executive Dashboard Apeiron Systems.
 * Memenuhi SLA < 200ms dengan indexing tenant_id dan fail-closed multi-tenancy.
 */
class DashboardDrilldownQueryService
{
    public function __construct(
        protected DashboardOverviewQueryService $overviewQueryService,
        protected MetricRegistry $metricRegistry,
    ) {}

    /**
     * Detail analitik penjualan untuk satu tanggal spesifik.
     *
     * @return array<string, mixed>
     */
    public function getDateSalesDrilldown(int $tenantId, int|array|null $storeId, string $date, ?string $endDate = null, ?int $companyId = null): array
    {
        $dateCarbon = Carbon::parse($date, 'Asia/Jakarta')->startOfDay();
        $endCarbon = Carbon::parse($endDate ?? $date, 'Asia/Jakarta')->endOfDay();
        abort_if($dateCarbon->diffInDays($endCarbon) > 366, 422);
        $dateStr = $dateCarbon->toDateString();
        $dateBounds = [$dateStr, $endCarbon->toDateString()];
        $saleDate = SalesAndPosMetricProvider::saleBusinessDateSql('o.');

        $query = DB::table('orders as o')
            ->where('o.tenant_id', $tenantId)
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))
            ->whereBetween(DB::raw($saleDate), $dateBounds);

        if ($storeId !== null) {
            $query->whereIn('o.store_id', (array) $storeId);
        }

        $orders = (clone $query)
            ->leftJoin('stores as s', fn ($j) => $j->on('o.store_id', '=', 's.id')->on('o.tenant_id', '=', 's.tenant_id'))
            ->leftJoin('customers as c', fn ($j) => $j->on('o.customer_id', '=', 'c.id')->on('o.tenant_id', '=', 'c.tenant_id'))
            ->select(
                'o.id',
                'o.order_code',
                'o.created_at',
                'o.order_amount',
                'o.order_status',
                'o.payment_method',
                DB::raw("COALESCE(s.name, 'Main Outlet') as store_name"),
                DB::raw("COALESCE(c.name, 'Walk-in Customer') as customer_name")
            )
            ->orderByDesc('o.created_at')
            ->limit(15)
            ->get();

        $sales = $this->metricRegistry->computeAccrualDailySales($dateCarbon, $endCarbon, $storeId, $tenantId, $companyId);
        $totalOrders = array_sum(array_column($sales, 'order_count'));
        $totalGross = $totalNet = $totalDiscount = '0.00';
        foreach ($sales as $day) {
            $totalGross = bcadd($totalGross, $day['gross_sales'], 2);
            $totalNet = bcadd($totalNet, $day['net_sales'], 2);
            $totalDiscount = bcadd($totalDiscount, $day['discounts'], 2);
        }
        $totalTax = (float) (clone $query)->sum('o.tax_amount');
        $aov = (float) $this->metricRegistry->calculateAverageOrderValue($totalNet, $totalOrders);

        // Distribusi 24 jam (WIB)
        $hourlyRaw = (clone $query)
            ->select(
                DB::raw('HOUR(CONVERT_TZ(created_at, "+00:00", "+07:00")) as hr'),
                DB::raw('COUNT(*) as tx_count'),
                DB::raw('COALESCE(SUM(order_amount), 0) as total_net')
            )
            ->groupBy('hr')
            ->pluck('total_net', 'hr')
            ->toArray();

        $hourly = [];
        for ($h = 0; $h < 24; $h++) {
            $hourly[] = [
                'hour' => sprintf('%02d:00', $h),
                'amount' => (float) ($hourlyRaw[$h] ?? 0.0),
            ];
        }

        // Top 5 Produk Terjual pada Hari Tersebut
        $topProducts = DB::table('order_items as oi')
            ->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id'))
            ->leftJoin('products as pr', fn ($j) => $j->on('oi.product_id', '=', 'pr.id')->on('oi.tenant_id', '=', 'pr.tenant_id'))
            ->where('oi.tenant_id', $tenantId)
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))
            ->whereBetween(DB::raw($saleDate), $dateBounds)
            ->when($storeId !== null, fn ($q) => $q->whereIn('o.store_id', (array) $storeId))
            ->select(
                DB::raw("COALESCE(oi.product_name_snapshot, pr.product_name, 'Product') as product_name"),
                DB::raw('SUM(oi.qty) as total_qty'),
                DB::raw('COALESCE(SUM(oi.order_subtotal), 0) as total_sales')
            )
            ->groupBy(DB::raw("COALESCE(oi.product_name_snapshot, pr.product_name, 'Product')"))
            ->orderByDesc('total_sales')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'name' => (string) $r->product_name,
                'qty' => (int) $r->total_qty,
                'sales' => (float) $r->total_sales,
            ])
            ->toArray();

        return [
            'date' => $dateCarbon->isSameDay($endCarbon)
                ? $dateCarbon->translatedFormat('l, d F Y')
                : $dateCarbon->translatedFormat('d F Y').' – '.$endCarbon->translatedFormat('d F Y'),
            'date_raw' => $dateStr,
            'end_date' => $endCarbon->toDateString(),
            'summary' => [
                'total_orders' => $totalOrders,
                'gross_sales' => (float) $totalGross,
                'net_sales' => (float) $totalNet,
                'discount' => (float) $totalDiscount,
                'tax' => $totalTax,
                'aov' => $aov,
            ],
            'hourly' => $hourly,
            'top_products' => $topProducts,
            'orders' => $orders->map(fn ($o) => [
                'id' => $o->id,
                'order_number' => $o->order_code ?? ('#'.$o->id),
                'time' => Carbon::parse($o->created_at, 'UTC')->setTimezone('Asia/Jakarta')->format('d M H:i'),
                'customer' => $o->customer_name,
                'store' => $o->store_name,
                'payment_method' => strtoupper((string) ($o->payment_method ?? 'Unknown')),
                'amount' => (float) $o->order_amount,
                'status' => $o->order_status,
            ])->toArray(),
        ];
    }

    /**
     * Detail pesanan untuk slot hari dan jam tertentu dari demand heatmap.
     *
     * @return array<string, mixed>
     */
    public function getHourlyOrdersDrilldown(int $tenantId, int|array|null $storeId, int $dayOfWeek, int $hour, string $period = '30d', ?int $companyId = null): array
    {
        $range = $this->overviewQueryService->resolveDateRange($period);
        $daysNameMap = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $dayLabel = $daysNameMap[$dayOfWeek % 7] ?? 'Hari';
        $timeLabel = sprintf('%02d:00 - %02d:59 WIB', $hour, $hour);

        $weekday = ($dayOfWeek + 6) % 7;
        [$dayExpression, $hourExpression] = $this->overviewQueryService->orderWeekdayAndHourSql();

        $ordersQuery = DB::table('orders as o')
            ->where('o.tenant_id', $tenantId)
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))
            ->whereBetween('o.order_date', [$range['start']->toDateString(), $range['end']->toDateString()])
            ->whereIn('o.order_status', ['paid', 'completed'])
            ->whereRaw("{$dayExpression} = ?", [$weekday])
            ->whereRaw("{$hourExpression} = ?", [$hour]);

        if ($storeId !== null) {
            $ordersQuery->whereIn('o.store_id', (array) $storeId);
        }

        $totalCount = (clone $ordersQuery)->count();
        $totalRevenue = (float) (clone $ordersQuery)->sum('o.order_amount');
        $avgTicket = $totalCount > 0 ? round($totalRevenue / $totalCount, 2) : 0.0;

        $orders = (clone $ordersQuery)
            ->leftJoin('stores as s', fn ($j) => $j->on('o.store_id', '=', 's.id')->on('o.tenant_id', '=', 's.tenant_id'))
            ->leftJoin('customers as c', fn ($j) => $j->on('o.customer_id', '=', 'c.id')->on('o.tenant_id', '=', 'c.tenant_id'))
            ->select(
                'o.id',
                'o.order_code',
                'o.order_date',
                'o.created_at',
                'o.order_amount',
                'o.payment_method',
                DB::raw("COALESCE(s.name, 'Outlet') as store_name"),
                DB::raw("COALESCE(c.name, 'Walk-in') as customer_name")
            )
            ->orderByDesc('o.created_at')
            ->limit(12)
            ->get();

        // Top items pada window waktu ini
        $popularItems = DB::table('order_items as oi')
            ->join('orders as o', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.tenant_id', '=', 'o.tenant_id'))
            ->leftJoin('products as pr', fn ($j) => $j->on('oi.product_id', '=', 'pr.id')->on('oi.tenant_id', '=', 'pr.tenant_id'))
            ->where('oi.tenant_id', $tenantId)
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId))
            ->whereBetween('o.order_date', [$range['start']->toDateString(), $range['end']->toDateString()])
            ->whereIn('o.order_status', ['paid', 'completed'])
            ->whereRaw("{$dayExpression} = ?", [$weekday])
            ->whereRaw("{$hourExpression} = ?", [$hour])
            ->when($storeId !== null, fn ($q) => $q->whereIn('o.store_id', (array) $storeId))
            ->select(
                DB::raw("COALESCE(oi.product_name_snapshot, pr.product_name, 'Product') as product_name"),
                DB::raw('SUM(oi.qty) as qty'),
                DB::raw('COALESCE(SUM(oi.order_subtotal), 0) as total')
            )
            ->groupBy(DB::raw("COALESCE(oi.product_name_snapshot, pr.product_name, 'Product')"))
            ->orderByDesc('qty')
            ->limit(5)
            ->get();

        return [
            'slot_title' => "{$dayLabel}, {$timeLabel}",
            'day_name' => $dayLabel,
            'time_range' => $timeLabel,
            'summary' => [
                'transaction_count' => $totalCount,
                'total_revenue' => $totalRevenue,
                'avg_ticket' => $avgTicket,
                'velocity_rating' => $totalCount > 50 ? 'PEAK' : ($totalCount > 20 ? 'HIGH' : 'NORMAL'),
            ],
            'popular_items' => $popularItems->map(fn ($i) => [
                'name' => (string) $i->product_name,
                'qty' => (int) $i->qty,
                'total' => (float) $i->total,
            ])->toArray(),
            'orders' => $orders->map(fn ($o) => [
                'id' => $o->id,
                'order_number' => $o->order_code ?? ('#'.$o->id),
                'date' => Carbon::parse($o->order_date)->format('d M Y'),
                'time' => Carbon::parse($o->created_at)->setTimezone('Asia/Jakarta')->format('H:i'),
                'customer' => $o->customer_name,
                'store' => $o->store_name,
                'amount' => (float) $o->order_amount,
                'payment_method' => strtoupper((string) ($o->payment_method ?? 'CASH')),
            ])->toArray(),
        ];
    }

    /**
     * Detail kanal pembayaran (QRIS, Card, Cash, Transfer).
     *
     * @return array<string, mixed>
     */
    public function getPaymentMethodDrilldown(int $tenantId, int|array|null $storeId, string $method, string $period = '30d', ?string $date = null, string $metric = 'revenue', ?int $companyId = null): array
    {
        $range = $this->overviewQueryService->resolveDateRange($period);
        $channels = DashboardTenderQuery::labels();
        $channel = isset($channels[$method]) ? $method : array_search($method, $channels, true);
        abort_if($channel === false, 422);
        $query = DashboardTenderQuery::query($tenantId, $storeId, $range['start'], $range['end'], $channel, $companyId);
        if ($date !== null) {
            $query->whereRaw(DashboardTenderQuery::captureDaySql().' = ?', [$date]);
        }

        $totals = (clone $query)->selectRaw('COUNT(*) as payment_count, COUNT(DISTINCT p.order_id) as unique_orders, COALESCE(SUM(p.amount), 0) as amount')->first();
        $totalAmount = (float) $totals->amount;
        $txCount = (int) $totals->payment_count;
        $avgTicket = (float) $this->metricRegistry->calculateAverageOrderValue($totals->amount, $txCount);

        // Breakdown per Store
        $storeBreakdown = (clone $query)
            ->leftJoin('stores as s', fn ($join) => $join->on('o.store_id', '=', 's.id')->on('o.tenant_id', '=', 's.tenant_id'))
            ->select('s.name as store_name', DB::raw('COUNT(*) as count'), DB::raw('SUM(p.amount) as amount'))
            ->groupBy('s.id', 's.name')
            ->orderByDesc('amount')
            ->get();

        // 10 Transaksi Terakhir
        $recentTx = (clone $query)
            ->select('p.id', 'o.order_code', 'p.amount')
            ->selectRaw(DashboardTenderQuery::captureTimeWibSql().' AS captured_at_wib')
            ->orderByDesc('p.captured_at')->orderByDesc('p.id')
            ->limit(10)
            ->get();

        return [
            'method_name' => $channels[$channel],
            'date' => $date,
            'metric' => $metric,
            'summary' => [
                'total_volume' => $totalAmount,
                'tx_count' => $txCount,
                'unique_orders' => (int) $totals->unique_orders,
                'avg_ticket' => $avgTicket,
            ],
            'stores' => $storeBreakdown->map(fn ($sb) => [
                'store_name' => (string) ($sb->store_name ?? 'Pusat'),
                'count' => (int) $sb->count,
                'amount' => (float) $sb->amount,
            ])->toArray(),
            'recent_transactions' => $recentTx->map(function ($tx): array {
                $capture = Carbon::parse($tx->captured_at_wib, 'Asia/Jakarta');

                return [
                    'id' => $tx->id,
                    'order_number' => $tx->order_code ?? ('#'.$tx->id),
                    'date' => $capture->format('d M Y'),
                    'time' => $capture->format('H:i'),
                    'amount' => (float) $tx->amount,
                ];
            })->toArray(),
        ];
    }

    /**
     * Detail Waterfall Bridge Step.
     *
     * @return array<string, mixed>
     */
    public function getWaterfallStepDrilldown(int $tenantId, int|array|null $storeId, string $step, string $period = '30d', bool $hasMarginPermission = false, ?int $companyId = null): array
    {
        $bridge = $this->overviewQueryService->getRevenueWaterfallBridge($tenantId, $storeId, $period, $hasMarginPermission, $companyId);
        $stepData = collect($bridge['steps'] ?? [])->firstWhere('label', $step)
            ?? collect($bridge['steps'] ?? [])->firstWhere('step', $step);
        abort_if($stepData === null, 404);

        return [
            'step' => $step,
            'step_data' => $stepData,
            'period' => $period,
            'explanation' => match (strtolower($step)) {
                'gross sales' => 'Total nilai pesanan kotor sebelum potongan diskon, promosi, atau retur.',
                'discounts', 'promotions' => 'Akumulasi diskon item, voucher kampanye, dan potongan harga manual.',
                'returns', 'refunds' => 'Total pengembalian dana atau retur barang yang disetujui.',
                'cogs', 'hpp' => 'Harga Pokok Penjualan yang dialokasikan berdasarkan resep BOM dan HPP tercatat.',
                default => 'Nilai kontribusi bersih pada periode berjalan.',
            },
        ];
    }
}
