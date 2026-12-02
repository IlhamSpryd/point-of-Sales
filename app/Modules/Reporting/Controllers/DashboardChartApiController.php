<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Controllers;

use App\Core\Context\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Services\DashboardDrilldownQueryService;
use App\Modules\Reporting\Services\DashboardOperationsQueryService;
use App\Modules\Reporting\Services\DashboardOverviewQueryService;
use App\Platform\Authorization\AbilityEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
    ) {}

    public function revenueSeries(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $granularity = (string) $request->input('granularity', 'daily');
        $user = $request->user();
        $hasMargin = ($user instanceof User && $this->abilityEvaluator->can($user, 'reports.view_margins'))
            || (bool) $request->user()?->hasPermission('*')
            || in_array($request->user()?->role?->name, ['Owner', 'Admin', 'Manager'], true);

        $data = $this->overviewQueryService->getRevenueSeries(
            $tenantId,
            $storeId,
            $period,
            $granularity,
            $hasMargin
        );

        return response()->json($data);
    }

    public function paymentVolume(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $metric = (string) $request->input('metric', 'revenue');

        $data = $this->overviewQueryService->getPaymentMethodBreakdown($tenantId, $storeId, $period, $metric);

        return response()->json($data);
    }

    public function profitabilityCombo(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $user = $request->user();
        $hasMargin = ($user instanceof User && $this->abilityEvaluator->can($user, 'reports.view_margins'))
            || (bool) $request->user()?->hasPermission('*')
            || in_array($request->user()?->role?->name, ['Owner', 'Admin', 'Manager'], true);

        $data = $this->overviewQueryService->getProfitabilityCombo(
            $tenantId,
            $storeId,
            $period,
            $hasMargin
        );

        return response()->json($data);
    }

    public function waterfallBridge(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $period = (string) $request->input('period', '30d');

        $data = $this->overviewQueryService->getRevenueWaterfallBridge($tenantId, $storeId, $period);

        return response()->json($data);
    }

    public function demandHeatmap(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $period = (string) $request->input('period', '30d');
        $metric = (string) $request->input('metric', 'transactions');

        $data = $this->operationsQueryService->getDemandHeatmap($tenantId, $storeId, $period, $metric);

        return response()->json($data);
    }

    public function dateSalesDrilldown(Request $request): JsonResponse
    {
        $request->validate(['date' => 'required|date']);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $date = (string) $request->input('date');

        $data = $this->drilldownQueryService->getDateSalesDrilldown($tenantId, $storeId, $date);

        return response()->json($data);
    }

    public function hourlyOrdersDrilldown(Request $request): JsonResponse
    {
        $request->validate([
            'day_of_week' => 'required|integer|min:0|max:6',
            'hour' => 'required|integer|min:0|max:23',
        ]);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $dayOfWeek = (int) $request->input('day_of_week');
        $hour = (int) $request->input('hour');
        $period = (string) $request->input('period', '30d');

        $data = $this->drilldownQueryService->getHourlyOrdersDrilldown($tenantId, $storeId, $dayOfWeek, $hour, $period);

        return response()->json($data);
    }

    public function paymentMethodDrilldown(Request $request): JsonResponse
    {
        $request->validate(['method' => 'required|string']);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $method = (string) $request->input('method');
        $period = (string) $request->input('period', '30d');

        $data = $this->drilldownQueryService->getPaymentMethodDrilldown($tenantId, $storeId, $method, $period);

        return response()->json($data);
    }

    public function waterfallStepDrilldown(Request $request): JsonResponse
    {
        $request->validate(['step' => 'required|string']);

        $tenantId = (int) $this->tenantContext->requireTenantId();
        $storeId = $this->resolveAuthorizedStoreId($request, $tenantId);
        $step = (string) $request->input('step');
        $period = (string) $request->input('period', '30d');

        $data = $this->drilldownQueryService->getWaterfallStepDrilldown($tenantId, $storeId, $step, $period);

        return response()->json($data);
    }

    private function resolveAuthorizedStoreId(Request $request, int $tenantId): ?int
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if ($request->filled('store_id') && is_numeric($request->input('store_id'))) {
            $requestedStoreId = (int) $request->input('store_id');
            // @tenant-bypass: superadmin
            $belongsToTenant = Store::withoutTenantScope()
                ->where('tenant_id', $tenantId)
                ->where('id', $requestedStoreId)
                ->exists();

            if (! $belongsToTenant || ! $user->canAccessStore($requestedStoreId)) {
                abort(403, 'Anda tidak memiliki wewenang untuk mengakses data cabang ini.');
            }

            return $requestedStoreId;
        }

        $activeStoreId = $this->tenantContext->getStoreId();
        if ($activeStoreId === null && ! $user->canViewConsolidatedStores()) {
            $allowed = $this->tenantContext->getAllowedStoreIds();
            if (empty($allowed)) {
                abort(403, 'Anda tidak memiliki akses cabang yang valid.');
            }

            return (int) $allowed[0];
        }

        return $activeStoreId;
    }
}
