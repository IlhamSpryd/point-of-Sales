<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Core\Context\TenantContext;
use App\Enums\KitchenStation;
use App\Enums\OrderStatus;
use App\Enums\PreparationStatus;
use App\Livewire\Kds\Board;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class KitchenStationCompatibilityTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

    private Store $store;

    private User $ownerUser;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->tenant = $this->defaultTenant;
        $this->store = $this->defaultStore;

        $this->tenant->update([
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);
        app(TenantContext::class)->setStoreId($this->store->id);

        $role = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'role_code' => 'OWNER',
            'permissions' => ['*'],
            'is_active' => true,
        ]);

        $this->ownerUser = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $role->id,
            'email_verified_at' => now(),
        ]);

        $this->ownerUser->stores()->syncWithoutDetaching([$this->store->id => ['tenant_id' => $this->tenant->id]]);
    }

    public function test_categories_index_renders_successfully_with_legacy_or_simulation_kitchen_stations(): void
    {
        $hotCategory = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Indonesian Main Dishes',
            'category_code' => 'CAT-HOT-'.uniqid(),
            'is_active' => true,
        ]);
        $coldCategory = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Artisan Tea & Mocktails',
            'category_code' => 'CAT-COLD-'.uniqid(),
            'is_active' => true,
        ]);
        $pastryCategory = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Pastry & Desserts',
            'category_code' => 'CAT-PAST-'.uniqid(),
            'is_active' => true,
        ]);
        $emptyCategory = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Legacy Empty Station',
            'category_code' => 'CAT-EMP-'.uniqid(),
            'is_active' => true,
        ]);

        DB::table('categories')->where('id', $hotCategory->id)->update(['kitchen_station' => 'hot_kitchen']);
        DB::table('categories')->where('id', $coldCategory->id)->update(['kitchen_station' => 'cold_station']);
        DB::table('categories')->where('id', $pastryCategory->id)->update(['kitchen_station' => 'pastry']);
        DB::table('categories')->where('id', $emptyCategory->id)->update(['kitchen_station' => '']);

        $reloadedHot = Category::findOrFail($hotCategory->id);
        $reloadedCold = Category::findOrFail($coldCategory->id);
        $reloadedPastry = Category::findOrFail($pastryCategory->id);
        $reloadedEmpty = Category::findOrFail($emptyCategory->id);

        $this->assertSame(KitchenStation::Kitchen, $reloadedHot->kitchen_station);
        $this->assertSame(KitchenStation::Bar, $reloadedCold->kitchen_station);
        $this->assertSame(KitchenStation::Dessert, $reloadedPastry->kitchen_station);
        $this->assertNull($reloadedEmpty->kitchen_station);

        $this->assertSame('kitchen', $reloadedHot->toArray()['kitchen_station']);
        $this->assertSame('bar', $reloadedCold->toArray()['kitchen_station']);
        $this->assertSame('dessert', $reloadedPastry->toArray()['kitchen_station']);
        $this->assertNull($reloadedEmpty->toArray()['kitchen_station']);
        $this->assertNotFalse(json_encode($reloadedHot));

        $this->actingAs($this->ownerUser)
            ->get(route('categories.index'))
            ->assertOk()
            ->assertSee('Indonesian Main Dishes')
            ->assertSee('Artisan Tea & Mocktails')
            ->assertSee('Pastry & Desserts');
    }

    public function test_products_handle_legacy_and_empty_string_kitchen_stations_without_value_error(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Food Legacy',
            'category_code' => 'CAT-PROD-'.uniqid(),
            'is_active' => true,
        ]);
        DB::table('categories')->where('id', $category->id)->update(['kitchen_station' => 'hot_kitchen']);

        $prodEmpty = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'product_name' => 'Retail Empty Station Product',
            'product_code' => 'PRD-EMP-'.uniqid(),
            'product_price' => 25000,
            'product_type' => 'standard',
            'is_active' => true,
        ]);
        $prodCold = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'product_name' => 'Iced Lychee Tea',
            'product_code' => 'PRD-COLD-'.uniqid(),
            'product_price' => 32000,
            'product_type' => 'standard',
            'is_active' => true,
        ]);
        $prodPastry = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'product_name' => 'Butter Croissant',
            'product_code' => 'PRD-PAST-'.uniqid(),
            'product_price' => 28000,
            'product_type' => 'standard',
            'is_active' => true,
        ]);

        DB::table('products')->where('id', $prodEmpty->id)->update(['kitchen_station' => '']);
        DB::table('products')->where('id', $prodCold->id)->update(['kitchen_station' => 'cold_station']);
        DB::table('products')->where('id', $prodPastry->id)->update(['kitchen_station' => 'pastry']);

        $reloadedEmpty = Product::findOrFail($prodEmpty->id);
        $reloadedCold = Product::findOrFail($prodCold->id);
        $reloadedPastry = Product::findOrFail($prodPastry->id);

        $this->assertNull($reloadedEmpty->kitchen_station);
        $this->assertSame(KitchenStation::Bar, $reloadedCold->kitchen_station);
        $this->assertSame(KitchenStation::Dessert, $reloadedPastry->kitchen_station);

        $this->assertNull($reloadedEmpty->toArray()['kitchen_station']);
        $this->assertSame('bar', $reloadedCold->toArray()['kitchen_station']);
        $this->assertSame('dessert', $reloadedPastry->toArray()['kitchen_station']);

        $this->actingAs($this->ownerUser)
            ->get(route('products.index'))
            ->assertOk();
    }

    public function test_kds_board_filters_legacy_station_aliases_and_empty_product_station_fallbacks(): void
    {
        $hotCategory = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Hot Kitchen Category',
            'category_code' => 'CAT-KDS-HOT-'.uniqid(),
            'is_active' => true,
        ]);
        $coldCategory = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Cold Bar Category',
            'category_code' => 'CAT-KDS-COLD-'.uniqid(),
            'is_active' => true,
        ]);
        $pastryCategory = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Pastry Dessert Category',
            'category_code' => 'CAT-KDS-PAST-'.uniqid(),
            'is_active' => true,
        ]);

        DB::table('categories')->where('id', $hotCategory->id)->update(['kitchen_station' => 'hot_kitchen']);
        DB::table('categories')->where('id', $coldCategory->id)->update(['kitchen_station' => 'cold_station']);
        DB::table('categories')->where('id', $pastryCategory->id)->update(['kitchen_station' => 'pastry']);

        $hotInheritedProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $hotCategory->id,
            'product_name' => 'Nasi Goreng Simulasi',
            'product_code' => 'KDS-HOT-'.uniqid(),
            'product_price' => 45000,
            'product_type' => 'standard',
            'is_active' => true,
        ]);
        DB::table('products')->where('id', $hotInheritedProduct->id)->update(['kitchen_station' => '']);

        $coldExplicitProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $coldCategory->id,
            'product_name' => 'Matcha Latte Simulasi',
            'product_code' => 'KDS-COLD-'.uniqid(),
            'product_price' => 38000,
            'product_type' => 'standard',
            'is_active' => true,
        ]);
        DB::table('products')->where('id', $coldExplicitProduct->id)->update(['kitchen_station' => 'cold_station']);

        $pastryExplicitProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $pastryCategory->id,
            'product_name' => 'Chocolate Tart Simulasi',
            'product_code' => 'KDS-PAST-'.uniqid(),
            'product_price' => 42000,
            'product_type' => 'standard',
            'is_active' => true,
        ]);
        DB::table('products')->where('id', $pastryExplicitProduct->id)->update(['kitchen_station' => 'pastry']);

        $order = Order::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->ownerUser->id,
            'order_code' => 'ORD-SIM-'.uniqid(),
            'order_date' => now(),
            'order_status' => OrderStatus::Paid->value,
            'order_amount' => 125000,
            'subtotal_amount' => 125000,
            'order_type' => 'dine_in',
            'idempotency_key' => 'sim-kds-'.uniqid(),
        ]);

        foreach ([$hotInheritedProduct, $coldExplicitProduct, $pastryExplicitProduct] as $product) {
            OrderItem::create([
                'tenant_id' => $this->tenant->id,
                'store_id' => $this->store->id,
                'order_id' => $order->id,
                'product_id' => $product->id,
                'qty' => 1,
                'order_price' => $product->product_price,
                'order_subtotal' => $product->product_price,
                'preparation_status' => PreparationStatus::Pending->value,
            ]);
        }

        Livewire::actingAs($this->ownerUser)
            ->test(Board::class)
            ->call('setStationFilter', 'kitchen')
            ->assertSee('Nasi Goreng Simulasi')
            ->assertDontSee('Matcha Latte Simulasi')
            ->assertDontSee('Chocolate Tart Simulasi');

        Livewire::actingAs($this->ownerUser)
            ->test(Board::class)
            ->call('setStationFilter', 'bar')
            ->assertSee('Matcha Latte Simulasi')
            ->assertDontSee('Nasi Goreng Simulasi')
            ->assertDontSee('Chocolate Tart Simulasi');

        Livewire::actingAs($this->ownerUser)
            ->test(Board::class)
            ->call('setStationFilter', 'dessert')
            ->assertSee('Chocolate Tart Simulasi')
            ->assertDontSee('Nasi Goreng Simulasi')
            ->assertDontSee('Matcha Latte Simulasi');
    }

    public function test_kitchen_station_coerce_and_model_write_normalization_work_consistently(): void
    {
        $this->assertSame(KitchenStation::Kitchen, KitchenStation::coerce('hot_kitchen'));
        $this->assertSame(KitchenStation::Kitchen, KitchenStation::coerce('HOT_KITCHEN'));
        $this->assertSame(KitchenStation::Bar, KitchenStation::coerce('cold_station'));
        $this->assertSame(KitchenStation::Dessert, KitchenStation::coerce('pastry'));
        $this->assertSame(KitchenStation::None, KitchenStation::coerce('none'));
        $this->assertNull(KitchenStation::coerce(''));
        $this->assertNull(KitchenStation::coerce('unknown_legacy_station'));
        $this->assertNull(KitchenStation::coerce(null));

        $category = new Category([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Write Normalization Cat',
        ]);
        $category->kitchen_station = 'hot_kitchen';
        $this->assertSame('kitchen', $category->getAttributes()['kitchen_station']);
        $this->assertSame(KitchenStation::Kitchen, $category->kitchen_station);

        $product = new Product;
        $product->kitchen_station = 'cold_station';
        $this->assertSame('bar', $product->getAttributes()['kitchen_station']);
        $this->assertSame(KitchenStation::Bar, $product->kitchen_station);

        $product->kitchen_station = '';
        $this->assertNull($product->getAttributes()['kitchen_station']);
        $this->assertNull($product->kitchen_station);

        $product->setRawAttributes(['kitchen_station' => 'unrecognized_station']);
        $this->assertNull($product->kitchen_station);
        $this->assertNull($product->toArray()['kitchen_station']);
    }
}
