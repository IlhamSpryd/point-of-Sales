<?php

declare(strict_types=1);

namespace Tests\Feature\Domain2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Rollback safety for the POS business-evidence migrations.
 *
 * Each `down()` must refuse BEFORE any destructive DDL, because MySQL/MariaDB
 * implicitly commit DDL: a refusal raised after the first DROP/DROP COLUMN would
 * leave the schema half-migrated and the evidence already lost.
 */
class BusinessEvidenceMigrationRollbackTest extends TestCase
{
    use RefreshDatabase;

    protected bool $optOutFromDefaultTenant = true;

    // Every down() under test refuses before any DDL, so the wrapping transaction is
    // safe and gives each test an isolated dataset. No implicit commit can occur here.

    private int $tenantId;

    private int $storeId;

    private int $orderId;

    private int $userId;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $this->tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Rollback Tenant '.uniqid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userId = DB::table('users')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Rollback User',
            'email' => $email = 'rollback-'.uniqid().'@verify.test',
            'email_normalized' => $email,
            'password' => bcrypt('password123'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->storeId = DB::table('stores')->insertGetId([
            'tenant_id' => $this->tenantId, 'name' => 'Rollback Store', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->orderId = DB::table('orders')->insertGetId([
            'tenant_id' => $this->tenantId, 'store_id' => $this->storeId, 'user_id' => $this->userId,
            'order_code' => 'ROLL-'.uniqid(), 'idempotency_key' => 'roll-'.uniqid(),
            'order_date' => '2026-12-01', 'order_status' => 'pending',
            'subtotal_amount' => 1000, 'discount_amount' => 100, 'tax_amount' => 0,
            'service_charge_amount' => 0, 'order_amount' => 900,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    public function test_migration_003_refuses_to_drop_handover_evidence_even_when_the_handover_flag_is_false(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update([
            'control_transferred_at' => '2026-12-01 17:03:00',
            'business_date' => '2026-12-01',
            'business_timezone' => 'Asia/Makassar',
            'business_cutoff' => '03:00',
        ]);

        $this->assertSame(false, DB::table('orders')->where('recognition_requires_handover', true)->exists());
        $this->assertSame(0, DB::table('order_returns')->whereNotNull('received_at')->count());

        $this->assertRollbackRefused('2027_05_03_000003_add_pos_business_date_evidence', 'sale date evidence');

        $this->assertEvidenceColumnsIntact(['business_date', 'control_transferred_at', 'business_timezone', 'business_cutoff'], 'orders');
        $this->assertDatabaseHas('orders', [
            'id' => $this->orderId,
            'business_date' => '2026-12-01',
            'business_timezone' => 'Asia/Makassar',
        ]);
        $this->assertSame(1, DB::table('migrations')->where('migration', '2027_05_03_000003_add_pos_business_date_evidence')->count());
    }

    public function test_migration_003_refuses_to_drop_a_receipt_snapshot_without_a_received_at_value(): void
    {
        $this->createItem(['hpp_snapshot' => 0, 'hpp_snapshot_confirmed' => 0]);

        $returnOrder = $this->createOrder('paid');
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('order_returns')->insert([
            'tenant_id' => $this->tenantId, 'store_id' => $this->storeId, 'order_id' => $returnOrder,
            'shift_id' => 0, 'device_id' => 0,
            'return_number' => 'R-'.uniqid(), 'idempotency_key' => 'ret-'.uniqid(),
            'reason' => 'rollback guard test',
            'requested_by_user_id' => $this->userId,
            'approved_by_user_id' => $this->userId,
            'status' => 'completed', 'return_type' => 'partial',
            'subtotal_returned' => 100, 'discount_reversed' => 0,
            'tax_returned' => 0, 'service_charge_returned' => 0, 'total_refundable_amount' => 100,
            'received_business_date' => '2026-12-02', 'received_timezone' => 'Asia/Jakarta',
            'received_cutoff' => '05:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->assertSame(0, DB::table('order_returns')->whereNotNull('received_at')->count());

        $this->assertRollbackRefused('2027_05_03_000003_add_pos_business_date_evidence', 'return date evidence');
        $this->assertEvidenceColumnsIntact(['received_business_date', 'received_timezone', 'received_cutoff'], 'order_returns');
    }

    public function test_migration_002_refuses_to_drop_a_confirmed_zero_cost_after_the_cost_trigger_is_installed(): void
    {
        $itemId = $this->createItem(['hpp_snapshot' => 0, 'hpp_snapshot_confirmed' => 1]);

        $this->assertSame(true, DB::table('order_items')->where('hpp_snapshot_confirmed', true)->exists());

        $this->assertRollbackRefused('2027_05_03_000002_distinguish_confirmed_zero_order_cost', 'cost confirmation');

        $this->assertEvidenceColumnsIntact(['hpp_snapshot_confirmed'], 'order_items');
        $this->assertSame(1, DB::table('order_items')->where('id', $itemId)->where('hpp_snapshot_confirmed', true)->count());
        $this->assertSame(1, DB::table('migrations')->where('migration', '2027_05_03_000002_distinguish_confirmed_zero_order_cost')->count());
    }

    public function test_migration_001_refuses_rollback_before_removing_the_legal_company_constraint(): void
    {
        $companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $this->tenantId, 'company_code' => 'ROLL-COMPANY', 'company_name' => 'Rollback Fixture',
        ]);
        $orderId = $this->createOrder('paid', (int) $companyId);
        $before = $this->schemaFingerprint();

        $this->assertRollbackRefused('2027_05_03_000001_add_legal_company_snapshot_to_orders', 'legal company snapshots');

        $this->assertSame($before, $this->schemaFingerprint());
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'company_id' => $companyId]);
        $this->assertTriggerPresent('trg_orders_legal_company_immutable');
        $this->assertTrue(DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())->where('CONSTRAINT_NAME', 'fk_orders_legal_company')->exists());
    }

    public function test_migration_004_refuses_to_remove_the_guard_for_a_recognised_sale(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update(['order_status' => 'paid']);
        $this->createItem(['allocated_order_discount_amount' => 100]);

        $this->assertRollbackRefused('2027_05_03_000004_protect_final_order_discount_allocations', 'discount allocation guard');

        $this->assertTriggerPresent('trg_order_items_discount_allocation_immutable');
        $this->assertSame(1, DB::table('migrations')->where('migration', '2027_05_03_000004_protect_final_order_discount_allocations')->count());
    }

    public function test_migration_004_refuses_to_remove_the_guard_for_a_handed_over_pending_order(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update([
            'control_transferred_at' => '2026-12-01 17:00:00',
            'business_date' => '2026-12-01',
        ]);
        $this->createItem(['allocated_order_discount_amount' => 100]);

        $this->assertRollbackRefused('2027_05_03_000004_protect_final_order_discount_allocations', 'discount allocation guard');
        $this->assertTriggerPresent('trg_order_items_discount_allocation_immutable');
    }

    public function test_refused_migration_rolls_do_not_leave_a_half_changed_schema(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update([
            'control_transferred_at' => '2026-12-01 17:03:00',
            'business_date' => '2026-12-01',
        ]);
        $this->createItem(['hpp_snapshot_confirmed' => 1]);

        $before = $this->schemaFingerprint();

        $this->assertRollbackRefused('2027_05_03_000004_protect_final_order_discount_allocations', 'discount allocation guard');
        $this->assertRollbackRefused('2027_05_03_000003_add_pos_business_date_evidence', 'sale date evidence');
        $this->assertRollbackRefused('2027_05_03_000002_distinguish_confirmed_zero_order_cost', 'cost confirmation');

        $this->assertSame($before, $this->schemaFingerprint(), 'Refused rollbacks must not alter the schema or its triggers.');
    }

    private function assertRollbackRefused(string $migrationName, string $expectedMessage): void
    {
        $path = base_path('database/migrations/'.$migrationName.'.php');
        $this->assertFileExists($path);

        $migration = require $path;

        try {
            $migration->down();
            $this->fail("{$migrationName}::down() must refuse instead of discarding business evidence.");
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsStringIgnoringCase($expectedMessage, $exception->getMessage());
        }
    }

    /** @param list<string> $columns */
    private function assertEvidenceColumnsIntact(array $columns, string $table): void
    {
        foreach ($columns as $column) {
            $this->assertTrue(
                DB::getSchemaBuilder()->hasColumn($table, $column),
                "{$table}.{$column} must survive a refused rollback.",
            );
        }
    }

    private function assertTriggerPresent(string $name): void
    {
        $this->assertSame(1, (int) DB::scalar(
            'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?',
            [$name],
        ));
    }

    /** @return array<string, string> */
    private function schemaFingerprint(): array
    {
        $columns = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->whereIn('TABLE_NAME', ['orders', 'order_items', 'order_returns'])
            ->orderBy('TABLE_NAME')->orderBy('COLUMN_NAME')
            ->get(['TABLE_NAME', 'COLUMN_NAME', 'COLUMN_TYPE'])
            ->mapWithKeys(fn ($row) => ["{$row->TABLE_NAME}.{$row->COLUMN_NAME}" => (string) $row->COLUMN_TYPE])->all();

        $triggers = DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->orderBy('TRIGGER_NAME')->pluck('TRIGGER_NAME', 'TRIGGER_NAME')->all();

        $applied = DB::table('migrations')->orderBy('migration')->pluck('migration', 'migration')->all();

        return ['columns' => $columns, 'triggers' => $triggers, 'applied' => $applied];
    }

    private function createOrder(string $status, ?int $companyId = null): int
    {
        return DB::table('orders')->insertGetId([
            'tenant_id' => $this->tenantId, 'store_id' => $this->storeId, 'user_id' => $this->userId,
            'company_id' => $companyId,
            'order_code' => 'ROLL-'.uniqid(), 'idempotency_key' => 'roll-'.uniqid(),
            'order_date' => '2026-12-02', 'order_status' => $status,
            'subtotal_amount' => 1000, 'discount_amount' => 0, 'tax_amount' => 0,
            'service_charge_amount' => 0, 'order_amount' => 1000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function createItem(array $overrides = []): int
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $id = DB::table('order_items')->insertGetId($overrides + [
            'tenant_id' => $this->tenantId, 'store_id' => $this->storeId, 'order_id' => $this->orderId,
            'product_id' => 1, 'qty' => 1, 'order_price' => 1000, 'order_subtotal' => 1000,
            'net_line_total' => 900, 'item_discount_amount' => 0,
            'allocated_order_discount_amount' => 0, 'hpp_snapshot' => 0, 'hpp_snapshot_confirmed' => 0,
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        return (int) $id;
    }
}
