<?php

declare(strict_types=1);

namespace App\Exports;

use App\Core\Context\TenantContext;
use App\Enums\StockMovementType;
use App\Exports\Concerns\SanitizesSpreadsheetFormulas;
use App\Exports\Concerns\StreamsWithExportDriver;
use App\Modules\Inventory\Models\IngredientStockMovement;
use App\Modules\Inventory\Models\StockMovement;
use App\Platform\Exports\StreamingExportDriver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Kartu Stok (Stock Card / Inventory Ledger) — Zero-OOM Streaming (P0-06).
 */
class InventoryLedgerExport implements FromCollection, WithHeadings, WithMapping, WithStyles
{
    use SanitizesSpreadsheetFormulas;
    use StreamsWithExportDriver;

    public function __construct(
        protected Carbon $startDate,
        protected Carbon $endDate,
        protected ?int $storeId = null,
        protected string $itemType = 'all',
        protected ?int $itemId = null
    ) {}

    public function collection(): Collection
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $targetStoreId = $this->storeId;

        $rows = collect();

        if ($this->itemType === 'all' || $this->itemType === 'product') {
            $this->buildProductMovementsQuery($tenantId, $targetStoreId)
                ->chunkById(StreamingExportDriver::DEFAULT_CHUNK_SIZE, function ($movements) use ($rows): void {
                    foreach ($movements as $pm) {
                        $rows->push($this->formatProductMovement($pm));
                    }
                }, 'stock_movements.id', 'id');
        }

        if ($this->itemType === 'all' || $this->itemType === 'ingredient') {
            $this->buildIngredientMovementsQuery($tenantId, $targetStoreId)
                ->chunkById(StreamingExportDriver::DEFAULT_CHUNK_SIZE, function ($movements) use ($rows): void {
                    foreach ($movements as $im) {
                        $rows->push($this->formatIngredientMovement($im));
                    }
                }, 'ingredient_stock_movements.id', 'id');
        }

