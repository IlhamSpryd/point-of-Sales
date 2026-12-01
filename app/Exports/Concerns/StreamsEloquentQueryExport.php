<?php

declare(strict_types=1);

namespace App\Exports\Concerns;

use App\Platform\Exports\StreamingExportDriver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait StreamsEloquentQueryExport
{
    use StreamsWithExportDriver;

    /**
     * Stream an Eloquent FromQuery export in indexed 1,000-row primary-key chunks (O(1) memory).
     *
     * @param  callable(array<mixed>): void  $emit
     */
    protected function produceStreamRows(callable $emit): void
    {
        $this->produceQueryRows($this->query(), $emit);
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  callable(array<mixed>): void  $emit
     */
    protected function produceQueryRows(Builder $query, callable $emit, ?string $column = null, ?string $alias = null): void
    {
        $table = $query->getModel()->getTable();
        $pkColumn = $column ?? ($table.'.id');
        $pkAlias = $alias ?? 'id';

        $query->clone()->reorder()->chunkById(
            StreamingExportDriver::DEFAULT_CHUNK_SIZE,
            function ($records) use ($emit): void {
                foreach ($records as $record) {
                    $emit($this->map($record));
                }
            },
            $pkColumn,
            $pkAlias
        );
    }
}

