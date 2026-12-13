<?php

declare(strict_types=1);

namespace App\Casts;

use App\Enums\KitchenStation;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<KitchenStation|null, KitchenStation|string|null>
 */
class KitchenStationCast implements CastsAttributes
{
    /**
     * Cast the given value from storage.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?KitchenStation
    {
        if ($value === null) {
            return null;
        }

        return KitchenStation::coerce($value);
    }

    /**
     * Prepare the given value for storage.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        $coerced = KitchenStation::coerce($value);
        if ($coerced !== null) {
            return $coerced->value;
        }

        return (string) $value;
    }

    /**
     * Get the serialized representation of the value.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof KitchenStation) {
            return $value->value;
        }

        return KitchenStation::coerce($value)?->value;
    }
}
