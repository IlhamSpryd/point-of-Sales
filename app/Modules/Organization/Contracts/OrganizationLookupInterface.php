<?php

declare(strict_types=1);

namespace App\Modules\Organization\Contracts;

use App\Core\Contracts\TenantActorInterface;
use Illuminate\Validation\ValidationException;

interface OrganizationLookupInterface
{
    public function findActorById(int $userId): ?TenantActorInterface;

    public function findOrFailActorById(int $userId): TenantActorInterface;

    public function getDefaultStoreIdForTenant(int $tenantId): ?int;

    /**
     * @return array{id: int, name: string, code: ?string}|null
     */
    public function getStoreSummary(int $storeId): ?array;

    public function getDefaultDeviceIdForStore(int $tenantId, int $storeId): ?int;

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
    ): int;
}
