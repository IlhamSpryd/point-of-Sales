<?php

declare(strict_types=1);

namespace App\Policies;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\Capability\CapabilityManager;
use App\Modules\Sales\Models\Table;
use App\Modules\Subscription\Services\EntitlementService;

class TablePolicy
{
    private function canManage(User $user): bool
    {
        return $user->hasRoleInStore(['Owner', 'Manager']);
    }

    private function hasTableEntitlementAndVertical(User $user): bool
    {
        if ($user->tenant_id === null) {
            return false;
        }

        $context = app(TenantContext::class);
        $contextTenantId = $context->getTenantId();
        if ($contextTenantId !== null && (int) $user->tenant_id !== (int) $contextTenantId) {
            return false;
        }

        $tenantId = (int) ($contextTenantId ?? $user->tenant_id);
        $storeId = $context->getStoreId();

        $entitlements = app(EntitlementService::class);
        if (! $entitlements->canAccessFeature($tenantId, EntitlementService::FEATURE_TABLE_MANAGEMENT)) {
            return false;
        }

        if (! $entitlements->isTablesEnabled($tenantId, $storeId)) {
            return false;
        }

        $eligibility = app(CapabilityManager::class)->evaluateEligibility($tenantId, 'fnb.table_management');
        if ($eligibility['status_code'] !== 'ERR_CAPABILITY_NOT_FOUND' && ! $eligibility['is_eligible']) {
            return false;
        }

        return true;
    }

    private function hasStoreAccess(User $user, Table $table): bool
    {
        if ((int) $user->tenant_id !== (int) $table->tenant_id) {
            return false;
        }

        $contextStoreId = app(TenantContext::class)->getStoreId();
        if ($contextStoreId !== null && (int) $table->store_id !== (int) $contextStoreId) {
            return false;
        }

        $role = $user->role?->name;
        if ($role === 'Owner' || (bool) ($user->role?->is_admin ?? false)) {
            return true;
        }

        if (isset($user->store_id)) {
            return (int) $user->store_id === (int) $table->store_id;
        }

        return $user->stores()->where('stores.id', $table->store_id)->exists();
    }

    public function viewAny(User $user): bool
    {
        return $this->canManage($user) && $this->hasTableEntitlementAndVertical($user);
    }

    public function view(User $user, Table $table): bool
    {
        return $this->hasStoreAccess($user, $table);
    }

    public function create(User $user): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        $contextStoreId = app(TenantContext::class)->getStoreId();
        if ($contextStoreId !== null && $user->role?->name === 'Manager') {
            return $user->canAccessStore($contextStoreId);
        }

        return true;
    }

    public function update(User $user, Table $table): bool
    {
        return $this->canManage($user) && $this->hasStoreAccess($user, $table);
    }

    public function delete(User $user, Table $table): bool
    {
        return $this->canManage($user) && $this->hasStoreAccess($user, $table);
    }

    public function move(User $user, Table $table): bool
    {
        return $this->update($user, $table);
    }

    public function merge(User $user, Table $table): bool
    {
        return $this->update($user, $table);
    }

    public function rotateQr(User $user, Table $table): bool
    {
        return $this->update($user, $table);
    }

    public function release(User $user, Table $table): bool
    {
        return $this->update($user, $table);
    }
}
