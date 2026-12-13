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
        Schema::table('order_items', fn (Blueprint $table) => $table->boolean('hpp_snapshot_confirmed')->default(false));

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_order_items_cost_snapshot_immutable BEFORE UPDATE ON order_items
                FOR EACH ROW
                BEGIN
                    IF NOT (NEW.hpp_snapshot <=> OLD.hpp_snapshot)
                        OR NOT (NEW.hpp_snapshot_confirmed <=> OLD.hpp_snapshot_confirmed) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_items: historical cost snapshot is immutable';
                    END IF;
                END
                SQL);
        }
    }

    public function down(): void
    {
        // Guard runs BEFORE any destructive DDL (MySQL/MariaDB implicitly commit DDL).
        // A confirmed flag is the only record that a zero cost was asserted rather than
        // defaulted, so losing it silently turns "unknown cost" into "free item".
        $confirmed = DB::table('order_items')->where('hpp_snapshot_confirmed', true)->exists();
        if ($confirmed) {
            throw new RuntimeException('Cannot drop recorded cost confirmation.');
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_order_items_cost_snapshot_immutable');
        }

        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('hpp_snapshot_confirmed'));
    }
};
