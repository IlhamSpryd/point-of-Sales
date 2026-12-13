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

        $specifications = [
            'orders' => [
                'trg_orders_before_update',
                '01fc6841bf9a8101f167b8c14ea9b3b69717787e47754e896b38f20a55f0ea2f',
                '9439b1918ffd7a3b78527e6bfcc9b0459a704774685ba8978dc1261c7faf78dc',
            ],
            'order_items' => [
                'trg_order_items_before_update',
                '3de5ca8f4e626af63984c20b1063d5b6cdeb565bc05b94fca7541669c8b00288',
                '9c3892b812debab875b0b3baccbc397102af4e118c44d508f2ab8d2c8ec8ebd3',
            ],
        ];

        $replacements = [];
        foreach ($specifications as $table => [$name, $legacyHash, $canonicalHash]) {
            $triggers = DB::select(
                "SELECT TRIGGER_NAME AS name, SHA2(ACTION_STATEMENT, 256) AS body_hash
                    FROM information_schema.TRIGGERS
                    WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ?
                        AND ACTION_TIMING = 'BEFORE' AND EVENT_MANIPULATION = 'UPDATE'
                    ORDER BY ACTION_ORDER",
                [$table],
            );
            $position = array_search($name, array_column($triggers, 'name'), true);
            $hash = $position === false ? null : $triggers[$position]->body_hash;

            if ($hash === $canonicalHash) {
                continue;
            }
            if ($hash !== $legacyHash) {
                throw new RuntimeException("Unexpected definition for {$name}; review before repairing trigger topology.");
            }

            $body = file_get_contents(database_path("sql/migrations/2027_05_04/{$name}.sql"));
            if ($body === false || hash('sha256', trim($body)) !== $canonicalHash) {
                throw new RuntimeException("Missing or changed canonical definition for {$name}.");
            }

            $successor = $triggers[$position + 1]->name ?? null;
            $ordering = $successor === null ? '' : ' PRECEDES `'.str_replace('`', '``', $successor).'`';
            $replacements[] = "CREATE OR REPLACE TRIGGER `{$name}` BEFORE UPDATE ON `{$table}` FOR EACH ROW{$ordering}\n".trim($body);
        }

        // Each replacement is separate DDL. Preflight both before touching either; retries skip completed guards.
        foreach ($replacements as $statement) {
            DB::unprepared($statement);
        }
    }

    public function down(): void
    {
        // The canonical guards also belong to the prior schema. Rollback must not reintroduce drift.
    }
};
