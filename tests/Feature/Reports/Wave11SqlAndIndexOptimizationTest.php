<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Core\Context\TenantContext;
use App\Enums\IngredientStockMovementTypeEnum;
use App\Enums\OrderStatus;
use App\Livewire\DiscountManager;
use App\Livewire\Finance\JournalEntryManager;
use App\Livewire\Inventory\IngredientLedger;
use App\Livewire\ShiftManager;
use App\Modules\Finance\Enums\AccountingPeriodStatusEnum;
use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Models\AccountingPeriod;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\IngredientStockMovement;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Pricing\Models\Discount;
use App\Modules\Pricing\Models\DiscountRedemption;
use App\Modules\Reporting\Services\Analytics\RestockPredictionService;
use App\Modules\Reporting\Services\CashierWorkspaceService;
use App\Modules\Reporting\Services\DashboardService;
use App\Modules\Reporting\Services\ExecutiveDashboardService;
use App\Modules\Reporting\Services\ManagerDashboardService;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Services\ShiftService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class Wave11SqlAndIndexOptimizationTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

    private Store $store;

    private Role $ownerRole;

    private User $owner;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $uid = substr(uniqid(), -6);
        $this->tenant = Tenant::create([
            'name' => "Wave11 WS1 {$uid}",
            'slug' => "w11-ws1-{$uid}",
            'status' => 'active',
            'access_status' => Tenant::ACCESS_ACTIVE,
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'primary_industry' => 'fnb',
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'WS1 Outlet',
            'code' => "W11-{$uid}",
            'store_vertical' => 'fnb',
            'is_active' => true,
        ]);

        app(TenantContext::class)->setStoreId($this->store->id);

        $this->ownerRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'is_admin' => true,
            'dashboard_archetype' => 'executive',
            'permissions' => ['*'],
        ]);

        $this->owner = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'WS1 Owner',
            'email' => "w11.owner.{$uid}@test.internal",
            'email_normalized' => "w11.owner.{$uid}@test.internal",
            'password' => bcrypt('password'),
            'role_id' => $this->ownerRole->id,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $this->owner->stores()->attach($this->store->id, ['tenant_id' => $this->tenant->id]);
    }

    public function test_wave11_composite_indexes_exist_on_database(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Index metadata check targets MariaDB/MySQL.');
        }

        $db = DB::connection()->getDatabaseName();
        $expected = [
            'orders' => [
                'idx_orders_tenant_created_id',
                'idx_orders_tenant_store_created_id',
                'idx_orders_tenant_status_date_amt',
                'idx_orders_tenant_status_created',
            ],
            'payments' => [
                'idx_payments_tenant_status_created',
                'idx_payments_tenant_store_status_created',
                'idx_payments_tenant_shift_method_status',
            ],
            'order_returns' => [
                'idx_order_returns_tenant_status_completed',
                'idx_order_returns_tenant_status_created',
            ],
            'ingredient_stock_movements' => [
                'idx_ism_tenant_created_id',
                'idx_ism_tenant_type_created_ing',
            ],
            'stock_movements' => [
                'idx_sm_tenant_created_id',
                'idx_sm_tenant_store_created_id',
            ],
            'journal_entries' => [
                'idx_je_tenant_posting_id',
            ],
            'loyalty_ledger' => [
                'idx_loyalty_tenant_created_id',
            ],
        ];

        foreach ($expected as $table => $indexNames) {
            $found = collect(DB::select(
                'SELECT DISTINCT index_name FROM information_schema.statistics WHERE table_schema = ? AND table_name = ?',
                [$db, $table]
            ))->pluck('index_name')->all();

            foreach ($indexNames as $indexName) {
                $this->assertContains($indexName, $found, "Missing composite index {$indexName} on {$table}");
            }
        }
    }

    public function test_dashboard_controller_executes_only_active_archetype_service(): void
    {
        $restockMock = Mockery::mock(RestockPredictionService::class);
        $restockMock->shouldNotReceive('recomputeAll');
        $this->app->instance(RestockPredictionService::class, $restockMock);

        $legacyMock = Mockery::mock(DashboardService::class);
        $legacyMock->shouldNotReceive('getDashboardMetrics');
        $this->app->instance(DashboardService::class, $legacyMock);

        $managerMock = Mockery::mock(ManagerDashboardService::class);
        $managerMock->shouldNotReceive('getMetrics');
        $this->app->instance(ManagerDashboardService::class, $managerMock);

        $cashierMock = Mockery::mock(CashierWorkspaceService::class);
        $cashierMock->shouldNotReceive('getWorkspaceData');
        $this->app->instance(CashierWorkspaceService::class, $cashierMock);

        $execMock = Mockery::mock(ExecutiveDashboardService::class)->makePartial();
        $execMock->shouldReceive('getMetrics')->once()->andReturn([
            'period' => '30d',
            'kpi' => ['gross_sales' => 0, 'net_sales' => 0, 'total_orders' => 0, 'aov' => 0],
            'accrual_sales' => ['gross_sales' => 0, 'net_sales' => 0, 'total_orders' => 0, 'aov' => 0],
            'accrualSales' => ['gross_sales' => 0, 'net_sales' => 0, 'total_orders' => 0, 'aov' => 0],
            'plan_vs_actual' => ['target_revenue' => 0],
            'planVsActual' => ['target_revenue' => 0],
            'gl_trust' => ['status_state' => 'reconciled', 'is_reconciled' => true, 'status_badge' => '100% Reconciled', 'status_text' => 'OK'],
            'glTrustIndicator' => ['status_state' => 'reconciled', 'is_reconciled' => true, 'status_badge' => '100% Reconciled', 'status_text' => 'OK'],
            'branch_ranking' => [],
            'branchRanking' => [],
            'has_profit_margin_permission' => true,
            'revenue_series' => ['labels' => [], 'data' => [], 'gross_series' => [], 'net_series' => [], 'prior_series' => [], 'target_series' => [], 'margin_series' => []],
            'payment_methods' => ['items' => [], 'categories' => [], 'series' => []],
            'profitability_combo' => ['labels' => [], 'gross_profit_series' => [], 'margin_pct_series' => []],
            'waterfall_bridge' => ['steps' => []],
            'sales_mix' => ['by_category' => [], 'by_payment_method' => []],
            'demand_heatmap' => ['cells' => []],
            'outlet_comparison' => [],
            'product_unit_economics' => ['items' => [], 'total' => 0],
            'inventory_intelligence' => ['summary' => [], 'stock_control_table' => []],
            'recent_transactions' => ['items' => [], 'total' => 0],
            'operational_alerts' => [],
        ]);
        $this->app->instance(ExecutiveDashboardService::class, $execMock);

        $this->actingAs($this->owner)
            ->get(route('dashboard'))
            ->assertOk();
    }

    public function test_dashboard_service_never_triggers_recompute_all_on_empty_forecasts(): void
    {
        $restockMock = Mockery::mock(RestockPredictionService::class);
        $restockMock->shouldNotReceive('recomputeAll');
        $this->app->instance(RestockPredictionService::class, $restockMock);

        $this->actingAs($this->owner);
        $metrics = app(DashboardService::class)->getDashboardMetrics();

        $this->assertArrayHasKey('restockList', $metrics);
        $this->assertArrayHasKey('yearlyHistogram', $metrics);
        $this->assertArrayHasKey('quarterBars', $metrics);
    }

    public function test_shift_service_get_cash_summary_avoids_double_counting_and_includes_order_linked_payments(): void
    {
        $shift = Shift::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->owner->id,
            'active_cashier_id' => $this->owner->id,
            'opening_balance' => 100000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        // Order linked to shift + payment linked to BOTH payment.shift_id and order.shift_id
        $order1 = Order::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->owner->id,
            'shift_id' => $shift->id,
            'order_code' => 'ORD-W11-1-'.Str::random(4),
            'order_date' => now()->toDateString(),
            'order_status' => OrderStatus::Paid,
            'payment_method' => 'cash',
            'subtotal_amount' => 50000,
            'order_amount' => 50000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        Payment::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'order_id' => $order1->id,
            'shift_id' => $shift->id,
            'payment_method' => 'cash',
            'amount' => 50000,
            'status' => 'captured',
        ]);

        // Payment without payment.shift_id but linked via orders.shift_id
        $order2 = Order::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->owner->id,
            'shift_id' => $shift->id,
            'order_code' => 'ORD-W11-2-'.Str::random(4),
            'order_date' => now()->toDateString(),
            'order_status' => OrderStatus::Paid,
            'payment_method' => 'cash',
            'subtotal_amount' => 25000,
            'order_amount' => 25000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        Payment::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'order_id' => $order2->id,
            'shift_id' => null,
            'payment_method' => 'cash',
            'amount' => 25000,
            'status' => 'captured',
        ]);

        // Voided cash payment subtracts from cash summary
        Payment::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'order_id' => $order1->id,
            'shift_id' => $shift->id,
            'payment_method' => 'cash',
            'amount' => 10000,
            'status' => 'voided',
        ]);

        $summary = app(ShiftService::class)->getCashSummary($shift);

        $this->assertSame(65000, $summary['cash_sales']);
        $this->assertSame(165000, $summary['expected_cash']);
    }

    public function test_shift_manager_eager_loads_roles_without_n_plus_one(): void
    {
        $cashierRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kasir',
            'is_admin' => false,
            'permissions' => ['pos.access'],
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $email = "w11.cashier.{$i}.".uniqid().'@test.internal';
            $u = User::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenant->id,
                'name' => "Cashier {$i}",
                'email' => $email,
                'email_normalized' => $email,
                'password' => bcrypt('password'),
                'role_id' => $cashierRole->id,
                'is_active' => true,
            ]);
            $u->stores()->attach($this->store->id, ['tenant_id' => $this->tenant->id]);
        }

        $this->actingAs($this->owner);

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(ShiftManager::class)->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $roleQueries = collect($queries)->filter(
            fn (array $q): bool => str_contains(strtolower($q['query']), 'from `roles`')
        )->count();

        $this->assertLessThanOrEqual(2, $roleQueries, "Expected eager-loaded roles (<=2 queries), got {$roleQueries}.");
    }

    public function test_discount_manager_batches_applied_redemption_counts(): void
    {
        $discount = Discount::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'W11SAVE'.substr(uniqid(), -4),
            'name' => 'Wave11 Discount',
            'type' => 'percentage',
            'value' => 10,
            'min_purchase_amount' => 0,
            'is_active' => true,
        ]);

        $order1 = Order::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->owner->id,
            'order_code' => 'DISC-ORD-1-'.Str::random(4),
            'order_date' => now()->toDateString(),
            'order_status' => OrderStatus::Paid,
            'subtotal_amount' => 50000,
            'order_amount' => 45000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $order2 = Order::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->owner->id,
            'order_code' => 'DISC-ORD-2-'.Str::random(4),
            'order_date' => now()->toDateString(),
            'order_status' => OrderStatus::Paid,
            'subtotal_amount' => 50000,
            'order_amount' => 45000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        DiscountRedemption::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'discount_id' => $discount->id,
            'order_id' => $order1->id,
            'amount_discounted' => 5000,
            'status' => DiscountRedemption::STATUS_APPLIED,
            'redeemed_at' => now(),
        ]);
        DiscountRedemption::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'discount_id' => $discount->id,
            'order_id' => $order2->id,
            'amount_discounted' => 5000,
            'status' => DiscountRedemption::STATUS_APPLIED,
            'redeemed_at' => now(),
        ]);

        $this->actingAs($this->owner);

        Livewire::test(DiscountManager::class)
            ->assertOk()
            ->assertSee('Wave11 Discount')
            ->assertSee('2 /');
    }

    public function test_ingredient_ledger_and_journal_manager_default_to_30_day_window_and_support_clearing(): void
    {
        $ingredient = Ingredient::create([
            'tenant_id' => $this->tenant->id,
            'ingredient_code' => 'ING-'.substr(uniqid(), -4),
            'name' => 'Gula Aren Cair',
            'unit' => 'ml',
            'cost_per_unit' => 50,
            'current_stock' => 1000,
            'reorder_level' => 100,
            'is_active' => true,
        ]);

        $recentMove = IngredientStockMovement::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'ingredient_id' => $ingredient->id,
            'type' => IngredientStockMovementTypeEnum::PurchaseReceipt,
            'quantity' => 100,
            'unit_cost' => 50,
            'reason' => 'W11_RECENT_MOVE',
            'idempotency_key' => (string) Str::uuid(),
            'created_at' => now(),
        ]);

        $oldMove = IngredientStockMovement::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'ingredient_id' => $ingredient->id,
            'type' => IngredientStockMovementTypeEnum::PurchaseReceipt,
            'quantity' => 50,
            'unit_cost' => 50,
            'reason' => 'W11_OLD_MOVE',
            'idempotency_key' => (string) Str::uuid(),
            'created_at' => now()->subDays(45),
        ]);

        $period = AccountingPeriod::create([
            'tenant_id' => $this->tenant->id,
            'period_code' => 'PER-W11-'.now()->format('Ym'),
            'fiscal_year' => (int) now()->format('Y'),
            'period_number' => (int) now()->format('n'),
            'start_date' => now()->subMonths(2)->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'status' => AccountingPeriodStatusEnum::OPEN->value,
        ]);

        JournalEntry::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'accounting_period_id' => $period->id,
            'journal_number' => 'JV-RECENT-'.Str::random(4),
            'posting_date' => now()->toDateString(),
            'source_module' => 'MANUAL',
            'notes' => 'W11_RECENT_JV',
            'status' => JournalStatusEnum::POSTED->value,
            'total_debit' => 10000,
            'total_credit' => 10000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        JournalEntry::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'accounting_period_id' => $period->id,
            'journal_number' => 'JV-OLD-'.Str::random(4),
            'posting_date' => now()->subDays(45)->toDateString(),
            'source_module' => 'MANUAL',
            'notes' => 'W11_OLD_JV',
            'status' => JournalStatusEnum::POSTED->value,
            'total_debit' => 10000,
            'total_credit' => 10000,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->actingAs($this->owner);

        // Default 30-day window excludes 45d-old movement until dates are cleared
        Livewire::test(IngredientLedger::class)
            ->assertOk()
            ->assertSee($recentMove->reason)
            ->assertDontSee($oldMove->reason)
            ->call('clearDates')
            ->assertSee($oldMove->reason);

        Livewire::test(JournalEntryManager::class)
            ->assertOk()
            ->assertSee('W11_RECENT_JV')
            ->assertDontSee('W11_OLD_JV')
            ->set('dateFrom', '')
            ->set('dateTo', '')
            ->assertSee('W11_OLD_JV');
    }
}
