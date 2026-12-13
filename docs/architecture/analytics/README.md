# Apeiron POS — Analytics Architecture (Detailed Technical Design)

> **Status dokumen:** `READY FOR ARCHITECTURE APPROVAL` (per-dokumen; lihat gerbang di §8).
> **Mode:** `ARCHITECTURE DESIGN ONLY — NO IMPLEMENTATION`.
> Tidak ada perubahan source code, database, migration, test, dependency, atau konfigurasi yang dilakukan oleh dokumen ini.
> **Closure (lihat §4):** **PARTIAL — BLOCKED ON BUSINESS DECISION.** Bagian yang bergantung pada DEC-01…DEC-05 tidak boleh diimplementasikan sebelum keputusan pemilik bisnis/finance disetujui.

---

## 1. Tujuan Repository Dokumen Ini

Folder `docs/architecture/analytics/` adalah **spesifikasi resmi (LLD)** untuk remediation sistem visualisasi/data analytics Apeiron POS, diturunkan dari:

1. `docs/audit/APEIRON_DATA_VISUALIZATION_FORENSIC_AUDIT.md` (audit forensik awal — diperlakukan sebagai **hipotesis**).
2. `docs/audit/APEIRON_CHART_FINDINGS_VALIDATION.md` (validasi independen — gaun yang dipakai sebagai **basis adopsi**).

Seluruh desain ditulis **terhadap source code aktual**, bukan terhadap blueprint konseptual. Draf Domain-Driven Analytics Architecture digunakan sebagai **arah**, bukan copy-paste.

Setiap klaim desain menyertakan bukti `file:line` yang dapat direproduksi, atau ditandai **PROPOSED** bila komponen belum ada di repository.

---

## 2. Repository Fingerprinting (Baseline)

Tidak ada kondisi repository yang diubah. Nilai berikut diverifikasi saat penulisan dokumen.

| Item              | Nilai                                                                                                                                                                                   | Bukti                                                      |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------- |
| Root aplikasi     | `point-of-Sales/`                                                                                                                                                                       | Direktori modul `app/Modules`                              |
| Branch            | `main`                                                                                                                                                                                  | `git rev-parse --abbrev-ref HEAD`                          |
| HEAD              | `149094c1fa94e6e4a8b2a40c75e46ad90c46c045` (short `149094c1`)                                                                                                                           | `git rev-parse HEAD`                                       |
| Working tree      | **KOTOR — 21 entri** (milik pengguna, tidak disentuh)                                                                                                                                   | `git status --porcelain=v1`                                |
| Framework         | Laravel (`laravel/framework`) — PHP 8.5                                                                                                                                                 | `composer.json`, `php artisan --version`                   |
| Livewire          | Livewire 4 (komponen: `AdvancedAnalyticsDashboard`)                                                                                                                                     | `composer.json` `livewire/livewire`                        |
| Alpine.js         | Alpine 3.4.x (`alpinejs`)                                                                                                                                                               | `package.json`                                             |
| Apache ECharts    | `echarts ^6.1.0`, terpasang `6.1.0`, test-suite `aphecharts` tersedia.                                                                                                                  | `package.json`, `node_modules/echarts/package.json`        |
| Tailwind          | Tailwind CSS v4 (design token `resources/css/tokens.css`)                                                                                                                               | `package.json`                                             |
| DB engine         | MySQL (`.env` `DB_CONNECTION=mysql`); path SQLite dipertahankan untuk test                                                                                                              | `.env`; `DatabaseOperationsQueryService` branch driver     |
| Timezone aplikasi | `config/app.php` `'timezone' => 'UTC'`, `.env` `APP_TIMEZONE=UTC`                                                                                                                       | `config/app.php`                                           |
| Test framework    | PHPUnit; suite `Arch`, `Unit`, `Integrity`, `Feature`                                                                                                                                   | `phpunit.xml`                                              |
| Reporting module  | 13 bounded context (ADR-102); `app/Modules/Reporting`                                                                                                                                   | `app/Modules`                                              |
| KPI registry      | `MetricRegistry` + 4 provider domain (`SalesAndPosMetricProvider`, `InventoryAndManufacturingMetricProvider`, `FinanceAndCashflowMetricProvider`, `CustomerAndWorkforceMetricProvider`) | `app/Modules/Reporting/Services/MetricRegistry.php:19-106` |
| Chart engines     | `erpChart` (ECharts lazy), `dashboardEcharts` (ECharts), `dashboardCharts` (SVG custom)                                                                                                 | `resources/js/components/`                                 |

