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
            $table->boolean('recognition_requires_handover')->default(false);
            $table->date('business_date')->nullable();
            $table->timestamp('control_transferred_at')->nullable();
            $table->string('business_timezone', 64)->nullable();
            $table->string('business_cutoff', 5)->nullable();
            $table->index(['tenant_id', 'store_id', 'business_date'], 'idx_orders_branch_business_date');
        });
        Schema::table('order_returns', function (Blueprint $table): void {
            $table->timestamp('received_at')->nullable();
            $table->date('received_business_date')->nullable();
            $table->string('received_timezone', 64)->nullable();
            $table->string('received_cutoff', 5)->nullable();
            $table->index(['tenant_id', 'store_id', 'received_business_date'], 'idx_returns_branch_business_date');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_orders_handover_evidence_immutable BEFORE UPDATE ON orders
                FOR EACH ROW
                BEGIN
                    IF NOT (NEW.recognition_requires_handover <=> OLD.recognition_requires_handover)
                        OR (OLD.control_transferred_at IS NOT NULL AND (
                            NOT (NEW.control_transferred_at <=> OLD.control_transferred_at)
                            OR NOT (NEW.business_date <=> OLD.business_date)
                            OR NOT (NEW.business_timezone <=> OLD.business_timezone)
                            OR NOT (NEW.business_cutoff <=> OLD.business_cutoff)
                        )) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: recorded handover evidence is immutable';
                    END IF;
                END
                SQL);
        }
    }

    public function down(): void
    {
        // Guard runs BEFORE any destructive DDL. MySQL/MariaDB implicitly commit DDL,
        // so a refusal after the first DROP could leave the schema half-migrated.
        // Every column this migration creates is business evidence: handover snapshot
        // (business_date/control_transferred_at) is written without flipping
        // recognition_requires_handover, and received_* is written on every completed return.
        $handover = DB::table('orders')
            ->where(fn ($query) => $query->where('recognition_requires_handover', true)
                ->orWhereNotNull('business_date')
                ->orWhereNotNull('control_transferred_at')
                ->orWhereNotNull('business_timezone')
                ->orWhereNotNull('business_cutoff'))
            ->exists();
        if ($handover) {
            throw new RuntimeException('Cannot discard recorded sale date evidence: orders already carry handover or business-date snapshots.');
        }

        $returns = DB::table('order_returns')
            ->where(fn ($query) => $query->whereNotNull('received_at')
                ->orWhereNotNull('received_business_date')
                ->orWhereNotNull('received_timezone')
                ->orWhereNotNull('received_cutoff'))
            ->exists();
        if ($returns) {
            throw new RuntimeException('Cannot discard recorded return date evidence: returns already carry receipt snapshots.');
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_orders_handover_evidence_immutable');
        }
        Schema::table('order_returns', function (Blueprint $table): void {
            $table->dropIndex('idx_returns_branch_business_date');
            $table->dropColumn(['received_at', 'received_business_date', 'received_timezone', 'received_cutoff']);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('idx_orders_branch_business_date');
            $table->dropColumn(['recognition_requires_handover', 'business_date', 'control_transferred_at', 'business_timezone', 'business_cutoff']);
        });
    }
};
