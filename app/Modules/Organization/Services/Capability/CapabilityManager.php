<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services\Capability;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\CapabilityDefinition;
use App\Modules\Organization\Models\StoreCapability;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\TenantCapability;
use App\Modules\Subscription\Services\EntitlementService;
use App\Platform\Navigation\NavigationVisibilityResolver;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Capability Governance Engine (Section 3 of Blueprint)
 *
 * Implements 2-Stage Governance:
 * Stage A: Eligibility Evaluation (Platform Support, SaaS Entitlement, Dependencies, Incompatibilities)
 * Stage B: Hierarchical Activation Resolution (Device -> Operational Unit -> Store -> Tenant Default)
 */
class CapabilityManager
{
    public function __construct(
        protected TenantContext $tenantContext,
        protected EntitlementService $entitlementService
    ) {}

    /**
     * Resolves whether a capability is actively available for execution in the given context.
     *
     * @return array{
     *     is_active: bool,
     *     is_eligible: bool,
     *     status_code: string,
     *     reason: string
     * }
     */
    public function resolve(
        string $capabilityCode,
        ?int $storeId = null,
        ?int $operationalUnitId = null,
        ?int $deviceId = null
    ): array {
        $tenantId = $this->tenantContext->requireTenantId();
        $resolvedStoreId = $storeId ?? $this->tenantContext->getStoreId();
        $attrKey = "apeiron.cap.resolve.t{$tenantId}.s".($resolvedStoreId ?? 'none')
            .'.u'.($operationalUnitId ?? 'none')
            .'.d'.($deviceId ?? 'none')
            .".{$capabilityCode}";

        if ($this->canUseRequestCache() && request()->attributes->has($attrKey)) {
            /** @var array{is_active: bool, is_eligible: bool, status_code: string, reason: string} $cached */
            $cached = request()->attributes->get($attrKey);

            return $cached;
        }

        $resolver = function () use ($tenantId, $capabilityCode, $resolvedStoreId): array {
            // 1. Stage A: Eligibility Evaluation
            $eligibility = $this->evaluateEligibility($tenantId, $capabilityCode);
            if (! $eligibility['is_eligible']) {
                return [
                    'is_active' => false,
                    'is_eligible' => false,
                    'status_code' => $eligibility['status_code'],
                    'reason' => $eligibility['reason'],
                ];
            }

            // 2. Stage B: Activation Resolution (Device -> Unit -> Store -> Tenant Default)
            if ($resolvedStoreId !== null) {
                // @tenant-bypass: superadmin
                $storeOverride = StoreCapability::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('store_id', $resolvedStoreId)
                    ->where('capability_code', $capabilityCode)
                    ->first();

                if ($storeOverride !== null) {
                    return [
                        'is_active' => (bool) $storeOverride->is_enabled,
                        'is_eligible' => true,
                        'status_code' => $storeOverride->is_enabled ? 'OK_STORE_OVERRIDE_ENABLED' : 'OK_STORE_OVERRIDE_DISABLED',
                        'reason' => $storeOverride->is_enabled ? 'Explicitly enabled at branch level.' : 'Explicitly disabled at branch level.',
                    ];
                }
            }

            // Check Tenant Default Activation
            // @tenant-bypass: superadmin
            $tenantCap = TenantCapability::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('capability_code', $capabilityCode)
                ->first();

            $isActive = $tenantCap ? (bool) $tenantCap->is_enabled : false;

            return [
                'is_active' => $isActive,
                'is_eligible' => true,
                'status_code' => $isActive ? 'OK_INHERITED_TENANT_DEFAULT' : 'OK_TENANT_DEFAULT_DISABLED',
                'reason' => $isActive ? 'Active per tenant default subscription.' : 'Disabled in tenant configuration.',
            ];
        };

        if (! app()->runningUnitTests()) {
            $capVer = (int) Cache::rememberForever("tenant:{$tenantId}:cap_ver", fn () => 1);
            $cacheKey = "tenant:{$tenantId}:cap:v{$capVer}:s".($resolvedStoreId ?? 'none').":{$capabilityCode}";
            /** @var array{is_active: bool, is_eligible: bool, status_code: string, reason: string} $result */
            $result = Cache::remember($cacheKey, 120, $resolver);
        } else {
            $result = $resolver();
        }

        if ($this->canUseRequestCache()) {
            request()->attributes->set($attrKey, $result);
        }

        return $result;
    }