### 2.1 Baseline Workload

**Tidak ada data workload produksi.** Semua workload di dokumen ini berstatus **PROPOSED ASSUMPTION** dengan sumber asumsi eksplisit. Nilai baseline yang benar-benar dapat diverifikasi dari repository:

- `MetricRegistry` mendefinisikan **27 KPI** domain-specific (Sales, Finance, Inventory, CRM, F&B, Retail, Manufacturing, Workforce).
- Chart aktif: 10 family (CHART-001…010) + 6 instance sparkline (CHART-006).
- Endpoint chart yang tersedia: `routes/reports.php` (revenue-series, payment-volume, profitability-combo, waterfall-bridge, demand-heatmap, drilldown × 4).
- Cache dashboard: `Cache::put($cacheKey, $data, 180)` (`ExecutiveDashboardService.php:227`), key tenant-partitioned dengan `pos:dash:{tenantId}:v{dashVer}:...`.

### 2.2 Provenance Database & Schema (bukti ringkas)

| Tabel                               | Kolom pokok finansial                                                                                                                                                | Bukti                                                                                                                                           |
| ----------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `orders`                            | `subtotal_amount`, `discount_amount`, `tax_amount`, `service_charge_amount`, `dpp_amount`, `rounding_adjustment`, `order_amount`, `order_date`                       | `database/migrations/2026_09_10_000003_create_orders_table.php`; `add_financial_fields_to_orders_table.php`                                     |
| `order_items`                       | `order_price`, `order_subtotal`, `item_discount_amount`, `hpp_snapshot`, `price_source`                                                                              | `database/migrations/2027_01_08_000001_add_open_price_and_order_item_snapshots.php:32-36`                                                       |
| `payments`                          | `payment_method`, `amount`, `status`, `created_at`; **CHECK constraint** `payment_method IN ('cash','qris','ewallet','card')` (+ `gift_card`,`store_credit` di 2027) | `database/migrations/2026_09_22_020000_create_payments_table.php:50`; `2027_01_08_000005_add_gift_card_and_store_credit_to_payment_methods.php` |
| `order_returns`                     | `subtotal_returned`, `status`, `store_id`, `completed_at`                                                                                                            | `database/migrations/2026_12_12_000001_create_returns_and_payment_refunds_tables.php`                                                           |
| `journal_entries` / `journal_lines` | `company_id`, `store_id` (nullable), `posting_date`, `status`                                                                                                        | `database/migrations/2027_01_06_000003_create_journal_entries_lines_and_balances_tables.php:20,51,108,120,162`                                  |
| `stores`                            | `timezone` (string), `store_vertical` (default `hybrid`), `company_id`                                                                                               | `database/migrations/2027_03_25_000001_enhance_tenants_and_stores_dual_vertical.php:25`                                                         |
| `store_targets`                     | `target_net_sales`, `target_period` (`Y-m`), `company_id`                                                                                                            | `database/migrations/2027_04_04_000002_create_store_targets_table.php`                                                                          |

> **Catatan penting:** `orders.company_id` **tidak ditemukan** sebagai kolom terdaftar di seluruh migrations `orders` (`grep company_id database/migrations/*orders*.php` → kosong). `SalesAndPosMetricProvider::computeAccrualDailySales` menguji `Schema::hasColumn('orders', 'company_id')` (`:326`) — artinya filter company **no-op** saat kolom tidak ada. Ini diklasifikasikan sebagai temuan desain **B-07** (lihat `01-architecture-overview.md` §5).

---

## 3. Peta Dokumen

