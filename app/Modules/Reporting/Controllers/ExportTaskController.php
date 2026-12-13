<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Controllers;

use App\Core\Context\TenantContext;
use App\Enums\ExportTaskStatus;
use App\Http\Controllers\Controller;
use App\Modules\Reporting\Models\ExportTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportTaskController extends Controller
{
    public function status(Request $request, int $exportTask): JsonResponse
    {
        $exportTask = $this->findTask($request, $exportTask);
        $this->authorizeAccess($request, $exportTask);

        return response()->json([
            'id' => $exportTask->id,
            'status' => $exportTask->status->value,
            'error_message' => $exportTask->status === ExportTaskStatus::Failed ? 'Ekspor gagal. Coba lagi.' : null,
            'completed_at' => $exportTask->completed_at?->toIso8601String(),
            'download_url' => $exportTask->status === ExportTaskStatus::Completed
                ? route('exports.download', $exportTask)
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, int $exportTask): StreamedResponse
    {
        $exportTask = $this->findTask($request, $exportTask);
        $this->authorizeAccess($request, $exportTask);

        abort_unless($exportTask->status === ExportTaskStatus::Completed && $exportTask->file_path, 404);
        abort_unless(Storage::disk('local')->exists($exportTask->file_path), 404, 'File ekspor sudah tidak ada di server.');

        return Storage::disk('local')->download($exportTask->file_path, headers: ['Cache-Control' => 'private, no-store']);
    }

    private function findTask(Request $request, int $id): ExportTask
    {
        $context = app(TenantContext::class);

        return ExportTask::allStores()->where('tenant_id', $context->requireTenantId())
            ->where('requested_by', $request->user()?->getAuthIdentifier())
            ->where(fn ($query) => $query->whereIn('type', ExportTask::ANALYTICS_TYPES)
                ->orWhere('store_id', $context->getStoreId()))
            ->findOrFail($id);
    }

    private function authorizeAccess(Request $request, ExportTask $exportTask): void
    {
        Gate::authorize('download', $exportTask);

        $user = $request->user();
        abort_unless($user !== null, 401);

        // Validasi direktori penyimpanan terisolasi per tenant (mencegah path traversal dan kebocoran lintas tenant)
        if ($exportTask->file_path) {
            abort_if(str_contains($exportTask->file_path, '..'), 403);
            abort_unless(str_starts_with($exportTask->file_path, "exports/tenant_{$user->tenant_id}/"), 403);
        }
    }
}
