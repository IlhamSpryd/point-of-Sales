<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Preserve the legacy four-decimal display while exposing meaningful digits up to ledger scale.
 *
 * @implements CastsAttributes<string, string|int|float>
 */
final class LegacyQuantityCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): string
    {
        [$whole, $fraction] = array_pad(explode('.', bcadd((string) $value, '0', 6), 2), 2, '');

        return $whole.'.'.str_pad(rtrim($fraction, '0'), 4, '0');
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return bcadd((string) $value, '0', 6);
    }
}
