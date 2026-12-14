<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $table): void {
            $table->unsignedSmallInteger('prep_shelf_life_days')->nullable();
        });

        Schema::table('ingredient_stock_movements', function (Blueprint $table): void {
            $table->decimal('quantity', 18, 6)->change();
        });

        Schema::create('ingredient_lots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('ingredient_id');
            $table->unsignedBigInteger('manufacturing_order_id')->nullable();
            $table->string('lot_number', 80);
            $table->decimal('quantity', 18, 6)->unsigned();
            $table->decimal('remaining_quantity', 18, 6)->unsigned();
            $table->decimal('unit_cost', 18, 4)->unsigned()->default(0);
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'ingredient_lots_tenant_id_unique');
            $table->unique(['tenant_id', 'store_id', 'ingredient_id', 'lot_number'], 'ingredient_lots_number_unique');
            $table->unique(['tenant_id', 'manufacturing_order_id'], 'ingredient_lots_order_unique');
            $table->index(['tenant_id', 'store_id', 'ingredient_id', 'expires_at', 'id'], 'ingredient_lots_fefo_index');
            $table->foreign(['tenant_id', 'store_id'])->references(['tenant_id', 'id'])->on('stores')->restrictOnDelete();
            $table->foreign(['tenant_id', 'ingredient_id'])->references(['tenant_id', 'id'])->on('ingredients')->restrictOnDelete();
            $table->foreign(['tenant_id', 'manufacturing_order_id'])->references(['tenant_id', 'id'])->on('manufacturing_orders')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE ingredient_lots ADD CONSTRAINT ingredient_lots_quantity_check CHECK (quantity > 0 AND remaining_quantity <= quantity)');

        Schema::create('ingredient_lot_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('ingredient_lot_id');
            $table->unsignedBigInteger('ingredient_stock_movement_id');
            $table->decimal('quantity_delta', 18, 6);
            $table->timestamp('created_at');

            $table->unique(['tenant_id', 'id'], 'ingredient_lot_allocations_tenant_id_unique');
            $table->unique(['tenant_id', 'ingredient_stock_movement_id', 'ingredient_lot_id'], 'ingredient_lot_allocation_unique');
            $table->foreign(['tenant_id', 'ingredient_stock_movement_id'], 'ingredient_lot_allocation_movement_fk')
                ->references(['tenant_id', 'id'])->on('ingredient_stock_movements')->restrictOnDelete();
            $table->foreign(['tenant_id', 'ingredient_lot_id'], 'ingredient_lot_allocation_lot_fk')
                ->references(['tenant_id', 'id'])->on('ingredient_lots')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('ingredient_lots')->exists()
            || DB::table('ingredients')->whereNotNull('prep_shelf_life_days')->exists()
            || DB::table('ingredient_stock_movements')->whereRaw('quantity <> ROUND(quantity, 4) OR ABS(quantity) > 9999999999.9999')->exists()) {
            throw new RuntimeException('Cannot roll back ingredient lot tracking: stock custody or quantity precision would be lost.');
        }

        Schema::dropIfExists('ingredient_lot_allocations');
        Schema::dropIfExists('ingredient_lots');
        Schema::table('ingredient_stock_movements', function (Blueprint $table): void {
            $table->decimal('quantity', 14, 4)->change();
        });
        Schema::table('ingredients', function (Blueprint $table): void {
            $table->dropColumn('prep_shelf_life_days');
        });
    }
};
