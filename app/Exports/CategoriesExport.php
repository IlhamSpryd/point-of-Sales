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

class CategoriesExport implements FromQuery, StreamableExportInterface, WithCustomChunkSize, WithHeadings, WithMapping, WithStyles
{
    use SanitizesSpreadsheetFormulas;
    use StreamsEloquentQueryExport;

    public function __construct(protected Builder $query) {}

    public function query(): Builder
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $storeId = app(TenantContext::class)->getStoreId();

        $table = $this->query->getModel()->getTable();
        $this->query->where($table.'.tenant_id', $tenantId);
        if ($storeId !== null && Schema::hasColumn($table, 'store_id')) {
            $this->query->where($table.'.store_id', $storeId);
        }

        return $this->query->with(['parent' => fn ($q) => $q->where('tenant_id', $tenantId)])
            ->withCount(['products' => function ($q) use ($tenantId, $storeId) {
                $q->where('tenant_id', $tenantId);
                if ($storeId !== null && Schema::hasColumn('products', 'store_id')) {
                    $q->where('store_id', $storeId);
                }
            }]);
    }

    public function chunkSize(): int
    {
        return 1000;
    }

    public function headings(): array
    {
        return [
            'ID',
            'Category Name',
            'Parent Category',
            'Sort Order',
            'Status',
            'Total Products',
            'Created At',
        ];
    }

    public function map($category): array
    {
        $parentName = $category->parent ? $category->parent->category_name : '-';

        return $this->sanitizeRow([
            $category->id,
            $category->category_name,
            $parentName,
            $category->sort_order ?? 0,
            $category->is_active ? 'Active' : 'Inactive',
            $category->products_count ?? 0,
            $category->created_at ? $category->created_at->format('d/m/Y H:i') : '-',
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
