<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Core\Contracts\TenantActorInterface;
use App\Modules\Organization\Contracts\OrganizationLookupInterface;
use App\Modules\Organization\Models\Device;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\User;
use Illuminate\Validation\ValidationException;

class OrganizationLookupService implements OrganizationLookupInterface
{
    public function __construct(
        protected CashierPinService $pinService
    ) {}

    public function findActorById(int $userId): ?TenantActorInterface
    {
        return User::find($userId);
    }

    public function findOrFailActorById(int $userId): TenantActorInterface
    {
        return User::query()->findOrFail($userId);
    }

    public function getDefaultStoreIdForTenant(int $tenantId): ?int
    {
        $storeId = Store::query()
            ->where('tenant_id', $tenantId)
            ->value('id');

        return $storeId !== null ? (int) $storeId : null;
    }

    /**
     * @return array{id: int, name: string, code: ?string}|null
     */
    public function getStoreSummary(int $storeId): ?array
    {
        $store = Store::find($storeId);
        if ($store === null) {
            return null;
        }

        return [
            'id' => (int) $store->id,
            'name' => (string) $store->name,
            'code' => $store->code !== null ? (string) $store->code : null,
        ];
    }

    public function getDefaultDeviceIdForStore(int $tenantId, int $storeId): ?int
    {
        $deviceId = Device::allStores()
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)
            ->value('id');

        return $deviceId !== null ? (int) $deviceId : null;
    }

    /**
     * @param  array<int, string>  $requiredPermissions
     *
     * @throws ValidationException
     */
    public function resolveSupervisorApproverUserId(
        int $actorUserId,
        int $tenantId,
        string $supervisorPin,
        array $requiredPermissions = ['can_refund_order'],
        ?int $storeId = null,
    ): int {
        $actorUser = User::query()->findOrFail($actorUserId);
        $canApprove = static fn (User $user): bool => $user->is_active && ($storeId === null || $user->canAccessStore($storeId))
            && $user->rolesForStore($storeId)->contains(static fn ($role): bool => $role->is_active
                && ($role->is_admin || in_array($role->name, ['Owner', 'Manager', 'Supervisor', 'Admin'], true)
                    || collect($requiredPermissions)->contains(fn (string $permission): bool => $role->hasPermission($permission))));

        if ($canApprove($actorUser) && $this->pinService->verifyPin($actorUser, $supervisorPin)) {
            return (int) $actorUser->id;
        }

        $approver = User::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereNotNull('pin_hash')
            ->whereKeyNot($actorUserId)
            ->with('role')
            ->get()
            ->first(fn (User $supervisor): bool => $canApprove($supervisor) && $this->pinService->verifyPin($supervisor, $supervisorPin));

        if (! $approver) {
            throw ValidationException::withMessages([
                'supervisor_pin' => 'Invalid or unauthorized supervisor/manager PIN.',
            ]);
        }

        return (int) $approver->id;
    }
}