| No  | Dokumen                                         | Isi                                                                                                                       |
| --- | ----------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| 01  | `01-architecture-overview.md`                   | Target architecture, as-is vs to-be, alternatives matrix, NFR register, workload model, fitness functions, traceability   |
| 02  | `02-business-decision-register.md`              | DEC-01…DEC-05 (status, evidence, opsi, rekomendasi) + daftar pertanyaan yang harus disetujui pemilik bisnis               |
| 03  | `03-analytics-context-and-authorization.md`     | `AnalyticsContext`/`AnalyticsContextFactory`, fail-closed store/company resolution, threat model, CHT-004 security design |
| 04  | `04-financial-metrics-dictionary.md`            | Canonical metric definitions, source-of-truth, versioning, GC                                                             |
| 05  | `05-payment-and-transaction-semantics.md`       | Grain agregasi order/payment, split payment, stacked bar, CHT-005/007/N1                                                  |
| 06  | `06-sales-recognition-and-vertical-policies.md` | Recognition policy per vertical (F&B/Retail/Hybrid), CHT-002                                                              |
| 07  | `07-business-timezone-model.md`                 | UTC/DB/business-calendar, CHT-009                                                                                         |
| 08  | `08-cost-valuation-architecture.md`             | Cost provider per vertical, provenance, CHT-008                                                                           |
| 09  | `09-query-and-data-contract-design.md`          | Query service boundaries, JSON contract, error/empty, CHT-021                                                             |
| 10  | `10-frontend-chart-runtime.md`                  | Alpine/ECharts/SVG lifecycle, CHT-011…018                                                                                 |
| 11  | `11-testing-and-reconciliation.md`              | Test strategy, reconciliation invariant, property/mutation, regression                                                    |
| 12  | `12-remediation-implementation-plan.md`         | Wave 0…5, file targets, gates, rollback                                                                                   |
| 13  | `13-architecture-review-and-risks.md`           | Adversarial review, FMEA, skor, checklist, unresolved risks                                                               |
| —   | `decisions/ADR-001.md` …                        | Draft ADR (status `PROPOSED`/`ACCEPTED-UPSTREAM`)                                                                         |

---

## 4. Status Closure (Per Dokumen)

| Dokumen                              | Status                                                                            |
| ------------------------------------ | --------------------------------------------------------------------------------- |
| 01 Architecture Overview             | READY FOR ARCHITECTURE APPROVAL                                                   |
| 02 Business Decision Register        | **BLOCKED ON BUSINESS DECISION** (DEC-01, 03, 04, 05 terbuka; DEC-02 terarah)     |
| 03 Analytics Context & Authorization | READY FOR IMPLEMENTATION (Wave 1, independen dari DEC)                            |
| 04 Financial Metrics Dictionary      | **BLOCKED ON BUSINESS DECISION (DEC-01)**                                         |
| 05 Payment & Transaction Semantics   | **BLOCKED ON BUSINESS DECISION (DEC-02)**                                         |
| 06 Sales Recognition & Vertical      | **BLOCKED ON BUSINESS DECISION (DEC-03)**                                         |
| 07 Timezone Model                    | **BLOCKED ON BUSINESS DECISION (DEC-04)**                                         |
| 08 Cost Valuation                    | **BLOCKED ON BUSINESS DECISION (DEC-05)**                                         |
| 09 Query & Data Contract             | READY FOR ARCHITECTURE APPROVAL (kontrak & boundary terdesain)                    |
| 10 Frontend Chart Runtime            | READY FOR IMPLEMENTATION (Wave 3/4)                                               |
| 11 Testing & Reconciliation          | READY FOR ARCHITECTURE APPROVAL (test case terdefinisi; sebagian menunggu DEC)    |
| 12 Remediation Plan                  | PARTIAL (wave, file, gate terdefinisi; durasi & deret eksekusi menunggu approval) |
| 13 Review & Risks                    | READY FOR ARCHITECTURE APPROVAL                                                   |

Keseluruhan: **PARTIAL — READY FOR ARCHITECTURE APPROVAL**, dengan **BLOCKED ON BUSINESS DECISION** pada area keuangan/timezone/cost. **Tidak ada** yang berstatus READY FOR IMPLEMENTATION secara menyeluruh.

---

## 5. Koreksi Dokumentasi (terhadap laporan validasi)

Instruksi mandate §14 meminta koreksi konsistensi dokumentasi **tanpa** mengubah laporan audit/validasi. Koreksi dicatat di sini dan di `13-architecture-review-and-risks.md` §2.

### 5.1 Distribusi P2 — 10 baris, bukan 9

Laporan validasi §11 menulis **`P2 = 9`** dengan daftar `CHT-001, 005, 008, 011, 012, 013, 014, 016, 017, N1`. Itu berisi **10 ID** (9 CHT + N1). Koreksi:

| Severity         | Jumlah benar | Daftar                                                                                                                                              |
| ---------------- | ------------ | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| P0               | 0            | —                                                                                                                                                   |
| P1               | 6            | CHT-002, 003, 004, 007, 009, 010                                                                                                                    |
| **P2**           | **10**       | CHT-001, 005, 008, 011, 012, 013, 014, 016, 017, **N1**                                                                                             |
| P3               | 5            | CHT-006, 015, 018, 019, 021                                                                                                                         |
| REJECTED         | 1            | CHT-020 (klaim cache stale)                                                                                                                         |
| Total adjudikasi | 21 + 1       | (21 CHT + N1). Catatan: 3 P3 (015/019/021) berstatus NEEDS EVIDENCE — tetap P3, tetapi tidak boleh diselesaikan sebelum bukti runtime/tambahan ada. |

