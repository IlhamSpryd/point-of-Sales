<?php

declare(strict_types=1);

namespace Tests\Feature\Domain3;

use App\Core\Context\TenantContext;
use App\Livewire\Customers\CustomerManager;
use App\Livewire\Customers\LoyaltyAndValueInstrumentManager;
use App\Livewire\Reports\AdvancedAnalyticsDashboard;
use App\Livewire\Sales\QuotationManager;
use App\Modules\Customers\Models\Customer;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Livewire;
use Tests\TestCase;

class Wave11UiAndAssetOptimizationTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $optOutFromDefaultTenant = true;

    private Tenant $tenant;

    private Store $store;

    private User $owner;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->tenant = Tenant::create([
            'name' => 'Wave11 WS3 Tenant',
            'slug' => 'w11-ws3-'.uniqid(),
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
            'primary_industry' => 'fnb',
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'WS3 Flagship Store',
            'code' => 'WS3-'.substr(uniqid(), -4),
            'store_vertical' => 'fnb',
            'is_active' => true,
        ]);

        app(TenantContext::class)->setStoreId($this->store->id);

        $ownerRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'is_admin' => true,
            'permissions' => ['*'],
        ]);

        $this->owner = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $ownerRole->id,
            'email' => 'owner.ws3.'.uniqid().'@test.local',
            'email_verified_at' => now(),
        ]);

        DB::table('user_stores')->insert([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'store_id' => $this->store->id,
        ]);
    }

    public function test_memoized_twmerge_preserves_tailwind_precedence_without_duplicate_classes(): void
    {
        $bag = new ComponentAttributeBag(['class' => 'bg-destructive p-4', 'data-test' => '1']);
        $merged = $bag->twMerge('bg-primary p-2 text-primary-foreground');
        $classes = explode(' ', (string) $merged->get('class'));

        $this->assertContains('text-primary-foreground', $classes);
        $this->assertContains('bg-destructive', $classes);
        $this->assertContains('p-4', $classes);
        $this->assertNotContains('bg-primary', $classes);
        $this->assertNotContains('p-2', $classes);
        $this->assertSame('1', $merged->get('data-test'));

        $scoped = (new ComponentAttributeBag(['header:class' => 'px-6']))->twMergeFor('header', 'px-2 py-3');
        $this->assertContains('px-6', explode(' ', (string) $scoped->get('class')));
        $this->assertContains('py-3', explode(' ', (string) $scoped->get('class')));
        $this->assertNotContains('px-2', explode(' ', (string) $scoped->get('class')));
    }

    public function test_closed_modals_are_deferred_in_customer_and_quotation_components(): void
    {
        $this->actingAs($this->owner);

        // CustomerManager: closed modal markup omitted on initial render, rendered when opened
        Livewire::test(CustomerManager::class)
            ->assertOk()
            ->assertDontSee('Customer Statement of Account')
            ->assertDontSee('Manage Customer Addresses')
            ->call('create')
            ->assertSet('showModal', true)
            ->assertSee('Add New Customer');

        // QuotationManager: create modal omitted until opened
        Livewire::test(QuotationManager::class)
            ->assertOk()
            ->assertDontSee('Create New Price Quotation')
            ->call('openCreateModal')
            ->assertSet('showCreateModal', true)
            ->assertSee('Create New Price Quotation');
    }

    public function test_loyalty_instrument_manager_defers_and_bounds_customer_dropdown(): void
    {
        $this->actingAs($this->owner);

        for ($i = 1; $i <= 30; $i++) {
            Customer::create([
                'tenant_id' => $this->tenant->id,
                'customer_code' => sprintf('CUST-W11-%03d', $i),
                'customer_type' => 'INDIVIDUAL',
                'name' => sprintf('Customer Benchmark %02d', $i),
                'is_active' => true,
            ]);
        }

        // Closed modal loads 0 customer options
        $lw = Livewire::test(LoyaltyAndValueInstrumentManager::class)
            ->assertOk()
            ->assertDontSee('Customer Benchmark 01')
            ->assertDontSee('Create New Promotional Voucher');

        // Open Gift Card modal: bounded to <= 25 customers
        $lw->set('showGiftCardModal', true)
            ->assertSee('Customer Benchmark 01')
            ->assertDontSee('Customer Benchmark 30');

        // Filtering via customerSearch locates #30 specifically
        $lw->set('customerSearch', 'Benchmark 30')
            ->assertSee('Customer Benchmark 30');
    }

    public function test_analytics_route_is_lazy_and_bundle_sizes_meet_tier1_targets(): void
    {
        $route = Route::getRoutes()->getByName('reports.analytics');
        $this->assertNotNull($route);
        $this->assertNotEmpty((new AdvancedAnalyticsDashboard)->placeholder());

        $routesContents = file_get_contents(base_path('routes/reports.php'));
        $this->assertIsString($routesContents);
        $this->assertStringContainsString("AdvancedAnalyticsDashboard::class)->lazy()->name('reports.analytics')", $routesContents);

        $manifestPath = public_path('build/manifest.json');
        $this->assertFileExists($manifestPath);

        /** @var array<string, array{file?: string}> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertArrayHasKey('resources/js/app.js', $manifest);

        $appJsPath = public_path('build/'.$manifest['resources/js/app.js']['file']);
        $this->assertFileExists($appJsPath);
        $this->assertLessThanOrEqual(135_000, filesize($appJsPath), 'Main app.js bundle must stay <= 135 KB');

        $echartsChunks = glob(public_path('build/assets/vendor-echarts-*.js')) ?: [];
        $this->assertNotEmpty($echartsChunks);
        $this->assertLessThanOrEqual(650_000, filesize($echartsChunks[0]), 'Tree-shaken ECharts vendor chunk must stay <= 650 KB');
    }
}

