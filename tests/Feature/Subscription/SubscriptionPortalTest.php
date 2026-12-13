<?php

declare(strict_types=1);

namespace Tests\Feature\Subscription;

use App\Core\Context\TenantContext;
use App\Livewire\Subscription\SubscriptionPortal;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Subscription\Models\Plan;
use App\Modules\Subscription\Models\TenantSubscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SubscriptionPortalTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

    private Store $store;

    private Role $role;

    private User $user;

    private Plan $starterPlan;

    private Plan $enterprisePlan;

    protected function afterSubclassSetUp(): void
    {
        $this->tenant = Tenant::create([
            'name' => 'SaaS Subscriber Group '.uniqid(),
            'code' => 'SUB-'.strtoupper(Str::random(4)),
            'slug' => 'sub-'.uniqid(),
            'status' => 'ACTIVE',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        $this->store = Store::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Main Outlet Grand Indonesia',
            'code' => 'STR-'.substr(uniqid(), 0, 10),
            'is_active' => true,
        ]);

        app(TenantContext::class)->setStoreId($this->store->id);

        $this->role = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'permissions' => ['*'],
        ]);

        $this->user = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Tenant Owner Administrator',
            'email' => 'owner.saas.'.uniqid().'@example.com',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $this->role->id,
            'is_active' => true,
        ]);

        DB::table('user_stores')->insert([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'store_id' => $this->store->id,
        ]);

        // Create Plans
        $this->starterPlan = Plan::firstOrCreate(
            ['code' => 'starter'],
            [
                'name' => 'Starter Tier',
                'description' => 'Entry plan for single-store business',
                'price' => '299000.00',
                'billing_cycle' => 'monthly',
                'is_active' => true,
            ]
        );

        $this->enterprisePlan = Plan::firstOrCreate(
            ['code' => 'enterprise'],
            [
                'name' => 'Enterprise Unlimited Tier',
                'description' => 'Full enterprise capability with unlimited branches and devices',
                'price' => '1499000.00',
                'billing_cycle' => 'monthly',
                'is_active' => true,
            ]
        );

        // Assign active subscription
        TenantSubscription::create([
            'tenant_id' => $this->tenant->id,
            'plan_id' => $this->starterPlan->id,
            'status' => 'active',
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->addDays(25),
        ]);
    }

    public function test_subscription_portal_renders_current_tier_and_resource_quotas(): void
    {
        Livewire::actingAs($this->user)
            ->test(SubscriptionPortal::class)
            ->assertStatus(200)
            ->assertSee('SaaS Subscription & Quota Portal', false)
            ->assertSee('Physical Stores')
            ->assertSee('POS Registers')
            ->assertSee('Staff & Users');
    }

    public function test_quota_meter_distinguishes_large_finite_unlimited_and_zero_limits(): void
    {
        $gate = \Mockery::mock(\App\Modules\Subscription\Contracts\EntitlementGateInterface::class);
        $gate->shouldReceive('resolveActivePlanForTenant')->with($this->tenant->id)->andReturn($this->starterPlan);
        $gate->shouldReceive('getQuota')->with($this->tenant->id, 'max_stores')->andReturn(1000);
        $gate->shouldReceive('getQuota')->with($this->tenant->id, 'max_devices_per_store')->andReturn(PHP_INT_MAX);
        $gate->shouldReceive('getQuota')->with($this->tenant->id, 'max_employees')->andReturn(0);
        $this->app->instance(\App\Modules\Subscription\Contracts\EntitlementGateInterface::class, $gate);

        Livewire::actingAs($this->user)->test(SubscriptionPortal::class)
            ->assertSee('1 / 1000')
            ->assertSee('Unlimited')
            ->assertSee('1 / 0')
            ->assertSee('aria-label="Physical Stores"', false)
            ->assertDontSee('aria-label="Staff &amp; Users"', false);
    }

    public function test_invitation_meter_uses_the_same_override_as_staff_enforcement(): void
    {
        DB::table('tenant_entitlement_overrides')->insert([
            ['tenant_id' => $this->tenant->id, 'feature_code' => 'max_employees', 'feature_type' => 'quota', 'value' => '0'],
            ['tenant_id' => $this->tenant->id, 'feature_code' => 'max_users', 'feature_type' => 'quota', 'value' => '1000'],
        ]);
        $entitlement = app(\App\Modules\Subscription\Services\EntitlementService::class);
        $entitlement->clearCache($this->tenant->id);

        Livewire::actingAs($this->user)->test(SubscriptionPortal::class)
            ->assertViewHas('userUsage', ['used' => 1, 'limit' => 0]);

        $this->expectException(\DomainException::class);
        $entitlement->assertCanInviteEmployee($this->tenant->id);
    }

    public function test_cached_export_and_invitation_overrides_stop_at_their_expiry(): void
    {
        $this->freezeTime(function (): void {
            $tenantId = $this->tenant->id;
            $entitlement = app(\App\Modules\Subscription\Services\EntitlementService::class);
            $planQuota = $entitlement->getQuota($tenantId, 'max_employees');
            $planExport = $entitlement->hasFeature($tenantId, 'async_export');
            $overrideQuota = $planQuota === 0 ? 2 : 0;
            DB::table('tenant_entitlement_overrides')->insert([
                ['tenant_id' => $tenantId, 'feature_code' => 'max_employees', 'feature_type' => 'quota', 'value' => (string) $overrideQuota, 'expires_at' => now()->addMinute()],
                ['tenant_id' => $tenantId, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => $planExport ? 'false' : 'true', 'expires_at' => now()->addMinute()],
            ]);
            $entitlement->clearCache($tenantId);

            self::assertSame($overrideQuota, $entitlement->getQuota($tenantId, 'max_employees'));
            self::assertSame(! $planExport, $entitlement->hasFeature($tenantId, 'async_export'));
            $this->travel(61)->seconds();
            self::assertSame($planQuota, $entitlement->getQuota($tenantId, 'max_employees'));
            self::assertSame($planExport, $entitlement->hasFeature($tenantId, 'async_export'));
        });
    }

    public function test_long_lived_worker_does_not_memoize_entitlements_on_the_console_request(): void
    {
        $this->freezeTime(function (): void {
            $tenantId = $this->tenant->id;
            $entitlement = app(\App\Modules\Subscription\Services\EntitlementService::class);
            $planExport = $entitlement->hasFeature($tenantId, 'async_export');
            DB::table('tenant_entitlement_overrides')->insert([
                'tenant_id' => $tenantId, 'feature_code' => 'async_export', 'feature_type' => 'feature',
                'value' => $planExport ? 'false' : 'true', 'expires_at' => now()->addMinute(),
            ]);
            $entitlement->clearCache($tenantId);

            $this->app->instance('env', 'local');
            try {
                self::assertNull(request()->route());
                self::assertSame(! $planExport, $entitlement->hasFeature($tenantId, 'async_export'));
                $this->travel(61)->seconds();
                self::assertSame($planExport, $entitlement->hasFeature($tenantId, 'async_export'));
            } finally {
                $this->app->instance('env', 'testing');
            }
        });
    }

    public function test_subscription_portal_allows_requesting_plan_upgrade(): void
    {
        Livewire::actingAs($this->user)
            ->test(SubscriptionPortal::class)
            ->set('selectedPlanId', $this->enterprisePlan->id)
            ->call('requestPlanUpgrade')
            ->assertHasNoErrors()
            ->assertSet('isUpgradeModalOpen', false);
    }

    public function test_subscription_portal_route_access_restricted_by_role(): void
    {
        // 1. Owner can access via route
        $response = $this->actingAs($this->user)->get(route('subscription.portal'));
        $response->assertOk();

        // 2. Kasir cannot access subscription portal
        $kasirRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kasir',
            'permissions' => ['orders.create'],
        ]);

        $kasirUser = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kasir Staff',
            'email' => 'kasir.'.uniqid().'@example.com',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $kasirRole->id,
            'is_active' => true,
        ]);

        DB::table('user_stores')->insert([
            'tenant_id' => $this->tenant->id,
            'user_id' => $kasirUser->id,
            'store_id' => $this->store->id,
        ]);

        $responseKasir = $this->actingAs($kasirUser)->get(route('subscription.portal'));
        $this->assertContains($responseKasir->status(), [403, 302]);
    }
}
