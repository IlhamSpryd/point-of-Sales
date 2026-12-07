<?php

declare(strict_types=1);

namespace Tests\Feature\Organization;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Table;
use App\Modules\Subscription\Models\Plan;
use App\Modules\Subscription\Models\PlanEntitlement;
use App\Modules\Subscription\Services\EntitlementService;
use App\Modules\Subscription\Services\SubscriptionLifecycleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Wave 12 Guardrail Suite (BRANCH-001 & TEST-ARCH-07):
 * Verifies role restrictions on All-Branches switch, single-store branch assignment guards,
 * and complete cleanup of stale POS/table/cart session keys across branch transitions.
 */
class StoreSwitchStateTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $optOutFromDefaultTenant = true;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();
        app(TenantContext::class)->clear();
    }

    public function test_non_owner_roles_cannot_switch_to_all_branches_mode(): void
    {
        ['stores' => [$store1, $store2], 'users' => $users] = $this->createMultiBranchFixture();

        foreach (['Manager', 'Supervisor', 'Kasir', 'SwitchCustom'] as $roleName) {
            $user = $users[$roleName];

            $this->actingAs($user)
                ->withSession(['active_store_id' => $store1->id])
                ->post(route('store.switch'), ['store_id' => 'all'])
                ->assertForbidden();

            $this->assertSame($store1->id, session('active_store_id'));
        }

        // Manager assigned only to store1 cannot switch into store2 either
        $scopedManager = $users['ScopedManager'];
        $this->actingAs($scopedManager)
            ->withSession(['active_store_id' => $store1->id])
            ->post(route('store.switch'), ['store_id' => (string) $store2->id])
            ->assertForbidden();

        $this->assertSame($store1->id, session('active_store_id'));
    }

    public function test_owner_branch_switch_clears_table_and_cart_session_keys_and_updates_table_listing(): void
    {
        ['tenant' => $tenant, 'stores' => [$store1, $store2], 'users' => $users] = $this->createMultiBranchFixture();
        $owner = $users['Owner'];

        $table1 = $this->createTable($tenant, $store1, 'SWITCH-BR1');
        $table2 = $this->createTable($tenant, $store2, 'SWITCH-BR2');

        // Seed active table & POS cart session keys from Branch 1
        $this->actingAs($owner)
            ->withSession([
                'active_store_id' => $store1->id,
                'current_table_id' => $table1->id,
                'current_table_name' => $table1->table_name,
                'current_qr_token_version' => 1,
                'cashier_table_id' => $table1->id,
                'pos_cart' => [['product_id' => 99, 'qty' => 2]],
                'customer_cart' => [['product_id' => 99, 'qty' => 1]],
            ])
            ->post(route('store.switch'), ['store_id' => (string) $store2->id])
            ->assertRedirect();

        $this->assertSame($store2->id, session('active_store_id'));
        $this->assertNull(session('current_table_id'));
        $this->assertNull(session('current_table_name'));
        $this->assertNull(session('current_qr_token_version'));
        $this->assertNull(session('cashier_table_id'));
        $this->assertNull(session('pos_cart'));
        $this->assertNull(session('customer_cart'));

        // Table management now renders Branch 2 tables only
        $this->get(route('tables.index'))
            ->assertOk()
            ->assertSee($table2->table_name)
            ->assertSee('Branch Beta')
            ->assertDontSee($table1->table_name);
    }

    public function test_owner_can_switch_to_all_branches_and_back_to_specific_branch_cleanly(): void
    {
        ['tenant' => $tenant, 'stores' => [$store1, $store2], 'users' => $users] = $this->createMultiBranchFixture();
        $owner = $users['Owner'];

        $table1 = $this->createTable($tenant, $store1, 'ALL-BR1-TBL');
        $table2 = $this->createTable($tenant, $store2, 'ALL-BR2-TBL');

        // 1. Switch to All Branches -> fails closed on table rows & displays guidance banner
        $this->actingAs($owner)
            ->withSession([
                'active_store_id' => $store1->id,
                'cashier_table_id' => $table1->id,
            ])
            ->post(route('store.switch'), ['store_id' => 'all'])
            ->assertRedirect();

        $this->assertSame('all', session('active_store_id'));
        $this->assertNull(session('cashier_table_id'));

        $this->get(route('tables.index'))
            ->assertOk()
            ->assertSee('tables-all-branches-pill', false)
            ->assertSee('tables-all-branches-banner', false)
            ->assertDontSee($table1->table_name)
            ->assertDontSee($table2->table_name);

        // 2. Quick-switch back into Branch Alpha -> restores Branch Alpha tables immediately
        $this->post(route('store.switch'), ['store_id' => (string) $store1->id])
            ->assertRedirect();

        $this->assertSame($store1->id, session('active_store_id'));

        $this->get(route('tables.index'))
            ->assertOk()
            ->assertSee($table1->table_name)
            ->assertDontSee($table2->table_name);
    }

    /**
     * @return array{tenant: Tenant, stores: array{0: Store, 1: Store}, users: array<string, User>}
     */
    private function createMultiBranchFixture(): array
    {
        $tenant = Tenant::create([
            'name' => 'Switch Tenant '.Str::random(6),
            'slug' => 'switch-tenant-'.strtolower(Str::random(8)),
            'status' => 'active',
            'primary_industry' => 'fnb',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
            'subscription_status' => Tenant::SUBSCRIPTION_ACTIVE,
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

        $planCode = 'ent_switch_'.uniqid();
        $plan = Plan::create([
            'name' => 'Enterprise Switch Plan',
            'code' => $planCode,
            'price' => 300000,
            'is_active' => true,
        ]);
        PlanEntitlement::create([
            'plan_id' => $plan->id,
            'feature_code' => EntitlementService::FEATURE_TABLE_MANAGEMENT,
            'feature_type' => 'boolean',
            'value' => 'true',
        ]);
        app(SubscriptionLifecycleService::class)->activate($tenant, $plan);
        app(EntitlementService::class)->clearCache($tenant->id);

        Artisan::call('tenant:provision-system-users', ['tenant' => $tenant->id]);

        $store1 = Store::withoutTenantScope()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Branch Alpha',
            'code' => 'ALP-'.strtoupper(Str::random(4)),
            'store_vertical' => 'fnb',
            'default_channel' => 'dine_in',
            'timezone' => 'Asia/Jakarta',
            'business_date_cutoff' => '00:00',
            'is_active' => true,
        ]);

        $store2 = Store::withoutTenantScope()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Branch Beta',
            'code' => 'BET-'.strtoupper(Str::random(4)),
            'store_vertical' => 'fnb',
            'default_channel' => 'dine_in',
            'timezone' => 'Asia/Jakarta',
            'business_date_cutoff' => '00:00',
            'is_active' => true,
        ]);

        $users = [];
        app(TenantContext::class)->runAs($tenant->id, $store1->id, function () use ($tenant, $store1, $store2, &$users): void {
            $roleConfigs = [
                'Owner' => [
                    'stores' => [$store1->id, $store2->id],
                    'permissions' => ['*'],
                ],
                'Manager' => [
                    'stores' => [$store1->id, $store2->id],
                    'permissions' => ['dashboard', 'reports.*', 'orders.*', 'shifts.*', 'tables.*', 'stores.switch'],
                ],
                'Supervisor' => [
                    'stores' => [$store1->id, $store2->id],
                    'permissions' => ['orders.*', 'shifts.*', 'stores.switch'],
                ],
                'Kasir' => [
                    'stores' => [$store1->id],
                    'permissions' => ['orders.create', 'orders.view', 'payments.create', 'shifts.own'],
                ],
            ];

            foreach ($roleConfigs as $roleName => $cfg) {
                $role = Role::firstOrCreate(
                    ['tenant_id' => $tenant->id, 'name' => $roleName],
                    ['permissions' => $cfg['permissions'], 'is_active' => true]
                );

                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'role_id' => $role->id,
                    'name' => "{$roleName} Switch",
                    'email' => strtolower($roleName).'-sw-'.Str::random(8).'@apeiron.test',
                    'password' => bcrypt('password123'),
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                $sync = [];
                foreach ($cfg['stores'] as $sId) {
                    $sync[$sId] = ['tenant_id' => $tenant->id];
                }
                $user->stores()->sync($sync);
                $users[$roleName] = $user;
            }

            $customRole = Role::create([
                'tenant_id' => $tenant->id,
                'name' => 'BranchSwitchCustom',
                'permissions' => ['stores.switch'],
                'is_active' => true,
            ]);
            $customUser = User::create([
                'tenant_id' => $tenant->id,
                'role_id' => $customRole->id,
                'name' => 'Custom Switch',
                'email' => 'custom-sw-'.Str::random(8).'@apeiron.test',
                'password' => bcrypt('password123'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $customUser->stores()->sync([
                $store1->id => ['tenant_id' => $tenant->id],
                $store2->id => ['tenant_id' => $tenant->id],
            ]);
            $users['SwitchCustom'] = $customUser;

            $mgrRole = Role::where('tenant_id', $tenant->id)->where('name', 'Manager')->firstOrFail();
            $scopedMgr = User::create([
                'tenant_id' => $tenant->id,
                'role_id' => $mgrRole->id,
                'name' => 'Scoped Manager',
                'email' => 'scoped-mgr-'.Str::random(8).'@apeiron.test',
                'password' => bcrypt('password123'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $scopedMgr->stores()->sync([$store1->id => ['tenant_id' => $tenant->id]]);
            $users['ScopedManager'] = $scopedMgr;
        });

        return [
            'tenant' => $tenant,
            'stores' => [$store1, $store2],
            'users' => $users,
        ];
    }

    private function createTable(Tenant $tenant, Store $store, string $name): Table
    {
        return app(TenantContext::class)->runAs($tenant->id, $store->id, function () use ($tenant, $store, $name): Table {
            return Table::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'store_id' => $store->id,
                'table_name' => $name,
                'table_code' => 'TBL-'.strtoupper(Str::random(6)),
                'capacity' => 4,
                'area' => 'Main',
                'is_active' => true,
                'operational_status' => 'available',
                'qr_token' => hash('sha256', $name.uniqid()),
                'qr_token_version' => 1,
                'secure_token' => (string) Str::uuid(),
            ]);
        });
    }
}
