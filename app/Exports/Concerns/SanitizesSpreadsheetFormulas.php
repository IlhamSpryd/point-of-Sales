<?php

declare(strict_types=1);

namespace App\Exports\Concerns;

use App\Platform\Exports\SpreadsheetFormulaSanitizer;

trait SanitizesSpreadsheetFormulas
{
    /**
     * Sanitizes a single cell value to prevent Spreadsheet Formula Injection (CSV DDE).
     */
    protected function sanitizeFormula(?string $value): ?string
    {
        return SpreadsheetFormulaSanitizer::sanitizeCell($value);
    }

    /**
     * Sanitizes an entire row array recursively.
     *
     * @param  array<mixed>  $row
     * @return array<mixed>
     */
    protected function sanitizeRow(array $row): array
    {
        return SpreadsheetFormulaSanitizer::sanitizeRow($row);
    }
}
