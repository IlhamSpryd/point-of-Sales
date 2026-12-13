<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Core\Context\TenantContext;
use App\Livewire\Kasir\CreateOrder;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\MenuCacheService;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\ProductIngredient;
use App\Modules\Organization\Models\Device;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\TwoTenantFixture;
use Tests\TestCase;

/**
 * Regresi: partial POS product-grid sebelumnya melempar
 * "Undefined variable $resolvedStock" untuk produk BOM (hasBom = true),
 * karena variabel hanya didefinisikan pada cabang non-BOM, padahal tetap
 * dirender pada badge `@elseif (is_null($resolvedStock))`.
 */
class ProductGridPartialRenderTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenantFixture;

    private Category $bomCategory;

    private Product $bomProduct;

    private Product $simpleProduct;

    private User $cashier;

    private Device $device;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->setupTwoTenants();

        app(TenantContext::class)->runWithoutTenant(function () {
            Model::unguard();

            $roleKasir = Role::withoutTenantScope()->firstOrCreate(
                ['name' => 'Kasir', 'tenant_id' => $this->tenantA->id],
                ['is_active' => 1]
            );

            $this->cashier = User::create([
                'tenant_id' => $this->tenantA->id,
                'name' => 'Kasir Grid Test',
                'email' => 'kasir-grid@pos.test',
                'password' => bcrypt('password'),
                'pin_hash' => bcrypt('123456'),
                'role_id' => $roleKasir->id,
                'is_active' => 1,
                'email_verified_at' => now(),
            ]);
            $this->cashier->stores()->attach($this->storeA->id, ['tenant_id' => $this->tenantA->id]);

            $this->device = Device::create([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA->id,
                'device_name' => 'POS Grid Test',
                'device_code' => 'POS-GRID-1',
                'device_type' => Device::TYPE_POS_TERMINAL,
                'device_fingerprint' => 'fp-grid-1',
                'status' => Device::STATUS_PAIRED,
                'is_active' => true,
            ]);

            $this->bomCategory = Category::withoutTenantScope()->create([
                'category_name' => 'Kategori BOM',
                'tenant_id' => $this->tenantA->id,
            ]);

            $this->bomProduct = Product::withoutTenantScope()->create([
                'product_name' => 'Kopi Resep BOM',
                'tenant_id' => $this->tenantA->id,
                'category_id' => $this->bomCategory->id,
                'is_active' => 1,
                'status' => 'active',
                'track_inventory' => 0,
                'product_price' => 25000,
            ]);

            $ingredient = Ingredient::withoutTenantScope()->create([
                'ingredient_code' => 'ING-GRID-01',
                'name' => 'Biji Kopi Grid',
                'unit' => 'gram',
                'tenant_id' => $this->tenantA->id,
                'is_active' => 1,
            ]);

            ProductIngredient::withoutTenantScope()->create([
                'product_id' => $this->bomProduct->id,
                'ingredient_id' => $ingredient->id,
                'quantity_required' => 18,
                'tenant_id' => $this->tenantA->id,
            ]);

            $this->simpleProduct = Product::withoutTenantScope()->create([
                'product_name' => 'Air Mineral Grid',
                'tenant_id' => $this->tenantA->id,
                'category_id' => $this->bomCategory->id,
                'is_active' => 1,
                'status' => 'active',
                'track_inventory' => 1,
                'stock' => 5,
                'product_price' => 5000,
            ]);

            Model::reguard();
        });
    }

    /**
     * Produk BOM (hasBom = true) wajib merender badge tanpa "Undefined variable $resolvedStock".
     */
    public function test_product_grid_renders_bom_product_without_undefined_resolved_stock(): void
    {
        $this->actingAs($this->cashier);
        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);

        $this->stubCatalog();

        Livewire::test(CreateOrder::class)
            ->assertSee('Kopi Resep BOM')
            ->assertSee('Air Mineral Grid');
    }

    /**
     * Produk BOM tanpa porsi tersedia (available_portions NULL) juga wajib aman,
     * karena badge jatuh ke kondisi `is_null($resolvedStock)`.
     */
    public function test_product_grid_renders_bom_product_with_null_portions(): void
    {
        $this->actingAs($this->cashier);
        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);

        $this->stubCatalog(nullPortions: true);

        Livewire::test(CreateOrder::class)
            ->assertSee('Kopi Resep BOM')
            ->assertSee('In Stock');
    }

    private function stubCatalog(bool $nullPortions = false): void
    {
        $bom = Product::withoutTenantScope()->with('ingredients')->findOrFail($this->bomProduct->id);
        $bom->available_portions = $nullPortions ? null : 12;
        $bom->is_fulfillable = true;
        $bom->photo_url = null;

        $simple = Product::withoutTenantScope()->with('ingredients')->findOrFail($this->simpleProduct->id);
        $simple->photo_url = null;

        $category = new Category([
            'category_name' => $this->bomCategory->category_name,
            'tenant_id' => $this->tenantA->id,
        ]);
        $category->id = $this->bomCategory->id;
        $category->setRelation('products', collect([$bom, $simple]));

        $catalog = new \Illuminate\Database\Eloquent\Collection([$category]);

        $this->mock(MenuCacheService::class, function ($mock) use ($catalog, $bom, $simple) {
            $mock->shouldReceive('getCatalog')->andReturn($catalog);
            $mock->shouldReceive('getAllCategories')->andReturn($catalog);
            $mock->shouldReceive('getActiveProducts')->andReturn(new \Illuminate\Database\Eloquent\Collection([$bom, $simple]));
        });
    }

    protected function tearDown(): void
    {
        Model::reguard();
        parent::tearDown();
    }
}
