<?php

declare(strict_types=1);

namespace App\Policies;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\User;

class WorkSchedulePolicy
{
    public function manage(User $user, ?int $storeId = null): bool
    {
        $context = app(TenantContext::class);
        if ($user->tenant_id !== $context->getTenantId()
            || ($storeId !== null && ! in_array($storeId, $context->getAllowedStoreIds(), true))) {
            return false;
        }

        return $user->role?->name === 'Owner' || $user->hasPermissionInStore('hr.schedules.manage', $storeId);
    }
}
