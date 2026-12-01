<?php

declare(strict_types=1);

namespace App\Platform\Exports;

/**
 * Prevents Spreadsheet Formula Injection (CSV / XLSX DDE payloads) across all export streams.
 */
final class SpreadsheetFormulaSanitizer
{
    /**
     * Neutralizes potentially executable spreadsheet formulas while preserving numeric strings.
     */
    public static function sanitizeCell(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (is_numeric(trim($value))) {
            return $value;
        }

        if (preg_match('/^[\=\+\-\@\t\r]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $row
     * @return array<mixed>
     */
    public static function sanitizeRow(array $row): array
    {
        $sanitized = [];

        foreach ($row as $key => $value) {
            if (is_array($value)) {
                $sanitized[$key] = self::sanitizeRow($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = self::sanitizeCell($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }
}
