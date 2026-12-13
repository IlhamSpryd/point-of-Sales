<?php

declare(strict_types=1);

namespace App\Modules\Finance\Jobs;

use App\Enums\ExportTaskStatus;
use App\Exports\FinancialStatementExport;
use App\Modules\Finance\Services\FinancialStatementService;
use App\Modules\Reporting\Models\ExportTask;
use App\Platform\Tenancy\TenantAwareJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class GenerateFinancialStatementExportJob extends TenantAwareJob implements ShouldBeUnique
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
        return "fin_stmt_{$this->tenantId}_{$this->exportTask->id}";
    }

    protected function execute(): void
    {
        if ($this->exportTask->tenant_id !== null && $this->tenantId !== (int) $this->exportTask->tenant_id) {
            throw new RuntimeException('Tenant ID tidak cocok antara job dan export task.');
        }

        if ($this->exportTask->status !== ExportTaskStatus::Pending && $this->exportTask->status !== ExportTaskStatus::Processing) {
            return;
        }

        if (strtolower($this->exportTask->type) !== 'financial_statement'
            || ! $this->exportTask->canBeProcessed($this->tenantId, $this->branchId)) {
            $this->exportTask->update(['status' => ExportTaskStatus::Failed, 'error_message' => 'Akses ekspor laporan keuangan tidak lagi tersedia.']);

            return;
        }

        if ($this->exportTask->status !== ExportTaskStatus::Processing) {
            $this->exportTask->update(['status' => ExportTaskStatus::Processing]);
        }

        ini_set('memory_limit', '512M');

        $params = $this->exportTask->parameters ?? [];
        $reportType = (string) ($params['report_type'] ?? 'trial_balance');
        $periodId = (int) ($params['period_id'] ?? 0);
        $storeId = isset($params['store_id']) ? (int) $params['store_id'] : $this->storeId;
        $yearToDate = (bool) ($params['year_to_date'] ?? false);
        $format = strtolower((string) ($params['format'] ?? 'xlsx'));
        $ext = $format === 'csv' ? 'csv' : 'xlsx';

        if ($periodId <= 0) {
            throw new InvalidArgumentException('Accounting Period ID wajib disertakan.');
        }

        $statementService = app(FinancialStatementService::class);

        $data = match ($reportType) {
            'trial_balance' => $statementService->generateTrialBalance($periodId, $storeId, $this->tenantId),
            'profit_and_loss' => $statementService->generateProfitAndLoss($periodId, $storeId, $this->tenantId, $yearToDate),
            'balance_sheet' => $statementService->generateBalanceSheet($periodId, $storeId, $this->tenantId),
            'cash_flow' => $statementService->generateCashFlowStatement($periodId, $storeId, $this->tenantId),
            default => throw new InvalidArgumentException("Tipe laporan {$reportType} tidak didukung."),
        };

        $dir = "exports/tenant_{$this->tenantId}";
        Storage::disk('local')->makeDirectory($dir);
        $filename = "{$dir}/financial_statement_{$reportType}_period_{$periodId}_{$this->exportTask->id}.{$ext}";
        $fullPath = Storage::disk('local')->path($filename);

        $exporter = new FinancialStatementExport($reportType, $data);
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
                'error_message' => 'Ekspor laporan keuangan gagal: '.($exception?->getMessage() ?? 'Job failed.'),
            ]);
        }
    }
}
