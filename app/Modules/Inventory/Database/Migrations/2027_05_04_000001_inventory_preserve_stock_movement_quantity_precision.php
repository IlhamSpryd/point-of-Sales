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
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->decimal('quantity', 18, 6)->change();
            $table->decimal('balance_before', 20, 6)->default(0)->change();
            $table->decimal('balance_after', 20, 6)->default(0)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('stock_movements')
            ->whereRaw('quantity <> ROUND(quantity, 0) OR quantity < -2147483648 OR quantity > 2147483647
                OR balance_before <> ROUND(balance_before, 4) OR balance_after <> ROUND(balance_after, 4)')
            ->exists()) {
            throw new RuntimeException('Cannot roll back stock movement quantity precision: existing quantities would be lost.');
        }

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->integer('quantity')->change();
            $table->decimal('balance_before', 18, 4)->default(0)->change();
            $table->decimal('balance_after', 18, 4)->default(0)->change();
        });
    }
};
