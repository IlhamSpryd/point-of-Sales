<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ExportTaskStatus;
use App\Exports\InventoryLedgerExport;
use App\Modules\Reporting\Models\ExportTask;
use App\Platform\Tenancy\TenantAwareJob;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProcessInventoryLedgerExportJob extends TenantAwareJob implements ShouldBeUnique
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
        return "inv_export_{$this->tenantId}_{$this->exportTask->id}";
    }

    protected function execute(): void
    {
        if ($this->exportTask->tenant_id !== null && $this->tenantId !== (int) $this->exportTask->tenant_id) {
            throw new RuntimeException('Tenant ID mismatch between job and task.');
        }

        if ($this->exportTask->status !== ExportTaskStatus::Pending && $this->exportTask->status !== ExportTaskStatus::Processing) {
            return;
        }

        if ($this->exportTask->type !== 'inventory_ledger'
            || ! $this->exportTask->canBeProcessed($this->tenantId, $this->branchId)) {
            $this->exportTask->update(['status' => ExportTaskStatus::Failed, 'error_message' => 'Akses ekspor biaya inventori tidak lagi tersedia.']);

            return;
        }

        if ($this->exportTask->status !== ExportTaskStatus::Processing) {
            $this->exportTask->update(['status' => ExportTaskStatus::Processing]);
        }

        ini_set('memory_limit', '512M');

        $params = $this->exportTask->parameters ?? [];
        $start = Carbon::parse($params['start'] ?? now()->startOfMonth());
        $end = Carbon::parse($params['end'] ?? now());
        $itemType = (string) ($params['item_type'] ?? 'all');
        $itemId = isset($params['item_id']) ? (int) $params['item_id'] : null;

        $format = strtolower((string) ($params['format'] ?? 'xlsx'));
        $ext = $format === 'xlsx' ? 'xlsx' : 'csv';
        $dir = "exports/tenant_{$this->tenantId}";
        Storage::disk('local')->makeDirectory($dir);
        $filename = $dir.'/inventory_ledger_'.$start->format('Ymd').'-'.$end->format('Ymd').'_'.$this->exportTask->id.'.'.$ext;
        $fullPath = Storage::disk('local')->path($filename);

        $exportInstance = new InventoryLedgerExport(
            startDate: $start,
            endDate: $end,
            storeId: $this->storeId,
            itemType: $itemType,
            itemId: $itemId
        );

        if ($ext === 'xlsx') {
            $exportInstance->streamXlsx($fullPath);
        } else {
            $exportInstance->streamCsv($fullPath, true);
        }

        $fileSize = Storage::disk('local')->exists($filename)
            ? Storage::disk('local')->size($filename)
            : (file_exists($fullPath) ? filesize($fullPath) : null);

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
                'error_message' => $exception?->getMessage() ?? 'Job timed out or failed.',
            ]);
        }
    }
}
