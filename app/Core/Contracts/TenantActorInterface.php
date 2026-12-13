<?php

declare(strict_types=1);

namespace App\Core\Contracts;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Cross-module actor identity contract implemented by App\Modules\Organization\Models\User.
 *
 * Allows Tier 2-6 bounded contexts to accept authenticated actors without
 * importing Organization\Models\User directly across module boundaries.
 */
interface TenantActorInterface extends Authenticatable, Authorizable
{
    public function getId(): int;

    public function getTenantId(): int;

    public function getStoreId(): ?int;

    public function canAccessStore(int|string $storeId): bool;

    public function getName(): string;

    public function getRoleId(): ?int;
}
