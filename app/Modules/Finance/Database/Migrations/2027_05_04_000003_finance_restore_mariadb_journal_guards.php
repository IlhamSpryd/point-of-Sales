<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            || ! str_contains(strtolower((string) DB::scalar('SELECT VERSION()')), 'mariadb')) {
            return;
        }

        $expected = [
            'trg_journal_entries_before_delete' => ['journal_entries', 'DELETE', '4ed1765611886ca03b4a62a35ea48c2d412be084e0a4f8c30408356d46e351ad'],
            'trg_journal_entries_before_insert' => ['journal_entries', 'INSERT', 'd56539452f87fbdc45686cd77e1046dde1c9569ed2d3a48969d9a07f0db8fc8c'],
            'trg_journal_entries_before_update' => ['journal_entries', 'UPDATE', 'a14741ff9b6ef467fb3f121d001f2f75d43c857f3ecb0cb71304adb81b66e538'],
            'trg_journal_lines_before_delete' => ['journal_lines', 'DELETE', '979256df55aed244922b36266ade18b530cc3c541048b877ed86019c310cc357'],
            'trg_journal_lines_before_update' => ['journal_lines', 'UPDATE', 'dc9ee4e3b8899696bb58c538aa9d261b74ecf02be8ed4e9771e2da6c1140ce10'],
        ];

        $installed = collect(DB::select(
            "SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS table_name, EVENT_MANIPULATION AS event_name,
                ACTION_TIMING AS timing, SHA2(ACTION_STATEMENT, 256) AS body_hash
                FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE IN ('journal_entries', 'journal_lines')",
        ))->keyBy('name');

        $missing = [];
        foreach ($expected as $name => [$table, $event, $hash]) {
            $trigger = $installed->get($name);
            if ($trigger !== null) {
                if ($trigger->table_name !== $table || $trigger->event_name !== $event
                    || $trigger->timing !== 'BEFORE' || $trigger->body_hash !== $hash) {
                    throw new RuntimeException("Unexpected definition for {$name}; review the installed journal guard.");
                }

                continue;
            }

            $body = file_get_contents(database_path("sql/migrations/2027_05_04/{$name}.sql"));
            if ($body === false || hash('sha256', trim($body)) !== $hash) {
                throw new RuntimeException("Missing or changed canonical definition for {$name}.");
            }
            $missing[] = "CREATE TRIGGER `{$name}` BEFORE {$event} ON `{$table}` FOR EACH ROW\n".trim($body);
        }

        foreach ($missing as $statement) {
            DB::unprepared($statement);
        }
    }

    public function down(): void
    {
        // Journal invariants must continue to hold after rollback, as on the prior MySQL-driver schema.
    }
};
