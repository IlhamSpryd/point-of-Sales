<?php

declare(strict_types=1);

namespace App\Platform\Configuration;

use App\Core\Context\TenantContext;
use App\Platform\Authorization\Scope;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * High-performance typed configuration access service with scope resolution and caching (EXT-02, ADR-112).
 */
class TypedConfigService
{
    /**
     * @var array<string, mixed>
     */
    protected array $runtimeOverrides = [];

    public function __construct(
        protected TenantContext $tenantContext,
    ) {
        TypedConfigRegistry::boot();
    }

    /**
     * Retrieves a typed configuration value by key, resolving scope and default fallback.
     */
    public function get(string $key, ?int $scopeId = null, ?Scope $scope = null): mixed
    {
        $definition = TypedConfigRegistry::get($key);

        $resolvedScope = $scope ?? $definition->scope;
        $resolvedScopeId = $scopeId ?? match ($resolvedScope) {
            Scope::TENANT => $this->tenantContext->getTenantId(),
            Scope::COMPANY => $this->tenantContext->getCompanyId(),
            Scope::BRANCH => $this->tenantContext->getStoreId(),
            Scope::SELF => null,
        };

        if ($key === 'inventory.default_costing_method' && $resolvedScopeId !== null && app()->bound('db')) {
            return DB::table('settings')->where('tenant_id', $resolvedScopeId)->where('key', $key)->value('value')
                ?? $definition->default;
        }

        $overrideKey = $this->buildCacheKey($key, $resolvedScope, $resolvedScopeId);
        if (array_key_exists($overrideKey, $this->runtimeOverrides)) {
            return $definition->castValue($this->runtimeOverrides[$overrideKey]);
        }

        if (function_exists('app') && app()->bound('cache')) {
            $cached = Cache::get($overrideKey);
            if ($cached !== null) {
                return $definition->castValue($cached);
            }
        }

        return $definition->default;
    }

    /**
     * Sets a runtime or persistent override for a configuration key under a specific scope.
     */
    public function set(string $key, mixed $value, ?int $scopeId = null, ?Scope $scope = null): void
    {
        $definition = TypedConfigRegistry::get($key);
        $castValue = $definition->castValue($value);

        $resolvedScope = $scope ?? $definition->scope;
        $resolvedScopeId = $scopeId ?? match ($resolvedScope) {
            Scope::TENANT => $this->tenantContext->getTenantId(),
            Scope::COMPANY => $this->tenantContext->getCompanyId(),
            Scope::BRANCH => $this->tenantContext->getStoreId(),
            Scope::SELF => null,
        };

        if ($key === 'inventory.default_costing_method') {
            if ($resolvedScope !== Scope::TENANT || $resolvedScopeId !== $this->tenantContext->requireTenantId()) {
                throw new DomainException('Inventory costing must be configured for the active tenant.');
            }

            $this->setInventoryCostingMethod($resolvedScopeId, (string) $castValue);

            return;
        }

        $cacheKey = $this->buildCacheKey($key, $resolvedScope, $resolvedScopeId);
        $this->runtimeOverrides[$cacheKey] = $castValue;

        if (function_exists('app') && app()->bound('cache')) {
            Cache::put($cacheKey, $castValue, 3600);
        }
    }

    /**
     * Validates and casts an arbitrary value against the definition for the specified key.
     */
    public function validate(string $key, mixed $value): mixed
    {
        return TypedConfigRegistry::get($key)->castValue($value);
    }

    public function reservationLifetimeMinutes(int $tenantId): int
    {
        return max(1, (int) $this->get('pricing.reservation_ttl_minutes', $tenantId));
    }

    private function setInventoryCostingMethod(int $tenantId, string $method): void
    {
        DB::transaction(function () use ($tenantId, $method): void {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $current = $this->get('inventory.default_costing_method', $tenantId);
            if ($current === $method) {
                return;
            }

            foreach (['stock_movements', 'ingredient_stock_movements'] as $table) {
                if (DB::table($table)->where('tenant_id', $tenantId)->sharedLock()->first(['id']) !== null) {
                    throw new DomainException('Inventory costing cannot change after posting without formal revaluation.');
                }
            }

            if ($method !== 'weighted_average') {
                throw new DomainException('The inventory ledger does not support the requested costing method.');
            }

            DB::table('settings')->updateOrInsert(
                ['tenant_id' => $tenantId, 'key' => 'inventory.default_costing_method'],
                ['value' => $method, 'type' => 'string', 'created_at' => now(), 'updated_at' => now()],
            );
        });
    }

    /**
     * Clears all runtime and cached configuration overrides for this request.
     */
    public function clear(): void
    {
        $this->runtimeOverrides = [];
    }

    protected function buildCacheKey(string $key, Scope $scope, ?int $scopeId): string
    {
        $idPart = $scopeId !== null ? (string) $scopeId : 'global';

        return "typed_config:{$scope->value}:{$idPart}:{$key}";
    }
}
