<?php

return [
    'tax_rate' => 0.11,
    'rounding_behavior' => 'ROUND_NEAREST',
    'rounding_value' => 100,
    'active_payment_methods' => [
        'cash' => env('POS_PAYMENT_CASH', true),
        'qris' => env('POS_PAYMENT_QRIS', true),
        'ewallet' => env('POS_PAYMENT_EWALLET', true),
    ],
    'self_order_system_email' => env('POS_SELF_ORDER_SYSTEM_EMAIL', 'selforder@system.local'),
    'channel_order_system_email' => env('POS_CHANNEL_ORDER_SYSTEM_EMAIL', 'channel@system.local'),
    'system_users' => [
        'self_order_email' => env('POS_SELF_ORDER_SYSTEM_EMAIL', 'selforder@system.local'),
        'channel_order_email' => env('POS_CHANNEL_ORDER_SYSTEM_EMAIL', 'channel@system.local'),
    ],
    'receipt_width_mm' => env('POS_RECEIPT_WIDTH_MM', 58),
    'printer_name' => env('POS_PRINTER_NAME', 'EPSON_TM_T82'),
    'auto_open_drawer' => env('POS_AUTO_OPEN_DRAWER', false),
    'qz_cert_path' => env('QZ_CERT_PATH', storage_path('app/private/qz/digital-certificate.txt')),
    'qz_private_key_path' => env('QZ_PRIVATE_KEY_PATH', storage_path('app/private/qz/private-key.pem')),

    // PATCH FOR F-11: estimasi menit per item untuk ETA pelanggan self-order.
    'eta_per_item' => env('POS_ETA_PER_ITEM', 3),
    // KDS SLA Configuration
    'kds_sla_warning_minutes' => env('KDS_SLA_WARNING_MINUTES', 10),
    'kds_sla_critical_minutes' => env('KDS_SLA_CRITICAL_MINUTES', 15),

    // Phase 14: Shadow balances authority flag
    'stock_balances_authoritative' => env('POS_STOCK_BALANCES_AUTHORITATIVE', true),

    // Sprint 2: Owner self-registration flag (defaults to true for public SaaS onboarding)
    'allow_web_registration' => env('POS_ALLOW_WEB_REGISTRATION', true),

    // Explicit test-DB opt-in guard for Tier1DemoSeeder safety check
    'allow_tier1_demo_test_db' => env('TIER1_SEEDER_ALLOW_TEST_DB', false),

    /*
    |------------------------------------------------------------------
    | Domain 1 — Tenant provisioning
    |------------------------------------------------------------------
    */
    'provisioning' => [
        // Magic link onboarding Owner: masa berlaku token (jam).
        'onboarding_token_ttl_hours' => env('POS_ONBOARDING_TOKEN_TTL_HOURS', 48),
        // Batas retry pengiriman email outbox sebelum ditandai failed.
        'outbox_max_attempts' => env('POS_OUTBOX_MAX_ATTEMPTS', 5),
        // Umur klaim outbox (menit). Setelah lewat, baris 'processing' yang
        // worker-nya mati boleh diklaim ulang worker lain.
        'outbox_lease_minutes' => env('POS_OUTBOX_LEASE_MINUTES', 10),
        // Umur klaim ledger provisioning (menit). Sama seperti di atas, tetapi
        // untuk baris provisioning_requests('processing') yang ditinggalkan
        // worker yang mati di tengah transaksi.
        'ledger_lease_minutes' => env('POS_PROVISIONING_LEDGER_LEASE_MINUTES', 10),
    ],
    // Prefix identifier staf (format: <prefix>-<tenant_id>-<nomor>).
    'employee_id_prefix' => env('POS_EMPLOYEE_ID_PREFIX', 'YVL-EMP'),

    // Canonical POS keyboard shortcut definitions (single source of truth for UI legends & handlers).
    'shortcuts' => [
        ['key' => 'F2', 'label' => 'Search Products', 'short' => 'Search'],
        ['key' => 'F4', 'label' => 'Process Payment', 'short' => 'Pay'],
        ['key' => 'Alt+Enter', 'label' => 'Exact Cash', 'short' => 'Exact Cash'],
        ['key' => 'F8', 'label' => 'Park Cart', 'short' => 'Park'],
        ['key' => 'F9', 'label' => 'Parked Carts', 'short' => 'Parked List'],
        ['key' => 'Esc', 'label' => 'Close Modal', 'short' => 'Close'],
    ],
];
