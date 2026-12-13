<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ExportTaskStatus;
use App\Modules\Reporting\Models\ExportTask;
use App\Modules\Reporting\Services\Analytics\CustomerAnalyticsService;
use App\Modules\Reporting\Services\Analytics\FinancialBiService;
use App\Modules\Reporting\Services\Analytics\InventoryAnalyticsService;
use App\Modules\Reporting\Services\Analytics\SalesAnalyticsService;
use App\Platform\Exports\StreamingExportDriver;
use App\Platform\Tenancy\TenantAwareJob;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProcessAnalyticsExportJob extends TenantAwareJob implements ShouldBeUnique
{
    public int $tries = 2;

    public int $timeout = 600;

    public int $backoff = 10;

    public ?int $storeId = null;

    public function __construct(
        public ExportTask $exportTask,
        ?int $tenantId = null,
        ?int $storeId = null
    ) {
        $resolvedTenantId = $tenantId ?? (int) $exportTask->tenant_id;
        $resolvedStoreId = $storeId ?? $exportTask->store_id;
        $this->storeId = $resolvedStoreId;

        parent::__construct(
            tenantId: $resolvedTenantId,
            companyId: null,
            branchId: $resolvedStoreId,
            actorId: $exportTask->requested_by,
        );

        $this->onQueue('exports');
    }

    public function uniqueId(): string
    {
        return "analytics_{$this->tenantId}_{$this->exportTask->id}";
    }

    protected function execute(): void
    {
        if ($this->exportTask->tenant_id !== null && $this->tenantId !== (int) $this->exportTask->tenant_id) {
            throw new RuntimeException('Tenant ID mismatch between job and task.');
        }

        if ($this->exportTask->status !== ExportTaskStatus::Pending && $this->exportTask->status !== ExportTaskStatus::Processing) {
            return;
        }

        $storeId = $this->exportTask->analyticsStoreId();
        if (! in_array($this->exportTask->type, ExportTask::ANALYTICS_TYPES, true)
            || ! $this->exportTask->canBeProcessed($this->tenantId, $this->branchId)) {
            $this->exportTask->update([
                'status' => ExportTaskStatus::Failed,
                'error_message' => 'Analytics export access is no longer available.',
            ]);

            return;
        }

        if ($this->exportTask->status !== ExportTaskStatus::Processing) {
            $this->exportTask->update(['status' => ExportTaskStatus::Processing]);
        }

        $salesService = app(SalesAnalyticsService::class);
        $inventoryService = app(InventoryAnalyticsService::class);
        $financialService = app(FinancialBiService::class);
        $customerService = app(CustomerAnalyticsService::class);

        $params = $this->exportTask->parameters ?? [];
        $startDate = isset($params['start_date']) ? Carbon::parse((string) $params['start_date']) : Carbon::now()->subDays(30);
        $endDate = isset($params['end_date']) ? Carbon::parse((string) $params['end_date']) : Carbon::now();
        $type = (string) $this->exportTask->type;
        $snapshot = $params['sales_trend_snapshot'] ?? [];

        $dir = "exports/tenant_{$this->tenantId}";
        Storage::disk('local')->makeDirectory($dir);
        $filePath = "{$dir}/analytics-{$type}-".Carbon::now()->format('YmdHis').'-'.$this->exportTask->id.'.csv';
        $fullPath = Storage::disk('local')->path($filePath);

        app(StreamingExportDriver::class)->writeCsvStream(
            $fullPath,
            [],
            function (callable $emit) use ($type, $startDate, $endDate, $storeId, $salesService, $inventoryService, $financialService, $customerService, $snapshot): void {
                switch ($type) {
                    case 'sales_trend_series':
                        $scope = $snapshot['scope'];
                        $emit(['metric', 'grain', 'unit', 'from', 'to', 'branch_scope', 'branch_name', 'company_scope', 'company_name', 'as_of', 'business_date', 'value', 'date_basis']);
                        $metadata = [
                            $scope['metric'], $scope['grain'], $scope['unit'], $scope['from'], $scope['to'],
                            $scope['store_id'] === null ? 'authorized_branches' : 'selected_branch',
                            $snapshot['branch_name'],
                            $scope['company_id'] === null ? 'all_companies_in_scope' : 'selected_company',
                            $snapshot['company_name'],
                            $snapshot['as_of'],
                        ];
                        if ($snapshot['rows'] === []) {
                            $emit([...$metadata, null, null, null]);
                        }
                        foreach ($snapshot['rows'] as $row) {
                            $emit([...$metadata, $row[0], $row[1], $row[2] ?? 'unknown']);
                        }
                        break;

                    case 'sales_analytics':
                        $emit(['METRIK PENJUALAN', 'NILAI']);
                        $trend = $salesService->getSalesTrend($startDate, $endDate, 'daily', $storeId, includeGl: false);
                        $emit(['Total Hari Dianalisis', count($trend)]);
                        $topProducts = $salesService->getTopProducts($startDate, $endDate, $storeId, 20);
                        $emit([]);
                        $emit(['SKU / KODE', 'NAMA PRODUK', 'KATEGORI', 'QTY TERJUAL', 'TOTAL PENDAPATAN', 'KONTRIBUSI %']);
                        foreach ($topProducts as $p) {
                            $emit([$p['sku'], $p['product_name'], $p['category_name'], $p['quantity_sold'], $p['total_revenue'], $p['contribution_pct']]);
                        }
                        break;

                    case 'inventory_analytics':
                        $aging = $inventoryService->getStockAging($storeId);
                        $emit(['ANALISIS UMUR STOK (AGING)', 'JUMLAH ITEM', 'QTY', 'TOTAL VALUASI', 'PERSENTASE %']);
                        foreach ($aging['buckets'] as $bucket) {
                            $emit([$bucket['label'], $bucket['item_count'], $bucket['total_quantity'], $bucket['total_value'], $bucket['percentage']]);
                        }
                        $emit([]);
                        $emit(['STOK MATI (DEAD STOCK)', 'SKU', 'NAMA ITEM', 'QTY', 'BIAYA POKOK', 'MODAL TERTANAM', 'HARI TANPA PENJUALAN', 'REKOMENDASI']);
                        $deadStock = $inventoryService->getDeadStock(30, $storeId);
                        foreach ($deadStock['items'] as $item) {
                            $emit(['', $item['sku'], $item['product_name'], $item['quantity'], $item['unit_cost'], $item['tied_up_capital'], $item['days_without_sale'], $item['recommended_action']]);
                        }
                        break;

                    case 'financial_bi':
                        $pl = $financialService->getProfitAndLossSummary($startDate, $endDate, $storeId);
                        $emit(['RINGKASAN LABA RUGI BUKU BESAR', 'PERIODE', "{$pl['start_date']} s/d {$pl['end_date']}"]);
                        $emit(['Total Pendapatan (Revenue)', $pl['revenue']]);
                        $emit(['Harga Pokok Penjualan (COGS)', $pl['cogs']]);
                        $emit(['Laba Kotor (Gross Profit)', $pl['gross_profit'], "{$pl['gross_margin_pct']}%"]);
                        $emit(['Beban Operasional (OpEx)', $pl['operating_expense']]);
                        $emit(['Laba Operasional (Operating Profit)', $pl['operating_profit'], "{$pl['operating_margin_pct']}%"]);
                        $emit(['Pendapatan Lain-lain', $pl['other_income']]);
                        $emit(['Beban Lain-lain', $pl['other_expense']]);
                        $emit(['Laba Bersih (Net Profit)', $pl['net_profit'], "{$pl['net_margin_pct']}%"]);
                        break;

                    case 'customer_analytics':
                        $clv = $customerService->getCustomerLifetimeValueSummary($storeId);
                        $emit(['CUSTOMER LIFETIME VALUE SUMMARY', 'NILAI']);
                        $emit(['Total Pelanggan Terlacak', $clv['total_tracked_customers']]);
                        $emit(['Total Belanja Pelanggan', $clv['total_customer_revenue']]);
                        $emit(['Average CLV', $clv['average_clv']]);
                        $emit(['Average Order Value (AOV)', $clv['average_order_value']]);
                        $emit([]);
                        $emit(['TOP CUSTOMERS', 'NAMA', 'TELEPON', 'TOTAL BELANJA', 'JUMLAH TRANSAKSI', 'AOV']);
                        foreach ($clv['top_customers'] as $c) {
                            $emit(['', $c['name'], $c['phone'], $c['total_spend'], $c['order_count'], $c['average_order_value']]);
                        }
                        break;

                    default:
                        $emit(['DATA', 'KOSONG']);
                        break;
                }
            }
        );

        $fileSize = file_exists($fullPath) ? filesize($fullPath) : null;

        $this->exportTask->update([
            'status' => ExportTaskStatus::Completed,
            'file_path' => $filePath,
            'file_size_bytes' => $fileSize !== false ? $fileSize : null,
            'completed_at' => Carbon::now(),
            'error_message' => null,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->exportTask->status !== ExportTaskStatus::Failed) {
            $this->exportTask->update([
                'status' => ExportTaskStatus::Failed,
                'error_message' => $exception?->getMessage() ?? 'Analytics export failed.',
            ]);
        }
    }
}