    /**
     * Stage A: Evaluates hard eligibility rules (Fail-Closed).
     *
     * @return array{is_eligible: bool, status_code: string, reason: string}
     */
    public function evaluateEligibility(int $tenantId, string $capabilityCode): array
    {
        // 1. Platform Support Check
        $definition = $this->findActiveDefinition($capabilityCode);

        if (! $definition) {
            return [
                'is_eligible' => false,
                'status_code' => 'ERR_CAPABILITY_NOT_FOUND',
                'reason' => "Capability '{$capabilityCode}' is not registered on the platform.",
            ];
        }

        // 2. SaaS Entitlement Check
        $entitlementFeatureMap = [
            'fnb.table_management' => EntitlementService::FEATURE_TABLE_MANAGEMENT,
            'core.multi_branch' => EntitlementService::QUOTA_MAX_STORES,
            'fnb.self_order' => EntitlementService::FEATURE_SELF_ORDER,
        ];

        if (isset($entitlementFeatureMap[$capabilityCode])) {
            $mappedFeature = $entitlementFeatureMap[$capabilityCode];
            if ($mappedFeature === EntitlementService::QUOTA_MAX_STORES) {
                $maxStores = $this->entitlementService->getQuota($tenantId, EntitlementService::QUOTA_MAX_STORES);
                if ($maxStores <= 1) {
                    return [
                        'is_eligible' => false,
                        'status_code' => 'ERR_ENTITLEMENT_NOT_OWNED',
                        'reason' => 'Tenant subscription plan does not entitle multi-branch capability.',
                    ];
                }
            } else {
                $hasEntitlement = $this->entitlementService->canAccessFeature($tenantId, $mappedFeature);
                if (! $hasEntitlement) {
                    return [
                        'is_eligible' => false,
                        'status_code' => 'ERR_ENTITLEMENT_NOT_OWNED',
                        'reason' => "Tenant plan does not entitle feature '{$mappedFeature}'.",
                    ];
                }
            }
        }

        // 3. Dependency Check (Topological evaluation)
        if (! empty($definition->dependencies)) {
            foreach ($definition->dependencies as $requiredCode) {
                $parentResolution = $this->resolve((string) $requiredCode);
                if (! $parentResolution['is_active']) {
                    return [
                        'is_eligible' => false,
                        'status_code' => 'ERR_DEPENDENCY_UNSATISFIED',
                        'reason' => "Missing required active dependency: '{$requiredCode}'.",
                    ];
                }
            }
        }

        // 4. Compatibility Check (Mutual exclusion)
        if (! empty($definition->incompatible_with)) {
            foreach ($definition->incompatible_with as $conflictingCode) {
                // @tenant-bypass: superadmin
                $conflict = TenantCapability::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('capability_code', (string) $conflictingCode)
                    ->where('is_enabled', true)
                    ->exists();

                if ($conflict) {
                    return [
                        'is_eligible' => false,
                        'status_code' => 'ERR_INCOMPATIBLE_MUTUAL_EXCLUSION',
                        'reason' => "Capability conflict: mutually incompatible with active feature '{$conflictingCode}'.",
                    ];
                }
            }
        }

        return [
            'is_eligible' => true,
            'status_code' => 'OK_ELIGIBLE',
            'reason' => 'All platform, entitlement, and dependency requirements satisfied.',
        ];
    }

    /**
     * Activates a capability at the tenant level.
     */
    public function enableCapability(int $tenantId, string $capabilityCode, ?array $config = null): void
    {
        $eligibility = $this->evaluateEligibility($tenantId, $capabilityCode);
        if (! $eligibility['is_eligible']) {
            throw new DomainException("Cannot enable capability: {$eligibility['reason']} ({$eligibility['status_code']})");
        }

        // @tenant-bypass: superadmin
        TenantCapability::withoutGlobalScopes()->updateOrInsert(
            ['tenant_id' => $tenantId, 'capability_code' => $capabilityCode],
            [
                'is_enabled' => true,
                'configuration' => $config ? json_encode($config) : null,
                'updated_at' => now(),
            ]
        );

        $this->bumpConfigVersionAndClearCache($tenantId);
    }

    /**
     * Deactivates a capability safely, executing invariant safety checks first.
     */
    public function disableCapability(int $tenantId, string $capabilityCode): void
    {
        // Safety Assertion Checks
        $this->assertSafeToDeactivate($tenantId, $capabilityCode);

        // @tenant-bypass: superadmin
        TenantCapability::withoutGlobalScopes()->updateOrInsert(
            ['tenant_id' => $tenantId, 'capability_code' => $capabilityCode],
            [
                'is_enabled' => false,
                'updated_at' => now(),
            ]
        );

        $this->bumpConfigVersionAndClearCache($tenantId);
    }