        return $rows->sortBy('_raw_time')->values();
    }

    public function headings(): array
    {
        return [
            'Waktu',
            'Cabang',
            'Tipe Item',
            'Nama Item',
            'Kode Item',
            'Tipe Mutasi',
            'Perubahan Kuantitas',
            'Biaya Satuan (Rp)',
            'Total Nilai (Rp)',
            'Alasan / Referensi',
            'Rujukan Order',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function map($row): array
    {
        return $this->sanitizeRow([
            $row['created_at'],
            $row['store_name'],
            $row['item_type'],
            $row['item_name'],
            $row['item_code'],
            $row['movement_type'],
            $row['quantity'],
            $row['unit_cost'],
            $row['total_cost'],
            $row['reason'],
            $row['order_id'],
        ]);
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1F2937'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ],
        ];
    }

    /**
     * Stream inventory ledger rows directly via indexed chunkById(1000) without loading collections into RAM.
     *
     * @param  callable(array<mixed>): void  $emit
     */
    protected function produceStreamRows(callable $emit): void
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $targetStoreId = $this->storeId;

        if ($this->itemType === 'all' || $this->itemType === 'product') {
            $this->buildProductMovementsQuery($tenantId, $targetStoreId)
                ->chunkById(StreamingExportDriver::DEFAULT_CHUNK_SIZE, function ($movements) use ($emit): void {
                    foreach ($movements as $pm) {
                        $emit($this->map($this->formatProductMovement($pm)));
                    }
                }, 'stock_movements.id', 'id');
        }

        if ($this->itemType === 'all' || $this->itemType === 'ingredient') {
            $this->buildIngredientMovementsQuery($tenantId, $targetStoreId)
                ->chunkById(StreamingExportDriver::DEFAULT_CHUNK_SIZE, function ($movements) use ($emit): void {
                    foreach ($movements as $im) {
                        $emit($this->map($this->formatIngredientMovement($im)));
                    }
                }, 'ingredient_stock_movements.id', 'id');
        }
    }

    /**
     * @return Builder<StockMovement>
     */
    private function buildProductMovementsQuery(int $tenantId, ?int $targetStoreId): Builder
    {
        $query = ($targetStoreId !== null ? StockMovement::query() : StockMovement::allStores())
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$this->startDate->copy()->startOfDay(), $this->endDate->copy()->endOfDay()])
            ->with(['product', 'store']);

        if ($targetStoreId !== null) {
            $query->where('store_id', $targetStoreId);
        }

        if ($this->itemId !== null && $this->itemType === 'product') {
            $query->where('product_id', $this->itemId);
        }

        return $query;
    }

    /**
     * @return Builder<IngredientStockMovement>
     */
    private function buildIngredientMovementsQuery(int $tenantId, ?int $targetStoreId): Builder
    {
        $query = ($targetStoreId !== null ? IngredientStockMovement::query() : IngredientStockMovement::allStores())
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$this->startDate->copy()->startOfDay(), $this->endDate->copy()->endOfDay()])
            ->with(['ingredient', 'store']);

        if ($targetStoreId !== null) {
            $query->where('store_id', $targetStoreId);
        }

        if ($this->itemId !== null && $this->itemType === 'ingredient') {
            $query->where('ingredient_id', $this->itemId);
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatProductMovement(StockMovement $pm): array
    {
        $typeVal = $pm->type instanceof \BackedEnum ? $pm->type->value : (string) $pm->type;
        $isPositive = $pm->type instanceof StockMovementType ? $pm->type->isPositive() : true;
        $rawQty = (string) $pm->quantity;
        $signedQty = $isPositive ? $rawQty : '-'.abs((float) $rawQty);
        $unitCost = (string) ($pm->unit_cost ?? '0.0000');
        $totalCost = bcmul((string) abs((float) $rawQty), $unitCost, 2);

        return [
            'created_at' => $pm->created_at?->format('Y-m-d H:i:s'),
            'store_name' => $pm->store->name ?? "Cabang #{$pm->store_id}",
            'item_type' => 'Produk',
            'item_name' => $pm->product->product_name ?? "Produk #{$pm->product_id}",
            'item_code' => $pm->product->product_code ?? '-',
            'movement_type' => strtoupper((string) $typeVal),
            'quantity' => $signedQty,
            'unit_cost' => number_format((float) $unitCost, 2, '.', ''),
            'total_cost' => number_format((float) $totalCost, 2, '.', ''),
            'reason' => $pm->reason ?? '-',
            'order_id' => $pm->order_id ? "Order #{$pm->order_id}" : '-',
            '_raw_time' => $pm->created_at->timestamp,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatIngredientMovement(IngredientStockMovement $im): array
    {
        $typeVal = $im->type->value;
        $isPositive = $im->type->isPositive();
        $rawQty = (string) $im->quantity;
        $signedQty = $isPositive ? $rawQty : '-'.abs((float) $rawQty);
        $unitCost = (string) ($im->unit_cost ?? '0.0000');
        $totalCost = bcmul((string) abs((float) $rawQty), $unitCost, 2);

        return [
            'created_at' => $im->created_at?->format('Y-m-d H:i:s'),
            'store_name' => $im->store->name ?? "Cabang #{$im->store_id}",
            'item_type' => 'Bahan Baku',
            'item_name' => $im->ingredient->name ?? "Bahan #{$im->ingredient_id}",
            'item_code' => $im->ingredient->ingredient_code ?? '-',
            'movement_type' => strtoupper($typeVal),
            'quantity' => $signedQty,
            'unit_cost' => number_format((float) $unitCost, 2, '.', ''),
            'total_cost' => number_format((float) $totalCost, 2, '.', ''),
            'reason' => $im->reason ?? '-',
            'order_id' => $im->order_id ? "Order #{$im->order_id}" : '-',
            '_raw_time' => $im->created_at->timestamp,
        ];
    }
}
