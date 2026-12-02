<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Contracts;

interface CatalogLookupInterface
{
    /**
     * @return array{id: int, product_name: string, name: ?string, is_active: bool}|null
     */
    public function findProductSummary(int $productId, ?int $tenantId = null): ?array;

    /**
     * @return array{active_count: int, low_stock_count: int}
     */
    public function getActiveAndLowStockProductCounts(int $lowStockThreshold = 10): array;
}
