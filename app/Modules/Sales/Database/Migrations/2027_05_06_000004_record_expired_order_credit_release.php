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
        Schema::table('orders', fn (Blueprint $table) => $table->timestamp('expired_credit_released_at')->nullable());
    }

    public function down(): void
    {
        if (DB::table('orders')->whereNotNull('expired_credit_released_at')->exists()) {
            throw new RuntimeException('Cannot remove evidence of order credit release.');
        }

        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('expired_credit_released_at'));
    }
};
