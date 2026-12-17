<?php

declare(strict_types=1);

namespace App\Livewire\Reports;

use App\Core\Context\TenantContext;
use App\Enums\ExportTaskStatus;
use App\Jobs\ProcessAnalyticsExportJob;
use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Models\ExportTask;
use App\Modules\Reporting\Services\Analytics\CustomerAnalyticsService;
use App\Modules\Reporting\Services\Analytics\FinancialBiService;
use App\Modules\Reporting\Services\Analytics\InventoryAnalyticsService;
use App\Modules\Reporting\Services\Analytics\SalesAnalyticsService;
use App\Modules\Reporting\Services\ReportingAccess;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class AdvancedAnalyticsDashboard extends Component
{
    use RequiresTenantContext;

    #[Url(history: true)]
    public string $activeTab = 'sales';

    #[Url(history: true)]
    public string $datePreset = '30d';

    #[Url(history: true)]
    public string $startDate = '';

    #[Url(history: true)]
    public string $endDate = '';

    #[Url(history: true)]
    public ?int $selectedStoreId = null;

    #[Url(history: true)]
    public ?int $trendCompanyId = null;

    #[Locked]
    public ?string $salesTrendSnapshotId = null;

    #[Locked]
    public ?int $activeExportTaskId = null;

    public string $exportFeedback = '';

    public function placeholder(): string
    {
        return <<<'HTML'
        <div class="space-y-6 p-6 animate-pulse" role="status" aria-label="Loading analytics dashboard">
            <div class="flex items-center justify-between pb-4 border-b border-border">
                <div class="h-7 bg-muted rounded-xl w-64"></div>
                <div class="h-9 bg-muted rounded-xl w-48"></div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                <div class="h-28 bg-card border border-border rounded-xl"></div>
                <div class="h-28 bg-card border border-border rounded-xl"></div>
                <div class="h-28 bg-card border border-border rounded-xl"></div>
                <div class="h-28 bg-card border border-border rounded-xl"></div>
            </div>
            <div class="h-96 bg-card border border-border rounded-2xl"></div>
        </div>
        HTML;
    }

    public function boot(): void
    {
        $this->bootRequiresTenantContext();

        $user = Auth::user();
        abort_unless($user instanceof User && app(ReportingAccess::class)->canOpenAnalytics($user), 403);
    }

    public function mount(): void
    {
        $activeStore = session('active_store_id');
        if ($this->selectedStoreId === null && is_numeric($activeStore)) {
            $this->selectedStoreId = (int) $activeStore;
        }
        $this->selectedStoreId = $this->resolveStoreId(app(TenantContext::class));

        if (empty($this->startDate) || empty($this->endDate)) {
            $this->applyDatePreset('30d');
        }
    }

    public function updatedDatePreset(string $preset): void
    {
        $this->applyDatePreset($preset);
    }

    public function applyDatePreset(string $preset): void
    {
        $this->datePreset = $preset;
        $now = Carbon::now('Asia/Jakarta');

        switch ($preset) {
            case '7d':
                $this->startDate = $now->copy()->subDays(6)->toDateString();
                $this->endDate = $now->toDateString();
                break;
            case '30d':
                $this->startDate = $now->copy()->subDays(29)->toDateString();
                $this->endDate = $now->toDateString();
                break;
            case 'this_month':
                $this->startDate = $now->copy()->startOfMonth()->toDateString();
                $this->endDate = $now->copy()->endOfMonth()->toDateString();
                break;
            case 'last_month':
                $previousMonth = $now->copy()->startOfMonth()->subMonth();
                $this->startDate = $previousMonth->toDateString();
                $this->endDate = $previousMonth->copy()->endOfMonth()->toDateString();
                break;
            default:
                // custom: pertahankan tanggal yang dipilih pengguna
                break;
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['sales', 'inventory', 'finance', 'customers'], true)) {
            $this->activeTab = $tab;
            $this->exportFeedback = '';
        }
    }

    #[Renderless]
    public function selectTrendCompany(?int $companyId): void
    {
        $this->trendCompanyId = $companyId;
        $this->renderIsland('sales-trend');
    }

    /**
     * Dispatch tugas ekspor laporan analitik secara asinkron ke antrean 'exports'.
     */
    public function dispatchExport(string $exportType): void
    {
        $context = app(TenantContext::class);
        $tenantId = $context->requireTenantId();
        $actor = Auth::user();
        abort_unless($actor instanceof User, 401);
        $userId = $actor->id;
        $storeId = $this->resolveStoreId($context);
        $exportType = validator(['type' => $exportType], ['type' => ['required', Rule::in(ExportTask::ANALYTICS_TYPES)]])->validate()['type'];
        $access = app(ReportingAccess::class);
        abort_unless($access->hasAnalyticsExportEntitlement($tenantId)
            && $access->canExportAnalyticsType($actor, $tenantId, $storeId, $exportType), 403);
        $this->validate($this->dateRules());

        $snapshot = null;
        if ($exportType === 'sales_trend_series') {
            $storeScope = $this->trendStoreScope($actor, $tenantId, $storeId);
            $snapshot = $this->salesTrendSnapshotId === null ? null : Cache::get('bi-sales-trend:'.$this->salesTrendSnapshotId);
            if ($this->activeTab !== 'sales' || $snapshot === null
                || $snapshot['scope'] !== $this->trendScope($tenantId, $userId, $storeId, $storeScope)) {
                $this->exportFeedback = 'Snapshot chart sudah kedaluwarsa atau filter berubah. Ekspor ulang dari chart terbaru.';

                return;
            }
        }

        // A consolidated report still needs a physical branch to own its export task.
        $taskStoreId = $storeId ?? $access->storeId($actor, $tenantId, null, $context->getStoreId(), consolidated: false);
        $task = $context->runAs($tenantId, $taskStoreId, fn (): ExportTask => ExportTask::create([
            'tenant_id' => $tenantId,
            'store_id' => $taskStoreId,
            'requested_by' => $userId,
            'type' => $exportType,
            'parameters' => [
                'start_date' => $this->startDate,
                'end_date' => $this->endDate,
                'store_id' => $storeId,
                'scope_kind' => $storeId === null ? 'consolidated' : 'branch',
                'preset' => $this->datePreset,
                'sales_trend_snapshot' => $snapshot,
            ],
            'status' => ExportTaskStatus::Pending,
        ]));

        ProcessAnalyticsExportJob::dispatch($task, $tenantId, $taskStoreId);

        $this->activeExportTaskId = $task->id;
        $this->exportFeedback = "Export task #{$task->id} ({$exportType}) queued successfully.";
    }

    private function checkExportStatus(): ?ExportTask
    {
        if ($this->activeExportTaskId === null) {
            return null;
        }

        $tenantId = app(TenantContext::class)->requireTenantId();

        /** @var ExportTask|null $task */
        $task = ExportTask::allStores()->where('tenant_id', $tenantId)
            ->where('id', $this->activeExportTaskId)
            ->where('requested_by', Auth::id())
            ->first();

        if ($task && Gate::denies('view', $task)) {
            return null;
        }

        if ($task && $task->status === ExportTaskStatus::Completed) {
            $this->exportFeedback = "Export #{$task->id} is ready for download.";
        }

        return $task;
    }

    public function render(
        SalesAnalyticsService $salesService,
        InventoryAnalyticsService $inventoryService,
        FinancialBiService $financialService,
        CustomerAnalyticsService $customerService
    ): View {
        $context = app(TenantContext::class);
        $tenantId = $context->requireTenantId();
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $storeId = $this->resolveStoreId($context);
        $access = app(ReportingAccess::class);
        $canExportAnalytics = $access->hasAnalyticsExportEntitlement($tenantId);
        $canReadFinancialBi = $access->canReadFinancialBi($user, $tenantId, $storeId);
        $canReadInventoryBi = $access->canReadAnalyticsType($user, $tenantId, $storeId, 'inventory_analytics');
        $canReadCustomerBi = $access->canReadAnalyticsType($user, $tenantId, $storeId, 'customer_analytics');
        abort_if($this->activeTab === 'finance' && ! $canReadFinancialBi, 403);
        abort_if($this->activeTab === 'inventory' && ! $canReadInventoryBi, 403);
        abort_if($this->activeTab === 'customers' && ! $canReadCustomerBi, 403);
        $stores = Store::where('tenant_id', $tenantId)->whereIn('id', $access->storeIds($user, $tenantId))->orderBy('name')->get();

        $data = [
            'stores' => $stores,
            'canConsolidate' => $user->canViewConsolidatedStores(),
            'canReadFinancialBi' => $canReadFinancialBi,
            'canReadInventoryBi' => $canReadInventoryBi,
            'canReadCustomerBi' => $canReadCustomerBi,
            'canExportAnalytics' => $canExportAnalytics,
            'canExportSummary' => $this->activeTab !== 'customers' || $access->canExportCustomerPii($user),
            'activeExportTask' => $canExportAnalytics ? $this->checkExportStatus() : null,
        ];

        if (validator(['startDate' => $this->startDate, 'endDate' => $this->endDate], $this->dateRules())->fails()) {
            $this->salesTrendSnapshotId = null;

            return view('livewire.reports.advanced-analytics-dashboard', $data + ['invalidDateRange' => true]);
        }

        $start = Carbon::parse($this->startDate, 'Asia/Jakarta');
        $end = Carbon::parse($this->endDate, 'Asia/Jakarta');

        match ($this->activeTab) {
            'sales' => (function () use (&$data, $salesService, $start, $end, $storeId) {
                $data['topProducts'] = $salesService->getTopProducts($start, $end, $storeId, 10);
                $data['basketAnalysis'] = $salesService->getBasketAnalysis($start, $end, $storeId, 8, 1);
            })(),
            'inventory' => (function () use (&$data, $inventoryService, $start, $end, $storeId) {
                $data['valuation'] = $inventoryService->getValuationSummary($end, $storeId);
                $data['turnover'] = $inventoryService->getInventoryTurnoverRate($start, $end, $storeId);
                $data['aging'] = $inventoryService->getStockAging($storeId);
                $data['deadStock'] = $inventoryService->getDeadStock(30, $storeId);
            })(),
            'finance' => (function () use (&$data, $financialService, $start, $end, $storeId) {
                $data['plSummary'] = $financialService->getProfitAndLossSummary($start, $end, $storeId);
            })(),
            'customers' => (function () use (&$data, $customerService, $start, $end, $storeId) {
                $data['clvSummary'] = $customerService->getCustomerLifetimeValueSummary($storeId, 10);
                $data['rfm'] = $customerService->getRfmSegmentation($storeId);
                $data['loyaltyMovement'] = $customerService->getLoyaltyPointsMovementSummary($start, $end, $storeId);
            })(),
            default => null,
        };

        return view('livewire.reports.advanced-analytics-dashboard', $data);
    }

    #[Computed]
    public function salesKpis(): ?array
    {
        if ($this->activeTab !== 'sales' || validator(['startDate' => $this->startDate, 'endDate' => $this->endDate], $this->dateRules())->fails()) {
            return null;
        }

        return app(SalesAnalyticsService::class)->getMomComparison(
            Carbon::parse($this->endDate, 'Asia/Jakarta'),
            $this->resolveStoreId(app(TenantContext::class)),
            comparableThroughDate: true,
        );
    }

    #[Computed]
    public function salesTrendData(): array
    {
        if ($this->activeTab !== 'sales' || validator(['startDate' => $this->startDate, 'endDate' => $this->endDate], $this->dateRules())->fails()) {
            $this->salesTrendSnapshotId = null;

            return [];
        }

        $context = app(TenantContext::class);
        $tenantId = $context->requireTenantId();
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $storeId = $this->resolveStoreId($context);
        $access = app(ReportingAccess::class);
        $canExportAnalytics = $access->hasAnalyticsExportEntitlement($tenantId);
        $branches = $storeId === null ? $access->storeIds($user, $tenantId) : [$storeId];
        $trendCompanies = Company::query()->where('tenant_id', $tenantId)
            ->where(function ($companies) use ($branches, $tenantId): void {
                $companies->whereExists(fn ($stores) => $stores->selectRaw('1')->from('stores')
                    ->where('stores.tenant_id', $tenantId)->whereIn('stores.id', $branches)
                    ->whereColumn('stores.company_id', 'companies.id'))
                    ->orWhereExists(fn ($orders) => $orders->selectRaw('1')->from('orders')
                        ->where('orders.tenant_id', $tenantId)->whereIn('orders.store_id', $branches)
                        ->whereColumn('orders.company_id', 'companies.id'));
            })
            ->orderBy('company_name')->get(['id', 'company_name']);

        $start = Carbon::parse($this->startDate, 'Asia/Jakarta');
        $end = Carbon::parse($this->endDate, 'Asia/Jakarta');
        $storeScope = $this->trendStoreScope($user, $tenantId, $storeId);
        $asOf = now()->utc()->toIso8601String();
        $trend = app(SalesAnalyticsService::class)->getSalesTrend($start, $end, 'daily', $storeScope, $this->trendCompanyId, includeGl: false);

        if ($canExportAnalytics) {
            $this->salesTrendSnapshotId = (string) Str::uuid();
            Cache::put('bi-sales-trend:'.$this->salesTrendSnapshotId, [
                'scope' => $this->trendScope($tenantId, $user->id, $storeId, $storeScope),
                'branch_name' => $storeId === null ? null : Store::query()->where('tenant_id', $tenantId)->find($storeId)?->name,
                'company_name' => $this->trendCompanyId === null ? null : $trendCompanies->firstWhere('id', $this->trendCompanyId)?->company_name,
                'as_of' => $asOf,
                'rows' => array_map(fn (array $point): array => [$point['period_key'], $point['net_sales'], $point['date_basis']], $trend),
            ], now()->addMinutes(15));
        }

        return [
            'canExportAnalytics' => $canExportAnalytics,
            'trendCompanies' => $trendCompanies,
            'salesTrend' => $trend,
            'salesTrendAsOf' => $asOf,
            'salesTrendChartOptions' => [
                'useUTC' => true,
                'tooltip' => ['trigger' => 'axis'],
                'xAxis' => ['type' => 'time', 'min' => $this->startDate.'T00:00:00Z', 'max' => $this->endDate.'T23:59:59Z'],
                'yAxis' => ['type' => 'value'],
                'series' => [[
                    'name' => 'Penjualan net POS (IDR)',
                    'type' => 'line',
                    'data' => array_map(fn (array $point): array => [$point['period_key'].'T12:00:00Z', (float) $point['net_sales']], $trend),
                    'symbolSize' => 6,
                ]],
            ],
        ];
    }

    /** @param int|list<int> $storeScope */
    private function trendScope(int $tenantId, int $userId, ?int $storeId, int|array $storeScope): array
    {
        return [
            'tenant_id' => $tenantId,
            'actor_id' => $userId,
            'store_id' => $storeId,
            'store_scope' => $storeScope,
            'company_id' => $this->trendCompanyId,
            'from' => $this->startDate,
            'to' => $this->endDate,
            'metric' => 'pos_net_sales',
            'grain' => 'day',
            'unit' => 'IDR',
        ];
    }

    /** @return int|list<int> */
    private function trendStoreScope(User $user, int $tenantId, ?int $storeId): int|array
    {
        $access = app(ReportingAccess::class);
        if ($this->trendCompanyId === null) {
            return $storeId ?? $access->storeIds($user, $tenantId);
        }

        $companyStores = $access->companyStoreIds(
            $tenantId, $this->trendCompanyId, $storeId === null ? $access->storeIds($user, $tenantId) : [$storeId],
        );

        return $storeId ?? $companyStores;
    }

    private function resolveStoreId(TenantContext $context): ?int
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return app(ReportingAccess::class)->storeId(
            $user,
            $context->requireTenantId(),
            $this->selectedStoreId,
            $context->getStoreId(),
            consolidated: true,
        );
    }

    /** @return array<string, list<string>> */
    private function dateRules(): array
    {
        return [
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate', 'before_or_equal:'.Carbon::parse(
                preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->startDate) && strtotime($this->startDate) !== false ? $this->startDate : 'today',
                'Asia/Jakarta'
            )->addDays(365)->toDateString()],
        ];
    }
}
