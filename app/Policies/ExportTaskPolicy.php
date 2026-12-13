<?php

declare(strict_types=1);

namespace App\Policies;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Models\ExportTask;
use App\Modules\Reporting\Services\ReportingAccess;

class ExportTaskPolicy
{
    public function __construct(private ReportingAccess $reportingAccess) {}

    private function isOwnerOrManager(User $user): bool
    {
        // @tenant-bypass: auth_lookup
        $role = $user->relationLoaded('role') ? $user->role : $user->role()->withoutGlobalScopes()->first();
        if (! $role instanceof Role) {
            return false;
        }

        return in_array($role->name, ['Owner', 'Manager'], true) || (bool) $role->is_admin;
    }

    public function viewAny(User $user): bool
    {
        return $this->isOwnerOrManager($user);
    }

    public function exportMasterList(User $user, int $tenantId, ?int $storeId, string $type, bool $includesProductCost): bool
    {
        $model = match ($type) {
            'products_export' => Product::class,
            'categories_export' => Category::class,
            'users_export' => User::class,
            'roles_export' => Role::class,
            default => null,
        };

        return $model !== null && $user->is_active && $user->tenant_id === $tenantId
            && ($storeId === null ? $user->canViewConsolidatedStores() : $user->canAccessStore($storeId))
            && $user->can('viewAny', $model)
            && ($type !== 'products_export' || ! $includesProductCost
                || $user->can('dashboard.metric.profit_margin', ['tenant_id' => $tenantId]));
    }

    public function view(User $user, ExportTask $task): bool
    {
        if (! $user->is_active || (int) $user->tenant_id !== (int) $task->tenant_id
            || $task->requested_by !== $user->id
            || ! $this->reportingAccess->hasAnalyticsExportEntitlement((int) $task->tenant_id)) {
            return false;
        }

        if ($task->type === 'sales_report') {
            $allStores = (bool) ($task->parameters['all_stores'] ?? ($task->store_id === null));

            return $this->reportingAccess->canReadAnalyticsScope($user, (int) $task->tenant_id, $task->store_id)
                && (! $allStores || $user->canViewConsolidatedStores());
        }

        if ($task->type === 'inventory_ledger') {
            return $this->reportingAccess->canReadInventoryCosts($user, (int) $task->tenant_id, $task->store_id);
        }

        if ($task->type === 'customer_statement') {
            $customer = Customer::query()->where('tenant_id', $task->tenant_id)
                ->find((int) ($task->parameters['customer_id'] ?? 0));

            return $task->store_id !== null && $user->canAccessStore($task->store_id) && $customer instanceof Customer
                && $user->can('viewConsolidatedStatement', $customer);
        }

        if (strtolower($task->type) === 'financial_statement') {
            $reportStoreId = (int) ($task->parameters['store_id'] ?? $task->store_id);

            return $task->store_id === $reportStoreId && $user->canAccessStore($reportStoreId)
                && $user->can('finance.reports', ['tenant_id' => (int) $task->tenant_id, 'store_id' => $reportStoreId]);
        }

        if (in_array($task->type, ExportTask::MASTER_LIST_TYPES, true)) {
            return $this->exportMasterList(
                $user, (int) $task->tenant_id, $task->store_id, $task->type,
                ($task->parameters['include_product_cost'] ?? true) !== false,
            );
        }

        $isAnalytics = in_array($task->type, ExportTask::ANALYTICS_TYPES, true);
        if ($isAnalytics && ! $this->reportingAccess->canReadAnalyticsScope($user, (int) $task->tenant_id, $task->store_id)) {
            return false;
        }

        if ($task->type === 'sales_trend_series') {
            return $this->reportingAccess->canReadSalesTrendSnapshot(
                $user, (int) $task->tenant_id, $task->analyticsStoreId(), $task->parameters['sales_trend_snapshot']['scope'] ?? [],
            );
        }

        if ($isAnalytics) {
            return $this->reportingAccess->canExportAnalyticsType($user, (int) $task->tenant_id, $task->analyticsStoreId(), $task->type);
        }

        return false;
    }

    public function download(User $user, ExportTask $task): bool
    {
        return $this->view($user, $task);
    }

    public function create(User $user): bool
    {
        return $this->isOwnerOrManager($user);
    }
}
