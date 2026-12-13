<?php

declare(strict_types=1);

namespace Tests\Feature\Domain2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VerifyDatabaseTriggerTopologyTest extends TestCase
{
    use RefreshDatabase;

    protected bool $optOutFromDefaultTenant = true;

    // Trigger DDL implicitly commits and needs metadata locks on the order's FK parents.
    protected array $connectionsToTransact = [];

    public static function extraOrderTriggerBodies(): array
    {
        return [
            'conflicts with allowed print count increments' => ['SET NEW.print_count = 0'],
            'duplicates the legal company snapshot guard' => [<<<'SQL'
                BEGIN
                    IF NOT (NEW.company_id <=> OLD.company_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: legal company snapshot is immutable';
                    END IF;
                END
                SQL],
        ];
    }

    #[DataProvider('extraOrderTriggerBodies')]
    public function test_verify_database_rejects_additional_triggers_in_an_approved_group(string $body): void
    {
        DB::unprepared('CREATE TRIGGER trg_test_verification_extra_order_update BEFORE UPDATE ON orders FOR EACH ROW '.$body);

        try {
            $exitCode = Artisan::call('pos:verify-database');
            $output = Artisan::output();

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('DUPLICATE_TRIGGER', $output);
            $this->assertStringContainsString('trg_test_verification_extra_order_update', $output);
            $this->assertStringContainsString('FAILED: Found 1 discrepancies.', $output);
        } finally {
            DB::unprepared('DROP TRIGGER trg_test_verification_extra_order_update');
        }
    }

    public static function requiredGuards(): array
    {
        return [
            'order cost evidence' => ['trg_order_items_cost_snapshot_immutable'],
            'journal insertion period' => ['trg_journal_entries_before_insert'],
        ];
    }

    #[DataProvider('requiredGuards')]
    public function test_verify_database_detects_a_missing_guard(string $name): void
    {
        $definition = $this->showCreateTrigger($name);
        DB::unprepared('DROP TRIGGER '.$name);

        try {
            $exitCode = Artisan::call('pos:verify-database');
            $output = Artisan::output();
            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('MISSING_REQUIRED_TRIGGER', $output);
            $this->assertStringContainsString($name, $output);
        } finally {
            DB::unprepared($definition);
        }
    }

    public function test_verify_database_rejects_changed_logic_under_an_approved_trigger_name(): void
    {
        $name = 'trg_orders_handover_evidence_immutable';
        $definition = $this->showCreateTrigger($name);
        DB::unprepared('DROP TRIGGER '.$name);

        try {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON orders FOR EACH ROW SET NEW.print_count = 0');

            $exitCode = Artisan::call('pos:verify-database');
            $output = Artisan::output();
            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('TRIGGER_DEFINITION_MISMATCH', $output);
            $this->assertStringContainsString($name, $output);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$name);
            DB::unprepared($definition);
        }
    }

    public function test_verify_database_rejects_identical_bodies_under_two_approved_names(): void
    {
        $name = 'trg_orders_handover_evidence_immutable';
        $definition = $this->showCreateTrigger($name);
        $companyGuard = DB::scalar("SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_orders_legal_company_immutable'");
        DB::unprepared('DROP TRIGGER '.$name);

        try {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON orders FOR EACH ROW '.$companyGuard);

            $exitCode = Artisan::call('pos:verify-database');
            $output = Artisan::output();
            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('DUPLICATE_TRIGGER', $output);
            $this->assertStringContainsString('TRIGGER_DEFINITION_MISMATCH', $output);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$name);
            DB::unprepared($definition);
        }
    }

    public function test_verify_database_accepts_reordering_of_unchanged_read_only_guards(): void
    {
        $name = 'trg_orders_handover_evidence_immutable';
        $definition = $this->showCreateTrigger($name);
        $position = static fn (): int => (int) DB::scalar(
            'SELECT ACTION_ORDER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?',
            [$name],
        );
        $this->assertSame(3, $position());
        DB::unprepared('DROP TRIGGER '.$name);

        try {
            $reordered = str_replace('FOR EACH ROW', 'FOR EACH ROW PRECEDES trg_orders_before_update', $definition);
            DB::unprepared($reordered);

            $this->assertSame(1, $position());
            $exitCode = Artisan::call('pos:verify-database');
            $this->assertSame(0, $exitCode, Artisan::output());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$name);
            DB::unprepared($definition);
        }
    }

    private function showCreateTrigger(string $name): string
    {
        $trigger = (array) DB::selectOne('SHOW CREATE TRIGGER '.$name);

        return $trigger['SQL Original Statement'];
    }
}
