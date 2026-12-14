<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Models;

use App\Core\Context\TenantContext;
use App\Core\Traits\AssignsTenant;
use App\Core\Traits\ScopedToTenant;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\MenuCacheService;
use App\Modules\Organization\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string|null $code
 * @property string $unit
 * @property numeric-string $current_stock
 * @property numeric-string $reorder_level
 * @property numeric-string $cost_per_unit
 * @property int|null $prep_shelf_life_days
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read ProductIngredient $pivot
 */
class Ingredient extends Model
{
    use AssignsTenant;
    use ScopedToTenant;
    use SoftDeletes;

    protected $fillable = [
        'ingredient_code',
        'name',
        'unit',
        'current_stock',
        'cost_per_unit',
        'prep_shelf_life_days',
        'reorder_level',
        'is_active',
        'tenant_id',
    ];

    protected $casts = [
        'cost_per_unit' => 'decimal:4',
        'current_stock' => 'decimal:4',
        'reorder_level' => 'decimal:4',
        'prep_shelf_life_days' => 'integer',
    ];

    protected static function booted(): void
    {
        static::created(function ($model) {
            $stores = Store::where('tenant_id', $model->tenant_id)->orderBy('id')->get();
            $defaultStore = $stores->first();
            foreach ($stores as $store) {
                $qty = ($defaultStore && $store->id === $defaultStore->id) ? $model->current_stock : 0;
                DB::table('ingredient_stock_balances')->insertOrIgnore([
                    'tenant_id' => $model->tenant_id,
                    'store_id' => $store->id,
                    'ingredient_id' => $model->id,
                    'quantity' => $qty,
                    'baseline_quantity' => $qty,
                    'baseline_movement_id' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        // PATCH FOR F-07: BOM Cache Invalidation.
        //
        // Menutup celah yang didokumentasikan di Product::scopeAvailableForOrder():
        // produk ber-BOM tidak memiliki tracking `products.stock`, sehingga
        // hook Product::saved() TIDAK BISA mendeteksi produk ber-BOM yang
        // kehabisan bahan baku. Solusi: pantau ingredients.current_stock di
        // sini -- saat ambang nol dilewati (habis atau kembali tersedia),
        // flush menu cache agar pelanggan tidak bisa memesan produk yang
        // bahan bakunya sudah habis.
        //
        // Pola IDENTIK dengan Product::booted()::saved(): hanya bereaksi
        // pada perubahan yang bermakna (melewati nol), bukan setiap mutasi
        // stok, untuk menghindari flush berlebihan. DB::afterCommit()
        // digunakan karena decrement() terjadi di dalam DB::transaction()
        // milik TransactionService::createTransaction().
        static::saved(function (Ingredient $ingredient) {
            if ($ingredient->wasChanged('current_stock')) {
                $context = app(TenantContext::class);
                $storeId = $context->getStoreId() ?? Store::where('tenant_id', $ingredient->tenant_id)->orderBy('id')->value('id');

                if ($storeId) {
                    $delta = (float) $ingredient->current_stock - (float) $ingredient->getOriginal('current_stock');
                    DB::table('ingredient_stock_balances')
                        ->where('tenant_id', $ingredient->tenant_id)
                        ->where('store_id', $storeId)
                        ->where('ingredient_id', $ingredient->id)
                        ->increment('quantity', $delta, [
                            'updated_at' => now(),
                        ]);
                }
            }

            $stockCrossedToZero = $ingredient->wasChanged('current_stock')
                && (float) $ingredient->current_stock <= 0
                && (float) $ingredient->getOriginal('current_stock') > 0;

            $stockCrossedFromZero = $ingredient->wasChanged('current_stock')
                && (float) $ingredient->current_stock > 0
                && (float) $ingredient->getOriginal('current_stock') <= 0;

            if ($stockCrossedToZero || $stockCrossedFromZero) {
                DB::afterCommit(fn () => app(MenuCacheService::class)->flush($ingredient->tenant_id));
            }
        });
    }

    /**
     * FIX PRASYARAT BOM: Hapus 'unit_of_measurement' dari pivot.
     *
     * @return BelongsToMany<Product, $this, ProductIngredient>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_ingredients')
            ->using(ProductIngredient::class)
            ->withPivot('quantity_required');
    }

    public static function lockAndGetIngredient(int $id): ?self
    {
        return self::where('id', $id)->lockForUpdate()->first();
    }

    public function setSkuAttribute(mixed $value): void
    {
        if (empty($this->attributes['ingredient_code']) && ! empty($value)) {
            $this->attributes['ingredient_code'] = $value;
        }
    }

    public function getSkuAttribute(): ?string
    {
        return isset($this->attributes['ingredient_code']) ? (string) $this->attributes['ingredient_code'] : null;
    }

    public function setCodeAttribute(mixed $value): void
    {
        if (empty($this->attributes['ingredient_code']) && ! empty($value)) {
            $this->attributes['ingredient_code'] = $value;
        }
    }

    public function getCodeAttribute(): ?string
    {
        return isset($this->attributes['ingredient_code']) ? (string) $this->attributes['ingredient_code'] : null;
    }

    public function setCurrentCostAttribute(mixed $value): void
    {
        $this->attributes['cost_per_unit'] = $value;
    }

    public function getCurrentCostAttribute(): mixed
    {
        return $this->attributes['cost_per_unit'] ?? null;
    }
}
