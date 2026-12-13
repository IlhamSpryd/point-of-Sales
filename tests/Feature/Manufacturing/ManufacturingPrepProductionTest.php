<?php

declare(strict_types=1);

namespace Tests\Feature\Manufacturing;

use App\Enums\IngredientStockMovementTypeEnum;
use App\Modules\Catalog\Services\MenuCacheService;
use App\Modules\Finance\Services\FinancialOutboxDispatcherService;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Manufacturing\Models\IngredientRecipe;
use App\Modules\Manufacturing\Services\ManufacturingOrderService;
use App\Platform\Audit\AuditLoggerInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class ManufacturingPrepProductionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_prep_production_posts_ingredient_output_and_conserves_fractional_balances(): void
    {
        $tenantId = $this->defaultTenant->id;
        $storeId = $this->defaultStore->id;
        $raw = Ingredient::create(['name' => 'Prep raw', 'unit' => 'kg', 'current_stock' => '4.0000', 'cost_per_unit' => '1000.00']);
        $output = Ingredient::create(['name' => 'Prep output', 'unit' => 'kg', 'current_stock' => '0.0000', 'cost_per_unit' => '0.00']);
        IngredientRecipe::create([
            'parent_ingredient_id' => $output->id, 'component_ingredient_id' => $raw->id, 'quantity_required' => '0.7500',
        ]);
        DB::table('ingredient_stock_balances')->updateOrInsert(
            ['tenant_id' => $tenantId, 'store_id' => $storeId, 'ingredient_id' => $raw->id],
            ['quantity' => '4.0000'],
        );

        // Product and ingredient adjustment cases share the same backing value.
        // Check the typed call as well as the real ledger writes.
        $ledger = Mockery::mock(InventoryLedgerService::class, [app(MenuCacheService::class), app(AuditLoggerInterface::class)])->makePartial();
        $ledger->shouldReceive('recordMovement')->withArgs(fn (...$args): bool => $args[2] === 'ingredient'
            && $args[3] === $output->id && $args[5] === IngredientStockMovementTypeEnum::AdjustmentIn)
            ->once()->passthru();
        $service = new ManufacturingOrderService($ledger, app(FinancialOutboxDispatcherService::class));
        $order = $service->createPrepOrder($tenantId, $storeId, $output->id, '2.5000');
        $service->startProduction($order->id);
        $completed = $service->completeProduction($order->id);

        self::assertSame('COMPLETED', $completed->status);
        $this->assertDatabaseHas('ingredient_stock_movements', [
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'ingredient_id' => $output->id,
            'type' => IngredientStockMovementTypeEnum::AdjustmentIn->value, 'quantity' => '2.5000',
        ]);
        foreach ([[$raw->id, '2.1250'], [$output->id, '2.5000']] as [$ingredientId, $quantity]) {
            $this->assertDatabaseHas('ingredient_stock_balances', [
                'tenant_id' => $tenantId, 'store_id' => $storeId, 'ingredient_id' => $ingredientId, 'quantity' => $quantity,
            ]);
        }
    }
}
