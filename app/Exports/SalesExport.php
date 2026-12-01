<?php

declare(strict_types=1);

namespace App\Exports;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Exports\Concerns\SanitizesSpreadsheetFormulas;
use App\Exports\Concerns\StreamsWithExportDriver;
use App\Modules\Sales\Models\Order;
use App\Platform\Exports\StreamableExportInterface;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Streaming Sales Report Export (M6-B-001 + P0-06).
 */
class SalesExport implements FromQuery, StreamableExportInterface, WithChunkReading, WithHeadings, WithMapping, WithStyles
{
    use SanitizesSpreadsheetFormulas;
    use StreamsWithExportDriver;

    private const CHUNK_SIZE = 1000;

    public function __construct(
        protected Carbon $start,
        protected Carbon $end,
        protected bool $allStores = false
    ) {}

    public function query(): Builder
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $storeId = app(TenantContext::class)->getStoreId();

        $baseQuery = $this->allStores ? Order::allStores() : Order::query();

        $baseQuery
            ->select(['id', 'user_id', 'order_code', 'payment_method', 'subtotal_amount', 'discount_amount', 'tax_amount', 'service_charge_amount', 'order_amount', 'created_at', 'tenant_id', 'store_id'])
            ->with([
                'user' => function ($q) use ($tenantId) {
                    $q->select(['id', 'name', 'tenant_id'])->where('tenant_id', $tenantId);
                },
                'orderReturns' => function ($q) {
                    $q->where('status', 'completed');
                },
            ])
            ->where('tenant_id', $tenantId);

        if (! $this->allStores && $storeId !== null) {
            $baseQuery->where('store_id', $storeId);
        }

        return $baseQuery
            ->whereBetween('order_date', [$this->start, $this->end])
            ->where('order_status', OrderStatus::Paid->value)
            ->orderBy('id');
    }

    public function chunkSize(): int
    {
        return self::CHUNK_SIZE;
    }

    public function headings(): array
    {
        return [
            'Tanggal',
            'Kode Pesanan',
            'Kasir',
            'Metode Pembayaran',
            'Subtotal (Gross Sales)',
            'Diskon',
            'Retur (DPP)',
            'Net Sales',
            'Service Charge',
            'Pajak',
            'Grand Total Dibayar',
        ];
    }

    public function map($order): array
    {
        $dppReturned = (float) $order->orderReturns
            ->where('status', 'completed')
            ->sum(fn ($ret) => (float) $ret->subtotal_returned - (float) ($ret->discount_reversed ?? 0));

        $gross = (float) $order->subtotal_amount;
        $disc = (float) $order->discount_amount;
        $netSales = max(0.00, $gross - $disc - $dppReturned);

        return $this->sanitizeRow([
            $order->created_at->format('d/m/Y H:i'),
            $order->order_code,
            $order->user ? $order->user->name : 'Kasir',
            strtoupper($order->payment_method?->value ?? '-'),
            $gross,
            $disc,
            $dppReturned,
            $netSales,
            (float) $order->service_charge_amount,
            (float) $order->tax_amount,
            (float) $order->order_amount,
        ]);
    }

    /**
     * Stream sales rows cleanly using lightweight base-query primary-key chunks (O(1) RAM at 100k+ rows).
     *
     * @param  callable(array<mixed>): void  $emit
     */
    protected function produceStreamRows(callable $emit): void
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $storeId = app(TenantContext::class)->getStoreId();

        $base = DB::table('orders as o')
            ->leftJoin('users as u', function ($join) use ($tenantId): void {
                $join->on('u.id', '=', 'o.user_id')->where('u.tenant_id', '=', $tenantId);
            })
            ->where('o.tenant_id', $tenantId)
            ->when(! $this->allStores && $storeId !== null, fn ($q) => $q->where('o.store_id', $storeId))
            ->whereBetween('o.order_date', [$this->start, $this->end])
            ->where('o.order_status', OrderStatus::Paid->value)
            ->select([
                'o.id',
                'o.order_code',
                'o.payment_method',
                'o.subtotal_amount',
                'o.discount_amount',
                'o.tax_amount',
                'o.service_charge_amount',
                'o.order_amount',
                'o.created_at',
                'u.name as cashier_name',
            ]);

        $hasReturns = DB::table('order_returns')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->exists();

        $base->chunkById(250, function ($rows) use ($tenantId, $hasReturns, $emit): void {
            $returnsByOrder = [];
            if ($hasReturns) {
                $orderIds = [];
                foreach ($rows as $row) {
                    $orderIds[] = (int) $row->id;
                }

                $returnsByOrder = DB::table('order_returns')
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'completed')
                    ->whereIn('order_id', $orderIds)
                    ->selectRaw('order_id, COALESCE(SUM(subtotal_returned - COALESCE(discount_reversed, 0)), 0) as dpp_returned')
                    ->groupBy('order_id')
                    ->pluck('dpp_returned', 'order_id')
                    ->all();
            }

            foreach ($rows as $row) {
                $dppReturned = (float) ($returnsByOrder[(int) $row->id] ?? 0);
                $gross = (float) $row->subtotal_amount;
                $disc = (float) $row->discount_amount;
                $netSales = max(0.00, $gross - $disc - $dppReturned);

                $createdFmt = $row->created_at
                    ? (new DateTimeImmutable((string) $row->created_at))->format('d/m/Y H:i')
                    : '-';

                $emit([
                    $createdFmt,
                    (string) $row->order_code,
                    $row->cashier_name !== null ? (string) $row->cashier_name : 'Kasir',
                    strtoupper((string) ($row->payment_method ?: '-')),
                    $gross,
                    $disc,
                    $dppReturned,
                    $netSales,
                    (float) $row->service_charge_amount,
                    (float) $row->tax_amount,
                    (float) $row->order_amount,
                ]);
            }
        }, 'o.id', 'id');
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF09090B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ],
        ];
    }
}
