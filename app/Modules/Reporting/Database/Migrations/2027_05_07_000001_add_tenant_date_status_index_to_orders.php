<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'idx_orders_tenant_date_status';

    public function up(): void
    {
        if (Schema::hasTable('orders') && ! Schema::hasIndex('orders', self::INDEX)) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->index(['tenant_id', 'order_date', 'order_status'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders') && Schema::hasIndex('orders', self::INDEX)) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
        }
    }
};
