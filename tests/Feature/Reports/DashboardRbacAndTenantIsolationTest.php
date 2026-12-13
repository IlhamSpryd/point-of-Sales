<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Core\Context\TenantContext;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\StoreProductAssortment;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Models\StoreTarget;
use App\Modules\Reporting\Services\ExecutiveDashboardService;
use App\Modules\Reporting\Services\ManagerDashboardService;
use App\Modules\Sales\Models\Order;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardRbacAndTenantIsolationTest extends TestCase
{
    use DatabaseTransactions;

    protected Tenant $tenantA;

    protected Tenant $tenantB;

    protected Store $storeA1;

    protected Store $storeA2;

    protected Store $storeB1;

    protected User $ownerA;

    protected User $managerA;

    protected User $cashierA;

    protected User $ownerB;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        app(TenantContext::class)->clear();
        app(TenantContext::class)->runWithoutTenant(function () {
            // Setup Tenant A & B
            $this->tenantA = $this->defaultTenant;
            $this->tenantB = Tenant::create([
                'name' => 'Competitor Tenant B',
                'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
                'access_status' => Tenant::ACCESS_ACTIVE,
                'status' => 'active',
            ]);

            // Stores
            $this->storeA1 = $this->defaultStore;
            $this->storeA2 = Store::create([
                'tenant_id' => $this->tenantA->id,
                'name' => 'Branch South Jakarta',
                'address' => 'South Jakarta',
            ]);
            $this->storeB1 = Store::create([
                'tenant_id' => $this->tenantB->id,
                'name' => 'Branch B Surabaya',
                'address' => 'Surabaya',
            ]);

            // Roles with archetypes & permissions
            $executiveRole = Role::updateOrCreate(
                ['tenant_id' => $this->tenantA->id, 'name' => 'Owner'],
                [
                    'display_name' => 'Owner & Founder',
                    'dashboard_archetype' => 'executive',
                    'is_system_default' => true,
                    'is_admin' => true,
                    'permissions' => ['*'],
                ]
            );

            $managerRole = Role::updateOrCreate(
                ['tenant_id' => $this->tenantA->id, 'name' => 'Store Manager'],
                [
                    'display_name' => 'Store Manager',
                    'dashboard_archetype' => 'branch_ops',
                    'is_system_default' => true,
                    'is_admin' => false,
                    'permissions' => [
                        'dashboard',
                        'dashboard.metric.revenue',
                        'dashboard.action.approve_void_discount',
                    ],
                ]
            );

            $cashierRole = Role::updateOrCreate(
                ['tenant_id' => $this->tenantA->id, 'name' => 'Cashier'],
                [
                    'display_name' => 'Frontline Cashier',
                    'dashboard_archetype' => 'cashier_workspace',
                    'is_system_default' => true,
                    'is_admin' => false,
                    'permissions' => [
                        'dashboard',
                        'transaction.create',
                    ],
                ]
            );

            $ownerRoleB = Role::updateOrCreate(
                ['tenant_id' => $this->tenantB->id, 'name' => 'Owner B'],
                [
                    'display_name' => 'Owner B',
                    'dashboard_archetype' => 'executive',
                    'is_system_default' => true,
                    'is_admin' => true,
                    'permissions' => ['*'],
                ]
            );

            // Users
            $this->ownerA = User::factory()->create([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA1->id,
                'role_id' => $executiveRole->id,
                'name' => 'Director Tenant A',
                'email' => 'director@tenant-a.com',
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $this->ownerA->stores()->syncWithoutDetaching([
                $this->storeA1->id => ['tenant_id' => $this->tenantA->id],
                $this->storeA2->id => ['tenant_id' => $this->tenantA->id],
            ]);

            $this->managerA = User::factory()->create([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA1->id,
                'role_id' => $managerRole->id,
                'name' => 'Manager Branch A1',
                'email' => 'manager.a1@tenant-a.com',
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $this->managerA->stores()->syncWithoutDetaching([
                $this->storeA1->id => ['tenant_id' => $this->tenantA->id],
            ]);

            $this->cashierA = User::factory()->create([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA1->id,
                'role_id' => $cashierRole->id,
                'name' => 'Cashier Branch A1',
                'email' => 'cashier.a1@tenant-a.com',
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $this->cashierA->stores()->syncWithoutDetaching([
                $this->storeA1->id => ['tenant_id' => $this->tenantA->id],
            ]);

            $this->ownerB = User::factory()->create([
                'tenant_id' => $this->tenantB->id,
                'store_id' => $this->storeB1->id,
                'role_id' => $ownerRoleB->id,
                'name' => 'Director Tenant B',
                'email' => 'director@tenant-b.com',
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $this->ownerB->stores()->syncWithoutDetaching([
                $this->storeB1->id => ['tenant_id' => $this->tenantB->id],
            ]);
        });
    }

    protected function createOrderRecord(array $attributes): int
    {
        return (int) DB::table('orders')->insertGetId(array_merge([
            'order_code' => 'ORD-'.uniqid(),
            'idempotency_key' => (string) Str::uuid(),
            'order_date' => Carbon::today('Asia/Jakarta')->toDateString(),
            'subtotal_amount' => 100000.00,
            'discount_amount' => 0.00,
            'tax_amount' => 0.00,
            'service_charge_amount' => 0.00,
            'order_amount' => 100000.00,
            'order_status' => 'paid',
            'payment_status' => 'paid',
            'order_lifecycle_status' => 'completed',
            'fulfillment_status' => 'delivered',
            'currency_code' => 'IDR',
            'exchange_rate' => 1.0000,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    public function test_dashboard_chart_endpoints_use_the_same_margin_ability_as_the_page(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->managerA->role->update(['name' => 'Manager', 'dashboard_archetype' => 'executive']);
        $store = ['store_id' => $this->storeA1->id, 'period' => 'today'];

        $this->actingAs($this->managerA)
            ->getJson(route('dashboard.api.revenue-series', $store))
            ->assertOk()->assertJsonMissingPath('data.0.margin');
        $this->getJson(route('dashboard.api.profitability-combo', $store))
            ->assertOk()->assertJsonPath('gross_profit_series', []);
        $this->getJson(route('dashboard.api.waterfall-bridge', $store))
            ->assertOk()->assertJsonMissing(['step' => 'cogs']);
        $this->getJson(route('dashboard.api.drilldown.waterfall-step', $store + ['step' => 'Beban Pokok (HPP)']))
            ->assertNotFound();

        $this->actingAs($this->ownerA)
            ->getJson(route('dashboard.api.waterfall-bridge', $store))
            ->assertOk()->assertJsonFragment(['step' => 'cogs']);
        $this->getJson(route('dashboard.api.drilldown.waterfall-step', $store + ['step' => 'Beban Pokok (HPP)']))
            ->assertOk()->assertJsonPath('step_data.step', 'cogs');
    }

    public function test_executive_ranking_only_includes_stores_the_viewer_may_read(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        app(TenantContext::class)->setStoreId($this->storeA1->id);
        $service = app(ExecutiveDashboardService::class);

        $ownerData = $service->getMetrics($this->ownerA, 'today', $this->storeA1->id);
        $this->assertContains($this->storeA2->id, array_column($ownerData['branch_ranking'], 'id'));

        $managerData = $service->getMetrics($this->managerA, 'today', $this->storeA1->id);
        $this->assertSame([$this->storeA1->id], array_column($managerData['branch_ranking'], 'id'));
    }

    public function test_receipt_uses_order_store_authorization_and_omits_financial_journal_without_ability(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->managerA->role->update(['name' => 'Manager']);
        $accessibleOrder = $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->ownerA->id,
        ]);
        $otherOrder = $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA2->id,
            'user_id' => $this->ownerA->id,
        ]);

        $this->actingAs($this->managerA)
            ->getJson(route('dashboard.orders.receipt', ['orderId' => $accessibleOrder]))
            ->assertOk()->assertJsonPath('order.id', $accessibleOrder)->assertJsonMissingPath('gl_journal')
            ->assertJsonMissingPath('gl_journal_state')->assertJsonMissingPath('order.customer_name');
        $this->getJson(route('dashboard.orders.receipt', ['orderId' => $otherOrder]))
            ->assertNotFound();
    }

    public function test_analytics_export_resolves_the_branch_and_rechecks_access_in_the_worker(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        DB::table('tenant_entitlement_overrides')->insert([
            'tenant_id' => $this->tenantA->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true',
        ]);
        $this->managerA->role->update(['name' => 'Manager']);
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Storage::fake('local');

        \Livewire\Livewire::actingAs($this->managerA)
            ->test(\App\Livewire\Reports\AdvancedAnalyticsDashboard::class)
            ->assertDontSee($this->storeA2->name)
            ->call('dispatchExport', 'sales_analytics');

        $task = \App\Modules\Reporting\Models\ExportTask::query()->where('requested_by', $this->managerA->id)->sole();
        $this->assertSame($this->storeA1->id, $task->store_id);
        $this->assertSame($this->storeA1->id, $task->parameters['store_id']);

        $this->managerA->stores()->sync([$this->storeA2->id => ['tenant_id' => $this->tenantA->id]]);
        $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($this->managerA)->allows('download', $task));
        (new \App\Jobs\ProcessAnalyticsExportJob($task))->handle();
        $this->assertSame(\App\Enums\ExportTaskStatus::Failed, $task->fresh()->status);
        \Illuminate\Support\Facades\Storage::disk('local')->assertDirectoryEmpty('/');
    }

    public function test_branch_manager_without_finance_scope_cannot_open_or_export_gl_bi(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        DB::table('tenant_entitlement_overrides')->insert([
            'tenant_id' => $this->tenantA->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true',
        ]);
        $this->managerA->role->update(['name' => 'Manager']);
        \Illuminate\Support\Facades\Queue::fake();

        \Livewire\Livewire::actingAs($this->managerA)
            ->test(\App\Livewire\Reports\AdvancedAnalyticsDashboard::class)
            ->call('dispatchExport', 'financial_bi')
            ->assertForbidden();
        \Livewire\Livewire::actingAs($this->managerA)
            ->test(\App\Livewire\Reports\AdvancedAnalyticsDashboard::class)
            ->call('setTab', 'finance')
            ->assertForbidden();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_custom_reporting_role_is_branch_scoped_and_cannot_export_customer_data(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        DB::table('tenant_entitlement_overrides')->insert([
            'tenant_id' => $this->tenantA->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true',
        ]);
        $this->managerA->role->update(['permissions' => ['reports.view']]);
        \Illuminate\Support\Facades\Queue::fake();

        $viewer = \Livewire\Livewire::actingAs($this->managerA)
            ->test(\App\Livewire\Reports\AdvancedAnalyticsDashboard::class)
            ->assertSee($this->storeA1->name)
            ->assertDontSee($this->storeA2->name)
            ->call('dispatchExport', 'sales_analytics');
        $task = \App\Modules\Reporting\Models\ExportTask::query()->where('requested_by', $this->managerA->id)->sole();
        self::assertSame($this->storeA1->id, $task->store_id);

        $viewer->call('dispatchExport', 'customer_analytics')->assertForbidden();
        $this->managerA->role->update(['permissions' => []]);
        self::assertFalse(\Illuminate\Support\Facades\Gate::forUser($this->managerA)->allows('download', $task));
        (new \App\Jobs\ProcessAnalyticsExportJob($task))->handle();
        self::assertSame(\App\Enums\ExportTaskStatus::Failed, $task->fresh()->status);
    }

    public function test_company_scope_agrees_between_dashboard_and_chart_api(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $firstCompany = \App\Modules\Organization\Models\Company::create([
            'tenant_id' => $this->tenantA->id, 'company_code' => 'REPORT-A', 'company_name' => 'First Legal Entity',
        ]);
        $secondCompany = \App\Modules\Organization\Models\Company::create([
            'tenant_id' => $this->tenantA->id, 'company_code' => 'REPORT-B', 'company_name' => 'Second Legal Entity',
        ]);
        $this->storeA1->update(['company_id' => $firstCompany->id]);
        $this->storeA2->update(['company_id' => $secondCompany->id]);
        foreach ([$this->storeA1, $this->storeA2] as $store) {
            $this->createOrderRecord([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $store->id,
                'user_id' => $this->ownerA->id,
                'company_id' => $store->company_id,
            ]);
        }

        $filters = ['company_id' => $secondCompany->id, 'period' => 'today'];
        $this->actingAs($this->ownerA)->withSession(['active_store_id' => 'all'])
            ->get(route('dashboard', $filters))
            ->assertOk()->assertViewHas('executiveData', fn ($data) => $data['store_id'] === null && $data['kpi']['net_sales'] === '100000.00'
                && array_column($data['branch_ranking'], 'id') === [$this->storeA2->id]);
        $this->getJson(route('dashboard.api.revenue-series', $filters))
            ->assertOk()->assertJsonPath('data.0.net', 100000);
        $this->getJson(route('dashboard.api.revenue-series', $filters + ['store_id' => $this->storeA1->id]))
            ->assertForbidden();

        $this->storeA2->update(['company_id' => $firstCompany->id]);
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id, 'store_id' => $this->storeA2->id,
            'company_id' => $firstCompany->id, 'user_id' => $this->ownerA->id,
        ]);
        $this->getJson(route('dashboard.api.revenue-series', $filters + ['store_id' => $this->storeA2->id]))
            ->assertOk()->assertJsonPath('data.0.net', 100000);
        $this->getJson(route('dashboard.api.revenue-series', ['company_id' => $firstCompany->id, 'period' => 'today']))
            ->assertOk()->assertJsonPath('data.0.net', 200000);
    }

    public function test_bom_masks_cost_and_respects_branch_assortment(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->managerA->role->update(['name' => 'Manager']);
        $category = Category::create([
            'tenant_id' => $this->tenantA->id, 'category_name' => 'BOM test', 'category_code' => 'BOM-TEST',
        ]);
        $product = Product::forceCreate([
            'tenant_id' => $this->tenantA->id, 'category_id' => $category->id,
            'product_code' => 'BOM-MASK', 'product_name' => 'BOM product',
            'product_price' => '20.00', 'standard_cost' => '9.00', 'is_active' => true,
        ]);
        $url = route('dashboard.products.recipe-bom', ['productId' => $product->id]);

        $this->actingAs($this->managerA)->getJson($url)->assertOk()
            ->assertJsonPath('product.id', $product->id)
            ->assertJsonMissingPath('product.cogs')->assertJsonMissingPath('product.margin_pct');

        StoreProductAssortment::create([
            'tenant_id' => $this->tenantA->id, 'store_id' => $this->storeA1->id,
            'product_id' => $product->id, 'is_available' => false,
        ]);
        $this->getJson($url)->assertNotFound();

        $this->actingAs($this->ownerA)->getJson($url.'?store_id='.$this->storeA2->id)
            ->assertOk()->assertJsonPath('product.cogs', 9);
    }

    public function test_customer_bi_export_requires_pii_permission_at_enqueue_worker_and_download(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        app(TenantContext::class)->setStoreId($this->storeA1->id);
        DB::table('tenant_entitlement_overrides')->insert([
            'tenant_id' => $this->tenantA->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true',
        ]);
        $role = $this->managerA->role;
        $role->update(['permissions' => ['reports.view', 'customers.view']]);
        $this->actingAs($this->managerA)->withSession(['active_store_id' => $this->storeA1->id]);
        \Livewire\Livewire::test(\App\Livewire\Reports\AdvancedAnalyticsDashboard::class)->call('setTab', 'customers')
            ->assertSet('activeTab', 'customers')->call('dispatchExport', 'customer_analytics')->assertForbidden();

        $role->update(['permissions' => ['reports.view', 'customers.view', 'customers.export_pii']]);
        $this->actingAs($this->managerA->fresh());
        for ($count = 0; $count < 2; $count++) {
            \Livewire\Livewire::test(\App\Livewire\Reports\AdvancedAnalyticsDashboard::class)
                ->call('dispatchExport', 'customer_analytics')->assertHasNoErrors();
        }
        [$completed, $pending] = \App\Modules\Reporting\Models\ExportTask::query()
            ->where('requested_by', $this->managerA->id)->where('type', 'customer_analytics')->orderBy('id')->get()->all();
        (new \App\Jobs\ProcessAnalyticsExportJob($completed))->handle();
        $this->get(route('exports.download', $completed))->assertDownload();

        $role->update(['permissions' => ['reports.view', 'customers.view']]);
        $this->actingAs($this->managerA->fresh());
        $this->getJson(route('exports.status', $completed))->assertForbidden();
        $this->get(route('exports.download', $completed))->assertForbidden();
        (new \App\Jobs\ProcessAnalyticsExportJob($pending))->handle();
        self::assertSame(\App\Enums\ExportTaskStatus::Failed, $pending->fresh()->status);
        self::assertNull($pending->fresh()->file_path);
    }

    public function test_company_chart_excludes_sales_without_proven_legal_attribution(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $company = \App\Modules\Organization\Models\Company::create([
            'tenant_id' => $this->tenantA->id, 'company_code' => 'LEGACY-CHECK', 'company_name' => 'Current Operator',
        ]);
        $this->storeA1->update(['company_id' => $company->id]);
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id, 'store_id' => $this->storeA1->id, 'user_id' => $this->ownerA->id,
        ]);

        $this->actingAs($this->ownerA)->withSession(['active_store_id' => 'all'])
            ->getJson(route('dashboard.api.revenue-series', ['company_id' => $company->id, 'period' => 'today']))
            ->assertOk()->assertJsonPath('data.0.net', 0);
    }

    public function test_tenant_isolation_strictly_prevents_cross_tenant_data_leakage(): void
    {
        $today = Carbon::today('Asia/Jakarta')->toDateString();

        // Create Order in Tenant A (Rp 500.000)
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->ownerA->id,
            'order_date' => $today,
            'subtotal_amount' => 500000.00,
            'discount_amount' => 0.00,
            'order_amount' => 500000.00,
            'order_status' => 'paid',
        ]);

        // Create Order in Tenant B (Rp 1.200.000)
        $this->createOrderRecord([
            'tenant_id' => $this->tenantB->id,
            'store_id' => $this->storeB1->id,
            'user_id' => $this->ownerB->id,
            'order_date' => $today,
            'subtotal_amount' => 1200000.00,
            'discount_amount' => 0.00,
            'order_amount' => 1200000.00,
            'order_status' => 'paid',
        ]);

        // Query Tenant A as Owner A
        $this->actingAs($this->ownerA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $executiveService = app(ExecutiveDashboardService::class);
        $metricsA = $executiveService->getMetrics($this->ownerA, 'today');

        // Net sales in Tenant A must be exactly Rp 500.000 (never includes Tenant B's 1.200.000)
        $this->assertSame('500000.00', $metricsA['accrualSales']['net_sales']);

        // Query Tenant B as Owner B
        $this->actingAs($this->ownerB);
        app(TenantContext::class)->setTenantId($this->tenantB->id);
        $metricsB = $executiveService->getMetrics($this->ownerB, 'today');

        // Net sales in Tenant B must be exactly Rp 1.200.000 (never includes Tenant A's 500.000)
        $this->assertSame('1200000.00', $metricsB['accrualSales']['net_sales']);
    }

    public function test_store_isolation_locks_branch_manager_to_assigned_store(): void
    {
        $today = Carbon::today('Asia/Jakarta')->toDateString();

        // Order in Store A1: Rp 350.000
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->managerA->id,
            'order_date' => $today,
            'subtotal_amount' => 350000.00,
            'discount_amount' => 0.00,
            'order_amount' => 350000.00,
            'order_status' => 'paid',
        ]);

        // Order in Store A2: Rp 650.000
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA2->id,
            'user_id' => $this->ownerA->id,
            'order_date' => $today,
            'subtotal_amount' => 650000.00,
            'discount_amount' => 0.00,
            'order_amount' => 650000.00,
            'order_status' => 'paid',
        ]);

        $this->actingAs($this->managerA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $managerService = app(ManagerDashboardService::class);

        // Even if Store Manager attempts to request Store A2, service enforces user's assigned store A1
        $managerMetrics = $managerService->getMetrics($this->managerA, $this->storeA2->id);

        $this->assertSame($this->storeA1->id, $managerMetrics['store_id']);
        $this->assertSame(350000.0, $managerMetrics['todayStoreSales']);
        $this->assertSame(1, $managerMetrics['todayTransactionCount']);
    }

    public function test_branch_ops_uses_the_current_business_day_and_includes_handed_over_unpaid_sales(): void
    {
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->storeA1->forceFill(['timezone' => 'Asia/Makassar', 'business_date_cutoff' => '03:00'])->save();
        $this->travelTo(Carbon::parse('2026-12-10 01:45:00', 'Asia/Makassar'));
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id, 'store_id' => $this->storeA1->id, 'user_id' => $this->ownerA->id,
            'order_date' => '2026-12-10', 'business_date' => '2026-12-09', 'business_timezone' => 'Asia/Makassar',
            'business_cutoff' => '03:00', 'control_transferred_at' => '2026-12-09 17:40:00',
            'order_status' => 'pending', 'recognition_requires_handover' => true,
            'subtotal_amount' => 100000, 'discount_amount' => 15000,
        ]);

        $metrics = app(ManagerDashboardService::class)->getMetrics($this->managerA, $this->storeA1->id);
        self::assertSame('2026-12-09', $metrics['business_date']);
        self::assertSame(85000.0, $metrics['todayStoreSales']);
        self::assertSame(1, $metrics['todayTransactionCount']);
        self::assertNull($metrics['today_kpi']['daily_target']);
    }

    public function test_dynamic_rbac_widget_permission_gating_masks_profit_margin_payload(): void
    {
        $today = Carbon::today('Asia/Jakarta')->toDateString();

        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->ownerA->id,
            'order_date' => $today,
            'subtotal_amount' => 1000000.00,
            'discount_amount' => 0.00,
            'order_amount' => 1000000.00,
            'order_status' => 'paid',
        ]);

        $executiveService = app(ExecutiveDashboardService::class);

        // 1. User WITHOUT dashboard.metric.profit_margin (Manager A)
        $this->actingAs($this->managerA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $metricsWithoutMargin = $executiveService->getMetrics($this->managerA, 'today');

        $this->assertFalse($metricsWithoutMargin['has_profit_margin_permission']);
        $this->assertFalse($metricsWithoutMargin['chartOptions']['is_dual_axis']);
        $this->assertArrayNotHasKey('cogs', $metricsWithoutMargin['accrualSales']);
        $this->assertArrayNotHasKey('gross_profit', $metricsWithoutMargin['accrualSales']);
        $this->assertArrayNotHasKey('gross_margin_pct', $metricsWithoutMargin['accrualSales']);

        // 2. User WITH dashboard.metric.profit_margin (Owner A)
        $this->actingAs($this->ownerA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $metricsWithMargin = $executiveService->getMetrics($this->ownerA, 'today');

        $this->assertTrue($metricsWithMargin['has_profit_margin_permission']);
        $this->assertTrue($metricsWithMargin['chartOptions']['is_dual_axis']);
        $this->assertArrayHasKey('gross_profit', $metricsWithMargin['accrualSales']);
        $this->assertArrayHasKey('gross_margin_pct', $metricsWithMargin['accrualSales']);
    }

    public function test_archetype_resolution_routes_personas_to_correct_workspaces(): void
    {
        // 1. Cashier Role resolves to cashier_workspace and renders Fast POS CTA
        $this->actingAs($this->cashierA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->assertSame('cashier_workspace', $this->cashierA->getDashboardArchetype());

        $responseCashier = $this->get(route('dashboard'));
        $responseCashier->assertStatus(200);
        $responseCashier->assertSee('data-dashboard-view="cashier_workspace"', false);
        $responseCashier->assertSee('Buka POS');
        $responseCashier->assertSee('Belum ada shift aktif');

        // 2. Store Manager Role resolves to branch_ops and renders Approval Queue
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->cashierA->id,
            'order_date' => Carbon::today('Asia/Jakarta')->toDateString(),
            'order_status' => 'void',
            'payment_status' => 'refunded',
            'order_lifecycle_status' => 'cancelled',
            'order_amount' => 75000.00,
            'subtotal_amount' => 75000.00,
            'void_reason' => 'Customer input wrong items',
            'created_at' => Carbon::now('Asia/Jakarta'),
        ]);

        $this->actingAs($this->managerA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->assertSame('branch_ops', $this->managerA->getDashboardArchetype());

        $responseManager = $this->get(route('dashboard'));
        $responseManager->assertStatus(200);
        $responseManager->assertSee('Branch Ops');
        $responseManager->assertSee('Menunggu persetujuan');
        $responseManager->assertSee('Review &amp; Authorize', false);

        // 3. Owner Role resolves to executive and renders Executive BI & ECharts
        $this->actingAs($this->ownerA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->assertSame('executive', $this->ownerA->getDashboardArchetype());

        $responseOwner = $this->get(route('dashboard', ['scope' => 'all']));
        $responseOwner->assertStatus(200);
        $responseOwner->assertSee('Executive BI');
        $responseOwner->assertSee('Sales &amp; Profit Margin Evolution', false);
        $responseOwner->assertSee('Perbandingan cabang');
    }

    public function test_plan_vs_actual_attainment_calculation_in_executive_service(): void
    {
        $now = Carbon::now('Asia/Jakarta');
        $targetPeriod = $now->format('Y-m');

        // Create target: 100.000.000 for Store A1 this month
        StoreTarget::updateOrCreate(
            [
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA1->id,
                'target_period' => $targetPeriod,
            ],
            [
                'company_id' => null,
                'target_net_sales' => 100000000.00,
                'target_gross_profit' => 40000000.00,
                'target_transaction_count' => 1000,
            ]
        );

        // Create sales in Store A1: 25.000.000
        $this->createOrderRecord([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->ownerA->id,
            'order_date' => $now->toDateString(),
            'subtotal_amount' => 25000000.00,
            'discount_amount' => 0.00,
            'order_amount' => 25000000.00,
            'order_status' => 'paid',
        ]);

        $this->actingAs($this->ownerA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $executiveService = app(ExecutiveDashboardService::class);
        $metrics = $executiveService->getMetrics($this->ownerA, '30d', $this->storeA1->id);

        $this->assertArrayHasKey('planVsActual', $metrics);
        $this->assertSame('100000000.00', $metrics['planVsActual']['target_net_sales']);
        $this->assertSame('25.00', $metrics['planVsActual']['attainment_pct']);
        $this->assertNull($metrics['planVsActual']['run_rate_projection']);
        $this->assertSame('in_progress', $metrics['planVsActual']['status']);
    }
}
