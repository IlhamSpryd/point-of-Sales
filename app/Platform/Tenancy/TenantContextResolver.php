<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Core\Context\TenantContext;
use App\Core\Contracts\TenantActorInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Single audited seam for resolving tenant / company / store identity for domain services (ADR-104).
 *
 * Rules enforced here:
 *  1. The authoritative tenant is the authenticated `TenantContext`; the actor's own tenant is the
 *     only sanctioned fallback (queued jobs, CLI, system actors).
 *  2. A tenant supplied inside a payload is NEVER trusted — if it disagrees with the context/actor
 *     tenant the call is rejected outright (cross-tenant payload manipulation guard).
 *  3. A requested store is validated against the tenant AND against the actor's allowed store set.
 *     A store from another tenant or outside the actor's scope raises `DomainException`.
 *
 * Because every payload read is centralised here, this file is the only place annotated with
 * `@tenant-input-trust`. Domain services must call this resolver instead of touching `$data[...]`.
 *
 * @tenant-input-trust: centralised tenant/store payload validation seam (ADR-104 FND-03)
 */
final class TenantContextResolver
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * Resolve the authoritative tenant id.
     *
     * @param  array<string, mixed>  $payload
     */
    public function tenantId(array $payload = [], ?TenantActorInterface $actor = null): int
    {
        $contextTenantId = $this->context->getTenantId();
        $actorTenantId = $actor?->getTenantId();

        $authoritative = $contextTenantId ?? $actorTenantId;

        $claimed = isset($payload['tenant_id']) && is_numeric($payload['tenant_id'])
            ? (int) $payload['tenant_id']
            : null;

        if ($authoritative === null) {
            if ($claimed !== null && $claimed > 0) {
                throw new DomainException('Tenant context has not been set; refusing to trust a payload-supplied tenant id (ADR-104).');
            }

            throw new DomainException('Tenant context has not been set for this request.');
        }

        if ($claimed !== null && $claimed > 0 && $claimed !== (int) $authoritative) {
            throw new DomainException('Cross-tenant payload manipulation detected: tenant context mismatch.');
        }

        return (int) $authoritative;
    }

    /**
     * Resolve the company id (nullable when the tenant has no active company scope).
     *
     * @param  array<string, mixed>  $payload
     */
    public function companyId(array $payload = [], ?TenantActorInterface $actor = null): ?int
    {
        $contextCompanyId = $this->context->getCompanyId();
        if ($contextCompanyId !== null) {
            return (int) $contextCompanyId;
        }

        $claimed = isset($payload['company_id']) && is_numeric($payload['company_id'])
            ? (int) $payload['company_id']
            : null;

        if ($claimed === null || $claimed <= 0) {
            return null;
        }

        $tenantId = $this->tenantId($payload, $actor);
        $belongs = DB::table('companies')
            ->where('tenant_id', $tenantId)
            ->where('id', $claimed)
            ->exists();

        if (! $belongs) {
            throw new DomainException('The selected company does not belong to the active tenant.');
        }

        return $claimed;
    }

    /**
     * Resolve the store id. Defaults to the context store; a requested store must belong to the
     * active tenant and to the actor's allowed store set.
     *
     * @param  array<string, mixed>  $payload
     */
    public function storeId(array $payload = [], ?TenantActorInterface $actor = null): ?int
    {
        $requested = isset($payload['store_id']) && is_numeric($payload['store_id'])
            ? (int) $payload['store_id']
            : null;

        $contextStoreId = $this->context->getStoreId();

        if ($requested === null || $requested <= 0) {
            return $contextStoreId !== null ? (int) $contextStoreId : null;
        }

        $tenantId = $this->tenantId($payload, $actor);

        $belongs = DB::table('stores')
            ->where('tenant_id', $tenantId)
            ->where('id', $requested)
            ->exists();

        if (! $belongs) {
            throw new DomainException('The selected store does not belong to the active tenant.');
        }

        $allowedStoreIds = $this->context->getAllowedStoreIds();
        if ($allowedStoreIds !== []
            && ! in_array($requested, $allowedStoreIds, true)
            && ! $this->context->isOwnerScope()
        ) {
            throw new DomainException('Unauthorized store access: you do not have permission for this store.');
        }

        return $requested;
    }
}
