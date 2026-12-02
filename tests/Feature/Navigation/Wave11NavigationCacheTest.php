<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Core\Context\TenantContext;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Shift;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Wave11NavigationCacheTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $optOutFromDefaultTenant = true;

    private Tenant $tenant;

    private Store $storeA;

    private Store $storeB;

    private User $owner;

    private User $kasir;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->tenant = Tenant::create([
            'name' => 'Wave11 Nav Tenant',
            'slug' => 'w11-nav-'.uniqid(),
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
            'primary_industry' => 'fnb',
            'subscription_plan' => 'standard_trial',
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        $this->storeA = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cabang Alpha',
            'code' => 'ALP-01',
            'store_vertical' => 'fnb',
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cabang Beta',
            'code' => 'BET-02',
            'store_vertical' => 'fnb',
            'is_active' => true,
        ]);

        app(TenantContext::class)->setStoreId($this->storeA->id);

        $ownerRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'is_admin' => true,
            'permissions' => ['*'],
        ]);

        $kasirRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kasir',
            'is_admin' => false,
            'permissions' => ['pos.view', 'orders.view'],
        ]);

        $this->owner = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $ownerRole->id,
            'email' => 'owner.w11.'.uniqid().'@test.local',
            'email_verified_at' => now(),
        ]);

        $this->kasir = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $kasirRole->id,
            'email' => 'kasir.w11.'.uniqid().'@test.local',
            'email_verified_at' => now(),
        ]);

        DB::table('user_stores')->insert([
            ['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id, 'store_id' => $this->storeA->id],
            ['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id, 'store_id' => $this->storeB->id],
            ['tenant_id' => $this->tenant->id, 'user_id' => $this->kasir->id, 'store_id' => $this->storeA->id],
        ]);
    }

    public function test_command_palette_endpoint_requires_authentication_and_returns_authorized_items(): void
    {
        $this->getJson(route('navigation.command-palette'))
            ->assertStatus(401);

        $ownerRes = $this->actingAs($this->owner)
            ->getJson(route('navigation.command-palette'))
            ->assertOk();

        $ownerItems = $ownerRes->json('items');
        $this->assertIsArray($ownerItems);
        $this->assertNotEmpty($ownerItems);
        $this->assertArrayHasKey('title', $ownerItems[0]);
        $this->assertArrayHasKey('url', $ownerItems[0]);
        $this->assertArrayHasKey('value', $ownerItems[0]);

        $kasirRes = $this->actingAs($this->kasir)
            ->getJson(route('navigation.command-palette'))
            ->assertOk();

        $kasirUrls = collect($kasirRes->json('items'))->pluck('url')->all();
        $this->assertNotContains(url('/settings/users'), $kasirUrls);
    }

    public function test_shell_uses_lazy_command_palette_without_inline_json_bloat(): void
    {
        $response = $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->storeA->id])
            ->get(route('profile.edit'));

        $response->assertOk();
        $html = str_replace('\\/', '/', (string) $response->getContent());
        $this->assertStringContainsString(route('navigation.command-palette', [], false), $html);

        // Command palette registry entries should not be embedded inline in HTML on page load
        $this->assertStringNotContainsString('"haystack":', (string) $response->getContent());
    }

    public function test_navigation_lookups_are_memoized_within_request(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->storeA->id])
            ->get(route('profile.edit'));

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();

        $entitlementQueries = collect($queries)->filter(
            fn (array $q): bool => str_contains($q['query'], 'plan_entitlements')
        )->count();

        $verticalQueries = collect($queries)->filter(
            fn (array $q): bool => str_contains($q['query'], 'from `stores`') && str_contains($q['query'], 'store_vertical')
        )->count();

        $shiftQueries = collect($queries)->filter(
            fn (array $q): bool => str_contains($q['query'], 'from `shifts`') && str_contains($q['query'], '`status` = ?')
        )->count();

        $this->assertLessThanOrEqual(2, $entitlementQueries, 'Entitlement lookups must be memoized per request');
        $this->assertLessThanOrEqual(1, $verticalQueries, 'Vertical store lookup must execute at most once per request');
        $this->assertLessThanOrEqual(1, $shiftQueries, 'Active shift badge query must execute at most once per request');
    }

    public function test_notification_dropdown_scopes_void_alerts_to_active_store(): void
    {
        Shift::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->kasir->id,
            'status' => 'open',
            'opening_cash' => 100000,
            'opened_at' => now(),
        ]);

        $category = Category::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Cat Test',
            'category_code' => 'CAT-W11-'.uniqid(),
        ]);

        $product = Product::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Test Stockout Item',
            'sku' => 'SKU-OUT-'.uniqid(),
            'price' => 15000,
            'cost_price' => 8000,
            'stock' => 0,
            'is_active' => true,
            'track_inventory' => true,
        ]);

        DB::table('product_stock_balances')->updateOrInsert(
            [
                'tenant_id' => $this->tenant->id,
                'store_id' => $this->storeA->id,
                'product_id' => $product->id,
            ],
            [
                'quantity' => 0,
                'baseline_quantity' => 0,
                'baseline_movement_id' => 0,
                'updated_at' => now(),
            ]
        );

        DB::table('product_stock_balances')->updateOrInsert(
            [
                'tenant_id' => $this->tenant->id,
                'store_id' => $this->storeB->id,
                'product_id' => $product->id,
            ],
            [
                'quantity' => 12,
                'baseline_quantity' => 12,
                'baseline_movement_id' => 0,
                'updated_at' => now(),
            ]
        );

        // Even though owner's first user_stores row is storeA, active session is storeB
        $resStoreB = $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->storeB->id])
            ->get(route('profile.edit'));

        $resStoreB->assertOk();
        $resStoreB->assertDontSee('Stok Habis Terdeteksi', false);
        $resStoreB->assertDontSee('Sesi Shift Kasir Aktif', false);

        // Switching to storeA reveals storeA's stockout alert and open shift
        $resStoreA = $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->storeA->id])
            ->get(route('profile.edit'));

        $resStoreA->assertOk();
        $resStoreA->assertSee('Stok Habis Terdeteksi', false);
        $resStoreA->assertSee('Sesi Shift Kasir Aktif', false);
    }
}
