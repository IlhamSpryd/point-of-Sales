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
        array $requiredPermissions = ['can_refund_order']
    ): int {
        $actorUser = User::query()->findOrFail($actorUserId);
        $roleName = $actorUser->role?->name;

        $hasPermission = false;
        foreach ($requiredPermissions as $permission) {
            if ((bool) $actorUser->role?->hasPermission($permission)) {
                $hasPermission = true;
                break;
            }
        }

        $isSupervisorRole = in_array($roleName, ['Owner', 'Manager', 'Supervisor', 'Admin'], true)
            || (bool) $actorUser->role?->is_admin
            || $hasPermission;

        if ($isSupervisorRole && $this->pinService->verifyPin($actorUser, $supervisorPin)) {
            return (int) $actorUser->id;
        }

        $approver = User::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereHas('role', function ($q) {
                $q->whereIn('name', ['Owner', 'Manager', 'Supervisor', 'Admin']);
            })
            ->get()
            ->first(function (User $supervisor) use ($supervisorPin) {
                return $this->pinService->verifyPin($supervisor, $supervisorPin);
            });

        if (! $approver) {
            throw ValidationException::withMessages([
                'supervisor_pin' => 'Invalid or unauthorized supervisor/manager PIN.',
            ]);
        }

        return (int) $approver->id;
    }
}
