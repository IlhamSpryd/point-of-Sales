<?php

declare(strict_types=1);

namespace App\Exports\Concerns;

use App\Platform\Exports\StreamingExportDriver;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait StreamsWithExportDriver
{
    public function streamCsv(string $filePath, bool $withBom = false): int
    {
        return app(StreamingExportDriver::class)->writeCsvStream(
            $filePath,
            $this->headings(),
            fn (callable $emit) => $this->produceStreamRows($emit),
            $withBom
        );
    }

    public function streamXlsx(string $filePath): int
    {
        return app(StreamingExportDriver::class)->writeXlsxStream(
            $filePath,
            $this->headings(),
            fn (callable $emit) => $this->produceStreamRows($emit)
        );
    }

    public function streamDownload(string $filename, string $format = 'xlsx', bool $withBom = true): StreamedResponse
    {
        return app(StreamingExportDriver::class)->streamDownload(
            $filename,
            $this->headings(),
            fn (callable $emit) => $this->produceStreamRows($emit),
            $format,
            $withBom
        );
    }
}
