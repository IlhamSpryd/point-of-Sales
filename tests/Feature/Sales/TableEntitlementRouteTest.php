<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Subscription\Models\TenantEntitlementOverride;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class TableEntitlementRouteTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $optOutFromDefaultTenant = true;

    public function test_table_management_routes_use_the_tables_entitlement_middleware(): void
    {
        $tableRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'tables.'));

        $this->assertNotEmpty($tableRoutes);
        foreach ($tableRoutes as $route) {
            $this->assertContains(
                'enforce.entitlement:tables',
                $route->gatherMiddleware(),
                "Route [{$route->getName()}] must enforce the tables entitlement.",
            );
        }
    }

    public function test_table_management_returns_403_for_an_owner_without_the_entitlement(): void
    {
        [$owner, $store] = $this->createFnbOwnerWithTableEntitlement(false);

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->getJson(route('tables.index'))
            ->assertForbidden()
            ->assertJsonPath('code', 'ENTITLEMENT_FORBIDDEN');
    }

    public function test_table_management_allows_an_owner_with_the_existing_table_management_entitlement(): void
    {
        [$owner, $store] = $this->createFnbOwnerWithTableEntitlement(true);
        $this->withoutVite();

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->get(route('tables.index'))
            ->assertOk();
    }

    /**
     * @return array{User, Store}
     */
    private function createFnbOwnerWithTableEntitlement(bool $entitled): array
    {
        $tenant = Tenant::create([
            'name' => 'Restaurant Table Entitlement Tenant',
            'slug' => 'table-entitlement-'.Str::lower(Str::random(8)),
            'primary_industry' => 'fnb',
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
            'subscription_status' => Tenant::SUBSCRIPTION_ACTIVE,
        ]);

        return app(TenantContext::class)->runAs($tenant->id, null, function () use ($tenant, $entitled): array {
            $company = Company::create([
                'tenant_id' => $tenant->id,
                'company_code' => 'TABLE-POS',
                'company_name' => 'Restaurant Table Entitlement Company',
                'is_active' => true,
                'is_default' => true,
            ]);
            $store = Store::create([
                'tenant_id' => $tenant->id,
                'company_id' => $company->id,
                'name' => 'Restaurant Branch',
                'code' => 'TBL-BRANCH',
                'store_vertical' => 'fnb',
                'default_channel' => 'dine_in',
                'is_active' => true,
            ]);
            $role = Role::create([
                'tenant_id' => $tenant->id,
                'name' => 'Owner',
                'permissions' => ['*'],
                'is_active' => true,
            ]);
            $owner = User::factory()->create([
                'tenant_id' => $tenant->id,
                'role_id' => $role->id,
            ]);
            $owner->stores()->attach($store->id, ['tenant_id' => $tenant->id]);

            TenantEntitlementOverride::create([
                'tenant_id' => $tenant->id,
                'feature_code' => 'table_management',
                'feature_type' => 'boolean',
                'value' => $entitled ? 'true' : 'false',
            ]);

            return [$owner, $store];
        });
    }
}
