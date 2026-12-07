<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\RoleService;
use App\Modules\Organization\Services\UserService;
use App\Modules\Subscription\Models\Plan;
use App\Modules\Subscription\Models\PlanEntitlement;
use App\Modules\Subscription\Models\TenantEntitlementOverride;
use App\Modules\Subscription\Services\EntitlementService;
use App\Modules\Subscription\Services\SubscriptionLifecycleService;
use App\Platform\Navigation\NavigationVisibilityResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Wave 12 Guardrail Suite (CACHE-001, AUTH-001, TEST-ARCH-08, TEST-ARCH-12):
 * 1. Verifies immediate command palette cache invalidation & separation across
 *    role changes, permission edits, branch-specific role overrides, and entitlement toggles.
 * 2. Verifies 100% parity between NavigationVisibilityResolver / Command Palette and
 *    HTTP RoleMiddleware across all canonical roles, including Delegated IT Admin.
 */
class CommandPaletteAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $optOutFromDefaultTenant = true;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();
        app(TenantContext::class)->clear();
    }

    public function test_command_palette_invalidates_immediately_on_role_permission_store_role_and_entitlement_changes(): void
    {
        ['tenant' => $tenant, 'stores' => [$store1, $store2], 'roles' => $roles] = $this->createFnbMultiBranchTenant();

        app(TenantContext::class)->setTenantId($tenant->id);
        app(TenantContext::class)->setStoreId($store1->id);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $roles['Owner']->id,
            'name' => 'Cache Test User',
            'email' => 'cache-user-'.Str::random(8).'@apeiron.test',
            'password' => bcrypt('password123'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $user->stores()->sync([
            $store1->id => ['tenant_id' => $tenant->id],
            $store2->id => ['tenant_id' => $tenant->id],
        ]);

        // 1. Warm command palette cache as Owner -> includes tables.index, users.index, subscription.portal
        $ownerRoutes = $this->fetchPaletteRoutes($user, $store1->id);
        $this->assertContains('tables.index', $ownerRoutes);
        $this->assertContains('users.index', $ownerRoutes);
        $this->assertContains('subscription.portal', $ownerRoutes);

        // Repeat request within cache TTL continues returning Owner destinations
        $this->assertContains('subscription.portal', $this->fetchPaletteRoutes($user, $store1->id));

        // 2. Role Demotion (Owner -> Kasir) via UserService::update() invalidates immediately
        app(UserService::class)->update($user, [
            'role_id' => $roles['Kasir']->id,
            'store_ids' => [$store1->id, $store2->id],
        ]);
        $user->refresh();

        $demotedRoutes = $this->fetchPaletteRoutes($user, $store1->id);
        $this->assertNotContains('subscription.portal', $demotedRoutes);
        $this->assertNotContains('users.index', $demotedRoutes);
        $this->assertNotContains('tables.index', $demotedRoutes);
        $this->assertContains('transaction.create', $demotedRoutes, 'Demoted routes: '.implode(', ', $demotedRoutes));
        $this->assertContains('orders.index', $demotedRoutes);

        // 3. Per-branch role override isolation: Store 2 assigned Manager in user_store_roles while Store 1 remains Kasir
        DB::table('user_store_roles')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'store_id' => $store2->id,
            'role_id' => $roles['Manager']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNotContains('tables.index', $this->fetchPaletteRoutes($user, $store1->id));
        $this->assertContains('tables.index', $this->fetchPaletteRoutes($user, $store2->id));
        $this->actingAs($user)->withSession(['active_store_id' => $store1->id])->get(route('tables.index'))->assertForbidden();
        $this->actingAs($user)->withSession(['active_store_id' => $store2->id])->get(route('tables.index'))->assertOk();

        // 4. Role permission edit via RoleService::update() invalidates immediately
        $customRole = Role::create([
            'tenant_id' => $tenant->id,
            'name' => 'Custom Floor Watcher',
            'permissions' => ['orders.view'],
            'is_active' => true,
        ]);
        $customUser = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $customRole->id,
            'name' => 'Custom Palette User',
            'email' => 'custom-pal-'.Str::random(8).'@apeiron.test',
            'password' => bcrypt('password123'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $customUser->stores()->sync([$store1->id => ['tenant_id' => $tenant->id]]);

        $beforeEdit = $this->fetchPaletteRoutes($customUser, $store1->id);
        $this->assertContains('orders.index', $beforeEdit);
        $this->assertNotContains('dashboard', $beforeEdit);

        app(RoleService::class)->update($customRole, [
            'name' => 'Custom Floor Watcher',
            'permissions' => ['orders.view', 'dashboard'],
        ]);

        // Fresh user load mirrors a subsequent browser HTTP request hydrated by SessionGuard
        $customUser = $customUser->fresh();
        $afterEdit = $this->fetchPaletteRoutes($customUser, $store1->id);
        $this->assertContains('dashboard', $afterEdit);

        // 5. Entitlement toggle (table_management = false) + EntitlementService::clearCache() invalidates immediately
        $owner = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $roles['Owner']->id,
            'name' => 'Ent Owner',
            'email' => 'ent-owner-'.Str::random(8).'@apeiron.test',
            'password' => bcrypt('password123'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->assertContains('tables.index', $this->fetchPaletteRoutes($owner, $store1->id));

        TenantEntitlementOverride::create([
            'tenant_id' => $tenant->id,
            'feature_code' => EntitlementService::FEATURE_TABLE_MANAGEMENT,
            'feature_type' => 'boolean',
            'value' => 'false',
        ]);
        app(EntitlementService::class)->clearCache($tenant->id);

        $this->assertNotContains('tables.index', $this->fetchPaletteRoutes($owner, $store1->id));
    }

    public function test_full_rbac_matrix_parity_between_navigation_visibility_command_palette_and_http_routes(): void
    {
        ['tenant' => $tenant, 'stores' => [$store1], 'roles' => $roles] = $this->createFnbMultiBranchTenant();

        app(TenantContext::class)->setTenantId($tenant->id);
        app(TenantContext::class)->setStoreId($store1->id);

        $testRoutes = [
            'subscription.portal',
            'tables.index',
            'kds.index',
            'dashboard',
            'finance.index',
            'inventory.ingredients',
            'purchasing.orders.index',
            'sales.orders.index',
            'hr.employees.index',
            'users.index',
            'roles.index',
            'orders.index',
            'transaction.create',
        ];

        $roleKeys = [
            'Owner',
            'Admin',
            'Manager',
            'Kasir',
            'Waiter',
            'Cook',
            'Barista',
            'Inventory',
            'Finance',
            'Sales',
            'Supervisor',
        ];

        $resolver = app(NavigationVisibilityResolver::class);

        foreach ($roleKeys as $key) {
            $role = $roles[$key];
            $user = User::create([
                'tenant_id' => $tenant->id,
                'role_id' => $role->id,
                'name' => "Matrix {$key}",
                'email' => strtolower($key).'-mat-'.Str::random(8).'@apeiron.test',
                'password' => bcrypt('password123'),
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $user->stores()->sync([$store1->id => ['tenant_id' => $tenant->id]]);

            $paletteRoutes = $this->fetchPaletteRoutes($user, $store1->id);

            $resolverRoutes = app(TenantContext::class)->runAs($tenant->id, $store1->id, function () use ($resolver, $user): array {
                return collect($resolver->commandPaletteItems($user))
                    ->pluck('route')
                    ->filter()
                    ->values()
                    ->all();
            });

            sort($paletteRoutes);
            sort($resolverRoutes);
            $this->assertSame($resolverRoutes, $paletteRoutes, "Command palette endpoint diverges from NavigationVisibilityResolver for [{$key}].");

            foreach ($testRoutes as $routeName) {
                $response = $this->actingAs($user)
                    ->withSession(['active_store_id' => $store1->id])
                    ->get(route($routeName));

                $status = $response->getStatusCode();
                $inPalette = in_array($routeName, $paletteRoutes, true);

                if ($status === 403) {
                    $this->assertFalse(
                        $inPalette,
                        "AUTH-001 Parity Violation: Role [{$key}] sees [{$routeName}] in Command Palette despite HTTP 403."
                    );
                }

                if ($inPalette) {
                    $this->assertNotSame(
                        403,
                        $status,
                        "AUTH-001 Parity Violation: Route [{$routeName}] visible in palette returned 403 for [{$key}]."
                    );
                    $this->assertSame(
                        200,
                        $status,
                        "Route [{$routeName}] visible in palette returned unexpected status {$status} for [{$key}]."
                    );
                }
            }

            // Explicit AUTH-001 & SoD assertion for Delegated IT Admin (ROLE-ADM)
            if ($key === 'Admin') {
                foreach (['subscription.portal', 'tables.index', 'kds.index', 'hr.employees.index', 'inventory.ingredients'] as $forbiddenForAdmin) {
                    $this->actingAs($user)
                        ->withSession(['active_store_id' => $store1->id])
                        ->get(route($forbiddenForAdmin))
                        ->assertForbidden();
                    $this->assertNotContains($forbiddenForAdmin, $paletteRoutes);
                }
            }
        }

        // Also verify legacy seeded Admin role_code 'ROL-ADMIN' with is_system_default=true has zero wildcard bypass
        ['tenant' => $legacyTenant, 'stores' => [$legacyStore], 'roles' => $legacyRoles] = $this->createFnbMultiBranchTenant(adminRoleCode: 'ROL-ADMIN');
        $legacyAdmin = User::create([
            'tenant_id' => $legacyTenant->id,
            'role_id' => $legacyRoles['Admin']->id,
            'name' => 'Legacy ROL-ADMIN',
            'email' => 'legacy-adm-'.Str::random(8).'@apeiron.test',
            'password' => bcrypt('password123'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $legacyAdmin->stores()->sync([$legacyStore->id => ['tenant_id' => $legacyTenant->id]]);
        foreach (['subscription.portal', 'tables.index', 'kds.index', 'hr.employees.index'] as $forbiddenLegacy) {
            $this->actingAs($legacyAdmin)
                ->withSession(['active_store_id' => $legacyStore->id])
                ->get(route($forbiddenLegacy))
                ->assertForbidden();
        }
    }

    /**
     * @return list<string>
     */
    private function fetchPaletteRoutes(User $user, int $storeId): array
    {
        $response = $this->actingAs($user)
            ->withSession(['active_store_id' => $storeId])
            ->getJson(route('navigation.command-palette'));

        $response->assertOk();

        $items = $response->json('items') ?? $response->json();

        return collect($items)
            ->map(function (array $item): ?string {
                $route = $item['route'] ?? null;
                if (is_string($route) && $route !== '') {
                    return $route;
                }

                $url = $item['url'] ?? null;
                if (! is_string($url) || $url === '') {
                    return null;
                }

                $path = parse_url($url, PHP_URL_PATH) ?: '/';
                foreach (app('router')->getRoutes() as $r) {
                    if ('/'.ltrim($r->uri(), '/') === $path && in_array('GET', $r->methods(), true) && $r->getName()) {
                        return $r->getName();
                    }
                }

                return null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array{tenant: Tenant, stores: array{0: Store, 1: Store}, roles: array<string, Role>}
     */
    private function createFnbMultiBranchTenant(string $adminRoleCode = 'ROLE-ADM'): array
    {
        $tenant = Tenant::create([
            'name' => 'Palette Auth '.Str::random(6),
            'slug' => 'pal-auth-'.strtolower(Str::random(8)),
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

        $planCode = 'pal_ent_'.uniqid();
        $plan = Plan::create([
            'name' => 'Palette Ent Plan',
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
            'name' => 'Palette Branch 1',
            'code' => 'PB1-'.strtoupper(Str::random(4)),
            'store_vertical' => 'fnb',
            'default_channel' => 'dine_in',
            'timezone' => 'Asia/Jakarta',
            'business_date_cutoff' => '00:00',
            'is_active' => true,
        ]);

        $store2 = Store::withoutTenantScope()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Palette Branch 2',
            'code' => 'PB2-'.strtoupper(Str::random(4)),
            'store_vertical' => 'fnb',
            'default_channel' => 'dine_in',
            'timezone' => 'Asia/Jakarta',
            'business_date_cutoff' => '00:00',
            'is_active' => true,
        ]);

        $roleSpecs = [
            'Owner' => ['name' => 'Owner', 'code' => 'ROLE-OWN', 'sys' => true, 'perms' => ['*']],
            'Admin' => ['name' => 'Admin', 'code' => $adminRoleCode, 'sys' => true, 'perms' => ['dashboard', 'reports.*', 'orders.*', 'users.*', 'roles.*', 'stores.*', 'settings.*', 'shifts.*', 'purchasing.*', 'customers.*', 'products.*', 'pricing.*', 'finance.*']],
            'Manager' => ['name' => 'Manager', 'code' => 'ROLE-MGR', 'sys' => true, 'perms' => ['dashboard', 'reports.*', 'orders.*', 'users.view', 'shifts.*', 'tables.*', 'inventory.*', 'purchasing.*', 'customers.*', 'products.*', 'pricing.*', 'discounts.*', 'finance.*', 'hr.*']],
            'Finance' => ['name' => 'Finance', 'code' => 'ROLE-FIN', 'sys' => true, 'perms' => ['finance.*', 'sales.orders.*', 'sales.invoices.*', 'purchasing.invoice.*', 'customers.view', 'customers.credit.*', 'reports.financial.*']],
            'Sales' => ['name' => 'Sales', 'code' => 'ROLE-SLS', 'sys' => true, 'perms' => ['sales.*', 'customers.*', 'products.view', 'pricing.view']],
            'Kasir' => ['name' => 'Kasir', 'code' => 'ROLE-KSR', 'sys' => true, 'perms' => ['orders.create', 'orders.view', 'payments.create', 'shifts.own']],
            'Waiter' => ['name' => 'Waiter', 'code' => 'ROLE-WTR', 'sys' => true, 'perms' => ['orders.create', 'orders.view', 'tables.view', 'kds.access']],
            'Barista' => ['name' => 'Barista', 'code' => 'ROLE-BAR', 'sys' => true, 'perms' => ['orders.view', 'kds.view', 'kds.update', 'kds.access']],
            'Inventory' => ['name' => 'Inventory', 'code' => 'ROLE-INV', 'sys' => true, 'perms' => ['inventory.*', 'ingredients.*', 'purchasing.*', 'products.view', 'pricing.view']],
            'Supervisor' => ['name' => 'Supervisor', 'code' => 'ROLE-SPV', 'sys' => true, 'perms' => ['orders.*', 'shifts.*', 'reports.daily', 'void.approve']],
            'Cook' => ['name' => 'Cook', 'code' => 'ROLE-COK', 'sys' => true, 'perms' => ['orders.view', 'kds.view', 'kds.update', 'kds.access']],
        ];

        $roles = [];
        app(TenantContext::class)->runAs($tenant->id, $store1->id, function () use ($tenant, $roleSpecs, &$roles): void {
            foreach ($roleSpecs as $key => $spec) {
                $roles[$key] = Role::create([
                    'tenant_id' => $tenant->id,
                    'name' => $spec['name'],
                    'role_code' => $spec['code'],
                    'is_system_default' => $spec['sys'],
                    'permissions' => $spec['perms'],
                    'is_active' => true,
                ]);
            }
        });

        return [
            'tenant' => $tenant,
            'stores' => [$store1, $store2],
            'roles' => $roles,
        ];
    }
}