**Jumlah total = 1 P0 + 6 P1 + 10 P2 + 5 P3 = 22 item.** Registrasi konsisten.

### 5.2 Weighted scorecard dihitung ulang — formula dieksplisitkan

Formula (sesuai validasi §12, direproduksi secara eksplisit). Definisi yang benar untuk rata-rata tertimbang pada skala 1–5:

```
Weighted = Σ (score_i × weight_i) / Σ (weight_i)     untuk dimensi yang terverifikasi
         = Σ (score_i / 5 × weight_i) / (Σ weight_i / 5)
```

Weight (nominal): Data = 25, Tenant = 20, Lifecycle = 15, Security/A11y = 15, Visual = 10, Performance = 10, Maintainability = 5. Total nominal = **100**. Dimensi **Performance** (10) berstatus `N/A` → dikeluarkan dari penyebut. Denominator ternormalisasi = **90** (= 18 pada skala 1–5).

| Chart         | Data(25) | Tenant(20) | Lifecycle(15) | Sec/A11y(15) | Visual(10) | Perf(10) | Maint(5) | Σ(score×w)                  | ÷90    | **Weighted** |
| ------------- | -------- | ---------- | ------------- | ------------ | ---------- | -------- | -------- | --------------------------- | ------ | ------------ |
| CHART-001     | 2        | 3          | 4             | 2            | 3          | N/A      | 4        | 50+60+60+30+30+20 = **250** | 250/90 | **2.78**     |
| CHART-002     | 2        | 3          | 4             | 2            | 3          | N/A      | 3        | 50+60+60+30+30+15 = **245** | 245/90 | **2.72**     |
| CHART-003     | 2        | 3          | 4             | 2            | 3          | N/A      | 3        | **245**                     | 245/90 | **2.72**     |
| CHART-004     | 2        | 3          | 4             | 3            | 2          | N/A      | 3        | 50+60+60+45+20+15 = **250** | 250/90 | **2.78**     |
| CHART-005     | 1        | 3          | 4             | 2            | 2          | N/A      | 2        | 25+60+60+30+20+10 = **205** | 205/90 | **2.28**     |
| CHART-006     | 2        | 2          | 4             | 1            | 1          | N/A      | 2        | 50+40+60+15+10+10 = **185** | 185/90 | **2.06**     |
| CHART-007     | 3        | 1          | 2             | 2            | 3          | N/A      | 2        | 75+20+30+30+30+10 = **195** | 195/90 | **2.17**     |
| CHART-008-010 | 3        | 1          | 4             | 3            | 3          | N/A      | 3        | 75+20+60+45+30+15 = **245** | 245/90 | **2.72**     |

Verifikasi satu baris: CHART-001 → `2·25 + 3·20 + 4·15 + 2·15 + 3·10 + 4·5 = 50+60+60+30+30+20 = 250`; `250 ÷ 90 = 2.777…` → **2.78**.

**Catatan koreksi:**

1. Laporan validasi §12 mencantumkan nilai berbeda (2.68, 2.75, 2.75, 2.74, 2.42, 2.16, 2.32, 2.55) yang **tidak dapat direproduksi** dari tabel skor yang ia tampilkan. Contoh CHART-001 dengan bobot di atas menghasilkan **2.78**, bukan 2.68. Nilai di tabel ini adalah recompute eksplisit dan menjadi acuan.
2. **Angka agregat sistem** (validasi §12: 2.55) juga tidak direproduksi. Recompute = `(2.78+2.72+2.72+2.78+2.28+2.06+2.17+2.72) / 8 = 20.23 / 8` = **2.53 / 5** (STATIC). Tetap berkualifikasi **NEEDS MAJOR IMPROVEMENT**.
3. **Skor statis vs runtime dipisahkan.** Semua nilai di atas adalah **STATIC SCORE** (dapat dibuktikan dari kode). **RUNTIME SCORE = NOT MEASURED** (tidak ada eksekusi browser/DB). Keduanya tidak boleh dicampur menjadi satu angka.
4. **Agregasi CHART-008-010 adalah per-kelompok**, bukan per-chart. Dashboard Outlet Comparison menampilkan tiga visual (net-revenue bar, attainment bar, sales-mix share bar) dari dua payload service (`getOutletComparison` + `getSalesMix`), dan tidak ada perbedaan perilaku material per-bar (`outlet-comparison.blade.php:86-161`). Laporan pertama memisahkan CHART-008/009/010 individual; validasi menggabungkannya; desain ini **mengadopsi agregasi per-kelompok** dengan alasan tersebut.

