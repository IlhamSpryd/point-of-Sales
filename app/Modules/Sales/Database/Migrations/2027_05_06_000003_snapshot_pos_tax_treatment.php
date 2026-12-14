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
        Schema::table('orders', fn (Blueprint $table) => $table->string('tax_treatment', 12)->nullable());
    }

    public function down(): void
    {
        if (DB::table('orders')->whereNotNull('tax_treatment')->exists()) {
            throw new RuntimeException('Cannot remove recorded order tax evidence.');
        }

        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('tax_treatment'));
    }
};
