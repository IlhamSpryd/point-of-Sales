<?php

declare(strict_types=1);

namespace App\Modules\Subscription\Services;

use App\Modules\Organization\Models\Device;
use App\Modules\Organization\Models\Setting;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Subscription\Contracts\EntitlementGateInterface;
use App\Modules\Subscription\Exceptions\PlanLimitExceededException;
use App\Modules\Subscription\Models\Plan;
use App\Modules\Subscription\Models\PlanEntitlement;
use App\Modules\Subscription\Models\TenantEntitlementOverride;
use App\Modules\Subscription\Models\TenantSubscription;
use App\Platform\Navigation\NavigationVisibilityResolver;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class EntitlementService implements EntitlementGateInterface
{
    /**
     * Determines whether the tenant's active subscription plan or override grants access to a feature.
     */
    public function hasFeature(int $tenantId, string $featureKey): bool
    {
        return $this->canAccessFeature($tenantId, $featureKey);
    }

    /**
     * Determines whether the given usage count is within the tenant's plan quota.
     */
    public function withinQuota(int $tenantId, string $quotaKey, int $currentUsage): bool
    {
        $limit = $this->getQuota($tenantId, $quotaKey);
        if ($limit === PHP_INT_MAX) {
            return true;
        }

        return $currentUsage <= $limit;
    }

    public const FEATURE_RESTOCK_FORECAST = 'restock_forecast';

    public const FEATURE_OMNICHANNEL = 'omnichannel';

    public const FEATURE_ASYNC_EXPORT = 'async_export';

    public const FEATURE_TABLE_MANAGEMENT = 'table_management';

    public const FEATURE_MULTI_BRANCH_ASSORTMENT = 'multi_branch_assortment';

    public const FEATURE_SELF_ORDER = 'self_order';

    public const QUOTA_MAX_STORES = 'max_stores';

    public const QUOTA_MAX_DEVICES_PER_STORE = 'max_devices_per_store';

    public const QUOTA_MAX_EMPLOYEES = 'max_employees';

    public const QUOTA_MAX_PRODUCTS = 'max_products';

    /**
     * Memeriksa apakah tenant memiliki hak akses ke suatu fitur berbayar.
     */
    public function canAccessFeature(int $tenantId, string $featureCode): bool
    {
        if ($featureCode === 'tables') {
            $featureCode = self::FEATURE_TABLE_MANAGEMENT;
        }

        $attrKey = "apeiron.entitlement.t{$tenantId}.{$featureCode}";
        if ($this->canUseRequestCache() && request()->attributes->has($attrKey)) {
            return (bool) request()->attributes->get($attrKey);
        }

        $cacheKey = "tenant:{$tenantId}:entitlement:v2:{$featureCode}";

        $enabled = static fn (string $value): bool => in_array(strtolower($value), ['true', '1', 'yes'], true);
        $result = $this->cachedValue($cacheKey, $tenantId, $featureCode, $enabled, function () use ($tenantId, $featureCode, $enabled): bool {
            $plan = $this->resolveActivePlanForTenant($tenantId);
            if (! $plan) {
                if ($featureCode === self::FEATURE_TABLE_MANAGEMENT) {
                    return $this->isTablesEnabled($tenantId);
                }
                if ($featureCode === self::FEATURE_MULTI_BRANCH_ASSORTMENT) {
                    return true;
                }

                return false;
            }

            // 3. Cek plan entitlements
            $entitlement = PlanEntitlement::where('plan_id', $plan->id)
                ->where('feature_code', $featureCode)
                ->first();

            if (! $entitlement) {
                if ($featureCode === self::FEATURE_TABLE_MANAGEMENT) {
                    return $this->isTablesEnabled($tenantId);
                }
                if ($featureCode === self::FEATURE_MULTI_BRANCH_ASSORTMENT) {
                    return $plan->code !== 'starter';
                }

                return false;
            }

            return $enabled((string) $entitlement->value);
        });

        if ($this->canUseRequestCache()) {
            request()->attributes->set($attrKey, $result);
        }

        return $result;
    }

    /**
     * Mengambil batas kuota numerik untuk tenant.
     */
    public function getQuota(int $tenantId, string $quotaCode): int
    {
        $attrKey = "apeiron.quota.t{$tenantId}.{$quotaCode}";
        if ($this->canUseRequestCache() && request()->attributes->has($attrKey)) {
            return (int) request()->attributes->get($attrKey);
        }

        $cacheKey = "tenant:{$tenantId}:quota:v2:{$quotaCode}";

        $quota = $this->cachedValue($cacheKey, $tenantId, $quotaCode, $this->parseQuotaValue(...), function () use ($tenantId, $quotaCode): int {
            $plan = $this->resolveActivePlanForTenant($tenantId);
            if (! $plan) {
                return 1;
            }

            // 3. Cek plan entitlements
            $entitlement = PlanEntitlement::where('plan_id', $plan->id)
                ->where('feature_code', $quotaCode)
                ->first();

            if (! $entitlement) {
                return 1;
            }

            return $this->parseQuotaValue((string) $entitlement->value);
        });

        if ($this->canUseRequestCache()) {
            request()->attributes->set($attrKey, $quota);
        }

        return $quota;
    }

    /**
     * @template TValue of bool|int
     *
     * @param  callable(string): TValue  $parseOverride
     * @param  callable(): TValue  $resolvePlanValue
     * @return TValue
     */
    private function cachedValue(string $key, int $tenantId, string $code, callable $parseOverride, callable $resolvePlanValue): bool|int
    {
        /** @var TValue|null $cached */
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }

        // @tenant-bypass: platform_entitlement
        $override = TenantEntitlementOverride::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)->where('feature_code', $code)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();
        $value = $override === null ? $resolvePlanValue() : $parseOverride((string) $override->value);
        $expiresAt = now()->addHour();
        if ($override?->expires_at !== null) {
            $expiresAt = $expiresAt->min($override->expires_at);
        }
        Cache::put($key, $value, $expiresAt);

        return $value;
    }

    /**
     * Memastikan tenant belum melampaui batas kuota cabang.
     *
     * @throws DomainException
     */
    public function assertCanCreateStore(int $tenantId): void
    {
        $quota = $this->getQuota($tenantId, self::QUOTA_MAX_STORES);
        if ($quota === PHP_INT_MAX) {
            return;
        }

        // @tenant-bypass: platform_entitlement
        $currentCount = Store::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->count();

        if ($currentCount >= $quota) {
            throw PlanLimitExceededException::forQuota('cabang', $quota);
        }
    }

    /**
     * Memastikan cabang belum melampaui batas kuota perangkat fisik POS.
     *
     * @throws DomainException
     */
    public function assertCanCreateDevice(int $tenantId, int $storeId): void
    {
        $quota = $this->getQuota($tenantId, self::QUOTA_MAX_DEVICES_PER_STORE);
        if ($quota === PHP_INT_MAX) {
            return;
        }

        // @tenant-bypass: platform_entitlement
        $currentCount = Device::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)
            ->count();

        if ($currentCount >= $quota) {
            throw new DomainException("Batas kuota perangkat ({$quota}) untuk cabang ini telah tercapai. Silakan upgrade paket langganan Anda untuk menambah perangkat kasir.");
        }
    }

    /**
     * Memastikan tenant belum melampaui batas kuota pengguna/karyawan.
     *
     * @throws DomainException
     */
    public function assertCanInviteEmployee(int $tenantId): void
    {
        $quota = $this->getQuota($tenantId, self::QUOTA_MAX_EMPLOYEES);
        if ($quota === PHP_INT_MAX) {
            return;
        }

        $currentCount = User::where('tenant_id', $tenantId)->count();

        if ($currentCount >= $quota) {
            throw new DomainException("Batas kuota karyawan ({$quota}) untuk paket langganan Anda telah tercapai. Silakan upgrade paket langganan Anda untuk mengundang karyawan baru.");
        }
    }

    /**
     * Memastikan tenant belum melampaui batas kuota produk.
     * Hanya membatasi jika ada konfigurasi kuota eksplisit di override atau plan entitlement.
     *
     * @throws DomainException
     */
    public function assertCanCreateProduct(int $tenantId): void
    {
        // @tenant-bypass: platform_entitlement
        $hasExplicitQuota = TenantEntitlementOverride::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('feature_code', self::QUOTA_MAX_PRODUCTS)
            ->exists();

        if (! $hasExplicitQuota) {
            $plan = $this->resolveActivePlanForTenant($tenantId);
            if ($plan) {
                $hasExplicitQuota = PlanEntitlement::where('plan_id', $plan->id)
                    ->where('feature_code', self::QUOTA_MAX_PRODUCTS)
                    ->exists();
            }
        }

        if (! $hasExplicitQuota) {
            return;
        }

        $quota = $this->getQuota($tenantId, self::QUOTA_MAX_PRODUCTS);
        if ($quota === PHP_INT_MAX) {
            return;
        }

        $currentCount = \Illuminate\Support\Facades\DB::table('products')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->count();

        if ($currentCount >= $quota) {
            throw new DomainException("Batas kuota produk ({$quota}) untuk paket langganan Anda telah tercapai. Silakan upgrade paket Anda untuk menambah produk baru.");
        }
    }

    /**
     * Membersihkan cache entitlement dan kuota untuk tenant.
     */
    public function clearCache(int $tenantId): void
    {
        $features = [
            self::FEATURE_RESTOCK_FORECAST,
            self::FEATURE_OMNICHANNEL,
            self::FEATURE_ASYNC_EXPORT,
            self::FEATURE_TABLE_MANAGEMENT,
            self::FEATURE_MULTI_BRANCH_ASSORTMENT,
            self::FEATURE_SELF_ORDER,
        ];

        $quotas = [
            self::QUOTA_MAX_STORES,
            self::QUOTA_MAX_DEVICES_PER_STORE,
            self::QUOTA_MAX_EMPLOYEES,
            self::QUOTA_MAX_PRODUCTS,
        ];

        foreach ($features as $f) {
            Cache::forget("tenant:{$tenantId}:entitlement:v2:{$f}");
        }

        foreach ($quotas as $q) {
            Cache::forget("tenant:{$tenantId}:quota:v2:{$q}");
        }

        NavigationVisibilityResolver::invalidateTenantNavigationCache($tenantId);

        if (app()->bound('request')) {
            $prefixes = [
                "apeiron.entitlement.t{$tenantId}.",
                "apeiron.quota.t{$tenantId}.",
                "apeiron.tables.t{$tenantId}.",
                "apeiron.self_order.t{$tenantId}.",
                "apeiron.plan.t{$tenantId}",
            ];
            foreach (request()->attributes->keys() as $attrKey) {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with((string) $attrKey, $prefix)) {
                        request()->attributes->remove((string) $attrKey);
                        break;
                    }
                }
            }
        }
    }

    /**
     * Memeriksa apakah manajemen meja aktif untuk tenant dan cabang spesifik.
     * Mengimplementasikan 3 lapisan server-side (Entitlement, Setting/Config, Business Category).
     */
    public function isTablesEnabled(int $tenantId, ?int $storeId = null): bool
    {
        $attrKey = "apeiron.tables.t{$tenantId}.s".($storeId ?? 'all');
        if ($this->canUseRequestCache() && request()->attributes->has($attrKey)) {
            return (bool) request()->attributes->get($attrKey);
        }

        // 1. Cek Tenant Plan Entitlement jika didefinisikan eksplisit
        $plan = $this->resolveActivePlanForTenant($tenantId);
        if ($plan) {
            $entitlement = PlanEntitlement::where('plan_id', $plan->id)
                ->where('feature_code', self::FEATURE_TABLE_MANAGEMENT)
                ->first();
            if ($entitlement && in_array(strtolower((string) $entitlement->value), ['false', '0', 'no'], true)) {
                return $this->storeRequestAttr($attrKey, false);
            }
        }

        // Cek tenant override
        // @tenant-bypass: platform_entitlement
        $override = TenantEntitlementOverride::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('feature_code', self::FEATURE_TABLE_MANAGEMENT)
            ->first();
        if ($override && (! $override->expires_at || $override->expires_at->isFuture())) {
            if (in_array(strtolower((string) $override->value), ['false', '0', 'no'], true)) {
                return $this->storeRequestAttr($attrKey, false);
            }
            if (in_array(strtolower((string) $override->value), ['true', '1', 'yes'], true)) {
                // If explicitly overridden to true, proceed to store check
            }
        }

        // 2. Cek Konfigurasi Operasional Cabang
        if ($storeId !== null) {
            // @tenant-bypass: platform_entitlement
            $storeSetting = Setting::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('key', ["store.{$storeId}.tables_enabled", "store_{$storeId}_tables_enabled"])
                ->first();
            if ($storeSetting !== null) {
                return $this->storeRequestAttr($attrKey, filter_var($storeSetting->value, FILTER_VALIDATE_BOOLEAN));
            }
        }

        // @tenant-bypass: platform_entitlement
        $posSetting = Setting::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('key', ['pos.tables_enabled', 'tables_enabled'])
            ->first();
        if ($posSetting !== null) {
            return $this->storeRequestAttr($attrKey, filter_var($posSetting->value, FILTER_VALIDATE_BOOLEAN));
        }

        // 3. Fallback berdasarkan vertikal & kategori bisnis (Fail-closed untuk Retail)
        if ($storeId !== null) {
            $storeVertical = DB::table('stores')->where('id', $storeId)->value('store_vertical');
            if ($storeVertical === 'retail') {
                return $this->storeRequestAttr($attrKey, false);
            }
        }

        $tenantVertical = DB::table('tenants')->where('id', $tenantId)->value('primary_industry');
        if ($tenantVertical === 'retail') {
            return $this->storeRequestAttr($attrKey, false);
        }

        // @tenant-bypass: platform_entitlement
        $bizCat = Setting::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('key', 'business_category')
            ->value('value');
        if ($bizCat === 'retail_other' || $bizCat === 'fnb_cloud_kitchen' || (is_string($bizCat) && str_starts_with($bizCat, 'retail'))) {
            return $this->storeRequestAttr($attrKey, false);
        }

        return $this->storeRequestAttr($attrKey, true);
    }

    /**
     * Memeriksa apakah QR Self-Order aktif untuk tenant dan cabang spesifik.
     */
    public function isSelfOrderEnabled(int $tenantId, ?int $storeId = null): bool
    {
        if (! $this->isTablesEnabled($tenantId, $storeId)) {
            return false;
        }

        $plan = $this->resolveActivePlanForTenant($tenantId);
        if ($plan) {
            $entitlement = PlanEntitlement::where('plan_id', $plan->id)
                ->where('feature_code', self::FEATURE_SELF_ORDER)
                ->first();
            if ($entitlement && in_array(strtolower((string) $entitlement->value), ['false', '0', 'no'], true)) {
                return false;
            }
        }

        // @tenant-bypass: platform_entitlement
        $override = TenantEntitlementOverride::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('feature_code', self::FEATURE_SELF_ORDER)
            ->first();
        if ($override && (! $override->expires_at || $override->expires_at->isFuture())) {
            if (in_array(strtolower((string) $override->value), ['false', '0', 'no'], true)) {
                return false;
            }
        }

        if ($storeId !== null) {
            // @tenant-bypass: platform_entitlement
            $storeSetting = Setting::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('key', ["store.{$storeId}.self_order_enabled", "store_{$storeId}_self_order_enabled"])
                ->first();
            if ($storeSetting !== null) {
                return filter_var($storeSetting->value, FILTER_VALIDATE_BOOLEAN);
            }
        }

        // @tenant-bypass: platform_entitlement
        $posSetting = Setting::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('key', ['pos.self_order_enabled', 'self_order_enabled'])
            ->first();
        if ($posSetting !== null) {
            return filter_var($posSetting->value, FILTER_VALIDATE_BOOLEAN);
        }

        return true;
    }

    /**
     * Menemukan Plan aktif milik tenant dari tabel subscription atau kolom tenant.
     */
    public function resolveActivePlanForTenant(int $tenantId): ?Plan
    {
        $attrKey = "apeiron.plan.t{$tenantId}";
        if ($this->canUseRequestCache() && request()->attributes->has($attrKey)) {
            return request()->attributes->get($attrKey);
        }

        /** @var TenantSubscription|null $subscription */
        // @tenant-bypass: platform_entitlement
        $subscription = TenantSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', [TenantSubscription::STATUS_ACTIVE, TenantSubscription::STATUS_TRIALING])
            ->latest('id')
            ->first();

        if ($subscription && $subscription->plan) {
            if ($this->canUseRequestCache()) {
                request()->attributes->set($attrKey, $subscription->plan);
            }

            return $subscription->plan;
        }

        /** @var Tenant|null $tenant */
        // @tenant-bypass: platform_entitlement
        $tenant = Tenant::withoutGlobalScopes()->find($tenantId);
        $planCode = $tenant !== null && $tenant->subscription_plan ? $tenant->subscription_plan : 'standard_trial';

        $plan = Plan::where('code', $planCode)->first();

        if ($this->canUseRequestCache()) {
            request()->attributes->set($attrKey, $plan);
        }

        return $plan;
    }

    private function canUseRequestCache(): bool
    {
        // Queue workers also bind a request, but reuse it between jobs.
        return app()->bound('request') && request()->route() !== null;
    }

    private function storeRequestAttr(string $key, bool $value): bool
    {
        if ($this->canUseRequestCache()) {
            request()->attributes->set($key, $value);
        }

        return $value;
    }

    private function parseQuotaValue(string $val): int
    {
        $normalized = strtolower(trim($val));
        if ($normalized === 'unlimited' || $normalized === '-1') {
            return PHP_INT_MAX;
        }

        return max(0, (int) $val);
    }
}
