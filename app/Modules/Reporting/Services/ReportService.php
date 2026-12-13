<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Core\Context\TenantContext;
use App\Enums\ExportTaskStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatusEnum;
use App\Exports\SalesExport;
use App\Jobs\ProcessInventoryLedgerExportJob;
use App\Jobs\ProcessSalesReportExportJob;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\CashierPinService;
use App\Modules\Reporting\Models\ExportTask;
use App\Modules\Sales\Models\EodSettlement;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\PaymentAttempt;
use App\Modules\Sales\Models\PaymentRefund;
use App\Modules\Sales\Models\Shift;
use App\Platform\Audit\AuditLoggerInterface;
use App\Platform\Exports\StreamingExportDriver;
use App\Platform\Money\OfflineCashVarianceSummary;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportService
{
    // FIX (M6-B-002): a crafted ?start=...\&end=... on /reports/sales let
    // any caller of AsyncExportButton request a full-history export,
    // reliably reproducing the memory-exhaustion risk fixed in M6-B-001.
    private const MAX_EXPORT_RANGE_DAYS = 366;

    public const MAX_SYNC_EXPORT_ROWS = StreamingExportDriver::MAX_SYNC_EXPORT_ROWS;

    /**
     * Method ini generik: bisa dipanggil untuk rentang tanggal APAPUN
     * (harian/mingguan/bulanan/custom), cukup ganti parameter $start dan $end.
     */
    public function getSalesSummary(Carbon $start, Carbon $end, ?bool $allStores = null): object
    {
        $tenantContext = app(TenantContext::class);
        $user = auth()->user();
        $isOwner = $user?->role !== null && ($user->role->name === 'Owner' || $user->role->is_admin);
        $isAll = $allStores ?? (
            $isOwner &&
            (session('active_store_id') === 'all' || session('active_store_id') === null)
        );
        $orderQuery = $isAll ? Order::allStores() : Order::query();

        $summary = (clone $orderQuery)->whereBetween('order_date', [$start, $end])
            ->where('order_status', OrderStatus::Paid->value)
            ->selectRaw('COALESCE(SUM(order_amount), 0) as total, COUNT(*) as count')
            ->first();

        return $summary ?? (object) ['total' => 0, 'count' => 0];
    }

    /**
     * Mengambil daftar pesanan berstatus paid terbaru dalam rentang tanggal tertentu.
     *
     * @return LengthAwarePaginator<int, Order>
     */
    public function getRecentPaidOrders(Carbon $start, Carbon $end, int $perPage = 15, ?bool $allStores = null): LengthAwarePaginator
    {
        $tenantContext = app(TenantContext::class);
        $user = auth()->user();
        $isOwner = $user?->role !== null && ($user->role->name === 'Owner' || $user->role->is_admin);
        $isAll = $allStores ?? (
            $isOwner &&
            (session('active_store_id') === 'all' || session('active_store_id') === null)
        );
        $orderQuery = $isAll ? Order::allStores() : Order::query();

        /** @var LengthAwarePaginator<int, Order> $paginator */
        $paginator = (clone $orderQuery)->with(['user', 'store'])
            ->whereBetween('order_date', [$start, $end])
            ->where('order_status', OrderStatus::Paid->value)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return $paginator;
    }

    /**
     * Mengekspor laporan penjualan menggunakan Zero-OOM StreamingExportDriver (P0-06),
     * otomatis mengalihkan ke antrean ExportTask bila melewati MAX_SYNC_EXPORT_ROWS.
     */
    public function exportCsv(Carbon $start, Carbon $end, ?bool $allStores = null): StreamedResponse|JsonResponse|RedirectResponse
    {
        if ($start->diffInDays($end) > self::MAX_EXPORT_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'range' => 'Rentang tanggal ekspor maksimal '.self::MAX_EXPORT_RANGE_DAYS.' hari. Silakan pecah menjadi beberapa ekspor.',
            ]);
        }

        $user = auth()->user();
        $isOwner = $user?->role !== null && ($user->role->name === 'Owner' || $user->role->is_admin);
        $isAll = $allStores ?? (
            $isOwner &&
            (session('active_store_id') === 'all' || session('active_store_id') === null)
        );

        $export = new SalesExport($start, $end, $isAll);
        $rowCount = $export->query()->clone()->reorder()->toBase()->count();

        if ($rowCount > self::MAX_SYNC_EXPORT_ROWS) {
            $task = $this->queueExport($start, $end, $user?->id !== null ? (int) $user->id : null, $isAll);

            return app(StreamingExportDriver::class)->queuedResponse(
                request(),
                [
                    'task_id' => (int) $task->id,
                    'status' => $task->status->value,
                    'status_url' => route('exports.status', $task),
                ],
                $rowCount
            );
        }

        $filename = 'Laporan_Penjualan_'.$start->format('Ymd').'-'.$end->format('Ymd').'.xlsx';

        return $export->streamDownload($filename, 'xlsx');
    }

    /**
     * Versi ASINKRON exportCsv() untuk rentang besar --
     * exportCsv() (sinkron) SENGAJA TIDAK diubah, UI existing (Node 2)
     * masih memakainya untuk rentang kecil. Lihat SYNC ALERT NODE 2.
     */
    public function queueExport(Carbon $start, Carbon $end, ?int $requestedBy = null, ?bool $allStores = null): ExportTask
    {
        if ($start->diffInDays($end) > self::MAX_EXPORT_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'range' => 'Rentang tanggal ekspor maksimal '.self::MAX_EXPORT_RANGE_DAYS.' hari. Silakan pecah menjadi beberapa ekspor.',
            ]);
        }

        $tenantContext = app(TenantContext::class);
        $tenantId = $tenantContext->requireTenantId();
        $user = auth()->user();
        $isOwner = $user?->role !== null && ($user->role->name === 'Owner' || $user->role->is_admin);
        $resolvedAllStores = $allStores ?? (
            $isOwner &&
            (session('active_store_id') === 'all' || session('active_store_id') === null)
        );
        $access = app(ReportingAccess::class);
        abort_unless($user instanceof User && ($requestedBy === null || $requestedBy === $user->id)
            && $access->hasAnalyticsExportEntitlement($tenantId)
            && $access->canReadAnalyticsScope($user, $tenantId, $resolvedAllStores ? null : $tenantContext->requireStoreId()), 403);

        $task = ExportTask::create([
            'requested_by' => $user->id,
            'type' => 'sales_report',
            'parameters' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'all_stores' => $resolvedAllStores,
            ],
            'status' => ExportTaskStatus::Pending,
        ]);

        ProcessSalesReportExportJob::dispatch($task, $tenantId, $task->store_id);

        return $task;
    }

    /**
     * Memasukkan tugas ekspor Kartu Stok / Ledger Mutasi Inventori ke dalam antrean (asinkron).
     */
    public function queueInventoryLedgerExport(
        Carbon $start,
        Carbon $end,
        ?int $requestedBy = null,
        ?int $storeId = null,
        string $itemType = 'all',
        ?int $itemId = null
    ): ExportTask {
        if ($start->diffInDays($end) > self::MAX_EXPORT_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'range' => 'Rentang tanggal ekspor maksimal '.self::MAX_EXPORT_RANGE_DAYS.' hari. Silakan pecah menjadi beberapa ekspor.',
            ]);
        }

        $tenantContext = app(TenantContext::class);
        $tenantId = $tenantContext->requireTenantId();
        $resolvedStoreId = $storeId ?? $tenantContext->getStoreId();
        $actor = auth()->user() ?? User::query()->where('tenant_id', $tenantId)->find($requestedBy);
        $access = app(ReportingAccess::class);
        abort_unless($actor instanceof User && ($requestedBy === null || $requestedBy === $actor->id)
            && $access->hasAnalyticsExportEntitlement($tenantId)
            && $access->canReadInventoryCosts($actor, $tenantId, $resolvedStoreId), 403);

        $task = $tenantContext->runAs($tenantId, $resolvedStoreId, fn (): ExportTask => ExportTask::create([
            'tenant_id' => $tenantId,
            'store_id' => $resolvedStoreId,
            'requested_by' => $actor->id,
            'type' => 'inventory_ledger',
            'parameters' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'store_id' => $resolvedStoreId,
                'item_type' => $itemType,
                'item_id' => $itemId,
            ],
            'status' => ExportTaskStatus::Pending,
        ]), $tenantContext->getCompanyId());

        ProcessInventoryLedgerExportJob::dispatch($task, $tenantId, $task->store_id);

        return $task;
    }

    /**
     * Melakukan penutupan buku akhir hari (End-of-Day / Z-Report Closing).
     */
    public function closeEndOfDay(
        int $tenantId,
        int $storeId,
        string $businessDate,
        int $managerUserId,
        string $pin,
        ?string $notes = null
    ): EodSettlement {
        // 1. Verifikasi PIN Manager/Owner
        app(CashierPinService::class)->verifySupervisorPin($managerUserId, $pin, $tenantId);

        return app(TenantContext::class)->runAs($tenantId, $storeId, fn (): EodSettlement => DB::transaction(function () use ($tenantId, $storeId, $businessDate, $managerUserId, $notes) {
            // 2. Cek apakah sudah pernah ditutup untuk tanggal ini
            $alreadyClosed = EodSettlement::where('tenant_id', $tenantId)
                ->where('store_id', $storeId)
                ->where('business_date', $businessDate)
                ->where('status', EodSettlement::STATUS_CLOSED)
                ->exists();

            if ($alreadyClosed) {
                throw ValidationException::withMessages([
                    'eod' => "End-of-Day untuk tanggal {$businessDate} di cabang ini sudah ditutup sebelumnya.",
                ]);
            }

            // 3. Validasi bahwa SELURUH shift di cabang terkait pada tanggal tersebut sudah closed (AC-5.2)
            $openShiftsCount = Shift::where('tenant_id', $tenantId)
                ->where('store_id', $storeId)
                ->whereDate('opened_at', $businessDate)
                ->where('status', '!=', 'closed')
                ->lockForUpdate()
                ->count();

            if ($openShiftsCount > 0) {
                throw ValidationException::withMessages([
                    'eod' => 'Tidak dapat melakukan End-of-Day closing: masih ada shift yang belum ditutup pada tanggal ini.',
                ]);
            }

            // 4. Validasi tidak ada transaksi pending provider / timeout
            $pendingAttemptsCount = PaymentAttempt::where('tenant_id', $tenantId)
                ->where('store_id', $storeId)
                ->whereDate('created_at', $businessDate)
                ->whereIn('status', [PaymentAttemptStatus::UnknownTimeout, PaymentAttemptStatus::PendingProvider])
                ->count();

            if ($pendingAttemptsCount > 0) {
                throw ValidationException::withMessages([
                    'eod' => 'Masih ada transaksi pembayaran yang berstatus pending/timeout. Selesaikan rekonsiliasi sebelum EOD.',
                ]);
            }

            // 5. Agregasi SQL Order & Penjualan + Varians Sinkronisasi Luring (P2-01, F-04)
            $orderStats = $this->aggregateOrderStats($tenantId, function ($q) use ($storeId, $businessDate): void {
                $q->where('store_id', $storeId)->whereDate('order_date', $businessDate);
            });
            $grossSales = $orderStats['gross_sales'];
            $totalDiscounts = $orderStats['total_discounts'];
            $totalTax = $orderStats['total_tax'];
            $totalServiceCharge = $orderStats['total_service_charge'];
            $totalVoids = $orderStats['total_voids'];

            // Agregasi SQL Refund & Retur
            $totalReturnsRefunds = (float) PaymentRefund::where('tenant_id', $tenantId)
                ->where('store_id', $storeId)
                ->whereDate('created_at', $businessDate)
                ->where('request_status', 'completed')
                ->sum('amount');

            // Net sales = Gross Sales - Total Discounts - Total Returns/Refunds
            $netSales = max(0.00, $grossSales - $totalDiscounts - $totalReturnsRefunds);

            // Agregasi SQL Shift & Kas Laci
            $shiftAgg = Shift::where('tenant_id', $tenantId)
                ->where('store_id', $storeId)
                ->whereDate('opened_at', $businessDate)
                ->where('status', 'closed')
                ->toBase()
                ->selectRaw(
                    'COUNT(*) as total_shifts_count, '.
                    'COALESCE(SUM(expected_cash), 0) as expected_cash_total, '.
                    'COALESCE(SUM(closing_balance), 0) as counted_cash_total, '.
                    'COALESCE(SUM(cash_difference), 0) as cash_discrepancy_total'
                )
                ->first();

            $totalShiftsCount = (int) ($shiftAgg->total_shifts_count ?? 0);
            $expectedCashTotal = (float) ($shiftAgg->expected_cash_total ?? 0);
            $countedCashTotal = (float) ($shiftAgg->counted_cash_total ?? 0);
            $cashDiscrepancyTotal = (float) ($shiftAgg->cash_discrepancy_total ?? 0);

            // Payment Breakdown Snapshot via SQL GROUP BY
            $paymentRows = Payment::where('tenant_id', $tenantId)
                ->where('store_id', $storeId)
                ->whereDate('created_at', $businessDate)
                ->whereIn('status', [PaymentStatusEnum::Captured, 'settled'])
                ->toBase()
                ->selectRaw('payment_method, COUNT(*) as tx_count, COALESCE(SUM(amount), 0) as tx_total')
                ->groupBy('payment_method')
                ->get();

            $paymentBreakdown = [];
            foreach ($paymentRows as $row) {
                $paymentBreakdown[(string) $row->payment_method] = [
                    'count' => (int) $row->tx_count,
                    'total' => (float) $row->tx_total,
                ];
            }

            if ($orderStats['offline_variance_orders_count'] > 0 || $orderStats['offline_cash_variance'] !== 0) {
                $paymentBreakdown['offline_cash_variance'] = [
                    'count' => $orderStats['offline_variance_orders_count'],
                    'total' => (float) $orderStats['offline_cash_variance'],
                ];
            }

            // 6. Simpan EOD Settlement
            $eod = EodSettlement::create([
                'tenant_id' => $tenantId,
                'store_id' => $storeId,
                'business_date' => $businessDate,
                'status' => EodSettlement::STATUS_CLOSED,
                'total_shifts_count' => $totalShiftsCount,
                'gross_sales' => $grossSales,
                'total_discounts' => $totalDiscounts,
                'total_returns_refunds' => $totalReturnsRefunds,
                'total_voids' => $totalVoids,
                'net_sales' => $netSales,
                'total_tax' => $totalTax,
                'total_service_charge' => $totalServiceCharge,
                'expected_cash_total' => $expectedCashTotal,
                'counted_cash_total' => $countedCashTotal,
                'cash_discrepancy_total' => $cashDiscrepancyTotal,
                'payment_breakdown_snapshot' => $paymentBreakdown,
                'closed_by_user_id' => $managerUserId,
                'closed_at' => now(),
                'notes' => $notes,
            ]);

            app(AuditLoggerInterface::class)->log(
                tenantId: $tenantId,
                action: 'store.eod_closed',
                userId: $managerUserId,
                storeId: $storeId,
                subjectType: EodSettlement::class,
                subjectId: $eod->id,
                description: "End-of-Day untuk tanggal {$businessDate} cabang {$storeId} ditutup oleh Manager #{$managerUserId}",
                metadata: [
                    'business_date' => $businessDate,
                    'net_sales' => $netSales,
                    'total_shifts' => $totalShiftsCount,
                    'cash_discrepancy' => $cashDiscrepancyTotal,
                    'offline_cash_variance' => $orderStats['offline_cash_variance'],
                    'offline_variance_orders_count' => $orderStats['offline_variance_orders_count'],
                ]
            );

            return $eod;
        }));
    }

    /**
     * Mengambil ringkasan detail penjualan untuk EOD dan pelaporan.
     *
     * @return array<string, float|int>
     */
    public function getDetailedSalesSummary(Carbon $start, Carbon $end, ?int $storeId = null): array
    {
        $tenantId = app(TenantContext::class)->requireTenantId();

        $orderStats = $this->aggregateOrderStats($tenantId, function ($q) use ($start, $end, $storeId): void {
            $q->whereBetween('order_date', [$start, $end]);
            if ($storeId !== null) {
                $q->where('store_id', $storeId);
            }
        });

        $refundQuery = PaymentRefund::where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->where('request_status', 'completed');

        if ($storeId !== null) {
            $refundQuery->where('store_id', $storeId);
        }

        $totalReturnsRefunds = (float) $refundQuery->sum('amount');
        $netSales = max(0.00, $orderStats['gross_sales'] - $orderStats['total_discounts'] - $totalReturnsRefunds);

        return [
            'gross_sales' => $orderStats['gross_sales'],
            'total_discounts' => $orderStats['total_discounts'],
            'total_voids' => $orderStats['total_voids'],
            'total_returns_refunds' => $totalReturnsRefunds,
            'net_sales' => $netSales,
            'total_tax' => $orderStats['total_tax'],
            'total_service_charge' => $orderStats['total_service_charge'],
            'paid_orders_count' => $orderStats['paid_orders_count'],
            'voided_orders_count' => $orderStats['voided_orders_count'],
            'offline_cash_variance' => $orderStats['offline_cash_variance'],
            'offline_variance_orders_count' => $orderStats['offline_variance_orders_count'],
        ];
    }

    /**
     * Aggregates paid/voided orders and offline cash sync variances strictly via SQL (P2-01, F-04).
     *
     * @param  callable(\Illuminate\Database\Eloquent\Builder<\App\Modules\Sales\Models\Order>): void  $scope
     * @return array{
     *     gross_sales: float,
     *     total_discounts: float,
     *     total_tax: float,
     *     total_service_charge: float,
     *     total_voids: float,
     *     paid_orders_count: int,
     *     voided_orders_count: int,
     *     offline_cash_variance: int,
     *     offline_variance_orders_count: int
     * }
     */
    private function aggregateOrderStats(int $tenantId, callable $scope): array
    {
        $baseQuery = Order::query()->where('tenant_id', $tenantId);
        $scope($baseQuery);

        $rows = (clone $baseQuery)
            ->toBase()
            ->whereIn('order_status', [OrderStatus::Paid->value, OrderStatus::Void->value])
            ->selectRaw(
                'order_status, COUNT(*) as orders_count, '.
                'COALESCE(SUM(subtotal_amount), 0) as gross_sales, '.
                'COALESCE(SUM(discount_amount), 0) as total_discounts, '.
                'COALESCE(SUM(tax_amount), 0) as total_tax, '.
                'COALESCE(SUM(service_charge_amount), 0) as total_service_charge, '.
                'COALESCE(SUM(order_amount), 0) as total_order_amount'
            )
            ->groupBy('order_status')
            ->get()
            ->keyBy('order_status');

        $paid = $rows->get(OrderStatus::Paid->value);
        $void = $rows->get(OrderStatus::Void->value);

        $varianceRefs = (clone $baseQuery)
            ->where('order_status', OrderStatus::Paid->value)
            ->where('is_offline_sync', true)
            ->where('source_reference', 'like', '%[OFFLINE CATALOG VARIANCE:%')
            ->pluck('source_reference');

        $offlineSummary = OfflineCashVarianceSummary::fromReferences($varianceRefs);

        return [
            'gross_sales' => (float) ($paid->gross_sales ?? 0),
            'total_discounts' => (float) ($paid->total_discounts ?? 0),
            'total_tax' => (float) ($paid->total_tax ?? 0),
            'total_service_charge' => (float) ($paid->total_service_charge ?? 0),
            'total_voids' => (float) ($void->total_order_amount ?? 0),
            'paid_orders_count' => (int) ($paid->orders_count ?? 0),
            'voided_orders_count' => (int) ($void->orders_count ?? 0),
            'offline_cash_variance' => $offlineSummary['offline_cash_variance'],
            'offline_variance_orders_count' => $offlineSummary['offline_variance_orders_count'],
        ];
    }
}
