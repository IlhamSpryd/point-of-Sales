<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Core\Context\StoreResolver;
use App\Modules\Customers\Models\Customer;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\User;
use App\Modules\Subscription\Contracts\EntitlementGateInterface;
use App\Platform\Authorization\AbilityEvaluator;
use Illuminate\Support\Facades\Gate;

final class ReportingAccess
{
    public function __construct(
        private StoreResolver $stores,
        private AbilityEvaluator $abilities,
        private EntitlementGateInterface $entitlements,
    ) {}

    /** @return array<string, string> */
    public function dashboardViews(User $user): array
    {
        $views = [];
        $role = $user->role?->name;
        if ($user->canViewConsolidatedStores() || $this->abilities->can($user, 'dashboard.scope.all_stores')) {
            $views['executive'] = 'Executive';
        }
        if ($role === 'Manager' || $this->abilities->can($user, 'dashboard.perspective.branch_ops')
            || ($user->getDashboardArchetype() === 'branch_ops' && $user->hasPermission('dashboard.action.approve_void_discount'))) {
            $views['branch_ops'] = 'Branch Ops';
        }
        if (in_array($role, ['Cashier', 'Kasir'], true) || $this->abilities->can($user, 'dashboard.perspective.cashier')
            || (in_array($user->getDashboardArchetype(), ['cashier', 'cashier_workspace'], true)
                && $user->hasPermission('pos.access'))) {
            $views['cashier_workspace'] = 'Cashier';
        }
        if ($this->abilities->can($user, 'inventory.view') || $this->abilities->can($user, 'dashboard.perspective.inventory')) {
            $views['inventory'] = 'Inventori';
        }
        if ($this->abilities->can($user, 'finance.view') || $this->abilities->can($user, 'dashboard.perspective.finance')) {
            $views['finance'] = 'Finance';
        }

        return $views;
    }

    /** @return list<int> */
    public function storeIds(User $user, int $tenantId): array
    {
        if (! $user->is_active || (int) $user->tenant_id !== $tenantId) {
            return [];
        }

        if ($user->canViewConsolidatedStores()) {
            return Store::query()->where('tenant_id', $tenantId)->orderBy('id')
                ->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
        }

        return array_values($this->stores->allowedStoreIdsFor($user, $tenantId));
    }

    public function storeId(User $user, int $tenantId, ?int $requestedStoreId, ?int $activeStoreId, bool $consolidated): ?int
    {
        $allowedStoreIds = $this->storeIds($user, $tenantId);
        abort_if($allowedStoreIds === [], 403);

        if ($requestedStoreId !== null) {
            if (! in_array($requestedStoreId, $allowedStoreIds, true)) {
                abort(403);
            }

            return $requestedStoreId;
        }

        if ($consolidated && $user->canViewConsolidatedStores()) {
            return null;
        }

        return in_array($activeStoreId, $allowedStoreIds, true) ? $activeStoreId : $allowedStoreIds[0];
    }

    public function canReadAnalyticsScope(User $user, int $tenantId, ?int $storeId): bool
    {
        if (! $this->canOpenAnalytics($user)) {
            return false;
        }

        $allowed = $this->storeIds($user, $tenantId);

        return $storeId === null
            ? $allowed !== [] && $user->canViewConsolidatedStores()
            : in_array($storeId, $allowed, true);
    }

    public function canOpenAnalytics(User $user): bool
    {
        return $user->is_active && (in_array($user->role?->name, ['Owner', 'Manager', 'Admin'], true)
            || $this->abilities->can($user, 'reports.view'));
    }

    public function canReadAnalyticsType(User $user, int $tenantId, ?int $storeId, string $type): bool
    {
        if ($type === 'inventory_analytics') {
            return $this->canOpenAnalytics($user) && $this->canReadInventoryCosts($user, $tenantId, $storeId);
        }
        if (! $this->canReadAnalyticsScope($user, $tenantId, $storeId)) {
            return false;
        }

        $context = ['tenant_id' => $tenantId, 'store_id' => $storeId];

        return match ($type) {
            'sales_analytics', 'sales_trend_series' => true,
            'financial_bi' => $this->abilities->can($user, 'finance.reports', $context),
            'customer_analytics' => $this->abilities->can($user, 'customers.view', $context),
            default => false,
        };
    }

    public function canReadInventoryCosts(User $user, int $tenantId, ?int $storeId): bool
    {
        $allowed = $this->storeIds($user, $tenantId);
        $scopeAllowed = $storeId === null
            ? $allowed !== [] && $user->canViewConsolidatedStores()
            : in_array($storeId, $allowed, true);
        $context = ['tenant_id' => $tenantId, 'store_id' => $storeId];

        return $scopeAllowed && $this->abilities->can($user, 'inventory.view', $context)
            && $this->abilities->can($user, 'dashboard.metric.profit_margin', $context);
    }

    public function hasAnalyticsExportEntitlement(int $tenantId): bool
    {
        return $this->entitlements->hasFeature($tenantId, 'async_export');
    }

    public function canExportAnalyticsType(User $user, int $tenantId, ?int $storeId, string $type): bool
    {
        return $this->canReadAnalyticsType($user, $tenantId, $storeId, $type)
            && ($type !== 'customer_analytics' || $this->canExportCustomerPii($user));
    }

    public function canExportCustomerPii(User $user): bool
    {
        return Gate::forUser($user)->allows('exportPii', Customer::class);
    }

    /** @param array<string, mixed> $scope */
    public function canReadSalesTrendSnapshot(User $user, int $tenantId, ?int $storeId, array $scope): bool
    {
        if (($scope['actor_id'] ?? null) !== $user->id || ($scope['tenant_id'] ?? null) !== $tenantId
            || ! array_key_exists('store_id', $scope) || $scope['store_id'] !== $storeId
            || ! $this->canReadAnalyticsScope($user, $tenantId, $storeId)) {
            return false;
        }

        $companyId = $scope['company_id'] ?? null;

        return ($companyId === null || Company::query()->where('tenant_id', $tenantId)->whereKey($companyId)->exists())
            && array_diff((array) ($scope['store_scope'] ?? []), $this->storeIds($user, $tenantId)) === [];
    }

    public function canReadFinancialBi(User $user, int $tenantId, ?int $storeId): bool
    {
        return $this->canReadAnalyticsType($user, $tenantId, $storeId, 'financial_bi');
    }

    /** @return list<int> */
    public function companyStoreIds(int $tenantId, int $companyId, array $allowedStoreIds, bool $includeHistory = true): array
    {
        abort_unless(Company::query()->where('tenant_id', $tenantId)->whereKey($companyId)->exists(), 403);
        $storeIds = Store::query()->where('tenant_id', $tenantId)->whereIn('id', $allowedStoreIds)
            ->where(function ($query) use ($tenantId, $companyId, $includeHistory): void {
                $query->where('company_id', $companyId);
                if ($includeHistory) {
                    $query->orWhereExists(fn ($orders) => $orders->selectRaw('1')->from('orders')
                        ->whereColumn('orders.store_id', 'stores.id')->where('orders.tenant_id', $tenantId)
                        ->where('orders.company_id', $companyId));
                }
            })
            ->orderBy('id')->pluck('id')
            ->map(static fn ($id): int => (int) $id)->values()->all();
        abort_if($includeHistory && $storeIds === [], 403);

        return $storeIds;
    }
}