### 5.3 Catatan label "P0" yang dibatalkan

Audit awal menulis **P0=1** (CHT-001). Validasi menekannya menjadi P1 dengan argumen bahwa basis `subtotal_amount` = excl-tax telah dikunci test akuntansi (`Wave7SalesAnalyticsTest:544-554`). Desain ini **mengadopsi status validasi** (CHT-001 = P1), namun mempertahankan **risk treatment setara P0** untuk aspek _UI mislabel_ (keputusan tampilan untuk pelanggan distributor) selama **DEC-01 belum disetujui**. alasan: sebuah angka yang benar tetapi berlabel salah dapat menyesatkan keputusan bisnis sekelas P0; namun _financial calculation_ tidak rusak. Edge risk dicatat di `13-architecture-review-and-risks.md` §4.

---

## 6. Prinsip Desain

1. **Repository adalah source of truth arsitektur.** Tidak ada abstraksi baru bila komponen existing mencukupi.
2. **Minimum necessary architectural change.** REUSE > EXTEND > REFACTOR > CREATE. CREATE hanya jika ada alasan teknis yang dibuktikan.
3. **Fail-closed multi-tenancy.** `WHERE 1=0` bila tidak ada konteks; tidak ada query unbounded.
4. **Server-enforced authorization.** Authorization mengikuti data sampai query execution; tidak ada kontrol UI-only.
5. **Financial correctness over velocity.** `Money`/BCMath, immutable audit, deterministic rounding.
6. **No speculative infrastructure.** Microservices, event sourcing, materialized views, dan dependency baru hanya jika dibuktikan.
7. **Design for correctness, security, and long-term maintainability — without unnecessary complexity.**

---

## 7. Dokumen Referensi Pembaca

- Pembaca **Principal Engineer**: mulai dari `01-architecture-overview.md`, `02-business-decision-register.md`, `13-architecture-review-and-risks.md`.
- Pembaca **AI coding agent**: mulai dari `12-remediation-implementation-plan.md` (wave, file target, acceptance criteria), lalu `03-…` (security), `09-…` (kontrak), `10-…` (frontend).
- Pembaca **Security Architect**: mulai dari `03-analytics-context-and-authorization.md`.
- Pembaca **QA/Test Architect**: mulai dari `11-testing-and-reconciliation.md`.

---

## 8. Approval Gates

| Gate                            | Kondisi                                           | Status                     |
| ------------------------------- | ------------------------------------------------- | -------------------------- |
| G1 — Baseline & evidence        | Fingerprint + bukti file:line lengkap             | ✅ PASS                    |
| G2 — Finding → solution mapping | Semua confirmed finding terpetakan ke desain/test | ✅ PASS (lihat `01` §7)    |
| G3 — Security path lengkap      | CHT-004 + S-01…S-07 memiliki desain + test        | ✅ PASS (lihat `03`)       |
| G4 — Financial definitions      | DEC-01/02/03/05 disetujui                         | ⛔ **BLOCKED**             |
| G5 — Timezone decision          | DEC-04 disetujui                                  | ⛔ **BLOCKED**             |
| G6 — Migration impact           | Expand-contract terdefinisi; rollback             | ✅ PASS (lihat `07`, `12`) |
| G7 — Test strategy              | Test case terpetakan; sebagian menunggu DEC       | ⚠️ PARTIAL                 |
| G8 — Runtime evidence           | Hanya tersedia untuk Wave 3/4 (UI)                | ⏳ NOT MEASURED            |

**Verdict:** desain **tidak** dinyatakan `READY FOR IMPLEMENTATION` secara keseluruhan. `READY FOR IMPLEMENTATION` diberikan **hanya** untuk Wave 1 (security, `03`), Wave 3 (chart lifecycle, `10`), dan Wave 4 (a11y/tokens, `10`) — area tersebut tidak bergantung pada DEC bisnis.

---

## 9. Catatan Kebijakan

- Dokumen ini **tidak** mengklaim "Tier-1", "enterprise-grade", "secure", atau "scalable" secara absolut. Klaim hanya diberikan untuk bagian yang memiliki bukti + test.
- Semua **PROPOSED** component harus direview sebelum dibuat.
- Semua **unresolved risks** didokumentasikan di `13-architecture-review-and-risks.md`; tidak disembunyikan.
- Dokumen audit/validasi sebelumnya **tidak diubah**.
