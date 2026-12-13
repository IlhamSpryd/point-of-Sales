<?php

declare(strict_types=1);

namespace App\Exports;

use App\Core\Context\TenantContext;
use App\Exports\Concerns\SanitizesSpreadsheetFormulas;
use App\Exports\Concerns\StreamsEloquentQueryExport;
use App\Platform\Exports\StreamableExportInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Ekspor Data Produk Anti-OOM (EXP-01 / P0-06).
 */
class ProductsExport implements FromQuery, StreamableExportInterface, WithCustomChunkSize, WithHeadings, WithMapping, WithStyles
{
    use SanitizesSpreadsheetFormulas;
    use StreamsEloquentQueryExport;

    public function __construct(protected Builder $query, private bool $includeCost = true) {}

    public function query(): Builder
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $storeId = app(TenantContext::class)->getStoreId();

        $table = $this->query->getModel()->getTable();
        $this->query->where($table.'.tenant_id', $tenantId);
        if ($storeId !== null && Schema::hasColumn($table, 'store_id')) {
            $this->query->where($table.'.store_id', $storeId);
        }

        return $this->query->with([
            'category' => fn ($q) => $q->where('tenant_id', $tenantId),
            'brand' => fn ($q) => $q->where('tenant_id', $tenantId),
            'baseUom' => fn ($q) => $q->where('tenant_id', $tenantId),
            'taxClass' => fn ($q) => $q->where('tenant_id', $tenantId),
        ]);
    }

    public function chunkSize(): int
    {
        return 1000;
    }

    public function headings(): array
    {
        return [
            'ID',
            'SKU',
            'Product Name',
            'Barcode',
            'Category',
            'Brand',
            'Base UoM',
            'Product Type',
            'Price (Rp)',
            'Costing Method',
            'Standard Cost (Rp)',
            'Tax Class',
            'Tax Inclusive',
            'Track Inventory',
            'Stock',
            'Status',
        ];
    }

    public function map($product): array
    {
        $categoryName = $product->category ? $product->category->category_name : '-';
        $brandName = $product->brand ? $product->brand->name : '-';
        $uomName = $product->baseUom ? $product->baseUom->name : '-';
        $taxName = $product->taxClass ? $product->taxClass->name : '-';

        return $this->sanitizeRow([
            $product->id,
            $product->product_code ?? $product->sku ?? null,
            $product->product_name,
            $product->barcode,
            $categoryName,
            $brandName,
            $uomName,
            $product->product_type ?? 'standard',
            $product->product_price,
            $this->includeCost ? ($product->costing_method ?? 'standard') : null,
            $this->includeCost ? $product->standard_cost : null,
            $taxName,
            $product->is_tax_inclusive ? 'Yes' : 'No',
            $product->track_inventory ? 'Yes' : 'No',
            $product->stock,
            ucfirst((string) ($product->status ?? ($product->is_active ? 'Active' : 'Inactive'))),
        ]);
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => [
                    'bold' => true,
                    'color' => ['argb' => 'FFFFFFFF'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FF09090B'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ],
        ];
    }
}
