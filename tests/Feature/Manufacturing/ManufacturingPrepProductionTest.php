<?php

declare(strict_types=1);

namespace Tests\Feature\Manufacturing;

use App\Enums\IngredientStockMovementTypeEnum;
use App\Modules\Catalog\Services\MenuCacheService;
use App\Modules\Finance\Services\FinancialOutboxDispatcherService;
use App\Modules\Inventory\Exceptions\InsufficientStockException;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Manufacturing\Models\IngredientRecipe;
use App\Modules\Manufacturing\Services\ManufacturingOrderService;
use App\Platform\Audit\AuditLoggerInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

        self::assertTrue(Schema::hasTable('ingredient_lots'), 'Completing prep must write a tracked output lot.');
        $this->assertDatabaseHas('ingredient_lots', [
            'tenant_id' => $tenantId,
            'store_id' => $storeId,
            'ingredient_id' => $output->id,
            'manufacturing_order_id' => $order->id,
            'quantity' => '2.500000',
            'remaining_quantity' => '2.500000',
        ]);
    }

    public function test_child_production_consumes_earliest_unexpired_prep_lots_and_inherits_their_expiry(): void
    {
        $this->freezeTime();
        $tenantId = $this->defaultTenant->id;
        $storeId = $this->defaultStore->id;
        $prep = Ingredient::create(['name' => 'Tracked prep', 'unit' => 'kg', 'current_stock' => '8.0000', 'cost_per_unit' => '1000.00']);
        $output = Ingredient::create(['name' => 'Child prep', 'unit' => 'kg', 'current_stock' => '0.0000', 'cost_per_unit' => '0.00']);
        IngredientRecipe::create([
            'parent_ingredient_id' => $output->id, 'component_ingredient_id' => $prep->id, 'quantity_required' => '1.0000',
        ]);

        $none = $this->createIngredientLot($prep, 'UNDATED', '2.000000', null);
        $later = $this->createIngredientLot($prep, 'LATER', '2.000000', now()->addDays(3)->toDateTimeString());
        $firstExpiry = now()->addDay()->toDateTimeString();
        $first = $this->createIngredientLot($prep, 'FIRST', '2.000000', $firstExpiry);
        $expired = $this->createIngredientLot($prep, 'EXPIRED', '2.000000', now()->subSecond()->toDateTimeString());

        $service = app(ManufacturingOrderService::class);
        $order = $service->createPrepOrder($tenantId, $storeId, $output->id, '2.5000');
        $service->startProduction($order->id);
        $service->completeProduction($order->id, '2.500001');

        foreach ([[$first, '0.000000'], [$later, '1.499999'], [$none, '2.000000'], [$expired, '2.000000']] as [$id, $remaining]) {
            $this->assertDatabaseHas('ingredient_lots', ['id' => $id, 'remaining_quantity' => $remaining]);
        }

        $lot = DB::table('ingredient_lots')
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)
            ->where('manufacturing_order_id', $order->id)
            ->sole();
        self::assertSame('2.500001', $lot->quantity);
        self::assertSame('2.500001', $lot->remaining_quantity);
        self::assertSame($firstExpiry, $lot->expires_at);
    }

    public function test_prep_consumption_cannot_treat_expired_lot_stock_as_available(): void
    {
        $ingredient = Ingredient::create([
            'name' => 'Expired prep',
            'unit' => 'kg',
            'current_stock' => '1.0000',
            'cost_per_unit' => '1000.00',
        ]);
        $expired = $this->createIngredientLot($ingredient, 'EXPIRED', '1.000000', now()->subDay()->toDateTimeString());

        try {
            app(InventoryLedgerService::class)->recordMovement(
                $this->defaultTenant->id, $this->defaultStore->id, 'ingredient', $ingredient->id,
                '-1.000000', IngredientStockMovementTypeEnum::AdjustmentOut,
            );
            self::fail('Expired prep stock must not satisfy the requested kitchen consumption.');
        } catch (InsufficientStockException) {
            $this->assertDatabaseHas('ingredient_lots', ['id' => $expired, 'remaining_quantity' => '1.000000']);
            $this->assertDatabaseMissing('ingredient_stock_movements', ['ingredient_id' => $ingredient->id, 'quantity' => '-1.0000']);
        }
    }

    public function test_prep_uses_configured_shelf_life_when_consumed_lots_have_no_expiry(): void
    {
        $this->freezeTime();
        $tenantId = $this->defaultTenant->id;
        $storeId = $this->defaultStore->id;
        $raw = Ingredient::create(['name' => 'Undated raw', 'unit' => 'kg', 'current_stock' => '1.0000', 'cost_per_unit' => '1000.00']);
        $prep = Ingredient::create(['name' => 'Shelf-life prep', 'unit' => 'kg', 'current_stock' => '0.0000', 'cost_per_unit' => '0.00']);
        DB::table('ingredients')->where('tenant_id', $tenantId)->where('id', $prep->id)->update(['prep_shelf_life_days' => 2]);
        IngredientRecipe::create([
            'parent_ingredient_id' => $prep->id, 'component_ingredient_id' => $raw->id, 'quantity_required' => '1.0000',
        ]);
        $this->createIngredientLot($raw, 'UNDATED', '1.000000', null);

        $service = app(ManufacturingOrderService::class);
        $order = $service->createPrepOrder($tenantId, $storeId, $prep->id, '1.0000');
        $service->startProduction($order->id);
        $service->completeProduction($order->id);

        $this->assertDatabaseHas('ingredient_lots', [
            'tenant_id' => $tenantId,
            'store_id' => $storeId,
            'manufacturing_order_id' => $order->id,
            'ingredient_id' => $prep->id,
            'expires_at' => now()->addDays(2)->toDateTimeString(),
            'quantity' => '1.000000',
        ]);
    }

    private function createIngredientLot(Ingredient $ingredient, string $number, string $quantity, ?string $expiry): int
    {
        return (int) DB::table('ingredient_lots')->insertGetId([
            'tenant_id' => $this->defaultTenant->id,
            'store_id' => $this->defaultStore->id,
            'ingredient_id' => $ingredient->id,
            'lot_number' => $number,
            'quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'unit_cost' => '1000.00',
            'expires_at' => $expiry,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
