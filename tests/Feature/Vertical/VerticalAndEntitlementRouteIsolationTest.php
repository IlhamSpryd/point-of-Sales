<?php

declare(strict_types=1);

namespace Tests\Feature\Vertical;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Table;
use App\Modules\Subscription\Models\Plan;
use App\Modules\Subscription\Models\PlanEntitlement;
use App\Modules\Subscription\Models\TenantEntitlementOverride;
use App\Modules\Subscription\Services\EntitlementService;
use App\Modules\Subscription\Services\SubscriptionLifecycleService;
use App\Platform\Navigation\NavigationRegistry;
use App\Platform\Navigation\NavigationVisibilityResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Wave 12 Guardrail Suite (TEST-ARCH-03 & TEST-ARCH-04):
 * Verifies server-side vertical & entitlement enforcement parity with NavigationRegistry,
 * hardened TablePolicy defense-in-depth, and Tier-1 F&B Table Management UX.
 */
class VerticalAndEntitlementRouteIsolationTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $optOutFromDefaultTenant = true;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();
        app(TenantContext::class)->clear();
    }

    public function test_retail_tenant_receives_403_across_all_fnb_vertical_routes_and_nav_hides_them(): void
    {
        ['tenant' => $tenant, 'stores' => $stores, 'users' => $users] = $this->createTenantFixture(
            industry: 'retail',
            planCode: 'enterprise_retail_'.uniqid(),
            featureOverrides: [
                EntitlementService::FEATURE_TABLE_MANAGEMENT => 'true',
                EntitlementService::FEATURE_OMNICHANNEL => 'true',
                EntitlementService::FEATURE_MULTI_BRANCH_ASSORTMENT => 'true',
            ],
            storeSpecs: [
                ['name' => 'Retail Flagship', 'code' => 'RET-01', 'vertical' => 'retail', 'channel' => 'counter_retail'],
            ],
            roles: ['Owner']
        );

        $owner = $users['Owner'];
        $store = $stores[0];

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id]);

        // All 5 F&B-only routes must return HTTP 403 even on Enterprise plan
        $this->get(route('kds.index'))->assertForbidden();
        $this->get(route('tables.index'))->assertForbidden();
        $this->get(route('inventory.modifiers'))->assertForbidden();
        $this->get(route('manufacturing.orders.index'))->assertForbidden();
        $this->get(route('integrations.ofd-channels'))->assertForbidden();

        // Retail-vertical routes must succeed cleanly
        $this->get(route('retail.barcodes.index'))->assertOk();
        $this->get(route('retail.shelf-labels.index'))->assertOk();
        $this->get(route('retail.exchanges.index'))->assertOk();

        // Navigation visibility must hide all F&B nodes
        app(TenantContext::class)->runAs($tenant->id, $store->id, function () use ($owner): void {
            $registry = app(NavigationRegistry::class);
            $resolver = app(NavigationVisibilityResolver::class);

            foreach ([
                'nav.frontline.desk.kds',
                'nav.frontline.desk.tables',
                'nav.catalog.master.modifiers',
                'nav.supply.manufacturing.orders',
                'nav.admin.org.ofd_channels',
            ] as $nodeId) {
                $node = $registry->find($nodeId);
                $this->assertNotNull($node);
                $this->assertFalse($resolver->isVisible($node, $owner), "Retail Owner must not see [{$nodeId}].");
            }
        });
    }

    public function test_entitlement_gates_enforce_server_side_403_and_policy_denial_parity(): void
    {
        ['tenant' => $tenant, 'stores' => $stores, 'users' => $users] = $this->createTenantFixture(
            industry: 'fnb',
            planCode: 'unentitled_fnb_'.uniqid(),
            featureOverrides: [
                EntitlementService::FEATURE_TABLE_MANAGEMENT => 'false',
                EntitlementService::FEATURE_MULTI_BRANCH_ASSORTMENT => 'false',
            ],
            storeSpecs: [
                ['name' => 'Cafe Starter', 'code' => 'FNB-STR', 'vertical' => 'fnb', 'channel' => 'dine_in'],
            ],
            roles: ['Owner'],
            tenantOverrides: [
                EntitlementService::FEATURE_TABLE_MANAGEMENT => 'false',
                EntitlementService::FEATURE_MULTI_BRANCH_ASSORTMENT => 'false',
            ]
        );

        $owner = $users['Owner'];
        $store = $stores[0];

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id]);

        // Unentitled F&B tenant receives 403 on all table management & multi-branch assortment routes
        $this->get(route('tables.index'))->assertForbidden();
        $this->get(route('tables.create'))->assertForbidden();
        $this->post(route('tables.store'), ['table_name' => 'A-01', 'capacity' => 4])->assertForbidden();
        $this->get(route('assortments.index'))->assertForbidden();
        $this->post(route('assortments.update'), [])->assertForbidden();

        // Defense-in-depth: TablePolicy::viewAny & NavigationVisibilityResolver deny access
        app(TenantContext::class)->runAs($tenant->id, $store->id, function () use ($owner): void {
            $this->assertTrue(Gate::forUser($owner)->denies('viewAny', Table::class));
            $this->assertTrue(Gate::forUser($owner)->denies('create', Table::class));

            $registry = app(NavigationRegistry::class);
            $resolver = app(NavigationVisibilityResolver::class);

            $tablesNode = $registry->find('nav.frontline.desk.tables');
            $assortmentNode = $registry->find('nav.catalog.master.assortment');
            $this->assertNotNull($tablesNode);
            $this->assertNotNull($assortmentNode);

            $this->assertFalse($resolver->isVisible($tablesNode, $owner));
            $this->assertFalse($resolver->isVisible($assortmentNode, $owner));

            $paletteRoutes = collect($resolver->commandPaletteItems($owner))->pluck('route')->all();
            $this->assertNotContains('tables.index', $paletteRoutes);
            $this->assertNotContains('assortments.index', $paletteRoutes);
        });
    }

    public function test_entitled_hybrid_tenant_allows_fnb_branch_tables_and_blocks_retail_branch_and_kasir(): void
    {
        ['tenant' => $tenant, 'stores' => $stores, 'users' => $users] = $this->createTenantFixture(
            industry: 'hybrid',
            planCode: 'enterprise_hybrid_'.uniqid(),
            featureOverrides: [
                EntitlementService::FEATURE_TABLE_MANAGEMENT => 'true',
                EntitlementService::FEATURE_SELF_ORDER => 'true',
            ],
            storeSpecs: [
                ['name' => 'Resto Hybrid', 'code' => 'HYB-FNB', 'vertical' => 'fnb', 'channel' => 'dine_in'],
                ['name' => 'Mart Hybrid', 'code' => 'HYB-RET', 'vertical' => 'retail', 'channel' => 'counter_retail'],
            ],
            roles: ['Owner', 'Manager', 'Kasir']
        );

        $fnbStore = $stores[0];
        $retailStore = $stores[1];
        $owner = $users['Owner'];
        $manager = $users['Manager'];
        $kasir = $users['Kasir'];

        // 1. Owner on F&B branch sees Table Management, sub-navbar & branch pill
        $response = $this->actingAs($owner)
            ->withSession(['active_store_id' => $fnbStore->id])
            ->get(route('tables.index'));

        $response->assertOk()
            ->assertSee('tables-active-branch-pill', false)
            ->assertSee('Resto Hybrid')
            ->assertSee('Frontline Desk')
            ->assertSee(route('orders.index'), false)
            ->assertSee(route('shifts.index'), false)
            ->assertSee(route('tables.index'), false);

        // Frontline Desk sub-nav is also rendered on sibling pages & tables/create
        $this->actingAs($owner)
            ->withSession(['active_store_id' => $fnbStore->id])
            ->get(route('tables.create'))
            ->assertOk()
            ->assertSee('Resto Hybrid')
            ->assertSee(route('tables.index'), false);

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $fnbStore->id])
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee(route('tables.index'), false);

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $fnbStore->id])
            ->get(route('shifts.index'))
            ->assertOk()
            ->assertSee(route('tables.index'), false);

        // 2. Manager assigned to F&B branch can access /tables and passes TablePolicy
        $this->actingAs($manager)
            ->withSession(['active_store_id' => $fnbStore->id])
            ->get(route('tables.index'))
            ->assertOk();

        app(TenantContext::class)->runAs($tenant->id, $fnbStore->id, function () use ($owner, $manager, $kasir): void {
            $this->assertTrue(Gate::forUser($owner)->allows('viewAny', Table::class));
            $this->assertTrue(Gate::forUser($manager)->allows('viewAny', Table::class));
            $this->assertTrue(Gate::forUser($kasir)->denies('viewAny', Table::class));
        });

        // 3. Cashier (Kasir) receives 403 on /tables
        $this->actingAs($kasir)
            ->withSession(['active_store_id' => $fnbStore->id])
            ->get(route('tables.index'))
            ->assertForbidden();

        // 4. Switching hybrid Owner into Retail branch blocks F&B /tables with 403
        $this->actingAs($owner)
            ->withSession(['active_store_id' => $retailStore->id])
            ->get(route('tables.index'))
            ->assertForbidden();
    }

    public function test_entitled_fnb_owner_in_all_branches_mode_sees_guidance_banner_and_fail_closed_table_list(): void
    {
        ['tenant' => $tenant, 'stores' => $stores, 'users' => $users] = $this->createTenantFixture(
            industry: 'fnb',
            planCode: 'enterprise_fnb_'.uniqid(),
            featureOverrides: [
                EntitlementService::FEATURE_TABLE_MANAGEMENT => 'true',
            ],
            storeSpecs: [
                ['name' => 'Branch Utara', 'code' => 'FNB-UTR', 'vertical' => 'fnb', 'channel' => 'dine_in'],
                ['name' => 'Branch Selatan', 'code' => 'FNB-SLT', 'vertical' => 'fnb', 'channel' => 'dine_in'],
            ],
            roles: ['Owner']
        );

        $utara = $stores[0];
        $owner = $users['Owner'];

        app(TenantContext::class)->runAs($tenant->id, $utara->id, function () use ($tenant, $utara): void {
            Table::create([
                'tenant_id' => $tenant->id,
                'store_id' => $utara->id,
                'table_name' => 'VIP-UTARA-99',
                'capacity' => 6,
                'qr_token' => hash('sha256', 'vip-utara-99-'.uniqid()),
                'token_version' => 1,
                'operational_status' => 'available',
                'is_active' => true,
            ]);
        });

        // Owner in All Branches mode sees guidance banner, quick-switch forms, and disabled create button
        $response = $this->actingAs($owner)
            ->withSession(['active_store_id' => 'all'])
            ->get(route('tables.index'));

        $response->assertOk()
            ->assertSee('tables-all-branches-pill', false)
            ->assertSee('tables-all-branches-banner', false)
            ->assertSee('add-table-disabled-btn', false)
            ->assertSee('Branch Utara')
            ->assertSee('Branch Selatan')
            ->assertDontSee('VIP-UTARA-99');

        // Create view in All Branches mode redirects cleanly instead of allowing orphan branch writes
        $this->actingAs($owner)
            ->withSession(['active_store_id' => 'all'])
            ->get(route('tables.create'))
            ->assertRedirect(route('tables.index'))
            ->assertSessionHas('error');
    }

    /**
     * @param  array<string, string>  $featureOverrides
     * @param  list<array{name: string, code: string, vertical: string, channel: string}>  $storeSpecs
     * @param  list<string>  $roles
     * @param  array<string, string>  $tenantOverrides
     * @return array{tenant: Tenant, stores: list<Store>, users: array<string, User>}
     */
    private function createTenantFixture(
        string $industry,
        string $planCode,
        array $featureOverrides,
        array $storeSpecs,
        array $roles,
        array $tenantOverrides = []
    ): array {
        $tenant = Tenant::create([
            'name' => "Wave12 {$industry} ".Str::random(6),
            'slug' => "wave12-{$industry}-".strtolower(Str::random(8)),
            'status' => 'active',
            'primary_industry' => $industry,
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
            'subscription_status' => Tenant::SUBSCRIPTION_ACTIVE,
            'subscription_plan' => $planCode,
            'country_code' => 'ID',
        ]);

        Company::create([
            'tenant_id' => $tenant->id,
            'company_code' => 'CMP-'.strtoupper(Str::random(5)),
            'company_name' => $tenant->name,
            'legal_name' => $tenant->name.' PT',
            'is_active' => true,
            'is_default' => true,
        ]);

        $plan = Plan::firstOrCreate(
            ['code' => $planCode],
            ['name' => ucfirst($planCode), 'price' => 250000, 'is_active' => true]
        );

        foreach ($featureOverrides as $featureCode => $value) {
            PlanEntitlement::updateOrCreate(
                ['plan_id' => $plan->id, 'feature_code' => $featureCode],
                ['feature_type' => 'boolean', 'value' => $value]
            );
        }

        app(SubscriptionLifecycleService::class)->activate($tenant, $plan);

        foreach ($tenantOverrides as $featureCode => $value) {
            TenantEntitlementOverride::create([
                'tenant_id' => $tenant->id,
                'feature_code' => $featureCode,
                'feature_type' => 'boolean',
                'value' => $value,
            ]);
        }

        app(EntitlementService::class)->clearCache($tenant->id);
        Artisan::call('tenant:provision-system-users', ['tenant' => $tenant->id]);

        $stores = [];
        foreach ($storeSpecs as $spec) {
            $stores[] = Store::withoutTenantScope()->create([
                'tenant_id' => $tenant->id,
                'name' => $spec['name'],
                'code' => $spec['code'].'-'.strtoupper(Str::random(4)),
                'store_vertical' => $spec['vertical'],
                'default_channel' => $spec['channel'],
                'timezone' => 'Asia/Jakarta',
                'business_date_cutoff' => '00:00',
                'is_active' => true,
            ]);
        }

        $storeIds = array_map(fn (Store $s): int => $s->id, $stores);
        $users = [];

        app(TenantContext::class)->runAs($tenant->id, $storeIds[0] ?? null, function () use ($tenant, $roles, $storeIds, &$users): void {
            foreach ($roles as $roleName) {
                $role = Role::firstOrCreate(
                    ['tenant_id' => $tenant->id, 'name' => $roleName],
                    ['permissions' => ['*'], 'is_active' => true]
                );

                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'role_id' => $role->id,
                    'name' => "{$roleName} User",
                    'email' => strtolower($roleName).'-'.Str::random(8).'@apeiron.test',
                    'password' => bcrypt('password123'),
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                $sync = [];
                foreach ($storeIds as $sId) {
                    $sync[$sId] = ['tenant_id' => $tenant->id];
                }
                if ($sync !== []) {
                    $user->stores()->sync($sync);
                }

                $users[$roleName] = $user;
            }
        });

        return [
            'tenant' => $tenant,
            'stores' => $stores,
            'users' => $users,
        ];
    }
}
