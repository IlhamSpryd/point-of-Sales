<?php

declare(strict_types=1);

namespace Tests\Feature\Manufacturing;

use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Manufacturing\Models\IngredientRecipe;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MultiLevelBomCycleTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('cycles')]
    public function test_recipe_creation_rejects_a_cycle_without_persisting_the_edge(array $edges, array $closingEdge): void
    {
        $ingredients = $this->ingredients();
        foreach ($edges as [$parent, $component]) {
            $this->addEdge($ingredients[$parent], $ingredients[$component]);
        }

        try {
            $this->addEdge($ingredients[$closingEdge[0]], $ingredients[$closingEdge[1]]);
            self::fail('The proposed edge closes a BOM cycle.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('cycle', strtolower($exception->getMessage()));
        }

        self::assertSame(count($edges), IngredientRecipe::query()->where('tenant_id', $this->defaultTenant->id)->count());
    }

    public static function cycles(): array
    {
        return [
            'self-loop' => [[], [0, 0]],
            'two nodes' => [[[0, 1]], [1, 0]],
            'multi-hop' => [[[0, 1], [1, 2]], [2, 0]],
        ];
    }

    public function test_shared_descendant_in_diamond_is_valid(): void
    {
        [$a, $b, $c, $d] = $this->ingredients();
        foreach ([[$a, $b], [$a, $c], [$b, $d], [$c, $d]] as [$parent, $component]) {
            $this->addEdge($parent, $component);
        }

        self::assertSame(4, IngredientRecipe::query()->where('tenant_id', $this->defaultTenant->id)->count());
        // Traversing A from a new root visits D twice without finding a back-edge.
        $root = Ingredient::create(['name' => 'Root', 'unit' => 'kg']);
        $this->addEdge($root, $a);
        self::assertSame(5, IngredientRecipe::query()->where('tenant_id', $this->defaultTenant->id)->count());
    }

    public function test_updating_an_edge_cannot_create_a_cycle(): void
    {
        [$a, $b, $c] = $this->ingredients();
        $this->addEdge($a, $b);
        $line = $this->addEdge($b, $c);

        try {
            $line->update(['component_ingredient_id' => $a->id]);
            self::fail('An edge update must enforce the same cycle invariant as creation.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('cycle', strtolower($exception->getMessage()));
        }
        self::assertSame($c->id, $line->fresh()->component_ingredient_id);
    }

    /** @return list<Ingredient> */
    private function ingredients(): array
    {
        return array_map(fn (string $name) => Ingredient::create(['name' => $name, 'unit' => 'kg']), ['A', 'B', 'C', 'D']);
    }

    private function addEdge(Ingredient $parent, Ingredient $component): IngredientRecipe
    {
        return IngredientRecipe::create([
            'parent_ingredient_id' => $parent->id, 'component_ingredient_id' => $component->id, 'quantity_required' => '1.0000',
        ]);
    }
}
