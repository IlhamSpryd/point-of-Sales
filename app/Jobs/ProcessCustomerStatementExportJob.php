<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ExportTaskStatus;
use App\Exports\CustomerStatementExport;
use App\Modules\Reporting\Models\ExportTask;
use App\Platform\Tenancy\TenantAwareJob;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ProcessCustomerStatementExportJob extends TenantAwareJob implements ShouldBeUnique
{
    public int $tries = 2;

    public int $timeout = 600;

    public int $backoff = 10;

    public ?int $storeId = null;

    public function __construct(
        public ExportTask $exportTask,
        ?int $tenantId = null,
        ?int $storeId = null
    ) {
        $resolvedTenantId = $tenantId ?? (int) $exportTask->tenant_id;
        $resolvedStoreId = $storeId ?? $exportTask->store_id;
        $this->storeId = $resolvedStoreId;

        parent::__construct(
            tenantId: $resolvedTenantId,
            companyId: null,
            branchId: $resolvedStoreId,
            actorId: $exportTask->requested_by,
        );

        $this->onQueue('exports');
    }

    public function uniqueId(): string
    {
        return "cust_stmt_{$this->tenantId}_{$this->exportTask->id}";
    }

    protected function execute(): void
    {
        if ($this->exportTask->tenant_id !== null && $this->tenantId !== (int) $this->exportTask->tenant_id) {
            throw new RuntimeException('Tenant ID mismatch between job and task.');
        }

        if ($this->exportTask->status !== ExportTaskStatus::Pending && $this->exportTask->status !== ExportTaskStatus::Processing) {
            return;
        }

        if ($this->exportTask->type !== 'customer_statement'
            || ! $this->exportTask->canBeProcessed($this->tenantId, $this->branchId)) {
            $this->exportTask->update(['status' => ExportTaskStatus::Failed, 'error_message' => 'Akses ekspor rekening koran tidak lagi tersedia.']);

            return;
        }

        if ($this->exportTask->status !== ExportTaskStatus::Processing) {
            $this->exportTask->update(['status' => ExportTaskStatus::Processing]);
        }

        ini_set('memory_limit', '512M');

        $params = $this->exportTask->parameters ?? [];
        $customerId = (int) ($params['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new InvalidArgumentException('Customer ID is required for statement export.');
        }

        $start = Carbon::parse($params['start_date'] ?? $params['start'] ?? now()->startOfMonth());
        $end = Carbon::parse($params['end_date'] ?? $params['end'] ?? now());
        $format = strtolower((string) ($params['format'] ?? 'xlsx'));
        $ext = $format === 'csv' ? 'csv' : 'xlsx';

        $dir = "exports/tenant_{$this->tenantId}";
        Storage::disk('local')->makeDirectory($dir);
        $filename = $dir.'/customer_statement_'.$customerId.'_'.$start->format('Ymd').'-'.$end->format('Ymd').'_'.$this->exportTask->id.'.'.$ext;
        $fullPath = Storage::disk('local')->path($filename);

        $exporter = new CustomerStatementExport($customerId, $start, $end);
        if ($ext === 'csv') {
            $exporter->streamCsv($fullPath, true);
        } else {
            $exporter->streamXlsx($fullPath);
        }

        $fileSize = file_exists($fullPath) ? filesize($fullPath) : null;

        $this->exportTask->update([
            'status' => ExportTaskStatus::Completed,
            'file_path' => $filename,
            'file_size_bytes' => $fileSize !== false ? $fileSize : null,
            'completed_at' => now(),
            'error_message' => null,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->exportTask->status !== ExportTaskStatus::Failed) {
            $this->exportTask->update([
                'status' => ExportTaskStatus::Failed,
                'error_message' => 'Ekspor rekening koran gagal: '.($exception?->getMessage() ?? 'Job failed.'),
            ]);
        }
    }
}
