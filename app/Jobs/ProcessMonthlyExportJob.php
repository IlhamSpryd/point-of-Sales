<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ExportTaskStatus;
use App\Modules\Reporting\Models\ExportTask;
use App\Modules\Sales\Models\Order;
use App\Platform\Exports\StreamingExportDriver;
use App\Platform\Tenancy\TenantAwareJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessMonthlyExportJob extends TenantAwareJob implements ShouldBeUnique
{
    public int $tries = 2;

    public int $timeout = 600;

    public int $backoff = 10;

    public ?int $storeId = null;

    public function __construct(
        public string $month,
        public string $year,
        int $tenantId,
        ?int $storeId = null,
        public ?ExportTask $exportTask = null
    ) {
        $this->storeId = $storeId;

        parent::__construct(
            tenantId: $tenantId,
            companyId: null,
            branchId: $storeId,
            actorId: $exportTask?->requested_by !== null ? (int) $exportTask->requested_by : null,
        );

        $this->onQueue('exports');
    }

    public function uniqueId(): string
    {
        $storeScope = $this->storeId !== null ? (string) $this->storeId : 'all';
        $taskPart = $this->exportTask !== null ? (string) $this->exportTask->id : 'batch';

        return "monthly_export_{$this->tenantId}_{$this->year}_{$this->month}_{$storeScope}_{$taskPart}";
    }

    protected function execute(): void
    {
        if ($this->exportTask !== null) {
            if ($this->exportTask->status !== ExportTaskStatus::Pending && $this->exportTask->status !== ExportTaskStatus::Processing) {
                return;
            }
            if ($this->exportTask->status !== ExportTaskStatus::Processing) {
                $this->exportTask->update(['status' => ExportTaskStatus::Processing]);
            }
        }

        $dir = "exports/tenant_{$this->tenantId}";
        Storage::disk('local')->makeDirectory($dir);
        $suffix = $this->exportTask !== null ? (string) $this->exportTask->id : (string) time();
        $filename = "{$dir}/sales_{$this->month}_{$this->year}_{$suffix}.csv";
        $fullPath = Storage::disk('local')->path($filename);

        app(StreamingExportDriver::class)->writeCsvStream(
            $fullPath,
            ['Order Code', 'Total', 'Payment Method', 'Status', 'Date'],
            function (callable $emit): void {
                $orderQuery = $this->storeId !== null ? Order::query() : Order::allStores();
                $orderQuery->where('tenant_id', $this->tenantId);
                if ($this->storeId !== null) {
                    $orderQuery->where('store_id', $this->storeId);
                }

                $orderQuery->whereMonth('created_at', $this->month)
                    ->whereYear('created_at', $this->year)
                    ->chunkById(StreamingExportDriver::DEFAULT_CHUNK_SIZE, function ($orders) use ($emit): void {
                        foreach ($orders as $order) {
                            $emit([
                                $order->order_code,
                                $order->order_amount,
                                $order->payment_method !== null ? $order->payment_method->value : '-',
                                $order->order_status->value,
                                $order->created_at?->format('Y-m-d H:i:s'),
                            ]);
                        }
                    }, 'orders.id', 'id');
            }
        );

        if ($this->exportTask !== null) {
            $fileSize = file_exists($fullPath) ? filesize($fullPath) : null;
            $this->exportTask->update([
                'status' => ExportTaskStatus::Completed,
                'file_path' => $filename,
                'file_size_bytes' => $fileSize !== false ? $fileSize : null,
                'completed_at' => now(),
                'error_message' => null,
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->exportTask !== null && $this->exportTask->status !== ExportTaskStatus::Failed) {
            $this->exportTask->update([
                'status' => ExportTaskStatus::Failed,
                'error_message' => $exception?->getMessage() ?? 'Monthly export failed.',
            ]);
        }
    }
}
