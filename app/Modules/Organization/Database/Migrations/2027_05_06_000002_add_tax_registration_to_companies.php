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
        if (! Schema::hasTable('companies') || Schema::hasColumn('companies', 'is_pkp')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->boolean('is_pkp')->nullable()->after('npwp');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('companies') || ! Schema::hasColumn('companies', 'is_pkp')) {
            return;
        }

        if (DB::table('companies')->whereNotNull('is_pkp')->exists()) {
            throw new RuntimeException('Cannot remove recorded PKP registration status.');
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('is_pkp');
        });
    }
};
