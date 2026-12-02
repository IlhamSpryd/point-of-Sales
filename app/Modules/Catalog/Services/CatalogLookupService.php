<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Contracts\CatalogLookupInterface;
use App\Modules\Catalog\Models\Product;

class CatalogLookupService implements CatalogLookupInterface
{
    /**
     * @return array{id: int, product_name: string, name: ?string, is_active: bool}|null
     */
    public function findProductSummary(int $productId, ?int $tenantId = null): ?array
    {
        $query = Product::query()->where('id', $productId);
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $product = $query->first();
        if ($product === null) {
            return null;
        }

        return [
            'id' => (int) $product->id,
            'product_name' => (string) $product->product_name,
            'name' => $product->name !== null ? (string) $product->name : null,
            'is_active' => (bool) $product->is_active,
        ];
    }

    /**
     * @return array{active_count: int, low_stock_count: int}
     */
    public function getActiveAndLowStockProductCounts(int $lowStockThreshold = 10): array
    {
        return [
            'active_count' => Product::where('is_active', true)->count(),
            'low_stock_count' => Product::where('is_active', true)->where('stock', '<=', $lowStockThreshold)->count(),
        ];
    }
}
