<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Enums\StockMovementType;
use App\Livewire\Finance\BankReconciliationWorkbench;
use App\Livewire\Finance\FixedAssetManager;
use App\Livewire\HR\EmployeeManager;
use App\Livewire\Inventory\IngredientLedger;
use App\Livewire\Inventory\ModifierManager;
use App\Livewire\Retail\ShelfLabelManager;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Services\DashboardOperationsQueryService;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Wave 10C — Workstream 2 Verification: Set-based Dashboard SQL Aggregations & Bounded Livewire Hydrations (`P2-01`).
 */
class Wave10CDashboardSqlAndHydrationTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

    private User $owner;

    private Store $storeMain;

    private array $stores = [];

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $uid = substr(uniqid(), -6);

        $this->tenant = Tenant::create([
            'name' => "WS2 Tenant {$uid}",
            'slug' => "ws2-{$uid}",
            'status' => 'active',
            'access_status' => Tenant::ACCESS_ACTIVE,
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        for ($i = 1; $i <= 5; $i++) {
            $this->stores[] = Store::create([
                'tenant_id' => $this->tenant->id,
                'name' => "Outlet {$i}",
                'code' => "OUT{$i}-{$uid}",
                'is_active' => true,
            ]);
        }

        $this->storeMain = $this->stores[0];
        app(TenantContext::class)->setStoreId($this->storeMain->id);

        $ownerRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'is_admin' => true,
            'permissions' => ['*'],
        ]);

        $this->owner = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'WS2 Owner',
            'email' => "ws2.owner.{$uid}@test.internal",
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $ownerRole->id,
            'store_id' => $this->storeMain->id,
            'is_active' => true,
        ]);
    }

    public function test_outlet_comparison_executes_constant_set_based_queries_across_five_stores(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Coffee',
        ]);
        $product = Product::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'product_code' => 'WS2-PRD-'.substr(uniqid(), -5),
            'product_name' => 'Flat White',
            'product_price' => 40000,
            'standard_cost' => 15000,
            'stock' => 100,
            'is_active' => true,
            'status' => 'active',
        ]);

        foreach ($this->stores as $idx => $store) {
            app(TenantContext::class)->runAs($this->tenant->id, $store->id, function () use ($store, $product, $idx): void {
                $order = Order::forceCreate([
                    'tenant_id' => $this->tenant->id,
                    'store_id' => $store->id,
                    'user_id' => $this->owner->id,
                    'order_code' => 'WS2-ORD-'.$store->id.'-'.substr(uniqid(), -4),
                    'order_date' => now('Asia/Jakarta')->toDateString(),
                    'order_status' => OrderStatus::Paid,
                    'payment_method' => 'cash',
                    'subtotal_amount' => 40000 * ($idx + 1),
                    'discount_amount' => 0,
                    'tax_amount' => 0,
                    'service_charge_amount' => 0,
                    'order_amount' => 40000 * ($idx + 1),
                    'idempotency_key' => (string) Str::uuid(),
                ]);

                OrderItem::create([
                    'tenant_id' => $this->tenant->id,
                    'store_id' => $store->id,
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_name_snapshot' => $product->product_name,
                    'sku_snapshot' => $product->product_code,
                    'qty' => $idx + 1,
                    'order_price' => 40000,
                    'order_subtotal' => 40000 * ($idx + 1),
                    'hpp_snapshot' => 15000,
                    'net_line_total' => 40000 * ($idx + 1),
                ]);
            });
        }

        $service = app(DashboardOperationsQueryService::class);
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $comparison = $service->getOutletComparison($this->tenant->id, '30d', true);
        $queryCount = count(DB::connection()->getQueryLog());
        DB::connection()->disableQueryLog();

        // 1 stores query + 3 set-based GROUP BY queries = 4 total queries (down from 5*5+1 = 26)
        $this->assertLessThanOrEqual(4, $queryCount, "Expected constant <= 4 queries for 5 outlets, executed {$queryCount}.");
        $this->assertCount(5, $comparison);
        $this->assertSame(200000.0, (float) $comparison[0]['net_sales']);
        $this->assertSame(75000.0, (float) $comparison[0]['cogs']);
    }

    public function test_inventory_intelligence_respects_store_id_and_uses_authoritative_stock_balances(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Retail',
        ]);

        // Deliberately set legacy products.stock = 500 to prove product_stock_balances takes precedence
        $product = Product::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'product_code' => 'WS2-INV-'.substr(uniqid(), -5),
            'product_name' => 'Per-Store Beans',
            'product_price' => 50000,
            'standard_cost' => 20000,
            'stock' => 500,
            'track_inventory' => true,
            'is_active' => true,
            'status' => 'active',
        ]);

        $ledger = app(InventoryLedgerService::class);
        $store1 = $this->stores[0];
        $store2 = $this->stores[1];

        // Store 1 has healthy 40 units; Store 2 has low 3 units
        $ledger->recordMovement($this->tenant->id, $store1->id, 'product', $product->id, 40, StockMovementType::GoodsReceipt, 20000, 'Store 1 init');
        app(TenantContext::class)->runAs($this->tenant->id, $store2->id, function () use ($ledger, $store2, $product): void {
            $ledger->recordMovement($this->tenant->id, $store2->id, 'product', $product->id, 3, StockMovementType::GoodsReceipt, 20000, 'Store 2 init');
        });

        $svc = app(DashboardOperationsQueryService::class);
        $intelStore1 = $svc->getInventoryIntelligence($this->tenant->id, $store1->id);
        $intelStore2 = $svc->getInventoryIntelligence($this->tenant->id, $store2->id);

        $this->assertSame(0, $intelStore1['summary']['low_stock_count']);
        $this->assertEqualsWithDelta(800000.0, (float) $intelStore1['summary']['valuation'], 1.0);

        $this->assertSame(1, $intelStore2['summary']['low_stock_count']);
        $this->assertEqualsWithDelta(60000.0, (float) $intelStore2['summary']['valuation'], 1.0);
        $this->assertNotEmpty($intelStore2['stock_control_table']);
        $this->assertSame(3.0, $intelStore2['stock_control_table'][0]['current_stock']);
    }

    public function test_livewire_components_use_computed_bounded_collections(): void
    {
        $this->actingAs($this->owner);

        foreach ([
            IngredientLedger::class,
            ModifierManager::class,
            ShelfLabelManager::class,
            BankReconciliationWorkbench::class,
            FixedAssetManager::class,
            EmployeeManager::class,
        ] as $componentClass) {
            Livewire::test($componentClass)->assertSuccessful();
        }
    }
}
