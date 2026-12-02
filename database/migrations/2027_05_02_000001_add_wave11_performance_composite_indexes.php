<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wave 11 WS1 — Composite & covering indexes eliminating million-row full table scans
 * and filesorts across orders, payments, order_returns, stock ledgers, journals, and loyalty.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver !== 'mysql' && $driver !== 'mariadb') {
            return;
        }

        $indexes = [
            // 1. orders (1.54M+ rows)
            ['orders', 'idx_orders_tenant_created_id', '`tenant_id`, `created_at`, `id`'],
            ['orders', 'idx_orders_tenant_store_created_id', '`tenant_id`, `store_id`, `created_at`, `id`'],
            ['orders', 'idx_orders_tenant_status_date_amt', '`tenant_id`, `order_status`, `order_date`, `subtotal_amount`, `discount_amount`, `order_amount`'],
            ['orders', 'idx_orders_tenant_status_created', '`tenant_id`, `order_status`, `created_at`'],

            // 2. payments (1.60M+ rows) — previously 0 indexes containing created_at
            ['payments', 'idx_payments_tenant_status_created', '`tenant_id`, `status`, `created_at`, `payment_method`, `amount`'],
            ['payments', 'idx_payments_tenant_store_status_created', '`tenant_id`, `store_id`, `status`, `created_at`, `payment_method`, `amount`'],
            ['payments', 'idx_payments_tenant_shift_method_status', '`tenant_id`, `shift_id`, `payment_method`, `status`, `amount`'],

            // 3. order_returns — supports sargable completed_at / created_at split in MetricRegistry
            ['order_returns', 'idx_order_returns_tenant_status_completed', '`tenant_id`, `status`, `completed_at`, `store_id`, `subtotal_returned`'],
            ['order_returns', 'idx_order_returns_tenant_status_created', '`tenant_id`, `status`, `created_at`, `store_id`, `subtotal_returned`'],

            // 4. ingredient_stock_movements (3.89M+ rows) & stock_movements (2.29M+ rows)
            ['ingredient_stock_movements', 'idx_ism_tenant_created_id', '`tenant_id`, `created_at`, `id`'],
            ['ingredient_stock_movements', 'idx_ism_tenant_type_created_ing', '`tenant_id`, `type`, `created_at`, `ingredient_id`'],
            ['stock_movements', 'idx_sm_tenant_created_id', '`tenant_id`, `created_at`, `id`'],
            ['stock_movements', 'idx_sm_tenant_store_created_id', '`tenant_id`, `store_id`, `created_at`, `id`'],

            // 5. journal_entries & loyalty_ledger
            ['journal_entries', 'idx_je_tenant_posting_id', '`tenant_id`, `posting_date`, `id`'],
            ['loyalty_ledger', 'idx_loyalty_tenant_created_id', '`tenant_id`, `created_at`, `id`'],
        ];

        foreach ($indexes as [$table, $indexName, $columnList]) {
            if (! Schema::hasTable($table) || $this->indexExists($table, $indexName)) {
                continue;
            }

            DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$columnList})");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver !== 'mysql' && $driver !== 'mariadb') {
            return;
        }

        $indexes = [
            ['orders', 'idx_orders_tenant_created_id'],
            ['orders', 'idx_orders_tenant_store_created_id'],
            ['orders', 'idx_orders_tenant_status_date_amt'],
            ['orders', 'idx_orders_tenant_status_created'],
            ['payments', 'idx_payments_tenant_status_created'],
            ['payments', 'idx_payments_tenant_store_status_created'],
            ['payments', 'idx_payments_tenant_shift_method_status'],
            ['order_returns', 'idx_order_returns_tenant_status_completed'],
            ['order_returns', 'idx_order_returns_tenant_status_created'],
            ['ingredient_stock_movements', 'idx_ism_tenant_created_id'],
            ['ingredient_stock_movements', 'idx_ism_tenant_type_created_ing'],
            ['stock_movements', 'idx_sm_tenant_created_id'],
            ['stock_movements', 'idx_sm_tenant_store_created_id'],
            ['journal_entries', 'idx_je_tenant_posting_id'],
            ['loyalty_ledger', 'idx_loyalty_tenant_created_id'],
        ];

        foreach ($indexes as [$table, $indexName]) {
            if (Schema::hasTable($table) && $this->indexExists($table, $indexName)) {
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
            }
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $database = DB::connection()->getDatabaseName();
        $row = DB::selectOne(
            'SELECT 1 FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ? LIMIT 1',
            [$database, $table, $indexName]
        );

        return $row !== null;
    }
};
