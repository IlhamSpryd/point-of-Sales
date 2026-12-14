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
        Schema::table('manufacturing_orders', function (Blueprint $table): void {
            $table->decimal('planned_quantity', 20, 6)->change();
            $table->decimal('produced_quantity', 20, 6)->default(0)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('manufacturing_orders')
            ->whereRaw('planned_quantity <> ROUND(planned_quantity, 4) OR produced_quantity <> ROUND(produced_quantity, 4)')
            ->exists()) {
            throw new RuntimeException('Cannot roll back manufacturing quantity precision: existing quantities would be lost.');
        }

        Schema::table('manufacturing_orders', function (Blueprint $table): void {
            $table->decimal('planned_quantity', 18, 4)->change();
            $table->decimal('produced_quantity', 18, 4)->default(0)->change();
        });
    }
};
