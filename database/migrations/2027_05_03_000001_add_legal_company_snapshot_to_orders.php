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
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('company_id')->nullable();
            $table->index(['tenant_id', 'company_id', 'store_id', 'order_date'], 'idx_orders_legal_company_date');
            $table->foreign(['tenant_id', 'company_id'], 'fk_orders_legal_company')
                ->references(['tenant_id', 'id'])->on('companies')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_orders_legal_company_immutable BEFORE UPDATE ON orders
                FOR EACH ROW
                BEGIN
                    IF NOT (NEW.company_id <=> OLD.company_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: legal company snapshot is immutable';
                    END IF;
                END
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('orders')->whereNotNull('company_id')->exists()) {
            throw new RuntimeException('Cannot drop legal company snapshots after orders have recorded them.');
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_orders_legal_company_immutable');
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign('fk_orders_legal_company');
            $table->dropIndex('idx_orders_legal_company_date');
            $table->dropColumn('company_id');
        });
    }
};
