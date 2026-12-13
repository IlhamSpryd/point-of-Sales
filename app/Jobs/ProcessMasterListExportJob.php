<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ExportTaskStatus;
use App\Exports\CategoriesExport;
use App\Exports\ProductsExport;
use App\Exports\RolesExport;
use App\Exports\UsersExport;
use App\Modules\Catalog\Services\CategoryService;
use App\Modules\Catalog\Services\ProductService;
use App\Modules\Organization\Services\RoleService;
use App\Modules\Organization\Services\UserService;
use App\Modules\Reporting\Models\ExportTask;
use App\Platform\Tenancy\TenantAwareJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProcessMasterListExportJob extends TenantAwareJob implements ShouldBeUnique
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
        return "master_export_{$this->tenantId}_{$this->exportTask->id}";
    }

    protected function execute(): void
    {
        if ($this->exportTask->tenant_id !== null && $this->tenantId !== (int) $this->exportTask->tenant_id) {
            throw new RuntimeException('Tenant ID mismatch between job and task.');
        }

        if ($this->exportTask->status !== ExportTaskStatus::Pending && $this->exportTask->status !== ExportTaskStatus::Processing) {
            return;
        }

        if (! in_array($this->exportTask->type, ExportTask::MASTER_LIST_TYPES, true)
            || ! $this->exportTask->canBeProcessed($this->tenantId, $this->branchId)) {
            $this->exportTask->update(['status' => ExportTaskStatus::Failed, 'error_message' => 'Akses ekspor data master tidak lagi tersedia.']);

            return;
        }

        if ($this->exportTask->status !== ExportTaskStatus::Processing) {
            $this->exportTask->update(['status' => ExportTaskStatus::Processing]);
        }

        $params = $this->exportTask->parameters ?? [];
        $request = new Request(is_array($params['filters'] ?? null) ? $params['filters'] : []);
        $format = strtolower((string) ($params['format'] ?? 'csv'));
        $ext = $format === 'xlsx' ? 'xlsx' : 'csv';
        $type = (string) $this->exportTask->type;

        $dir = "exports/tenant_{$this->tenantId}";
        Storage::disk('local')->makeDirectory($dir);
        $filename = "{$dir}/{$type}_{$this->exportTask->id}.{$ext}";
        $fullPath = Storage::disk('local')->path($filename);

        $exporter = match ($type) {
            'products_export' => new ProductsExport(app(ProductService::class)->getFilteredQuery($request), ($params['include_product_cost'] ?? true) !== false),
            'categories_export' => new CategoriesExport(app(CategoryService::class)->getFilteredQuery($request)),
            'users_export' => new UsersExport(app(UserService::class)->getFilteredQuery($request)),
            'roles_export' => new RolesExport(app(RoleService::class)->getFilteredQuery($request)),
        };

        if ($ext === 'xlsx') {
            $exporter->streamXlsx($fullPath);
        } else {
            $exporter->streamCsv($fullPath, true);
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
                'error_message' => $exception?->getMessage() ?? 'Master list export failed.',
            ]);
        }
    }
}
