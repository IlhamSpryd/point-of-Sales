<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\IngredientStockMovementTypeEnum;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Platform\Authorization\Scope;
use App\Platform\Configuration\TypedConfigService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TypedConfigNegativeStockTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('negativeStockPolicies')]
    public function test_tenant_default_and_explicit_channel_override_control_negative_stock(
        bool $configured,
        ?bool $override,
        bool $allowsDeficit,
    ): void {
        $tenantId = $this->defaultTenant->id;
        $storeId = $this->defaultStore->id;
        app(TypedConfigService::class)->set('pos.allow_negative_stock', $configured, $tenantId, Scope::TENANT);

        $ingredient = Ingredient::create([
            'name' => 'Negative stock fixture',
            'unit' => 'kg',
            'current_stock' => '0.0000',
            'cost_per_unit' => '0.00',
        ]);

        if (! $allowsDeficit) {
            $this->expectException(ValidationException::class);
        }

        $result = app(InventoryLedgerService::class)->recordMovement(
            $tenantId,
            $storeId,
            'ingredient',
            $ingredient->id,
            '-1.2500',
            IngredientStockMovementTypeEnum::AdjustmentOut,
            ...($override === null ? [] : ['allowNegative' => $override]),
        );

        $this->assertSame('-1.250000', $result['new_quantity']);
        $this->assertDatabaseHas('ingredient_stock_movements', [
            'id' => $result['movement']->id,
            'tenant_id' => $tenantId,
            'store_id' => $storeId,
            'quantity' => '-1.2500',
        ]);
    }

    public static function negativeStockPolicies(): iterable
    {
        yield 'tenant denies by default' => [false, null, false];
        yield 'tenant allows by default' => [true, null, true];
        yield 'paid external channel may opt in' => [false, true, true];
        yield 'strict caller may opt out' => [true, false, false];
    }
}
