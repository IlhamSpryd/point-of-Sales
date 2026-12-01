<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Core\Context\TenantContext;
use App\Enums\ExportTaskStatus;
use App\Jobs\ProcessMasterListExportJob;
use App\Modules\Reporting\Models\ExportTask;
use App\Platform\Exports\AsyncExportQueueInterface;
use Illuminate\Support\Facades\Auth;

final class AsyncExportDispatcherService implements AsyncExportQueueInterface
{
    /**
     * @param  array<string, mixed>  $parameters
     * @return array{task_id: int, status: string, status_url: string}
     */
    public function queueMasterListExport(
        string $type,
        array $parameters,
        ?int $requestedBy = null,
        ?int $storeId = null
    ): array {
        $context = app(TenantContext::class);
        $tenantId = $context->requireTenantId();
        $resolvedStoreId = $storeId ?? $context->getStoreId();
        $actorId = $requestedBy ?? (Auth::id() !== null ? (int) Auth::id() : null);

        $task = ExportTask::create([
            'tenant_id' => $tenantId,
            'store_id' => $resolvedStoreId,
            'requested_by' => $actorId,
            'type' => $type,
            'parameters' => $parameters,
            'status' => ExportTaskStatus::Pending,
        ]);

        ProcessMasterListExportJob::dispatch($task, $tenantId, $resolvedStoreId);

        return [
            'task_id' => (int) $task->id,
            'status' => ExportTaskStatus::Pending->value,
            'status_url' => route('exports.status', $task),
        ];
    }
}