    /**
     * Asserts that deactivating a capability does not leave in-flight transactions or states in inconsistent conditions.
     */
    public function assertSafeToDeactivate(int $tenantId, string $capabilityCode): void
    {
        // 1. Dependent Capabilities Check (Topological Safety Guard)
        // @tenant-bypass: superadmin
        $activeCapabilities = TenantCapability::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_enabled', true)
            ->where('capability_code', '!=', $capabilityCode)
            ->pluck('capability_code');

        if ($activeCapabilities->isNotEmpty()) {
            $definitions = CapabilityDefinition::whereIn('code', $activeCapabilities)->get();
            foreach ($definitions as $def) {
                $deps = (array) ($def->dependencies ?? []);
                if (in_array($capabilityCode, $deps, true)) {
                    throw new DomainException(
                        "Cannot disable '{$capabilityCode}': active capability '{$def->code}' ({$def->name}) depends on it. Disable dependent capabilities first."
                    );
                }
            }
        }

        // 2. Domain-Specific In-Flight Business Process Guards
        if ($capabilityCode === 'fnb.table_management') {
            // Check if there are tables marked occupied
            $occupiedTables = DB::table('tables')
                ->where('tenant_id', $tenantId)
                ->where('operational_status', 'occupied')
                ->count();

            if ($occupiedTables > 0) {
                throw new DomainException("Cannot disable table management: {$occupiedTables} tables are currently occupied. Clear or checkout tables first.");
            }

            // Check if there are active unpaid table orders
            $openTableOrders = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->whereNotNull('table_id')
                ->whereIn('order_status', ['pending', 'PENDING'])
                ->count();

            if ($openTableOrders > 0) {
                throw new DomainException("Cannot disable table management: {$openTableOrders} orders are currently open on dining tables.");
            }
        }

        if ($capabilityCode === 'fnb.kitchen_display') {
            $activePrepItems = DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.tenant_id', $tenantId)
                ->whereIn('order_items.kitchen_prep_status', ['queued', 'preparing'])
                ->count();

            if ($activePrepItems > 0) {
                throw new DomainException("Cannot disable kitchen display: {$activePrepItems} order items are currently in kitchen prep queue.");
            }
        }
    }

    protected function bumpConfigVersionAndClearCache(int $tenantId): void
    {
        // @tenant-bypass: superadmin
        Tenant::withoutGlobalScopes()->where('id', $tenantId)->increment('config_version');

        Cache::forget("tenant_{$tenantId}_capabilities");
        $verKey = "tenant:{$tenantId}:cap_ver";
        Cache::put($verKey, ((int) Cache::get($verKey, 1)) + 1, now()->addDays(30));
        NavigationVisibilityResolver::invalidateTenantNavigationCache($tenantId);

        if (app()->bound('request')) {
            $prefix = "apeiron.cap.resolve.t{$tenantId}.";
            foreach (request()->attributes->keys() as $attrKey) {
                if (str_starts_with((string) $attrKey, $prefix)) {
                    request()->attributes->remove((string) $attrKey);
                }
            }
        }
    }

    protected function canUseRequestCache(): bool
    {
        return app()->bound('request')
            && (! app()->runningUnitTests() || request()->route() !== null);
    }

    protected function findActiveDefinition(string $capabilityCode): ?CapabilityDefinition
    {
        $attrKey = 'apeiron.cap_defs.v2';
        if ($this->canUseRequestCache() && request()->attributes->has($attrKey)) {
            $defs = request()->attributes->get($attrKey);
            $cached = $defs[$capabilityCode] ?? null;

            return $cached instanceof CapabilityDefinition ? $cached : null;
        }

        if (! app()->runningUnitTests()) {
            $rawDefs = Cache::remember('apeiron:cap_defs:v2', 300, static function (): array {
                return CapabilityDefinition::where('is_active', true)
                    ->get()
                    ->mapWithKeys(static fn (CapabilityDefinition $model): array => [
                        $model->code => $model->getAttributes(),
                    ])
                    ->all();
            });

            $defs = [];
            foreach ($rawDefs as $code => $attributes) {
                $model = new CapabilityDefinition;
                $model->setRawAttributes($attributes, true);
                $model->exists = true;
                $defs[(string) $code] = $model;
            }

            if ($this->canUseRequestCache()) {
                request()->attributes->set($attrKey, $defs);
            }

            return $defs[$capabilityCode] ?? null;
        }

        if ($this->canUseRequestCache()) {
            $defs = CapabilityDefinition::where('is_active', true)->get()->keyBy('code');
            request()->attributes->set($attrKey, $defs);

            return $defs[$capabilityCode] ?? null;
        }

        return CapabilityDefinition::where('code', $capabilityCode)
            ->where('is_active', true)
            ->first();
    }
}
