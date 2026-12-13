<?php

declare(strict_types=1);

namespace App\Enums;

enum KitchenStation: string
{
    case Kitchen = 'kitchen';
    case Bar = 'bar';
    case Dessert = 'dessert';
    case None = 'none';

    /**
     * Canonical mapping for legacy / enterprise-simulation station strings in DB.
     *
     * @var array<string, string>
     */
    private const ALIAS_VALUES = [
        'hot_kitchen' => 'kitchen',
        'hot' => 'kitchen',
        'kitchen_hot' => 'kitchen',
        'grill' => 'kitchen',
        'fryer' => 'kitchen',
        'wok' => 'kitchen',
        'main_kitchen' => 'kitchen',
        'food' => 'kitchen',
        'cold_station' => 'bar',
        'cold' => 'bar',
        'beverage' => 'bar',
        'beverages' => 'bar',
        'drink' => 'bar',
        'drinks' => 'bar',
        'tea' => 'bar',
        'coffee' => 'bar',
        'espresso' => 'bar',
        'pastry' => 'dessert',
        'bakery' => 'dessert',
        'cake' => 'dessert',
        'sweet' => 'dessert',
        'gelato' => 'dessert',
        'no_station' => 'none',
        'unassigned' => 'none',
        'retail' => 'none',
    ];

    public function label(): string
    {
        return match ($this) {
            self::Kitchen => 'Kitchen / Dapur',
            self::Bar => 'Bar / Minuman',
            self::Dessert => 'Dessert / Pastry',
            self::None => 'Tanpa Stasiun',
        };
    }

    /**
     * Coerce canonical, legacy, or simulation station values to KitchenStation.
     */
    public static function coerce(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return null;
        }

        $exact = self::tryFrom($normalized);
        if ($exact !== null) {
            return $exact;
        }

        $canonical = self::ALIAS_VALUES[$normalized] ?? null;

        return $canonical !== null ? self::tryFrom($canonical) : null;
    }

    /**
     * Return all raw database values (canonical + aliases) for a KDS station filter.
     *
     * @return list<string>
     */
    public static function databaseValuesForFilter(self|string $station): array
    {
        $resolved = $station instanceof self ? $station : self::coerce($station);
        if ($resolved === null) {
            $raw = strtolower(trim($station));

            return $raw !== '' ? [$raw] : [];
        }

        $canonicalValue = $resolved->value;
        $aliases = [];
        foreach (self::ALIAS_VALUES as $alias => $mapped) {
            if ($mapped === $canonicalValue) {
                $aliases[] = $alias;
            }
        }

        return array_values(array_unique([$canonicalValue, ...$aliases]));
    }

    /**
     * Raw database values representing no explicit product station override.
     *
     * @return list<string>
     */
    public static function unassignedDatabaseValues(): array
    {
        return array_values(array_unique(['', ...self::databaseValuesForFilter(self::None)]));
    }
}
