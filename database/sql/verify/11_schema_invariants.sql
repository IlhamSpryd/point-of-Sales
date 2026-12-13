-- 11_schema_invariants.sql
-- Detect structural database anomalies, duplicate triggers, non-tenant-scoped unique keys, and non-composite FKs

SELECT 'FAIL' AS result, anomaly_type, table_name, details
FROM (
    -- Fingerprints are SHA-256 of ACTION_STATEMENT as stored by the supported engines.
    -- Update this contract together with any migration that changes a reviewed guard.
    WITH required_triggers AS (
        SELECT 'orders' AS table_name, 'DELETE' AS trigger_event, 'trg_orders_before_delete' AS trigger_name,
            'b5c4f0e73d37696b96d55ba9c805dd9bdeb8e83a0448c220b24a844b7a155d0d' AS body_hash
        UNION ALL SELECT 'orders', 'UPDATE', 'trg_orders_before_update',
            '9439b1918ffd7a3b78527e6bfcc9b0459a704774685ba8978dc1261c7faf78dc'
        UNION ALL SELECT 'orders', 'UPDATE', 'trg_orders_legal_company_immutable',
            '2915f0e1a18abfaf87c1f4dbb96adbd683f2b7075de59d057d30e2c91021f321'
        UNION ALL SELECT 'orders', 'UPDATE', 'trg_orders_handover_evidence_immutable',
            '55a9455aaed086c37140760daf21283e63daf1477e504754a180f0fbebfa4204'
        UNION ALL SELECT 'order_items', 'DELETE', 'trg_order_items_before_delete',
            '915ba2938437db9b80504bf6369204cfe2484b8d3d658630dbf9076facd30e50'
        UNION ALL SELECT 'order_items', 'UPDATE', 'trg_order_items_before_update',
            '9c3892b812debab875b0b3baccbc397102af4e118c44d508f2ab8d2c8ec8ebd3'
        UNION ALL SELECT 'order_items', 'UPDATE', 'trg_order_items_cost_snapshot_immutable',
            '8544570ea200f24e28383d77744ac484640d83c4d31530244a1584ab3eec7239'
        UNION ALL SELECT 'order_items', 'UPDATE', 'trg_order_items_discount_allocation_immutable',
            'a5c3e6b80464cf1c6ba422c5a43e3c98c22a1e7cd6f053afaeeeaeb33c9ac496'
        UNION ALL SELECT 'journal_entries', 'DELETE', 'trg_journal_entries_before_delete',
            '4ed1765611886ca03b4a62a35ea48c2d412be084e0a4f8c30408356d46e351ad'
        UNION ALL SELECT 'journal_entries', 'INSERT', 'trg_journal_entries_before_insert',
            'd56539452f87fbdc45686cd77e1046dde1c9569ed2d3a48969d9a07f0db8fc8c'
        UNION ALL SELECT 'journal_entries', 'UPDATE', 'trg_journal_entries_before_update',
            'a14741ff9b6ef467fb3f121d001f2f75d43c857f3ecb0cb71304adb81b66e538'
        UNION ALL SELECT 'journal_lines', 'DELETE', 'trg_journal_lines_before_delete',
            '979256df55aed244922b36266ade18b530cc3c541048b877ed86019c310cc357'
        UNION ALL SELECT 'journal_lines', 'UPDATE', 'trg_journal_lines_before_update',
            'dc9ee4e3b8899696bb58c538aa9d261b74ecf02be8ed4e9771e2da6c1140ce10'
    ),
    installed_triggers AS (
        SELECT EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, TRIGGER_NAME, ACTION_ORDER,
            SHA2(ACTION_STATEMENT, 256) AS body_hash
        FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE()
    )

    -- 1. An added trigger or a copied body in any shared trigger group is suspicious.
    -- Required guards reject writes without changing NEW; their ordering is diagnostic.
    SELECT
        'DUPLICATE_TRIGGER' AS anomaly_type,
        EVENT_OBJECT_TABLE AS table_name,
        CONCAT(ACTION_TIMING, ' ', EVENT_MANIPULATION, ': ', GROUP_CONCAT(installed.TRIGGER_NAME ORDER BY ACTION_ORDER SEPARATOR ', ')) AS details
    FROM installed_triggers installed
    LEFT JOIN required_triggers required
        ON installed.EVENT_OBJECT_TABLE = required.table_name
        AND installed.ACTION_TIMING = 'BEFORE'
        AND installed.EVENT_MANIPULATION = required.trigger_event
        AND CAST(installed.TRIGGER_NAME AS BINARY) = required.trigger_name
    GROUP BY EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION
    HAVING COUNT(*) > 1 AND (
        COUNT(required.trigger_name) <> COUNT(*)
        OR COUNT(DISTINCT installed.body_hash) <> COUNT(*)
    )

    UNION ALL

    SELECT
        CASE WHEN installed.TRIGGER_NAME IS NULL THEN 'MISSING_REQUIRED_TRIGGER' ELSE 'TRIGGER_DEFINITION_MISMATCH' END AS anomaly_type,
        required.table_name,
        CONCAT(required.trigger_name, ' (expected BEFORE ', required.trigger_event, ')') AS details
    FROM required_triggers required
    LEFT JOIN installed_triggers installed ON CAST(installed.TRIGGER_NAME AS BINARY) = required.trigger_name
    WHERE installed.TRIGGER_NAME IS NULL
        OR installed.EVENT_OBJECT_TABLE <> required.table_name
        OR installed.ACTION_TIMING <> 'BEFORE'
        OR installed.EVENT_MANIPULATION <> required.trigger_event
        OR NOT (installed.body_hash <=> required.body_hash)

    UNION ALL

    -- 2. Deteksi index shifts_one_open_per_user_unique yang belum di-scope per tenant & store
    SELECT
        'UNSCOPED_SHIFT_UNIQUE' AS anomaly_type,
        'shifts' AS table_name,
        CONCAT('Kolom index shifts_one_open_per_user_unique: ', GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ', ')) AS details
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'shifts'
      AND INDEX_NAME = 'shifts_one_open_per_user_unique'
    GROUP BY TABLE_NAME, INDEX_NAME
    HAVING COUNT(*) < 3 OR MAX(CASE WHEN COLUMN_NAME = 'tenant_id' THEN 1 ELSE 0 END) = 0 OR MAX(CASE WHEN COLUMN_NAME = 'store_id' THEN 1 ELSE 0 END) = 0

    UNION ALL

    -- 3. Deteksi hilangnya composite FK discounts -> stores
    SELECT
        'MISSING_DISCOUNT_STORE_COMPOSITE_FK' AS anomaly_type,
        'discounts' AS table_name,
        'Constraint fk_discounts_tenant_store tidak ditemukan pada tabel discounts' AS details
    FROM DUAL
    WHERE NOT EXISTS (
        SELECT 1
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'discounts'
          AND CONSTRAINT_NAME = 'fk_discounts_tenant_store'
    )

    UNION ALL

    -- 4. Deteksi idempotency key yang masih global (hanya 1 kolom, belum (tenant_id, idempotency_key))
    SELECT
        'UNSCOPED_IDEMPOTENCY_KEY' AS anomaly_type,
        TABLE_NAME AS table_name,
        CONCAT('Index ', INDEX_NAME, ' hanya memiliki ', COUNT(*), ' kolom (diharapkan >= 2 dengan tenant_id)') AS details
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN ('payments', 'stock_movements', 'ingredient_stock_movements', 'cash_drawer_movements')
      AND INDEX_NAME LIKE '%idempotency_key_unique%'
    GROUP BY TABLE_NAME, INDEX_NAME
    HAVING COUNT(*) < 2 OR MAX(CASE WHEN COLUMN_NAME = 'tenant_id' THEN 1 ELSE 0 END) = 0

    UNION ALL

    -- 5. Deteksi missing composite 3-column FK orders -> (order_items, payments, stock_movements)
    SELECT
        'MISSING_ORDER_3COL_FK' AS anomaly_type,
        tbl.required_table AS table_name,
        CONCAT('Foreign key 3-kolom ', tbl.required_fk, ' tidak ditemukan') AS details
    FROM (
        SELECT 'order_items' AS required_table, 'order_items_tenant_store_order_composite_fk' AS required_fk
        UNION ALL
        SELECT 'payments', 'payments_tenant_store_order_composite_fk'
        UNION ALL
        SELECT 'stock_movements', 'stock_movements_tenant_store_order_composite_fk'
    ) tbl
    WHERE NOT EXISTS (
        SELECT 1
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = tbl.required_table
          AND CONSTRAINT_NAME = tbl.required_fk
    )
) anomalies;
