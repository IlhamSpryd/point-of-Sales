<?php

declare(strict_types=1);

namespace App\Platform\Exports;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Contract for streaming exports powered by StreamingExportDriver.
 */
interface StreamableExportInterface
{
    public function streamCsv(string $filePath, bool $withBom = false): int;

    public function streamXlsx(string $filePath): int;

    public function streamDownload(string $filename, string $format = 'xlsx', bool $withBom = true): StreamedResponse;
}
