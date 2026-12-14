<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Modules\Finance\Database\FinanceForeignKeys;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantSchemaInvariantTest extends TestCase
{
    protected bool $optOutFromDefaultTenant = true;

    public function test_mysql_family_drivers_install_the_same_composite_foreign_key_count(): void
    {
        $driver = DB::connection()->getDriverName();
        $this->assertContains($driver, ['mysql', 'mariadb']);

        $keys = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->whereColumn('REFERENCED_TABLE_SCHEMA', 'TABLE_SCHEMA')
            ->select('TABLE_NAME', 'CONSTRAINT_NAME')
            ->groupBy('TABLE_NAME', 'CONSTRAINT_NAME')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $this->assertCount(556, $keys, "Composite foreign key parity is broken on the {$driver} driver.");
        $this->assertSame(['missing' => [], 'mismatched' => []], FinanceForeignKeys::inspect());
    }

    public function test_tenant_owned_tables_enforce_non_null_indexed_and_composite_tenant_keys(): void
    {
        $database = DB::connection()->getDatabaseName();
        $tenantColumns = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', $database)->where('COLUMN_NAME', 'tenant_id')
            ->pluck('IS_NULLABLE', 'TABLE_NAME');
        $indexed = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $database)->where('COLUMN_NAME', 'tenant_id')->where('SEQ_IN_INDEX', 1)
            ->distinct()->pluck('TABLE_NAME')->flip();
        $foreignKeys = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', $database)->where('REFERENCED_TABLE_SCHEMA', $database)
            ->get(['TABLE_NAME', 'CONSTRAINT_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME', 'ORDINAL_POSITION'])
            ->groupBy(['TABLE_NAME', 'CONSTRAINT_NAME']);

        $this->assertGreaterThan(100, $tenantColumns->count(), 'The fixture schema must be migrated before inspecting tenant keys.');
        // System workflows can exist before a tenant does. Keep their indexes and FK checks.
        $globalWorkflows = ['email_outbox', 'provisioning_steps'];
        $violations = [];
        foreach ($tenantColumns as $table => $nullable) {
            if ($nullable !== 'NO' && ! in_array($table, $globalWorkflows, true)) {
                $violations[] = "{$table}: tenant_id is nullable";
            }
            if (! $indexed->has($table)) {
                $violations[] = "{$table}: no index starts with tenant_id";
            }
            foreach ($foreignKeys->get($table, collect()) as $name => $columns) {
                $parent = $columns->first()->REFERENCED_TABLE_NAME;
                if ($tenantColumns->has($parent) && ($columns->count() < 2 || ! $columns->contains(
                    fn (object $column): bool => (int) $column->ORDINAL_POSITION === 1
                        && $column->COLUMN_NAME === 'tenant_id' && $column->REFERENCED_COLUMN_NAME === 'tenant_id',
                ))) {
                    $violations[] = "{$table}.{$name}: unscoped reference to {$parent}";
                }
            }
        }

        self::assertSame([], $violations);
    }
}
