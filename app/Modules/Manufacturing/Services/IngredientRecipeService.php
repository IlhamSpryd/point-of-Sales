<?php

declare(strict_types=1);

namespace App\Modules\Manufacturing\Services;

use DomainException;
use Illuminate\Database\Connection;

final class IngredientRecipeService
{
    private const UNVISITED = 0;

    private const VISITING = 1;

    private const VISITED = 2;

    public function assertNoCycle(Connection $connection, int $tenantId, int $parentIngredientId, int $componentIngredientId, ?int $replacedEdgeId = null): void
    {
        // Serialize edge writes throughout a tenant, including writes to an initially empty recipe.
        if ($connection->table('tenants')->where('id', $tenantId)->lockForUpdate()->first(['id']) === null) {
            throw new DomainException('The ingredient recipe requires an existing tenant.');
        }

        $rows = $connection->table('ingredient_recipes')->where('tenant_id', $tenantId)
            ->when($replacedEdgeId !== null, fn ($query) => $query->where('id', '!=', $replacedEdgeId))
            ->lockForUpdate()->get(['parent_ingredient_id', 'component_ingredient_id']);

        $edges = [];
        foreach ($rows as $row) {
            $edges[(int) $row->parent_ingredient_id][] = (int) $row->component_ingredient_id;
        }
        $edges[$parentIngredientId][] = $componentIngredientId;
        $states = [];
        $this->visit($parentIngredientId, $edges, $states);
    }

    /** @param array<int, list<int>> $edges @param array<int, int> $states */
    private function visit(int $ingredientId, array $edges, array &$states): void
    {
        $state = $states[$ingredientId] ?? self::UNVISITED;
        if ($state === self::VISITING) {
            throw new DomainException('Ingredient recipe would create a BOM cycle.');
        }
        if ($state === self::VISITED) {
            return;
        }

        $states[$ingredientId] = self::VISITING;
        foreach ($edges[$ingredientId] ?? [] as $componentId) {
            $this->visit($componentId, $edges, $states);
        }
        $states[$ingredientId] = self::VISITED;
    }
}
