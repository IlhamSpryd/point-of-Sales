<?php

declare(strict_types=1);

namespace App\Platform\Exports;

use App\Core\Context\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Unified Zero-OOM Streaming Export Driver (`P0-06`, `P1-05`).
 *
 * Streams rows directly to CSV (`fputcsv`) or XLSX (`openspout/openspout` v4)
 * with flat O(1) memory overhead (< 20 MB at 100k+ rows), header-only styling,
 * formula sanitization, and partial-file cleanup on failure.
 */
final class StreamingExportDriver
{
    public const MAX_SYNC_EXPORT_ROWS = 2000;

    public const DEFAULT_CHUNK_SIZE = 1000;

    /**
     * Stream rows to a CSV file via callable producer: `$producer(callable $emitRow): void`.
     *
     * @param  list<string|int|float|null>  $headings
     * @param  callable(callable(array<mixed>): void): void  $producer
     */
    public function writeCsvStream(string $filePath, array $headings, callable $producer, bool $withBom = false): int
    {
        $dir = dirname($filePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $handle = fopen($filePath, 'w');
        if ($handle === false) {
            throw new RuntimeException("Unable to open CSV export file for writing: {$filePath}");
        }

        $rowCount = 0;

        try {
            if ($withBom) {
                fwrite($handle, "\xEF\xBB\xBF");
            }

            if ($headings !== []) {
                fputcsv($handle, SpreadsheetFormulaSanitizer::sanitizeRow($headings));
            }

            $emit = static function (array $row) use ($handle, &$rowCount): void {
                fputcsv($handle, SpreadsheetFormulaSanitizer::sanitizeRow($row));
                $rowCount++;
            };

            $producer($emit);

            return $rowCount;
        } catch (Throwable $e) {
            fclose($handle);
            if (file_exists($filePath)) {
                @unlink($filePath);
            }

            throw $e;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Stream rows to an XLSX file via OpenSpout v4 row-by-row writer with header-only styling.
     *
     * @param  list<string|int|float|null>  $headings
     * @param  callable(callable(array<mixed>): void): void  $producer
     */
    public function writeXlsxStream(string $filePath, array $headings, callable $producer): int
    {
        $dir = dirname($filePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $writer = new Writer;
        $opened = false;
        $rowCount = 0;

        try {
            $writer->openToFile($filePath);
            $opened = true;

            if ($headings !== []) {
                $headerStyle = (new Style)
                    ->setFontBold()
                    ->setFontColor('FFFFFF')
                    ->setBackgroundColor('1F2937');

                $writer->addRow(Row::fromValues(
                    array_values(SpreadsheetFormulaSanitizer::sanitizeRow($headings)),
                    $headerStyle
                ));
            }

            $emit = static function (array $row) use ($writer, &$rowCount): void {
                $normalized = [];
                foreach ($row as $v) {
                    if (is_string($v)) {
                        $normalized[] = SpreadsheetFormulaSanitizer::sanitizeCell($v);
                    } elseif ($v instanceof \BackedEnum) {
                        $normalized[] = $v->value;
                    } elseif (is_scalar($v) || $v === null) {
                        $normalized[] = $v;
                    } else {
                        $normalized[] = (string) $v;
                    }
                }
                $writer->addRow(Row::fromValues($normalized));
                $rowCount++;
            };

            $producer($emit);

            $opened = false;
            $writer->close();

            return $rowCount;
        } catch (Throwable $e) {
            if ($opened) {
                try {
                    $writer->close();
                } catch (Throwable) {
                    // Best-effort writer close before cleanup
                }
            }
            if (file_exists($filePath)) {
                @unlink($filePath);
            }

            throw $e;
        }
    }

    /**
     * Dispatch a streaming browser download response in either CSV or XLSX format.
     *
     * @param  list<string|int|float|null>  $headings
     * @param  callable(callable(array<mixed>): void): void  $producer
     */
    public function streamDownload(
        string $filename,
        array $headings,
        callable $producer,
        string $format = 'csv',
        bool $withBom = false
    ): StreamedResponse {
        $ext = strtolower($format) === 'xlsx' ? 'xlsx' : 'csv';

        if ($ext === 'csv') {
            return response()->streamDownload(function () use ($headings, $producer, $withBom): void {
                $this->writeCsvStream('php://output', $headings, $producer, $withBom);
            }, $filename, [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        return response()->streamDownload(function () use ($headings, $producer): void {
            $tmpBase = tempnam(sys_get_temp_dir(), 'apeiron_xlsx_');
            if ($tmpBase === false) {
                throw new RuntimeException('Unable to allocate temporary file for XLSX streaming export.');
            }
            $tmpPath = $tmpBase.'.xlsx';
            @rename($tmpBase, $tmpPath);

            try {
                $this->writeXlsxStream($tmpPath, $headings, $producer);
                $out = fopen('php://output', 'wb');
                $in = fopen($tmpPath, 'rb');
                if ($out === false || $in === false) {
                    throw new RuntimeException('Unable to stream generated XLSX file to response output.');
                }
                try {
                    stream_copy_to_stream($in, $out);
                } finally {
                    fclose($in);
                    fclose($out);
                }
            } finally {
                if (file_exists($tmpPath)) {
                    @unlink($tmpPath);
                }
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Returns HTTP 202 JSON or RedirectResponse when dataset exceeds synchronous row cap.
     *
     * @param  array{task_id: int, status: string, status_url?: string}  $queuedResult
     */
    public function queuedResponse(Request $request, array $queuedResult, int $rowCount): JsonResponse|RedirectResponse
    {
        $message = 'Dataset exceeds synchronous limit ('.number_format(self::MAX_SYNC_EXPORT_ROWS)
            .' rows; found '.number_format($rowCount).' rows). Export queued in the background.';

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'status' => 'queued',
                'message' => $message,
                'export_task_id' => $queuedResult['task_id'],
                'status_url' => $queuedResult['status_url'] ?? null,
            ], 202);
        }

        return redirect()
            ->back(fallback: '/')
            ->with('info', $message)
            ->with('export_task_id', $queuedResult['task_id']);
    }

    /**
     * Streams small datasets synchronously or offloads datasets > MAX_SYNC_EXPORT_ROWS to an async ExportTask.
     *
     * @param  Builder<covariant Model>  $countQuery
     * @param  array<string, mixed>  $exportParameters
     */
    public function exportOrQueueMasterList(
        Request $request,
        Builder $countQuery,
        StreamableExportInterface $exporter,
        string $fileName,
        string $asyncType,
        string $format = 'xlsx',
        ?int $maxSyncRows = null,
        array $exportParameters = [],
    ): StreamedResponse|JsonResponse|RedirectResponse {
        $limit = $maxSyncRows ?? self::MAX_SYNC_EXPORT_ROWS;
        $count = $countQuery->clone()->reorder()->toBase()->count();

        if ($count > $limit) {
            $queued = app(AsyncExportQueueInterface::class)->queueMasterListExport(
                type: $asyncType,
                parameters: [
                    'format' => $format,
                    'filters' => $request->only(['search']),
                    'estimated_rows' => $count,
                ] + $exportParameters,
                requestedBy: $request->user()?->id !== null ? (int) $request->user()->id : null,
                storeId: app(TenantContext::class)->getStoreId(),
            );

            return $this->queuedResponse($request, $queued, $count);
        }

        return $exporter->streamDownload($fileName, $format);
    }
}
