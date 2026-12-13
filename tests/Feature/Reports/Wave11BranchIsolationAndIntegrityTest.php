<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Core\Context\TenantContext;
use App\Enums\CashDrawerMovementCategoryEnum;
use App\Enums\OrderStatus;
use App\Enums\StockMovementType;
use App\Livewire\Inventory\IngredientLedger;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Services\CashierWorkspaceService;
use App\Modules\Reporting\Services\DashboardOperationsQueryService;
use App\Modules\Reporting\Services\DashboardOverviewQueryService;
use App\Modules\Sales\Models\CashDrawerMovement;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\Shift;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class Wave11BranchIsolationAndIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $optOutFromDefaultTenant = true;

    private Tenant $tenant;

    private Tenant $otherTenant;

    private Store $storeA;

    private Store $storeB;

    private Store $otherStore;

    private User $owner;

    private User $managerStoreB;

    private User $kasirStoreA;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $uid = substr(uniqid(), -5);

        $this->tenant = Tenant::create([
            'name' => "Wave11 WS4 {$uid}",
            'slug' => "w11-ws4-{$uid}",
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
            'primary_industry' => 'fnb',
        ]);

        $this->otherTenant = Tenant::create([
            'name' => "Other WS4 {$uid}",
            'slug' => "w11-oth-{$uid}",
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
            'primary_industry' => 'retail',
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        $this->storeA = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Branch Alpha',
            'code' => "ALP-{$uid}",
            'store_vertical' => 'fnb',
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Branch Beta',
            'code' => "BET-{$uid}",
            'store_vertical' => 'fnb',
            'is_active' => true,
        ]);

        app(TenantContext::class)->setTenantId($this->otherTenant->id);
        $this->otherStore = Store::create([
            'tenant_id' => $this->otherTenant->id,
            'name' => 'Retail Gamma',
            'code' => "GAM-{$uid}",
            'store_vertical' => 'retail',
            'is_active' => true,
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);
        app(TenantContext::class)->setStoreId($this->storeA->id);

        $ownerRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'is_admin' => true,
            'dashboard_archetype' => 'executive',
            'permissions' => ['*'],
        ]);

        $mgrRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Manager',
            'is_admin' => false,
            'dashboard_archetype' => 'executive',
            'permissions' => ['dashboard.view', 'dashboard.metric.revenue', 'dashboard.metric.profit_margin', 'reports.view_margins'],
        ]);

        $kasirRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kasir',
            'is_admin' => false,
            'dashboard_archetype' => 'cashier',
            'permissions' => ['dashboard.view', 'pos.view'],
        ]);

        $this->owner = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $ownerRole->id,
            'email' => "owner.ws4.{$uid}@test.local",
            'email_verified_at' => now(),
        ]);

        $this->managerStoreB = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $mgrRole->id,
            'email' => "mgrb.ws4.{$uid}@test.local",
            'email_verified_at' => now(),
        ]);

        $this->kasirStoreA = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $kasirRole->id,
            'email' => "kasir.ws4.{$uid}@test.local",
            'email_verified_at' => now(),
        ]);

        DB::table('user_stores')->insert([
            ['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id, 'store_id' => $this->storeA->id],
            ['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id, 'store_id' => $this->storeB->id],
            ['tenant_id' => $this->tenant->id, 'user_id' => $this->managerStoreB->id, 'store_id' => $this->storeB->id],
            ['tenant_id' => $this->tenant->id, 'user_id' => $this->kasirStoreA->id, 'store_id' => $this->storeA->id],
        ]);
    }

    public function test_chart_api_enforces_store_authorization_and_respects_active_branch_session(): void
    {
        // Jakarta is already on the next business day.
        $this->travelTo(Carbon::parse('2026-12-13 17:30:00', 'UTC'));
        $businessDate = now('Asia/Jakarta')->toDateString();

        Order::withoutTenantScope()->forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->owner->id,
            'order_code' => 'ORD-A-'.Str::random(5),
            'order_date' => $businessDate,
            'order_status' => OrderStatus::Paid,
            'payment_method' => 'cash',
            'subtotal_amount' => 150000,
            'order_amount' => 150000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        app(TenantContext::class)->setStoreId($this->storeB->id);
        Order::withoutTenantScope()->forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeB->id,
            'user_id' => $this->owner->id,
            'order_code' => 'ORD-B-'.Str::random(5),
            'order_date' => $businessDate,
            'order_status' => OrderStatus::Paid,
            'payment_method' => 'cash',
            'subtotal_amount' => 45000,
            'order_amount' => 45000,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        app(TenantContext::class)->setStoreId($this->storeA->id);

        // Manager of Store B cannot query Store A or cross-tenant stores
        $this->actingAs($this->managerStoreB)
            ->withSession(['active_store_id' => $this->storeB->id])
            ->getJson(route('dashboard.api.revenue-series', ['store_id' => $this->storeA->id]))
            ->assertStatus(403);

        $this->actingAs($this->managerStoreB)
            ->withSession(['active_store_id' => $this->storeB->id])
            ->getJson(route('dashboard.api.revenue-series', ['store_id' => $this->otherStore->id]))
            ->assertStatus(403);

        // Owner switching session to Store B receives ONLY Store B revenue in Chart API without explicit ?store_id
        $ownerRes = $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->storeB->id])
            ->getJson(route('dashboard.api.revenue-series', ['period' => 'today']))
            ->assertOk();

        $netSeries = $ownerRes->json('net_series');
        $this->assertEqualsWithDelta(45000.0, (float) end($netSeries), 0.01);
    }

    public function test_cashier_workspace_and_receipt_drawer_capture_captured_payments_and_cash_movements(): void
    {
        $shift = Shift::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->kasirStoreA->id,
            'status' => 'open',
            'opening_balance' => 200000,
            'opened_at' => now()->subHours(2),
        ]);

        CashDrawerMovement::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'shift_id' => $shift->id,
            'created_by' => $this->kasirStoreA->id,
            'type' => 'cash_in',
            'category' => CashDrawerMovementCategoryEnum::RestockChange,
            'amount' => 50000,
            'reason' => 'Change topup',
        ]);

        $order = Order::withoutTenantScope()->forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->kasirStoreA->id,
            'shift_id' => $shift->id,
            'order_code' => 'ORD-CAP-'.Str::random(5),
            'order_date' => now()->toDateString(),
            'order_status' => OrderStatus::Paid,
            'payment_method' => 'cash',
            'subtotal_amount' => 80000,
            'order_amount' => 80000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        Payment::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'order_id' => $order->id,
            'shift_id' => $shift->id,
            'payment_method' => 'cash',
            'amount' => 80000,
            'status' => 'captured',
        ]);

        /** @var CashierWorkspaceService $cashierService */
        $cashierService = app(CashierWorkspaceService::class);
        $workspace = $cashierService->getWorkspaceData($this->kasirStoreA);

        $this->assertTrue($workspace['has_active_shift']);
        $this->assertEquals(80000.0, (float) $workspace['sales']['cash_sales']);
        // 200,000 opening + 80,000 captured cash + 50,000 cash_in = 330,000
        $this->assertEquals(330000.0, (float) $workspace['shift_expected_cash']);

        /** @var DashboardOperationsQueryService $ops */
        $ops = app(DashboardOperationsQueryService::class);
        $receipt = $ops->getTransactionReceiptDetail($this->tenant->id, $order->id);
        $this->assertNotEmpty($receipt['order']);
        $this->assertCount(1, $receipt['tenders']);
    }

    public function test_reporting_uses_real_cogs_margins_real_period_filtering_and_valid_deep_links(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 17:30:00', 'UTC'));
        $businessNow = now('Asia/Jakarta');

        $category = Category::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Food',
            'category_code' => 'FD-'.Str::random(4),
        ]);

        $product = Product::withoutTenantScope()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Wagyu Bowl',
            'sku' => 'WGY-'.Str::random(4),
            'price' => 100000,
            'cost_price' => 30000, // 70% real margin, NOT 42.5%
            'stock' => 0,
            'is_active' => true,
            'track_inventory' => true,
        ]);

        $todayOrder = Order::withoutTenantScope()->forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->owner->id,
            'order_code' => 'ORD-TDY-'.Str::random(4),
            'order_date' => $businessNow->toDateString(),
            'order_status' => OrderStatus::Paid,
            'payment_method' => 'cash',
            'subtotal_amount' => 100000,
            'order_amount' => 100000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        OrderItem::withoutTenantScope()->forceCreate([
            'tenant_id' => $this->tenant->id,
            'order_id' => $todayOrder->id,
            'product_id' => $product->id,
            'qty' => 1,
            'order_price' => 100000,
            'order_subtotal' => 100000,
            'hpp_snapshot' => 30000,
        ]);

        // Historical order 10 days ago (excluded by 'today' filter)
        $oldOrder = Order::withoutTenantScope()->forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->owner->id,
            'order_code' => 'ORD-OLD-'.Str::random(4),
            'order_date' => $businessNow->subDays(10)->toDateString(),
            'order_status' => OrderStatus::Paid,
            'payment_method' => 'cash',
            'subtotal_amount' => 200000,
            'order_amount' => 200000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        OrderItem::withoutTenantScope()->forceCreate([
            'tenant_id' => $this->tenant->id,
            'order_id' => $oldOrder->id,
            'product_id' => $product->id,
            'qty' => 2,
            'order_price' => 100000,
            'order_subtotal' => 200000,
            'hpp_snapshot' => 30000,
        ]);

        /** @var DashboardOverviewQueryService $overview */
        $overview = app(DashboardOverviewQueryService::class);
        $revSeries = $overview->getRevenueSeries($this->tenant->id, $this->storeA->id, 'today', 'daily', true);
        $this->assertEquals(70.0, $revSeries['margin_series'][0]);

        $kpis = $overview->getKpis($this->tenant->id, $this->storeA->id, 'today', true);
        $this->assertEquals(70.0, end($kpis['sparklines']['margin_pct']));
        $this->assertEquals(0.0, end($kpis['sparklines']['cash_collected'])); // no payments created => real cash 0.0, not 100k

        /** @var DashboardOperationsQueryService $ops */
        $ops = app(DashboardOperationsQueryService::class);
        $unitToday = $ops->getProductUnitEconomics($this->tenant->id, $this->storeA->id, 'today');
        $this->assertSame(1, $unitToday['items'][0]['units_sold']);
        $this->assertEquals(100000.0, end($unitToday['items'][0]['sparkline']));
        $this->assertEquals(0.0, $unitToday['items'][0]['sparkline'][0]); // no hardcoded $rev * 0.1!

        $alerts = $ops->getOperationalAlerts($this->tenant->id, $this->storeA->id);
        foreach ($alerts as $alert) {
            $this->assertNotSame('/inventory/stock-opname', $alert['action_url'] ?? null);
            $this->assertNotSame('/pricing', $alert['action_url'] ?? null);
        }
    }

    public function test_retail_store_uses_product_stock_movement_ledger_ui(): void
    {
        app(TenantContext::class)->setTenantId($this->otherTenant->id);
        app(TenantContext::class)->setStoreId($this->otherStore->id);

        $retailOwnerRole = Role::create([
            'tenant_id' => $this->otherTenant->id,
            'name' => 'Owner',
            'is_admin' => true,
            'permissions' => ['*'],
        ]);

        $retailOwner = User::factory()->create([
            'tenant_id' => $this->otherTenant->id,
            'role_id' => $retailOwnerRole->id,
            'email' => 'retail.ws4.'.uniqid().'@test.local',
            'email_verified_at' => now(),
        ]);

        DB::table('user_stores')->insert([
            'tenant_id' => $this->otherTenant->id,
            'user_id' => $retailOwner->id,
            'store_id' => $this->otherStore->id,
        ]);

        $category = Category::withoutTenantScope()->create([
            'tenant_id' => $this->otherTenant->id,
            'category_name' => 'Electronics',
            'category_code' => 'ELC-'.Str::random(4),
        ]);

        $retailProduct = Product::withoutTenantScope()->create([
            'tenant_id' => $this->otherTenant->id,
            'category_id' => $category->id,
            'name' => 'Retail Barcode Scanner',
            'sku' => 'RET-'.Str::random(4),
            'price' => 450000,
            'cost_price' => 250000,
            'stock' => 20,
            'is_active' => true,
            'track_inventory' => true,
        ]);

        StockMovement::withoutTenantScope()->create([
            'tenant_id' => $this->otherTenant->id,
            'store_id' => $this->otherStore->id,
            'product_id' => $retailProduct->id,
            'type' => StockMovementType::GoodsReceipt,
            'quantity' => 20,
            'unit_cost' => '250000.0000',
            'reason' => 'Initial retail GRN',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->actingAs($retailOwner)
            ->withSession(['active_store_id' => $this->otherStore->id]);

        Livewire::test(IngredientLedger::class)
            ->assertOk()
            ->assertSet('ledgerMode', 'products')
            ->assertSee('Product Stock Ledger')
            ->assertSee('Retail Barcode Scanner')
            ->assertSee('Initial retail GRN');
    }
}
