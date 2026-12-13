<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Controllers;

use App\Core\Context\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Services\DashboardDrilldownQueryService;
use App\Modules\Reporting\Services\DashboardOperationsQueryService;
use App\Modules\Reporting\Services\DashboardOverviewQueryService;
use App\Modules\Reporting\Services\ReportingAccess;
use App\Platform\Authorization\AbilityEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Controller untuk menyediakan REST API data grafik dan drilldown interaktif ECharts.
 * Mendukung filter mandiri (per-chart), debounce request, dan SLA < 200ms.
 */
class DashboardChartApiController extends Controller
{
    public function __construct(
        protected DashboardOverviewQueryService $overviewQueryService,
        protected DashboardOperationsQueryService $operationsQueryService,
        protected DashboardDrilldownQueryService $drilldownQueryService,
        protected AbilityEvaluator $abilityEvaluator,
        protected TenantContext $tenantContext,
        protected ReportingAccess $reportingAccess,
    ) {}

    public function revenueSeries(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $granularity = $this->granularity($request);
        $hasMargin = $this->canViewMargin($request, $tenantId);

        $data = $this->overviewQueryService->getRevenueSeries(
            $tenantId,
            $storeId,
            $period,
            $granularity,
            $hasMargin,
            $companyId,
        );

        return response()->json($data);
    }

    public function paymentVolume(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $filters = $request->validate(['metric' => ['nullable', Rule::in(['revenue', 'payments', 'transactions'])]]);
        $metric = $filters['metric'] ?? 'revenue';

        $data = $this->overviewQueryService->getPaymentMethodBreakdown($tenantId, $storeId, $period, $metric, $companyId);

        return response()->json($data);
    }

    public function profitabilityCombo(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $hasMargin = $this->canViewMargin($request, $tenantId);

        $data = $this->overviewQueryService->getProfitabilityCombo(
            $tenantId,
            $storeId,
            $period,
            $hasMargin,
            $companyId,
            granularity: $this->granularity($request),
        );

        return response()->json($data);
    }

    public function waterfallBridge(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $period = (string) $request->input('period', '30d');

        $data = $this->overviewQueryService->getRevenueWaterfallBridge($tenantId, $storeId, $period, $this->canViewMargin($request, $tenantId), $companyId);

        return response()->json($data);
    }

    public function demandHeatmap(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $metric = (string) $request->input('metric', 'transactions');

        $data = $this->operationsQueryService->getDemandHeatmap($tenantId, $storeId, $period, $metric, $companyId);

        return response()->json($data);
    }

    public function dateSalesDrilldown(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
        ]);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $data = $this->drilldownQueryService->getDateSalesDrilldown(
            $tenantId, $storeId, $filters['date'], $filters['end_date'] ?? null, $companyId,
        );

        return response()->json($data);
    }

    public function hourlyOrdersDrilldown(Request $request): JsonResponse
    {
        $request->validate([
            'day_of_week' => 'required|integer|min:0|max:6',
            'hour' => 'required|integer|min:0|max:23',
        ]);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $dayOfWeek = (int) $request->input('day_of_week');
        $hour = (int) $request->input('hour');
        $period = (string) $request->input('period', '30d');

        $data = $this->drilldownQueryService->getHourlyOrdersDrilldown($tenantId, $storeId, $dayOfWeek, $hour, $period, $companyId);

        return response()->json($data);
    }

    public function paymentMethodDrilldown(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'method' => ['required', Rule::in(array_keys(\App\Modules\Reporting\Services\DashboardTenderQuery::labels()))],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'metric' => ['nullable', Rule::in(['revenue', 'payments', 'transactions'])],
        ]);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $period = (string) $request->input('period', '30d');

        $data = $this->drilldownQueryService->getPaymentMethodDrilldown(
            $tenantId, $storeId, $filters['method'], $period, $filters['date'] ?? null, $filters['metric'] ?? 'revenue', $companyId,
        );

        return response()->json($data);
    }

    public function waterfallStepDrilldown(Request $request): JsonResponse
    {
        $request->validate(['step' => 'required|string']);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        [$storeId, $companyId] = $this->resolveScope($request, $tenantId);
        $step = (string) $request->input('step');
        $period = (string) $request->input('period', '30d');

        $data = $this->drilldownQueryService->getWaterfallStepDrilldown($tenantId, $storeId, $step, $period, $this->canViewMargin($request, $tenantId), $companyId);

        return response()->json($data);
    }

    /** @return array{int|list<int>|null, int|null} */
    private function resolveScope(Request $request, int $tenantId): array
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $filters = $request->validate([
            'store_id' => ['nullable', 'integer', 'min:1'],
            'company_id' => ['nullable', 'integer', 'min:1'],
            'scope' => ['nullable', 'in:all'],
        ]);

        $storeId = $this->reportingAccess->storeId(
            $user,
            $tenantId,
            isset($filters['store_id']) ? (int) $filters['store_id'] : null,
            $this->tenantContext->getStoreId(),
            isset($filters['scope']) || $request->session()->get('active_store_id') === 'all',
        );
        if (! isset($filters['company_id'])) {
            return [$storeId, null];
        }

        $companyStores = $this->reportingAccess->companyStoreIds(
            $tenantId, (int) $filters['company_id'], $this->reportingAccess->storeIds($user, $tenantId),
        );
        abort_if($storeId !== null && ! in_array($storeId, $companyStores, true), 403);

        return [$storeId ?? $companyStores, (int) $filters['company_id']];
    }

    private function canViewMargin(Request $request, int $tenantId): bool
    {
        $user = $request->user();

        return $user instanceof User
            && $this->abilityEvaluator->can($user, 'dashboard.metric.profit_margin', ['tenant_id' => $tenantId]);
    }

    private function granularity(Request $request): string
    {
        $filters = $request->validate(['granularity' => ['nullable', Rule::in(['daily', 'weekly', 'monthly'])]]);

        return $filters['granularity'] ?? 'daily';
    }
}
