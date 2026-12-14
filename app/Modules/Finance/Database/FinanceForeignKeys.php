<?php

declare(strict_types=1);

namespace App\Modules\Finance\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class FinanceForeignKeys
{
    private const REQUIRED_KEYS = [
        'accounting_periods' => [
            'fk_acc_periods_tenant' => ['tenant_id', 'tenants'],
        ],
        'account_period_balances' => [
            'fk_apb_account' => ['account_id', 'chart_of_accounts'],
            'fk_apb_period' => ['accounting_period_id', 'accounting_periods'],
            'fk_apb_store' => ['store_id', 'stores'],
            'fk_apb_tenant' => ['tenant_id', 'tenants'],
        ],
        'chart_of_accounts' => [
            'fk_coa_parent' => ['parent_id', 'chart_of_accounts'],
            'fk_coa_tenant' => ['tenant_id', 'tenants'],
        ],
        'financial_event_outboxes' => [
            'fk_feo_store' => ['store_id', 'stores'],
            'fk_feo_tenant' => ['tenant_id', 'tenants'],
        ],
        'journal_entries' => [
            'fk_je_period' => ['accounting_period_id', 'accounting_periods'],
            'fk_je_reversal_of' => ['reversal_of_journal_id', 'journal_entries'],
            'fk_je_reversed_by' => ['reversed_by_journal_id', 'journal_entries'],
            'fk_je_rule_ver' => ['posting_rule_version_id', 'posting_rule_versions'],
            'fk_je_store' => ['store_id', 'stores'],
            'fk_je_tenant' => ['tenant_id', 'tenants'],
        ],
        'journal_lines' => [
            'fk_jl_account' => ['account_id', 'chart_of_accounts'],
            'fk_jl_customer' => ['customer_id', 'customers'],
            'fk_jl_entry' => ['journal_entry_id', 'journal_entries'],
            'fk_jl_store' => ['store_id', 'stores'],
            'fk_jl_supplier' => ['supplier_id', 'suppliers'],
            'fk_jl_tenant' => ['tenant_id', 'tenants'],
        ],
        'period_closing_checklists' => [
            'fk_pcc_period' => ['accounting_period_id', 'accounting_periods'],
            'fk_pcc_tenant' => ['tenant_id', 'tenants'],
        ],
        'period_closing_logs' => [
            'fk_pcl_period' => ['accounting_period_id', 'accounting_periods'],
            'fk_pcl_tenant' => ['tenant_id', 'tenants'],
        ],
        'posting_rules' => [
            'fk_posting_rules_tenant' => ['tenant_id', 'tenants'],
        ],
        'posting_rule_lines' => [
            'fk_prl_account' => ['account_id', 'chart_of_accounts'],
            'fk_prl_tenant' => ['tenant_id', 'tenants'],
            'fk_prl_version' => ['posting_rule_version_id', 'posting_rule_versions'],
        ],
        'posting_rule_versions' => [
            'fk_prv_rule' => ['posting_rule_id', 'posting_rules'],
            'fk_prv_tenant' => ['tenant_id', 'tenants'],
        ],
    ];

    /** @return array{missing: array<string, array<string, array{list<string>, string, list<string>}>>, mismatched: list<string>} */
    public static function inspect(): array
    {
        $schema = DB::connection()->getDatabaseName();
        $installed = DB::table('information_schema.KEY_COLUMN_USAGE as k')
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', function ($join): void {
                $join->on('r.CONSTRAINT_SCHEMA', 'k.CONSTRAINT_SCHEMA')
                    ->on('r.TABLE_NAME', 'k.TABLE_NAME')
                    ->on('r.CONSTRAINT_NAME', 'k.CONSTRAINT_NAME');
            })
            ->where('k.TABLE_SCHEMA', $schema)
            ->whereIn('k.TABLE_NAME', array_keys(self::REQUIRED_KEYS))
            ->orderBy('k.ORDINAL_POSITION')
            ->get(['k.TABLE_NAME', 'k.CONSTRAINT_NAME', 'k.COLUMN_NAME', 'k.REFERENCED_TABLE_SCHEMA', 'k.REFERENCED_TABLE_NAME', 'k.REFERENCED_COLUMN_NAME', 'r.DELETE_RULE', 'r.UPDATE_RULE'])
            ->groupBy(fn (object $row): string => "{$row->TABLE_NAME}.{$row->CONSTRAINT_NAME}");

        $missing = [];
        $mismatched = [];
        foreach (self::REQUIRED_KEYS as $table => $keys) {
            foreach ($keys as $name => [$column, $parent]) {
                $columns = $parent === 'tenants' ? ['tenant_id'] : ['tenant_id', $column];
                $references = $parent === 'tenants' ? ['id'] : ['tenant_id', 'id'];
                $rows = $installed->get("{$table}.{$name}");
                if ($rows === null) {
                    $missing[$table][$name] = [$columns, $parent, $references];

                    continue;
                }

                if ($rows->pluck('COLUMN_NAME')->all() !== $columns
                    || $rows->pluck('REFERENCED_COLUMN_NAME')->all() !== $references
                    || $rows->pluck('REFERENCED_TABLE_SCHEMA')->unique()->values()->all() !== [$schema]
                    || $rows->pluck('REFERENCED_TABLE_NAME')->unique()->values()->all() !== [$parent]
                    || ! in_array($rows->first()->DELETE_RULE, ['RESTRICT', 'NO ACTION'], true)
                    || ! in_array($rows->first()->UPDATE_RULE, ['RESTRICT', 'NO ACTION'], true)) {
                    $mismatched[] = "{$table}.{$name}";
                }
            }
        }

        return ['missing' => $missing, 'mismatched' => $mismatched];
    }

    public static function restoreMissing(): void
    {
        ['missing' => $missing, 'mismatched' => $mismatched] = self::inspect();
        if ($mismatched !== []) {
            throw new RuntimeException('Unexpected Finance foreign key definitions: '.implode(', ', $mismatched));
        }

        // Check existing rows before the first non-transactional DDL statement.
        foreach ($missing as $table => $keys) {
            foreach ($keys as $name => [$columns, $parent, $references]) {
                $orphans = DB::table("{$table} as child")->leftJoin("{$parent} as parent", function ($join) use ($columns, $references): void {
                    foreach ($columns as $index => $column) {
                        $join->on("child.{$column}", "parent.{$references[$index]}");
                    }
                })->whereNull('parent.id');
                foreach ($columns as $column) {
                    $orphans->whereNotNull("child.{$column}");
                }
                if ($orphans->exists()) {
                    throw new RuntimeException("Cannot restore {$table}.{$name}: existing rows do not match the referenced tenant or record.");
                }
            }
        }

        foreach ($missing as $table => $keys) {
            Schema::table($table, function (Blueprint $blueprint) use ($keys): void {
                foreach ($keys as $name => [$columns, $parent, $references]) {
                    $blueprint->foreign($columns, $name)->references($references)->on($parent)->restrictOnDelete();
                }
            });
        }
    }
}
