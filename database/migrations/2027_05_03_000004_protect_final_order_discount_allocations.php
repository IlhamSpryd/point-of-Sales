<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_order_items_discount_allocation_immutable BEFORE UPDATE ON order_items
            FOR EACH ROW
            BEGIN
                DECLARE v_editable BOOLEAN DEFAULT FALSE;

                IF NOT (NEW.allocated_order_discount_amount <=> OLD.allocated_order_discount_amount) THEN
                    SELECT (order_status <=> 'pending') AND control_transferred_at IS NULL AND business_date IS NULL
                        INTO v_editable
                    FROM orders
                    WHERE id = OLD.order_id AND tenant_id = OLD.tenant_id AND store_id <=> OLD.store_id
                    LOCK IN SHARE MODE;

                    IF NOT v_editable OR EXISTS (
                        SELECT 1 FROM payments
                        WHERE order_id = OLD.order_id AND tenant_id = OLD.tenant_id AND store_id <=> OLD.store_id
                            AND status IN ('pending', 'authorized', 'captured', 'settled', 'success')
                        LOCK IN SHARE MODE
                    ) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_items: order discount allocation is immutable';
                    END IF;
                END IF;
            END
            SQL);
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        // Guard runs BEFORE the DROP (MySQL/MariaDB implicitly commit DDL).
        // Without the trigger, allocated_order_discount_amount becomes editable for every
        // recognisable sale: paid/completed/voided orders, handed-over pending orders, and
        // orders with a live payment. Removing the guard in those states silently rewrites
        // historical discounts, so the rollback is refused until data is archived.
        // NOT (... <=> 'pending') mirrors the trigger's null-safe comparison exactly.
        $guard = DB::table('order_items as item')
            ->join('orders as o', fn ($join) => $join
                ->on('o.id', '=', 'item.order_id')
                ->on('o.tenant_id', '=', 'item.tenant_id'))
            ->where(fn ($query) => $query
                ->whereRaw("NOT (o.order_status <=> 'pending')")
                ->orWhereNotNull('o.control_transferred_at')
                ->orWhereNotNull('o.business_date')
                ->orWhereExists(fn ($payment) => $payment->selectRaw('1')->from('payments')
                    ->whereColumn('payments.order_id', 'o.id')
                    ->whereColumn('payments.tenant_id', 'o.tenant_id')
                    ->whereIn('payments.status', ['pending', 'authorized', 'captured', 'settled', 'success'])))
            ->exists();
        if ($guard) {
            throw new RuntimeException('Cannot remove the final order discount allocation guard while recognised sales carry allocated discounts.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS trg_order_items_discount_allocation_immutable');
    }
};
