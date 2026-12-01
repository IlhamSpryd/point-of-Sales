<?php

declare(strict_types=1);

namespace App\Exports;

use App\Core\Context\TenantContext;
use App\Exports\Concerns\SanitizesSpreadsheetFormulas;
use App\Exports\Concerns\StreamsEloquentQueryExport;
use App\Platform\Exports\StreamableExportInterface;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class UsersExport implements FromQuery, StreamableExportInterface, WithCustomChunkSize, WithHeadings, WithMapping, WithStyles
{
    use SanitizesSpreadsheetFormulas;
    use StreamsEloquentQueryExport;

    public function __construct(protected Builder $query) {}

    public function query(): Builder
    {
        $tenantId = app(TenantContext::class)->requireTenantId();

        $table = $this->query->getModel()->getTable();
        $this->query->where($table.'.tenant_id', $tenantId);

        return $this->query->with(['role' => function ($q) use ($tenantId) {
            $q->where('tenant_id', $tenantId);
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
            'Full Name',
            'Email Address',
            'Role',
            'Registered At',
        ];
    }

    public function map($user): array
    {
        return $this->sanitizeRow([
            $user->id,
            $user->name,
            $user->email,
            $user->role ? $user->role->name : '-',
            $user->created_at ? $user->created_at->format('d/m/Y H:i') : '-',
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
