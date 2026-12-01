<?php

declare(strict_types=1);

namespace App\Exports;

use App\Core\Context\TenantContext;
use App\Exports\Concerns\SanitizesSpreadsheetFormulas;
use App\Exports\Concerns\StreamsWithExportDriver;
use App\Modules\Sales\Enums\ArLedgerEntryTypeEnum;
use App\Modules\Sales\Models\ArLedgerEntry;
use App\Platform\Exports\StreamingExportDriver;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class CustomerStatementExport implements FromArray, WithHeadings, WithStyles
{
    use SanitizesSpreadsheetFormulas;
    use StreamsWithExportDriver;

    public function __construct(
        protected int $customerId,
        protected Carbon $startDate,
        protected Carbon $endDate
    ) {}

    public function headings(): array
    {
        return [
            'ID Entry',
            'Tanggal',
            'Tipe Mutasi',
            'No. Referensi',
            'Keterangan / Catatan',
            'Debet (Tagihan Baru)',
            'Kredit (Pembayaran / CN)',
            'Saldo Berjalan (Piutang)',
        ];
    }

    /**
     * @return list<array<mixed>>
     */
    public function array(): array
    {
        $rows = [];
        $this->produceStreamRows(function (array $row) use (&$rows): void {
            $rows[] = $this->sanitizeRow($row);
        });

        return $rows;
    }

    /**
     * Stream AR customer statement directly from chunked primary-key query using BCMath (P0-06).
     *
     * @param  callable(array<mixed>): void  $emit
     */
    protected function produceStreamRows(callable $emit): void
    {
        $tenantId = app(TenantContext::class)->requireTenantId();
        $start = $this->startDate->copy()->startOfDay();
        $end = $this->endDate->copy()->endOfDay();

        $beforeAgg = ArLedgerEntry::allStores()
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $this->customerId)
            ->where('entry_date', '<', $start)
            ->toBase()
            ->selectRaw('COALESCE(SUM(debit_amount), 0) as sum_debit, COALESCE(SUM(credit_amount), 0) as sum_credit')
            ->first();

        $openingBalance = bcsub(
            number_format((float) ($beforeAgg->sum_debit ?? 0), 2, '.', ''),
            number_format((float) ($beforeAgg->sum_credit ?? 0), 2, '.', ''),
            2
        );
        $runningBalance = $openingBalance;

        $emit([
            '-',
            $this->startDate->format('d/m/Y'),
            'SALDO AWAL',
            '-',
            'Saldo piutang sebelum periode ini',
            '0.00',
            '0.00',
            $openingBalance,
        ]);

        ArLedgerEntry::allStores()
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $this->customerId)
            ->whereBetween('entry_date', [$start, $end])
            ->chunkById(
                StreamingExportDriver::DEFAULT_CHUNK_SIZE,
                function ($entries) use (&$runningBalance, $emit): void {
                    foreach ($entries as $entry) {
                        $debit = (string) $entry->debit_amount;
                        $credit = (string) $entry->credit_amount;
                        $runningBalance = bcadd($runningBalance, bcsub($debit, $credit, 2), 2);

                        $rawEntryType = (string) ($entry->getRawOriginal('entry_type') ?: $entry->entry_type);
                        $entryTypeLabel = ArLedgerEntryTypeEnum::tryFrom($rawEntryType)?->label() ?? $rawEntryType;

                        $emit([
                            $entry->id,
                            Carbon::parse($entry->entry_date)->format('d/m/Y H:i'),
                            $entryTypeLabel,
                            $entry->reference_number ?? '-',
                            $entry->notes ?? '-',
                            $debit,
                            $credit,
                            $runningBalance,
                        ]);
                    }
                },
                'ar_ledger_entries.id',
                'id'
            );

        $emit([
            '-',
            $this->endDate->format('d/m/Y'),
            'SALDO AKHIR',
            '-',
            'Total sisa piutang pada akhir periode',
            '0.00',
            '0.00',
            $runningBalance,
        ]);
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FF1E293B'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ],
        ];
    }
}
