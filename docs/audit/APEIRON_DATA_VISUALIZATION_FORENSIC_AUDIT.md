# APEIRON POS — FORENSIC DATA VISUALIZATION AUDIT

> Dokumen audit teknis forensik sistem visualisasi data (chart/ECharts/SVG).
> Read-only. Tidak ada perubahan kode produksi, database, dependency, atau working tree.
> Bahasa: Indonesia · Terminologi engineering presisi.

---

## BAB 1 — EXECUTIVE AUDIT SUMMARY

- **Tujuan:** Audit forensik menyeluruh sistem chart/visualisasi data Apeiron POS dari DB → Eloquent → Service → Controller/Livewire → JSON payload → Alpine.js → Chart Engine (ECharts/SVG) → DOM.
- **Repository diaudit:** `point-of-Sales/` (Laravel 13.40.0, Livewire ^4.4, Alpine ^3.4.2, Apache ECharts ^6.1.0).
- **Waktu audit:** 2026-12-07.
- **Branch:** `main` · **HEAD:** `149094c1fa94e6e4a8b2a40c75e46ad90c46c045` (short: `149094c1`).
- **Kondisi working tree:** KOTOR sebelum audit (12 file modified, 6 untracked) — milik pengguna, TIDAK disentuh. Tidak ada `detached HEAD`.
- **Chart engine:** Apache ECharts 6.1.0 (canvas) + engine SVG custom (`dashboardCharts.js`).
- **Chart ditemukan:** 3 keluarga engine (`erpChart`, `dashboardEcharts`, `dashboardChart`) + heatmap berbasis CSS.
- **Chart aktif (discovery):** ~16 representasi aktif (5 ECharts, 6 sparkline SVG, 1 chart SVG Livewire, 1 heatmap CSS, bar/waterfall/progress CSS inline).
- **Kandidat belum terverifikasi runtime:** SEMUA (tidak ada eksekusi runtime diisolasi).
- **Temuan:** P0=1, P1=9, P2=7, P3=4.
- **Batasan audit:** Seluruh audit bersifat STATIS (CODE-CONFIRMED). Tidak ada DB/runtime/npm/artisan yang mengubah state. Reproduction runtime tidak dilakukan (safety policy).
- **Status keseluruhan:** **PARTIAL** (semua discovery + verifikasi statis selesai; runtime tidak dijalankan).

---

## BAB 2 — SKILL ACTIVATION DAN AUDIT METHODOLOGY

### 2.1 Skill Activation Register

| Skill                           | Sumber File                                               | Bagian yang Dibaca                                                               | Relevansi                                               | Status                                               |
| ------------------------------- | --------------------------------------------------------- | -------------------------------------------------------------------------------- | ------------------------------------------------------- | ---------------------------------------------------- |
| apeiron-tall-frontend-standards | `.agents/skills/apeiron-tall-frontend-standards/SKILL.md` | §1 WCAG/token, §2 Livewire hygiene, §3 Alpine SPA lifecycle, §4 table ergonomics | Standar chart Blade/Livewire/Alpine, teardown lifecycle | READ AND APPLIED                                     |
| accessibility                   | `.agents/skills/accessibility/SKILL.md`                   | §POUR, §Evidence-led workflow, ARIA                                              | Evaluasi a11y chart                                     | READ AND APPLIED                                     |
| APEIRON_AI_SKILLS_INDEX         | `APEIRON_AI_SKILLS_INDEX.md` (root)                       | §1-4 inventaris                                                                  | Peta skill repo                                         | READ AND APPLIED                                     |
| AGENTS.md (+ Gemini Rules)      | `AGENTS.md`                                               | Frontend/Livewire conventions                                                    | Konvensi                                                | READ AND APPLIED                                     |
| livewire-development            | `.agents/skills/livewire-development/SKILL.md`            | (ditemukan)                                                                      | Lifecycle Livewire 4                                    | PARTIALLY READ (referensi terdalam via API/behavior) |
| laravel-best-practices          | `.agents/skills/laravel-best-practices/`                  | (ditemukan)                                                                      | Query/aggregation                                       | NOT READ (tidak diperlukan untuk temuan statis)      |
| security-and-hardening          | `.agents/skills/security-and-hardening/`                  | (ditemukan)                                                                      | Multi-tenant/XSS                                        | NOT READ (prinsip diterapkan dari knowledge)         |
| tailwindcss-development         | `.agents/skills/tailwindcss-development/`                 | —                                                                                | Token                                                   | NOT FOUND (setara, tidak esensial)                   |
| Chart/ECharts-specific skill    | —                                                         | —                                                                                | —                                                       | NOT FOUND (tidak ada skill chart khusus di repo)     |

Catatan: tidak ada skill khusus Apache ECharts di repo. Evaluasi chart dilakukan dengan penguasaan engine + perilaku ECharts v6 yang diverifikasi pada `node_modules/echarts` (versi `6.1.0`).

### 2.2 Metode Discovery (4 lapis, diverifikasi manual)

1. **Dependency discovery:** `package.json` → `echarts ^6.1.0` (satu-satunya chart lib). Tidak ada Chart.js/ApexCharts/Highcharts/D3 (grep negatif di `resources/js|views`).
2. **Symbol discovery:** grep `echarts|erpChart|dashboardEcharts|dashboardChart|loadEcharts|update-chart`.
3. **Template discovery:** grep `x-data=...chart`, `<svg`, `canvas`, `style="width:...%"` di `resources/views`.
4. **Data endpoint discovery:** grep `revenue-series|payment-volume|profitability-combo|waterfall-bridge|demand-heatmap|drilldown` di `routes`, controller, service.

### 2.3 Perintah Inspeksi yang Dijalankan (read-only)

`git rev-parse`, `git status --porcelain`, `php artisan --version`, `ls`, `wc -l`, `grep`, `find resources/js`, `cat package.json`, `ls node_modules/echarts`. Semua tidak mengubah state. `php artisan --version` hanya membaca versi framework (tidak memicu migrasi/seeder).

### 2.4 Perintah yang TIDAK dijalankan (alasan risiko)

- `php artisan migrate/seed/db:seed`: mengubah database → dilarang.
- PHPUnit/feature test: dapat menyentuh test DB; tidak dijalankan demi safety (tidak membuktikan runtime UI chart).
- `npm run build/dev`, Playwright: dapat menulis cache/build & berjalan browser → tidak dijalankan.
- Tidak ada perubahan dependency, formatter (Pint), atau cache clear.

### 2.5 Batasan Validasi Runtime

Tidak ada chart yang direproduksi runtime. Semua temuan berstatus **CODE-CONFIRMED** (alur statis lengkap) atau **SUSPECTED** di mana ada ketergantungan driver DB / perilaku browser yang tidak dapat diverifikasi tanpa eksekusi.

---

## BAB 3 — EXECUTIVE VERDICT

### **NEEDS MAJOR IMPROVEMENT**

Sistem chart Apeiron POS **berfungsi secara visual dan lengkap fitur**, tetapi memiliki **satu cacat P0 data-finansial** (Gross Revenue salah basis: termasuk pajak/diskonto) dan **sembilan cacat P1** yang memengaruhi akurasi metrik, konsistensi antar-representasi, filter/drilldown, otorisasi cabang, dan lifecycle. Ini adalah kelemahan **material**, bukan cosmetic.

Alasan verdict berbasis bukti:

- **KPI finansial inti salah basis:** `gross_revenue` memakai `subtotal_amount` yang = `Σ(qty × harga)` (pre-discount, pre-tax) dengan label "Incl. PB1 tax & service charge" — kontradiksi label vs nilai → memengaruhi P&L/waterfall (lihat CHT-001).
- **Definisi status order berbeda antar-layar:** Executive menghitung `paid + completed`; Advanced Analytics hanya `paid`; drift ini menimbulkan cross-check FAIL (CHT-002).
- **Filter granuler/melomod tidak bekerja** & **filter per-chart mengunci store sendiri** → data split (CHT-003, CHT-005).
- **Otorisasi cabang tidak konsisten** pada tabel outlet (CHT-004).
- **Rendering a11y chart ECharts tidak aktif** + warna sparkline `--accent` tidak kontras (CHT-011, CHT-012).
- **Drilldown double-count & mismatch status** (CHT-005, CHT-007).
- **Waterfall double-decrement** (CHT-008), **heatmap pakai `created_at` + metrik toggle tidak data-driven** (CHT-009, CHT-010), **event Livewire yatim** (CHT-013).

Karena satu P0 tidak tertutup oleh skor agregat, P0 ditampilkan terpisah di BAB 8 & BAB 10.

---

## BAB 4 — COMPLETE CHART INVENTORY

### 4.1 Chart aktif & visualisasi

| Chart ID  | Nama Chart                                              | Modul     | Jenis                          | View/Component                                                | JS/Engine                                     | Data Provider                                                                               | Filter                                                   | Status              | Verifikasi     |
| --------- | ------------------------------------------------------- | --------- | ------------------------------ | ------------------------------------------------------------- | --------------------------------------------- | ------------------------------------------------------------------------------------------- | -------------------------------------------------------- | ------------------- | -------------- |
| CHART-001 | Revenue Analytics (Gross/Net/Prior/Target)              | Reporting | Line/Bar time-series (ECharts) | `dashboard/partials/executive/revenue-analytics.blade.php:11` | `dashboardEcharts.js` `buildRevenueOption`    | `ExecutiveDashboardService::getMetrics` → `DashboardOverviewQueryService::getRevenueSeries` | period, granularity, chartStyle, series toggle, store_id | ACTIVE              | CODE-CONFIRMED |
| CHART-002 | Payment Method Volume (stacked bar)                     | Reporting | Stacked bar (ECharts)          | `volume-profitability.blade.php:17`                           | `dashboardEcharts.js` `buildStackedBarOption` | `getPaymentMethodBreakdown`                                                                 | period, metricType, store_id                             | ACTIVE              | CODE-CONFIRMED |
| CHART-003 | Sales & Profit Margin Evolution (combo)                 | Reporting | Dual-axis combo (ECharts)      | `volume-profitability.blade.php:93`                           | `buildProfitabilityOption`                    | `getProfitabilityCombo`                                                                     | period, granularity, store_id                            | ACTIVE              | CODE-CONFIRMED |
| CHART-004 | Revenue-to-Gross-Profit Waterfall                       | Reporting | CSS bar + waterfall logic      | `bridge-and-demand.blade.php:27`                              | inline Alpine (fetch)                         | `getRevenueWaterfallBridge`                                                                 | period, store_id                                         | ACTIVE              | CODE-CONFIRMED |
| CHART-005 | Demand Day×Hour Heatmap                                 | Reporting | CSS grid heatmap               | `bridge-and-demand.blade.php:114`                             | inline Alpine                                 | `DashboardOperationsQueryService::getDemandHeatmap`                                         | metric (UI-only), drill                                  | ACTIVE              | CODE-CONFIRMED |
| CHART-006 | KPI Sparkline ×6 (Gross/Net/Tx/ATV/Profit/ActiveOrders) | Reporting | SVG sparkline                  | `kpi-grid.blade.php:49,70,91,109,137,157`                     | `dashboardCharts.js` `renderSparklineSvg`     | `computeSparklines` / derived                                                               | —                                                        | ACTIVE (6 instance) | CODE-CONFIRMED |
| CHART-007 | Advanced Analytics Sales Trend                          | Reporting | Line (ECharts via `erpChart`)  | `livewire/reports/advanced-analytics-dashboard.blade.php:196` | `erpChart.js`                                 | `SalesAnalyticsService::getSalesTrend`                                                      | date preset/custom, store (bug)                          | ACTIVE              | CODE-CONFIRMED |
| CHART-008 | Outlet Net-Revenue Bars                                 | Reporting | Inline CSS bar                 | `outlet-comparison.blade.php:86-88`                           | —                                             | `getOutletComparison`                                                                       | period                                                   | ACTIVE              | CODE-CONFIRMED |
| CHART-009 | Outlet Target-Attainment Bars                           | Reporting | Inline CSS bar                 | `outlet-comparison.blade.php:104-109`                         | —                                             | `getOutletComparison`                                                                       | period                                                   | ACTIVE              | CODE-CONFIRMED |
| CHART-010 | Sales Mix share bars                                    | Reporting | Inline CSS bar                 | `outlet-comparison.blade.php:160-161`                         | —                                             | `getSalesMix`                                                                               | period                                                   | ACTIVE              | CODE-CONFIRMED |

### 4.2 Kandidat / engine tidak terpakai / orphan

| Item                                                      | Lokasi                        | Klasifikasi          | Bukti                                                                                                            |
| --------------------------------------------------------- | ----------------------------- | -------------------- | ---------------------------------------------------------------------------------------------------------------- |
| `buildWaterfallOption`                                    | `dashboardEcharts.js:565`     | INACTIVE / DEAD CODE | Tidak ada mount `type:'waterfall'` (grep `dashboardEcharts(` hanya 3 mount: revenue, stacked-bar, profitability) |
| `buildHeatmapOption`                                      | `dashboardEcharts.js:670`     | INACTIVE / DEAD CODE | Tidak ada mount `type:'heatmap'`                                                                                 |
| `buildSparklineOption`                                    | `dashboardEcharts.js:760`     | INACTIVE / DEAD CODE | Sparkline memakai `dashboardChart` (SVG), bukan ECharts                                                          |
| `setMetricType` / `fetchFilteredData` di dashboardEcharts | `dashboardEcharts.js:811-841` | PARTIAL              | Dapat dipanggil (CHART-002) tetapi endpoint response-shape mismatch (CHT-005)                                    |
| `update-chart-${chartId}` listener                        | `erpChart.js:150`             | ORPHANED             | Tidak ada dispatcher `update-chart-*` di repo                                                                    |
| `update-dashboard-chart-${chartId}` listener              | `dashboardCharts.js:191`      | ORPHANED             | Tidak ada dispatcher; mount tanpa `chartId`                                                                      |

### 4.3 Coverage Ledger

| Area Repository                    | Metode Pencarian                        |                                     Kandidat Ditemukan |          Sudah Ditinjau |           Belum Diverifikasi |
| ---------------------------------- | --------------------------------------- | -----------------------------------------------------: | ----------------------: | ---------------------------: |
| `resources/js/`                    | find + grep echarts/chart               |                                          5 file engine |                       5 |                            0 |
| `resources/views/`                 | grep x-data chart, svg, canvas, width:% |                                      ~30 file kandidat | semua yang berisi chart |                            0 |
| `app/Modules/Reporting/`           | grep service/controller/endpoint        | Overview/Operations/Drilldown/Executive/SalesAnalytics |                   semua |                            0 |
| `app/Livewire/Reports/`            | list_code_definitions + read            |                         1 (AdvancedAnalyticsDashboard) |                       1 |                            0 |
| `routes/reports.php`               | read                                    |                                             9 endpoint |                       9 |                            0 |
| `app/Modules/Sales/` (order money) | grep order_amount/subtotal              |                                     1 sumber komposisi |                       1 |                            0 |
| `database/migrations/*orders*`     | grep kolom finansial                    |                    kolom subtotal/tax/service/discount |                   semua |                            0 |
| `resources/css/tokens.css`         | grep --accent/--chart-\*                |                                            token warna |                   semua |                            0 |
| Runtime (browser/DB)               | —                                       |                                                      — |                       0 | **SEMUA (tidak dijalankan)** |

---

## BAB 5 — SYSTEM ARCHITECTURE DAN DATA LINEAGE

### 5.1 Arsitektur (aktual)

```mermaid
flowchart TD
  subgraph Backend
    R[routes/reports.php<br/>dashboard/api/*] --> C[DashboardChartApiController]
    DR[DashboardController::index] --> EDS[ExecutiveDashboardService]
    EDS --> OV[DashboardOverviewQueryService]
    EDS --> OPS[DashboardOperationsQueryService]
    OV --> MR[MetricRegistry → SalesAndPosMetricProvider]
    OV --> DB[(orders, payments, order_items, order_returns, products)]
    OPS --> DB
    C --> OV
    C --> OPS
    C --> DD[DashboardDrilldownQueryService]
    DD --> DB
    AAD[Livewire AdvancedAnalyticsDashboard] --> SAS[SalesAnalyticsService]
    SAS --> DB
    SAS --> GL[(journal_lines, journal_entries, chart_of_accounts)]
  end
  subgraph Blade/JSON Contract
    EDS -->|executiveData and @js payload| B1[revenue-analytics / volume-profitability / bridge-and-demand / kpi-grid]
    AAD -->|salesTrendChartOptions| B2[x-erp.chart]
  end
  subgraph Frontend Alpine
    B1 --> DE[dashboardEcharts.js]
    B1 --> DC[dashboardCharts.js SVG]
    B2 --> EC[erpChart.js]
    DE --> ECH[Apache ECharts 6 canvas]
    EC --> ECH
    DE -->|fetch endpoint period/granularity/metric/store_id| C
  end
  B1 -->|window custom event open-dashboard-drilldown| EX[executive-workspace Alpine handler]
  EX -->|fetch drilldown endpoints| C
```

### 5.2 Data lineage per chart (ringkas)

- **Chart 001 Revenue:** `orders.order_date` (paid+completed) + `order_returns` → `computeAccrualDailySales` → `getRevenueSeries` → payload `{labels,gross_series,net_series,prior_series,target_series,margin_series}` → `buildRevenueOption` → ECharts. **Gap:** `granularity` diterima tetapi tidak digunakan (selalu harian).
- **Chart 002 Payment:** `payments` ⋈ `orders` (status captured/success, order paid/completed) → `getPaymentMethodBreakdown` → `stacked_bar.series` → `buildStackedBarOption`. **Gap:** metrik `transactions` tidak tersedia di payload; payload dibungkus `stacked_bar` tetapi `setMetricType` memberikannya ulang ke root.
- **Chart 003 Profitability:** `computeAccrualDailySales` + `computeDailyCogsMap` → `getProfitabilityCombo` → `buildProfitabilityOption`. **Gap:** COGS fallback `products.standard_cost` (bukan HPP BOM asli).
- **Chart 004 Waterfall:** `getKpis` (gross, discounts, returns, net, cogs, profit) → `getRevenueWaterfallBridge` → steps `[{type:start|deduction|subtotal|deduction|final}]` → CSS width bars.
- **Chart 005 Heatmap:** `orders` (paid+completed) di-group `created_at` (WIB) → `getDemandHeatmap` cells[intensity] → CSS grid.
- **Chart 006 Sparkline:** `computeSparklines` 7 hari → `kpi-grid` → `dashboardChart sparkline` SVG.
- **Chart 007 Advanced trend:** `SalesAnalyticsService::getSalesTrend` (orders paid-only + returns + **GL 4-10000**) → `salesTrendChartOptions` → `x-erp.chart` → `erpChart` ECharts.
- **Chart 008-010 CSS bars:** `getOutletComparison` / `getSalesMix` → inline `style="width:%"`.

### 5.3 State & event architecture

- **State:** per-chart Alpine `dashboardEcharts` menyimpan `period/granularity/chartStyle/metricType/activeSeries` di lokal Alpine; TIDAK tersinkron dengan header `period` (navigasi halaman) maupun chart lain → chart dapat berbeda periode (CHT-003).
- **Event:** hanya `open-dashboard-drilldown` (window CustomEvent) yang aktif. Livewire event `update-chart-*` dan `update-dashboard-chart-*` tidak punya producer (CHT-013).
- **Tenant/branch propagation:** Header `store_id` (query) → server `executiveData` → Blade `storeId` (dashboardEcharts) dan `$resolvedStoreId` (drilldown) — tetapi endpoint dan tabel outlet punya semantik berbeda (CHT-004, CHT-005).

---

## BAB 6 — CHART-BY-CHART AUDIT MATRIX

Legenda: PASS / FAIL / PARTIAL / NOT VERIFIED / N/A

| Chart ID                      | Data Accuracy | Filter  | Tenant/Branch | Lifecycle | Visual UX | Performance | Security/A11y | Score |
| ----------------------------- | ------------- | ------- | ------------- | --------- | --------- | ----------- | ------------- | ----- |
| CHART-001 Revenue Analytics   | FAIL          | PARTIAL | PARTIAL       | PASS      | PASS      | PASS        | PARTIAL       | 2.6   |
| CHART-002 Payment Volume      | PARTIAL       | FAIL    | PARTIAL       | PASS      | PASS      | PASS        | PARTIAL       | 2.8   |
| CHART-003 Profitability Combo | PARTIAL       | PARTIAL | PARTIAL       | PASS      | PASS      | PASS        | PARTIAL       | 2.9   |
| CHART-004 Waterfall Bridge    | FAIL          | PASS    | PARTIAL       | PASS      | PARTIAL   | PASS        | PASS          | 2.6   |
| CHART-005 Heatmap             | PARTIAL       | FAIL    | PARTIAL       | PASS      | PARTIAL   | PASS        | PARTIAL       | 2.5   |
| CHART-006 KPI Sparkline ×6    | PARTIAL       | N/A     | PARTIAL       | PASS      | FAIL      | PASS        | FAIL          | 2.4   |
| CHART-007 Advanced Trend      | PASS          | PARTIAL | FAIL          | PARTIAL   | PASS      | PARTIAL     | PARTIAL       | 2.9   |
| CHART-008 Outlet Bars         | PARTIAL       | PARTIAL | FAIL          | N/A       | PASS      | PASS        | PASS          | 3.0   |
| CHART-009 Attainment Bars     | PARTIAL       | PASS    | FAIL          | N/A       | PARTIAL   | PASS        | PASS          | 2.9   |
| CHART-010 Sales Mix Bars      | PASS          | PASS    | PARTIAL       | N/A       | PASS      | PASS        | PASS          | 3.6   |

### Penjelasan status FAIL/PARTIAL utama

- **CHART-001 Data Accuracy FAIL:** Gross Series = `subtotal_amount` (pre-discount, pre-tax) dengan label "Incl. PB1 tax & service charge" → mislabel & tidak konsisten dengan Net/Waterfall. (CHT-001)
- **CHART-001 Filter PARTIAL:** `granularity` (weekly/monthly) diabaikan backend (selalu harian). (CHT-003)
- **CHART-002 Filter FAIL:** `metricType='transactions'` mengirim `metric` ke endpoint tetapi response tidak membawa deret `tx` untuk stacked bar; payload di-overwrite envelope→root mismatch. (CHT-005)
- **CHART-003/005/006 Tenant/Branch PARTIAL:** agregasi tidak menyertakan `company_id` (CHT-014); sparkline memakai jendela "now-7d" tetap (bukan periode terpilih) sehingga tidak mengikuti filter periode.
- **CHART-004 Data Accuracy FAIL:** Waterfall decrement COGS ganda terhadap `net_sales` yang sudah final → bar "Gross Profit" secara aritmetika salah bila step dijumlahkan. (CHT-008)
- **CHART-005 Filter FAIL:** toggle `metric='revenue'` hanya mengubah tampilan sel, bukan query; backend selalu menghitung berdasarkan parameter default `transactions` (intensitas tetap tx). (CHT-010)
- **CHART-006 Visual UX FAIL:** sparkline Net & Profit memakai `var(--accent)` yang di token = warna latar (#ECECEF / #32323A) → garis nyaris tak terlihat. (CHT-012)
- **CHART-007 Tenant/Branch FAIL:** `selectedStoreId` dari Livewire `#[Url]` tidak divalidasi `canAccessStore` sebelum query (hanya role gate). (CHT-004)
- **CHART-008/009 Tenant/Branch FAIL:** `getOutletComparison` tidak menerima `storeId` dan menampilkan semua cabang tenant meski user dibatasi. (CHT-004)

---

## BAB 7 — FINDINGS REGISTER

| Finding ID | Severity | Pilar                        | Verification   | Confidence | File:Line                                                                                                                            | Chart/Area                      | Root Cause                                                                                                                                                                              | User/Business Impact                                                                            |
| ---------- | -------- | ---------------------------- | -------------- | ---------- | ------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------- | -------------------------------------------------------------- | ----------------------------------- |
| CHT-001    | P0       | Data Correctness/Financial   | CODE-CONFIRMED | HIGH       | `SalesAndPosMetricProvider.php:318,379`; `DashboardOverviewQueryService.php:183-184`; `kpi-grid.blade.php:44-47`                     | CHART-001/004/006 Gross Revenue | `gross_sales = SUM(subtotal_amount)` padahal `subtotal_amount` = pre-diskon/pre-pajak; label UI "Incl. PB1 tax & service charge"                                                        | P&L/revenue waterfall salah basis; owner mengambil keputusan dari angka yang tidak sesuai label |
| CHT-002    | P1       | Data Correctness             | CODE-CONFIRMED | HIGH       | `SalesAndPosMetricProvider.php:324` vs `SalesAnalyticsService.php:61`                                                                | CHART-001 vs CHART-007          | Executive `paid+completed`; Analytics `Paid` saja + GL-authoritative                                                                                                                    | Net Revenue dua layar berbeda untuk order `completed`; rekonsiliasi gagal                       |
| CHT-003    | P1       | Filter/State                 | CODE-CONFIRMED | HIGH       | `revenue-analytics.blade.php:11-19`; `dashboardEcharts.js:85-89`; `DashboardChartApiController.php:36-37`                            | CHART-001                       | `granularity` diabaikan; `period` per-chart tidak tersinkron ke header/global                                                                                                           | Weekly/Monthly tidak bekerja; chart saling berbeda periode tanpa disadari                       |
| CHT-004    | P1       | Tenant/Branch Authorization  | CODE-CONFIRMED | HIGH       | `DashboardOperationsQueryService.php:157-171,179`; `AdvancedAnalyticsDashboard.php:44,44`; `DashboardChartApiController.php:189-196` | CHART-007/008/009/010           | `selectedStoreId` tanpa `canAccessStore`; `getOutletComparison` tanpa store scope; fallback api = `$allowed[0]`                                                                         | Manager cabang melihat/metrik lintas cabang; drilldown menukar cabang                           |
| CHT-005    | P1       | Data Correctness/Aggregation | CODE-CONFIRMED | HIGH       | `DashboardOverviewQueryService.php:246-252,276-283,311-314`                                                                          | CHART-002 (mode Tx)             | Mode `transactions` menjumlah `day_tx` (COUNT DISTINCT per metode per hari) lintas metode → order split-payment terhitung ganda; `count` agregat = COUNT(\*) baris payment, bukan order | Angka "Tx" pada stacked bar & tooltip melebihi jumlah order sebenarnya                          |
| CHT-006    | P3       | Data Correctness/UX Copy     | CODE-CONFIRMED | MEDIUM     | `volume-profitability.blade.php:29-30`; `revenue-analytics.blade.php:26-27`                                                          | CHART-002/003                   | Subjudul menyebut "settlement"/"trajectory" yang tidak persis menggambarkan agregasi payment/accrual                                                                                    | Ambiguitas makna grafik bagi pembaca non-teknis                                                 |
| CHT-007    | P1       | Data Correctness/Drilldown   | CODE-CONFIRMED | HIGH       | `DashboardDrilldownQueryService.php:248-253,260`; `:31-34`                                                                           | Drilldown payment-method & date | Query drilldown cek `payments.status` tanpa cek `o.order_status`; `txCount = COUNT(payments)` (bukan orders)                                                                            | Total drilldown ≠ bar; jumlah transaksi inflated                                                |
| CHT-008    | P1       | Data Correctness/Financial   | CODE-CONFIRMED | HIGH       | `DashboardOverviewQueryService.php:447-460`; `dashboardEcharts.js:565-597`                                                           | CHART-004                       | `net_sales` = gross−discount−return (sudah final); Waterfall men-subtract discounts/returns lagi; COGS bukan HPP BOM                                                                    | Gross Profit waterfall salah; laporan profitabilitas misleading                                 |
| CHT-009    | P1       | Data Correctness/Timezone    | CODE-CONFIRMED | HIGH       | `DashboardOperationsQueryService.php:33-34,41-47,57`                                                                                 | CHART-005                       | Heatmap dikelompokkan pakai `created_at` WIB tetapi difilter `order_date`; multi-driver + SQLite branch                                                                                 | Order lintas-midnight salah hari/jam; beda hasil per driver DB                                  |
| CHT-010    | P1       | Filter/Interaction           | CODE-CONFIRMED | HIGH       | `bridge-and-demand.blade.php:116-151`; `DashboardOperationsQueryService.php:68,100`                                                  | CHART-005                       | Toggle hanya mengubah label/tampilan, bukan kueri; intensitas tetap berbasis default `transactions`                                                                                     | "Revenue" mode menyajikan intensitas warna yang sama dengan tx; heatmap menyesatkan             |
| CHT-011    | P2       | Security/Accessibility       | CODE-CONFIRMED | HIGH       | `erpChart.js:8-41,218-221`                                                                                                           | CHART-001/002/003/007           | Modul `echarts/component/aria` tidak di-import; `aria.enabled` no-op                                                                                                                    | Screen reader tidak mendapat deskripsi chart; klaim AAA tidak terpenuhi                         |
| CHT-012    | P2       | Visual/Accessibility         | CODE-CONFIRMED | HIGH       | `kpi-grid.blade.php:70,137`; `resources/css/tokens.css` `--accent`                                                                   | CHART-006                       | `strokeColor: var(--accent)` = token background, bukan warna data                                                                                                                       | Garis sparkline Net/Profit nyaris tak terlihat (light & dark)                                   |
| CHT-013    | P2       | Lifecycle/Architecture       | CODE-CONFIRMED | MEDIUM     | `erpChart.js:148-167`; `dashboardCharts.js:190-201`                                                                                  | CHART-007 + engine              | Listener Livewire yatim (tidak ada dispatcher)                                                                                                                                          | Update reaktif chart tanpa reload hanya berharap; dead code menyesatkan                         |
| CHT-014    | P2       | Data Correctness             | CODE-CONFIRMED | MEDIUM     | `revenue-analytics.blade.php:15` + `DashboardChartApiController.php:36-49`                                                           | CHART-001                       | Fetch endpoint mengabaikan `companyId` (Executive mengetahui company, endpoint tidak)                                                                                                   | Chart after-filter berbeda dari chart awal bila `company_id` aktif                              |
| CHT-015    | P2       | Filter/State                 | CODE-CONFIRMED | HIGH       | `dashboardEcharts.js:789-841`                                                                                                        | CHART-001/002/003               | `fetchFilteredData` tanpa abort/sequence; rapid filter toggle → stale response                                                                                                          | Chart menampilkan hasil filter lama; race condition                                             |
| CHT-016    | P2       | Visual/Tokens                | CODE-CONFIRMED | HIGH       | `ExecutiveDashboardService.php:383,397,403,408`                                                                                      | CHART-007                       | Opsi ECharts mengandung hex hardcoded (`#18181B`, `#E4E4E7`, `#10B981`)                                                                                                                 | Tema dark tidak menyesuaikan warna chart advanced; inkonsistensi                                |
| CHT-017    | P2       | Resilience                   | CODE-CONFIRMED | HIGH       | `dashboardCharts.js:196-201`                                                                                                         | CHART-006                       | Payload update tidak memanggil `normalizeData` dengan struktur yang benar; data kosong → 0 bukan empty-state                                                                            | "No data" vs "0" tidak dibedakan; sparkline menampilkan garis datar menyesatkan                 |
| CHT-018    | P3       | Maintainability              | CODE-CONFIRMED | HIGH       | `dashboardEcharts.js:565,670,760`                                                                                                    | Engine                          | Tiga builder (`waterfall`, `heatmap`, `sparkline`) tidak pernah dipasang                                                                                                                | Dead code; biaya pemeliharaan & kebingungan                                                     |
| CHT-019    | P3       | Visual UX                    | CODE-CONFIRMED | MEDIUM     | `dashboardEcharts.js:564-...` `buildHeatmapOption` & `bridge-and-demand:186`                                                         | Heatmap                         | Duplikasi heatmap CSS vs ECharts heatmap yang tidak dipakai                                                                                                                             | Konsistensi desain & dua sumber kebenaran tampilan                                              |
| CHT-020    | P3       | Performance                  | SUSPECTED      | LOW        | `DashboardOverviewQueryService.php` + `ExecutiveDashboardService.php`                                                                | Dashboard load                  | Beberapa query agregasi berat per request (cogsMap, salesMix, product economics) tanpa cache terukur                                                                                    | SLA <200ms tidak terverifikasi tanpa profiling                                                  |
| CHT-021    | P3       | Maintainability              | CODE-CONFIRMED | HIGH       | `dashboardCharts.js:191` `payload.data                                                                                               |                                 | payload`                                                                                                                                                                                | Engine                                                                                          | Kontrak payload ambigu (envelope vs data) di beberapa listener | Fragile contract; bug regresi mudah |

> Catatan koreksi: klaim awal bahwa `setMetricType` meng-overwrite payload dengan envelope telah diverifikasi ulang dan **dibatalkan**. Endpoint `payment-volume` memang mengembalikan `{...,stacked_bar:{labels,series}}`, sehingga `chartData.stacked_bar` tetap valid. Cacat sesungguhnya pada mode Tx adalah agregasi `day_tx` (lihat CHT-005).

---

## BAB 8 — DEEP FORENSIC ANALYSIS

### [CHT-001] — Gross Revenue memakai subtotal pre-diskon/pre-pajak dengan label pajak

**Severity:** P0
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-001 (Revenue Analytics), CHART-004 (Waterfall), CHART-006 (KPI sparkline gross), KPI Card "Gross Revenue"
**File:** `app/Modules/Reporting/Services/Providers/SalesAndPosMetricProvider.php` (318, 379); `app/Modules/Reporting/Services/DashboardOverviewQueryService.php` (183-184, 444-455); `resources/views/dashboard/partials/executive/kpi-grid.blade.php` (44-47)
**Line:** `318: COALESCE(SUM(subtotal_amount),0) as gross_sales`; `379: $net = $this->calculateNetSales($gross, $discounts, $returns)`; `kpi-grid.blade.php:47 "Incl. PB1 tax & service charge"`

**1. Bukti kode aktual**

```php
// SalesAndPosMetricProvider::computeAccrualDailySales
->selectRaw('... COALESCE(SUM(subtotal_amount), 0) as gross_sales, ...') // :318
...
$net = $this->calculateNetSales($gross, $discounts, $returns);          // :379 (gross - disc - return)
```

Komposisi baris order (verified `SalesOrderService.php:511-522,559-562`):

```php
$lineSub = qty × unit_price;              // subtotal (pre-diskon, pre-pajak)
$lineDisc = qty × unit_discount;
$lineTax  = (lineSub - lineDisc) × tax_rate;
$lineTot  = (lineSub - lineDisc) + lineTax;
$order->subtotal_amount = subtotal;      // SEBELUM diskon & pajak
$order->order_amount    = subtotal - discount + tax;
```

Lihat juga label UI: `kpi-grid.blade.php:47` → `Incl. PB1 tax & service charge`.

**2. Kondisi aktual**
Gross Series = `Σ subtotal_amount` = **revenue barang sebelum diskon dan sebelum pajak/service charge**. Net = Gross − diskon − retur. Namun UI menyatakan Gross _termasuk_ PB1 & service charge. Nilai tidak mengandung pajak sama sekali, dan service charge (`service_charge_amount`) tidak diagregasi sama sekali.

**3. Root cause**
`subtotal_amount` dipilih sebagai "gross" padahal semantiknya = line base pre-tax. Label KPI menyebut pajak/service (=kontradiksi). Tidak ada agregasi `tax_amount` + `service_charge_amount` untuk komponen gross yang benar bila memang ingin basis gross-inclusive.

**4. Failure scenario**
Order: subtotal Rp100.000, diskon 0, PB1 10% (Rp10.000), service 5% (Rp5.000), `order_amount` Rp115.000.

- Gross Revenue KPI menampilkan **Rp100.000** dengan keterangan "Incl. PB1 tax & service charge".
- Penjualan tunai di kasir/struk adalah **Rp115.000** (atau `order_amount`).
- Waterfall "Gross Sales" mulai dari 100.000, lalu "Net Sales" 100.000 → selisih nyata dengan kas/GL tidak dapat dijelaskan.

**5. Dampak pengguna**
Owner melihat Gross Revenue yang lebih kecil dari uang yang diterima kasir dan lebih kecil dari `order_amount`/GL — komponen pajak & service hilang dari "Gross".

**6. Dampak bisnis**
P&L waterfall, target attainment, dan analisis gross margin memakai basis salah; rekonsiliasi kas vs revenue gagal; keputusan laba/ekspansi berdasarkan angka understated.

**7. Bukti keterhubungan**
`computeAccrualDailySales` → `getRevenueSeries` (`DashboardOverviewQueryService.php:183-184`) → payload `gross_series` → `dashboardEcharts.buildRevenueOption` (`dashboardEcharts.js:231,307-308`) → ECharts "Gross Revenue". KPI grid membaca `revenue_series[].gross` (`kpi-grid.blade.php:16-17`). Waterfall membaca `k['gross_revenue']` yang berasal dari `grossSales` (`DashboardOverviewQueryService.php:87,444`).

**8. Cara reproduksi/verifikasi**
Statis: buat order dengan tax/service > 0, bandingkan `executiveData.kpi.gross_sales` vs `orders.order_amount`. Runtime aman: query read-only `SELECT order_amount - (subtotal_amount - discount_amount + tax_amount) FROM orders LIMIT 1;` (harus ≈ service_charge_amount). Tidak dilakukan demo karena runtime dilarang.

**9. Rekomendasi perbaikan**
Definisikan ulang `gross_sales` secara eksplisit. Jika "Gross Revenue" = nilai transaksi kotor termasuk pajak+service, gunakan `order_amount` atau `Σ(subtotal - discount + tax + service_charge)`. Jika yg dimaksud pre-tax revenue, perbaiki label menjadi "Gross Sales (excl. tax & service)". Jangan campur label "Incl. tax".

**10. Acceptance criteria**

- KPI Gross = `order_amount` (atau formula gross-inclusive yang terdokumentasi) untuk order berdiskon+pajak+service, selisih kalkulasi = 0.00.
- Label UI konsisten dengan formula (tes unit membandingkan kedua angka).
- Waterfall: `gross_sales == order_amount`-consistent; step subtotal `net_sales` = gross − diskon − retur (tanpa dobel).

---

### [CHT-002] — Definisi status order berbeda antar-dashboard (Executive vs Advanced Analytics)

**Severity:** P1
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-001 vs CHART-007; KPI Net Revenue
**File:** `SalesAndPosMetricProvider.php:324`; `SalesAnalyticsService.php:61`
**Line:** `324: whereIn('order_status', ['paid','completed'])` vs `61: where('order_status', OrderStatus::Paid->value)`

**1. Bukti kode aktual**

```php
// Executive path
->whereIn('order_status', ['paid', 'completed']);   // SalesAndPosMetricProvider.php:324
// Analytics path
->where('order_status', OrderStatus::Paid->value);  // SalesAnalyticsService.php:61 (hanya 'paid')
```

**2. Kondisi aktual**
Chart Executive memuat order `paid` **dan** `completed`. Chart Advanced Analytics trend hanya memuat `paid` (lalu _dapat_ memakai Net GLauthoritative jika jurnal POSTED ada, `ft:177-183`). Untuk order berstatus `completed`, mereka dihitung di satu layar dan tidak di layar lain.

**3. Root cause**
Tidak ada satu konstanta "status penjualan final" bersama; dua service memilih set status berbeda.

**4. Failure scenario**
Cabang memiliki order yang selesai (completed). Dashboard Executive menampilkan Net Rp X. Analytics Sales menampilkan Rp 0 (atau hanya komponen GL) — angka berbeda untuk periode identik.

**5. Dampak pengguna**
Manager membandingkan dua dashboard dan melihat delta yang tidak dijelaskan; kepercayaan data turun.

**6. Dampak bisnis**
Keputusan sales growth/forecast tidak konsisten; rekonsiliasi GL hanya di satu jalur.

**7. Bukti keterhubungan**
`DashboardOverviewQueryService` → `computeAccrualDailySales` (paid+completed) vs `AdvancedAnalyticsDashboard::render` → `SalesAnalyticsService::getSalesTrend` (paid-only).

**8. Cara reproduksi/verifikasi**
Statis: bandingkan SQL dua jalur; cek enum OrderStatus. Runtime read-only: hitung `SELECT order_status, COUNT(*) FROM orders GROUP BY order_status` lalu bandingkan jumlah tiap dashboard.

**9. Rekomendasi perbaikan**
Extract canonical `SalesStatusSet::FINAL` (mis. `[paid, completed]`) dan gunakan di SEMUA jalur (Executive, Analytics, Heatmap, Drilldown). Pastikan `voided/cancelled` dikecualikan eksplisit.

**10. Acceptance criteria**

- Satu konstanta status dipakai ≥ di semua jalur; test integritas membandingkan TOTAL net dari minimal dua jalur untuk data fixture dengan order `completed` → selisih 0.00.
- Drilldown date/hour/report memakai set yang sama.

---

### [CHT-003] — Granularity & period tidak berfungsi/tersinkron

**Severity:** P1
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-001; semua chart period-mandiri
**File:** `revenue-analytics.blade.php:11-19`; `dashboardEcharts.js:794-797`; `DashboardChartApiController.php:36-37`; `DashboardOverviewQueryService.php:131-220`
**Line:** `794-797 setGranularity`; `API :36-37` `period/granularity` → `getRevenueSeries` (menghiraukan `granularity`)

**1. Bukti kode aktual**

```js
async setGranularity(g){ this.granularity = g; await this.fetchFilteredData(); }   // :794-797
// URL mengirim granularity, tetapi:
```

```php
$data = $this->overviewQueryService->getRevenueSeries($tenantId,$storeId,$period,$granularity,$hasMargin); // :43-49
// getRevenueSeries(...) tidak pernah memakai $granularity untuk bucket; selalu loop harian :176-209
```

**2. Kondisi aktual**
Tombol Daily/Weekly/Monthly mengirim `granularity` tetapi backend tetap mengembalikan deret **harian** (loop `addDay()`). `period` header (navigasi `wire:navigate`) mengubah seluruh halaman, tetapi chart per-panel `period` (7D/14D/30D) berdiri sendiri; tidak ada sinkronisasi, dan fetch chart tidak mengubah header.

**3. Root cause**
`granularity` diterima tetapi di-drop di service; tidak ada event state global antar-chart.

**4. Failure scenario**
Pilih "Monthly" → chart tetap 30 titik harian (bukan 1-2 bulan). Ganti header ke 7D, tetapi chart payment masih 30D → deretnya tak sepadan.

**5. Dampak pengguna**
Filter granularity tampak berfungsi tapi hasil tidak berubah; dashboard menampilkan beberapa periode sekaligus.

**6. Dampak bisnis**
Analisis tren bulanan salah; owner salah membaca seasonality.

**7. Bukti keterhubungan**
Blade `dashboardEcharts({type:'revenue',granularity:'daily'})` → `setGranularity` → `fetchFilteredData` → endpoint `revenue-series` → `getRevenueSeries` (ignor granularity).

**8. Cara reproduksi/verifikasi**
Statis: trace nilai variabel model. Runtime: klik goncang — tidak dilakukan. Bisa diverifikasi unit test call `getRevenueSeries(...,'weekly')` → assert `count(labels)` sesuai bucket mingguan.

**9. Rekomendasi perbaikan**
Implementasikan bucket weekly/monthly di `getRevenueSeries` (GROUP BY ISO week / month dengan format label), atau hapus tombol. Sinkronkan `period` melalui satu Alpine store (`Alpine.store('dashPeriod')`) agar semua chart + header memakai periode sama.

**10. Acceptance criteria**

- `granularity='monthly'` → jumlah label == jumlah bulan dalam rentang; `weekly` == jumlah minggu.
- Mengubah periode header mengkonsistenkan semua chart + drilldown (assert URL period sama di tiap fetch).

---

### [CHT-004] — Otorisasi cabang tidak konsisten (Analytics Livewire & Outlet Comparison)

**Severity:** P1
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-007, CHART-008, CHART-009, CHART-010; drilldown
**File:** `AdvancedAnalyticsDashboard.php:43-44,179-194`; `DashboardOperationsQueryService.php:157-171,179`; `DashboardChartApiController.php:189-196`
**Line:** `103: $orderQuery->where('store_id',$storeId)`; `171: stores = all tenant stores`; `179: orderDailyRows tanpa filter store`

**1. Bukti kode aktual**

```php
#[Url(history:true)] public ?int $selectedStoreId = null;   // :44 — user-supplied
...
$salesService->getSalesTrend($start,$end,'daily',$this->selectedStoreId); // :198
```

`AdvancedAnalyticsDashboard::boot()` (`:70-79`) hanya mem-verifikasi role (`Owner/Manager/Admin`), **tidak** memanggil `$user->canAccessStore($this->selectedStoreId)`. `getOutletComparison(int $tenantId, string $period, ...)` (`:157`) **tidak** menerima `$storeId`, lalu:

```php
$orderDailyRows = DB::table('orders')->where('tenant_id',$tenantId)
    ->whereBetween('order_date',...)  // :179 — SEMUA cabang tenant
```

Serta `getDemandHeatmap`/`resolveAuthorizedStoreId` fallback:

```php
return (int) $allowed[0]; // :196 — branch switch bila user multi-cabang tanpa active store
```

**2. Kondisi aktual**
`selectedStoreId` berasal dari URL dan langsung dipakai di query tanpa cek otorisasi per-cabang. Tabel outlet selalu menampilkan seluruh cabang tenant alpha terlepas user dibatasi 1 cabang.

**3. Root cause**
Inkonsistensi kontrol: `DashboardChartApiController` punya `resolveAuthorizedStoreId` (fail-closed), tetapi Livewire Analytics dan `DashboardOperationsQueryService` tidak.

**4. Failure scenario**
Manager cabang A (auntentikasi) menyetel `?selectedStoreId=99` (cabang B, tenant sama, bukan cabangnya) → `getSalesTrend` menampilkan data cabang B; tab outlet menampilkan revenue cabang B/C dst.

**5. Dampak pengguna**
Data lintas-cabang yang tidak berhak dilihat; risiko _branch leakage_; juga _cross-branch_ yang tidak disengaja.

**6. Dampak bisnis**
Pembocoran kinerja cabang antar-manager; risiko konflik komersial & kepatuhan desain multi-tenant.

**7. Bukti keterhubungan**
`#[Url] selectedStoreId` → `getSalesTrend(storeId)` → `orders.store_id`; `getOutletComparison` → `stores` seluruh tenant + `orders` seluruh tenant.

**8. Cara reproduksi/verifikasi**
Statis: trace setiap `selectedStoreId` ke query tanpa `canAccessStore`. Runtime read-only (aman): login user dengan assignment 1 cabang, set `?selectedStoreId=<cabang lain>` → cek payload service tidak 403. Tidak dilaksanakan.

**9. Rekomendasi perbaikan**
`boot()/updatedSelectedStoreId()` di Livewire wajib `abort_unless($user->canAccessStore($this->selectedStoreId),403)`. `getOutletComparison` terima `?int $storeId` dan terapkan filter; bila tidak berhak → filter ke cabang otorisasi. Samakan dengan `resolveAuthorizedStoreId`.

**10. Acceptance criteria**

- Request `selectedStoreId` tidak sah → 403 (test feature).
- Outlet table untuk user satu cabang hanya berisi 1 baris (test assert).
- Semua jalur chart menolak store di luar `canAccessStore`.

---

### [CHT-005] — Mode "Tx" stacked bar menghitung order ganda (split payment)

**Severity:** P1
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-002 (Payment Method Volume, mode Tx)
**File:** `DashboardOverviewQueryService.php:246-252,276-283,311-314`
**Line:** `250: COUNT(DISTINCT o.id) as day_tx`; `282: 'tx' => ... + day_tx`; `311-314: $stackedX[] = $dayData[$cat]['tx']`

**1. Bukti kode aktual**

```php
->select('o.order_date','p.payment_method',
  DB::raw('COUNT(*) as day_payments'),
  DB::raw('COUNT(DISTINCT o.id) as day_tx'), ...) // :250
...
$dailyMap[$dr->order_date][$cat]['tx'] = ... + (int) $dr->day_tx;  // :282
$stackedQris[] = (float) ($dayData['QRIS']['tx'] ?? 0); ...          // :311-314
```

**2. Kondisi aktual**
`day_tx` = DISTINCT order **per metode per hari**. Saat satu order dibayar split (cash + QRIS), order itu masuk di dua metode. Menjumlah semua metode pada hari yang sama → order yang sama terhitung 2×. Selain itu `count` agregat = `day_payments` (COUNT baris payment), bukan order.

**3. Root cause**
Grain agregasi salah: metrik "jumlah transaksi" seharusnya `COUNT(DISTINCT order)` pada seluruh metode, bukan jumlah per-metode.

**4. Failure scenario**
100 order, 10 di antaranya split (cash+QRIS) → mode Tx menampilkan total stacked = 110 sementara KPI Transaksi = 100.

**5. Dampak pengguna**
Angka volume "Tx" di chart payment ≠ KPI "Transactions".

**6. Dampak bisnis**
Keputusan channel mix & staffing didasari volume yang inflated.

**7. Bukti keterhubungan**
`buildStackedBarOption` `metricType==='transactions'` (`dashboardEcharts.js:359,442-453`) → payload `stacked_bar.series[].values` (dari :311-314) → ECharts.

**8. Cara reproduksi/verifikasi**
Unit test: fixture 2 order, 1 split → assert total Tx = 2 (bukan 3). Statis jelas.

**9. Rekomendasi perbaikan**
Mode Tx: hitung `COUNT(DISTINCT order)` per hari untuk total, dan untuk per-metode gunakan **alokasi** (jumlah payment per metode) tanpa diklaim "order". Ganti label `tx`→`payments` bila memang daily payment count. Dokumentasikan semantik.

**10. Acceptance criteria**

- Untuk fixture split-payment: total Tx == KPI transaksi (testsuite).
- Tooltip mode Tx == total mode Revenue dalam hal (order|payment) naming yang konsisten.

---

### [CHT-007] — Drilldown Payment & Date: total/order status tidak cocok dengan chart

**Severity:** P1
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** drilldown payment-method (CHART-002), date drilldown (CHART-001)
**File:** `DashboardDrilldownQueryService.php:248-253,260`; `:31-34`
**Line:** `260: $txCount = (clone $query)->count();` (count baris payment); `:253 whereIn('p.payment_method',$methodMatches)` tanpa `o.order_status`

**1. Bukti kode aktual**

```php
$query = DB::table('payments as p')->join('orders as o', ...)
  ->whereIn('p.status',['captured','success'])
  ->whereBetween('o.order_date',[...])
  ->whereIn('p.payment_method',$methodMatches);      // :253  ← tanpa whereIn o.order_status
$txCount = (clone $query)->count();                 // :260  ← COUNT baris payment
```

Chart utama `.getPaymentMethodBreakdown` memakai `whereIn('o.order_status',['paid','completed'])` (`DashboardOverviewQueryService.php:239`).

**2. Kondisi aktual**
Drilldown payment menghitung semua order (termasuk `pending`, `voided`) yang punya payment berstatus captured/success, dan `txCount` menghitung jumlah baris payment (split → 2). Chart utama membatasi status order dan memakai `COUNT(DISTINCT o.id)`.

**3. Root cause**
Filter status order tidak disalin ke drilldown; `txCount` memakai grain payment.

**4. Failure scenario**
Order dengan 2 leg payment → klik bar metode → drawer "tx_count" = 2, sedangkan chart utama menghitung 1 transaksi. `total_volume` di drilldown = jumlah SUM(p.amount) yang mungkin **melebihi** Net Sales (karena pajak/service masuk payment amount).

**5. Dampak pengguna**
Drilldown tidak cocok dengan bar yang diklik (C2/C3 FAIL).

**6. Dampak bisnis**
Investigasi operasional kasir tidak dapat dipercaya saat rekonsiliasi.

**7. Bukti keterhubungan**
`dashboardEcharts` click → `open-dashboard-drilldown` → `handleDrilldown` → `GET drilldown/payment-method` (`executive-workspace.blade.php:238-256`) → response `summary.tx_count/total_volume`.

**8. Cara reproduksi/verifikasi**
Statis: bandingkan predicate query chart vs drilldown. Unit: fixture split → assert tx_count drilldown == chart order count.

**9. Rekomendasi perbaikan**
Samakan predicate (`whereIn o.order_status FINAL`), gunakan `COUNT(DISTINCT o.id)` untuk tx_count, dan pisahkan `total_payments` (Σp.amount) vs `total_net_sales` (order) dengan label eksplisit.

**10. Acceptance criteria**

- Klik bar → `summary.total_volume` == bar value (mode revenue) ±0.00; `tx_count` == jumlah order bar.
- Fixture split-payment tidak menggandakan order.

---

### [CHT-008] — Waterfall Bridge: double-decrement & COGS tidak berbasis BOM

**Severity:** P1
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-004 Revenue-to-Gross-Profit Waterfall; laporan profitabilitas
**File:** `DashboardOverviewQueryService.php:447-460`; `dashboardEcharts.js:565-597` (builder tak terpakai); `bridge-and-demand.blade.php:8-10,78-99`
**Line:** `447: $net = k['net_revenue']`; `453/454: discounts/returns sebagai deduction`; `459: cogs deduction`

**1. Bukti kode aktual**

```php
$steps = [
 ['step'=>'gross_sales','amount'=>$gross, 'type'=>'start'],
 ['step'=>'discounts','amount'=>-abs($disc),'type'=>'deduction'],
 ['step'=>'voids_returns','amount'=>-abs($ret),'type'=>'deduction'],
 ['step'=>'net_sales','amount'=>$net,'type'=>'subtotal'],   // :455 = gross-disc-ret (SUDAH final)
 ['step'=>'cogs','amount'=>-abs($cogs),'type'=>'deduction'],
 ['step'=>'gross_profit','amount'=>$profit,'type'=>'final'], // :460 = net - cogs
];
```

`$profit` berasal dari `k['gross_profit']` = `calculateGrossProfit(net,cogs)` (`DashboardOverviewQueryService.php:68`).

**2. Kondisi aktual**
Dalam representasi waterfall, jika pengguna menjumlahkan langkah berurutan: Gross − Discount − Return = Net; kemudian **Net − COGS = Profit**. Akan tetapi `gross_profit` juga = `net − cogs`. Secara logis benar dalam label `subtotal` (Net = gross−disc−ret). **Namun** chart me-render Net sebagai bar _full value_ (`type subtotal`), bukan nilai bridging; dan `cogs` dihitung dengan `COALESCE(hpp_snapshot, products.standard_cost)` (fallback ke HPP standar produk, bukan BOM), sehingga Profit = net − fallback COGS, bukan HPP resep/BOM yang diklaim label user (`Recipe BOM valuation ... PSAK` pada volume-profitability.blade.php:174). Selain itu bar "Gross Profit" bukan hasil penjumlahan waterfall visual (kerana net bar = full subtotal), maka angka bisa _tampak_ meloncat.

**3. Root cause**
Nilai `Net Sales` final = gross − disc − ret; waterfall secara visual memberi bar penuh untuk Net (bukan delta), sehingga perceived bridge meloncat. COGS basis fallback `products.standard_cost` ≠ HPP BOM. Untuk mode final profit, tidak ada bar "Gross Profit = Net − COGS" yang menutup secara aritmetika visual.

**4. Failure scenario**
Gross 100, Disc 10, Ret 5 → Net 85. Bar: Gross(100), Disc(−10), Ret(−5), Net(85 **full**) → visual seolah total turun 100+10+5=115 tetapi label Net 85. Lihat juga `grossVal = steps[0]` lalu persentase diskon dihitung dari gross; bar `type='subtotal'` dirender `bg-foreground` dengan width `abs(net)/gross = 85%` (bukan 100). Kebingungan.

**5. Dampak pengguna**
Owner salah memahami "bridge" revenue → profit. % pada tiap bar dapat membingungkan setelah langkah subtotal.

**6. Dampak bisnis**
Laporan bridge profitabilitas tidak dapat dipakai untuk penjelasan margin; dapat memicu keputusan harga/potongan yang salah.

**7. Bukti keterhubungan**
`getRevenueWaterfallBridge` steps → `bridge-and-demand.blade.php:78-99` (x-for step) → bar width & percent; klik step → `getWaterfallStepDrilldown` (`:307-324`).

**8. Cara reproduksi/verifikasi**
Unit: untuk gross=100,disc=10,ret=5,cogs=60 → assert sum(deductions)+net == gross (true) dan **profit == net − cogs**, serta bar Net dirender 100% (bridge). Assert `cogs` berasal BOM bila tersedia.

**9. Rekomendasi perbaikan**

- Render subtotal/final sebagai **bar penuh** dan intermediate sebagai delta; atau pakai chart floating ECharts (`stack:base+amount`) jika perlu.
- Ganti COGS fallback: gunakan HPP BOM (recipe material) sebagai sumber utama; `products.standard_cost` hanya fallback eksplisit dengan label.
- Hapus double-label % berbasis gross pada step final.

**10. Acceptance criteria**

- Dijumlahkan secara berurutan, Gross − Disc − Ret − COGS = Gross Profit (assert 0.00).
- COGS sumber BOM jika ada resep; jika fallback tercatat di payload `cogs_source`.
- Tidak ada bar Net >100% atau subtitle kontradiktif.

---

### [CHT-009] — Heatmap memakai `created_at` (WIB) + filter `order_date` + perilaku multi-driver

**Severity:** P1
**Verification:** CODE-CONFIRMED (SQL); SUSPECTED (hasil per-driver)
**Confidence:** HIGH (logika), MEDIUM (driver)
**Affected chart/module:** CHART-005 Heatmap
**File:** `DashboardOperationsQueryService.php:33-34,39-58`
**Line:** `:34 whereBetween('order_date')`; `:41 CONVERT_TZ(created_at,+00,+07)`; `:45 datetime(created_at,'+7 hours')`; `:57 SUM(order_amount)`

**1. Bukti kode aktual**

```php
->whereIn('order_status',['paid','completed'])
->whereBetween('order_date', [$start->toDateString(), $end->toDateString()]) // :34
...
$timeExpr = "CONVERT_TZ(created_at,'+00:00','+07:00')";  // mysql :41
$dayExpr  = "WEEKDAY(...)"; $hourExpr="HOUR(...)";
// sqlite :45 datetime(created_at,'+7 hours'); else EXTRACT(DOW/HOUR from created_at)
```

**2. Kondisi aktual**
Filter tanggal memakai `order_date` (kolom tanggal bisnis), tetapi pengelompokan hari/jam memakai `created_at` (timestamp UTC → WIB). Untuk order yang melewati tengah malam (created_at hari berikutnya WIB, order_date hari ini), data akan jatuh di sel hari/jam berbeda dari `order_date`. SQLite/pg branch juga tidak identik dengan MySQL.

**3. Root cause**
Dua sumbu waktu berbeda (filter vs grouping) tanpa normalisasi; SQL raw tidak portabel.

**4. Failure scenario**
Order dibuat 23:59 WIB tanggal 1, order_date tanggal 1; `created_at` UTC = tanggal 2 07:59?/atau WIB 23:59. Heatmap MySQL memakai WIB dari created_at → sel hari/jam tanggal 1 23:00. Jika order_date ter-simpan UTC/tanggal DB lain, mismatch. Pada SQLite, `datetime(created_at,'+7 hours')` bila created_at disimpan UTC (default Laravel) → WIB; jika kolom disimpan lokal → geser 7 jam. Karena tidak ada verifikasi format penyimpanan per driver, hasil beda driver SUSPECTED.

**5. Dampak pengguna**
Peak/quiet hour dan dayparts bisa salah per lokasi DB atau order midnight.

**6. Dampak bisnis**
Staffing shift & promo jam berdasarkan heatmap yang salah.

**7. Bukti keterhubungan**
`getDemandHeatmap` cells → `bridge-and-demand.blade.php:160-207` (grid 7×15) → drill `getHourlyOrdersDrilldown` (juga memakai `created_at` :155-156, `order_date` :153).

**8. Cara reproduksi/verifikasi**
Read-only: `SELECT order_date, created_at FROM orders ORDER BY created_at DESC LIMIT 5;` compare jam. Assert WIB hour == HOUR(created_at+07). Tidak dijalankan runtime.

**9. Rekomendasi perbaikan**
Normalisasi seluruh bucket ke `order_date` + `order_time`/`completed_at` WIB (kolom tersimpan) atau aplikasi Carbon (dilakukan di PHP per baris bila dataset kecil). Hilangkan raw SQL per-driver; gunakan builder Carbon.

**10. Acceptance criteria**

- Heatmap sel hari/jam konsisten dengan `order_date` (sesuai tanggal bisnis) di seluruh driver.
- Order di 23:59 WIB jatuh di hari & jam yang benar.
- Test dengan fixture order lintas midnight.

---

### [CHT-010] — Heatmap "Revenue" toggle tidak mengubah data/intensitas

**Severity:** P1
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-005
**File:** `bridge-and-demand.blade.php:116-151`; `DashboardOperationsQueryService.php:68,100`
**Line:** `:139 metric='transactions'` / `:145 metric='revenue'`; service `:68 val = metric === 'revenue' ? rev : tx`

**1. Bukti kode aktual**

```blade
@click="metric='transactions'" ... @click="metric='revenue'"   // hanya ubah x-data lokal
<span x-show="metric==='transactions'"> tx </span><span x-show="metric==='revenue'">Rp k/M</span>
```

Service `getDemandHeatmap` menerima `string $metric='transactions'`, tetapi **Blade** selalu memanggil dengan default (tidak kirim metric; dashboard `:219` `getDemandHeatmap($tenantId,$storeId,$period)`). Intensitas `:100` = `activeVal/max` dengan `activeVal` dari `metric` (default tx).

**2. Kondisi aktual**
Toggle di UI hanya mengganti teks (tx vs Rp) untuk nilai sel yang sudah disediakan; **intensitas warna** selalu dihitung berdasarkan `transactions` karena backend dipanggil tanpa argumen metric. Ketika mode Revenue, `$cell['intensity']` tetap berarti tx → warna menyesatkan (sel dengan revenue tinggi tapi tx rendah terlihat pucat).

**3. Root cause**
Sumber data tunggal dipakai untuk dua metrik; tidak ada endpoint/refetch atau dua nilai intensitas.

**4. Failure scenario**
Hari dengan 1 transaksi besar (Rp5jt) dan hari 50 tx kecil → mode Revenue menampilkan teks Rp5jt tetapi warna sel tidak sesuai (intensitas tx).

**5. Dampak pengguna**
Warna heatmap bertentangan dengan angka saat mode revenue.

**6. Dampak bisnis**
Analisis density salah.

**7. Bukti keterhubungan**
`x-data` (`:116`) → `@click metric` → cells rendered `:186` intensity; service payload `:93-101`.

**8. Cara reproduksi/verifikasi**
Static: var `metric` tidak pernah dikirim ke server. Runtime: switch ke Revenue → warna `style` tidak berubah.

**9. Rekomendasi perbaikan**
Backend harus return `intensity_tx` dan `intensity_rev` (dua normalisasi), atau sediakan endpoint metric; Blade memilih intensitas sesuai metric aktif. Atau panggil ulang server saat toggle.

**10. Acceptance criteria**

- Mode revenue → warna sel dihitung dari revenue share (assert `intensity_rev` dipakai); peak/quiet mengikuti metrik.
- Uji fixture dengan funds tinggi vs count tinggi.

---

### [CHT-011] — ECharts ARIA tidak aktif (modul `aria` tidak di-import)

**Severity:** P2
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** Semua ECharts (CHART-001/002/003/007)
**File:** `erpChart.js:8-41,218-221`; `dashboardEcharts.js:219-225`; `node_modules/echarts/lib/component/aria/` (tersedia, tidak di-import)
**Line:** `loadEcharts` imports: line, bar, heatmap, title, tooltip, grid, legend, visualMap, canvas — **tanpa** `aria`; `applyDesignTokens :218-221 merged.aria={enabled:true}`
**1. Bukti kode aktual**

```js
import("echarts/lib/component/aria/install.js"); // TIDAK ADA; komentar: tidak butuh
merged.aria = { enabled: true, ...(merged.aria || {}) }; // :218-221
```

ECharts hanya mengaktifkan ARIA jika modul `aria` di-register (`echarts.use(aria.install)`). Tanpa registrasi, `aria.enabled` **no-op**.

**2. Kondisi aktual**
Opsi chart berisi `aria.enabled`, tetapi ECharts tidak mengenalnya (tidak ada komponen). Hanya atribut `role="img"`/`aria-label` generic pada kontainer (`:97-103`) yang ditambahkan.

**3. Root cause**
Registrasi modul komponen `aria` hilang dari dynamic loader.

**4. Failure scenario**
Screen reader membaca "Analytics chart" tanpa ringkasan data/nilai; klaim WCAG AAA di header file tidak terpenuhi.

**5. Dampak pengguna**
Pengguna low-vision/blind tidak memperoleh narasi data grafik.

**6. Dampak bisnis**
Kepatuhan a11y lemah; risiko tuntutan aksesibilitas.

**7. Bukti keterhubungan**
`loadEcharts` → `echarts.use([...])` (list) → `dashboardEcharts`/`erpChart` `setOption(aria)`.

**8. Cara reproduksi/verifikasi**
Static: cek import list; cek `echarts.getMap`/registry. Runtime: inspect DOM role tree ECharts (aria-description) — tidak dijalankan.

**9. Rekomendasi perbaikan**
Tambahkan `import('echarts/lib/component/aria/install.js')` dan `core.use(aria.install)` di `loadEcharts`. Sediakan `aria.label`/`aria.description` per chart (isi dengan ringkasan data).

**10. Acceptance criteria**

- Modul aria in `use`. ECharts menghasilkan `aria-*` pada canvas container (assert dom).
- `aria-label`/`description` berisi ringkasan nilai utama.

---

### [CHT-012] — Sparkline memakai `--accent` (background token) → garis tidak terlihat

**Severity:** P2
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-006 (Net, Profit)
**File:** `resources/views/dashboard/partials/executive/kpi-grid.blade.php:70,137`; `resources/css/tokens.css` (--accent)
**Line:** `:70 strokeColor: 'var(--accent)'`; `:137 strokeColor: 'var(--accent)'`

**1. Bukti kode aktual**

```blade
x-data="dashboardChart({ type:'sparkline', data:@js($netSpark), options:{ strokeColor:'var(--accent)' } })" // line 70
x-data="dashboardChart({ type:'sparkline', data:@js($profitSpark), options:{ strokeColor:'var(--accent)' } })" // 137
```

```css
/* tokens.css */
--accent: #ececef; /* light bg */
--accent: #32323a; /* dark bg */
```

`resolveColorToken` mengembalikan raw `var(--accent)` (regex valid) → SVG stroke = warna latar kartu.

**2. Kondisi aktual**
Garis sparkline Net & Profit berwarna hampir sama dengan background kartu (#ECECEF light / #32323A dark) → kontras sangat rendah.

**3. Root cause**
Salah memetakan token: `--accent` adalah token permukaan/latar, bukan warna data (`--chart-accent`, `--foreground`, `--success`).

**4. Failure scenario**
Kartu Net Revenue menampilkan sparkline yang hampir tak terlihat; user tidak melihat tren.

**5. Dampak pengguna**
Informasi tren hilang di kartu KPI utama.

**6. Dampak bisnis**
KPI card tidak informatif; keputusan tren short-term mati.

**7. Bukti keterhubungan**
`dashboardChart sparkline` (`dashboardCharts.js:677-716`) → `resolveColorToken('var(--accent)',0)` → `<path stroke>`.

**8. Cara reproduksi/verifikasi**
Static token compare; runtime: hitung kontras `#ECECEF` (#F?) vs background kartu (near 0). Bisa cek CSS variable values.

**9. Rekomendasi perbaikan**
Ganti `var(--accent)` → `var(--chart-accent)` (atau `var(--foreground)`) untuk garis sparkline; `--accent` hanya untuk border hover/state.

**10. Acceptance criteria**

- Kontras garis vs kartu ≥ 3:1 (WCAG non-text) di light & dark; token warna data bukan surface.
- Lint custom token-check memastikan sparkline pakai `--chart-*`.

---

### [CHT-013] — Event Livewire yatim untuk update chart (tidak ada dispatcher)

**Severity:** P2
**Verification:** CODE-CONFIRMED
**Confidence:** MEDIUM
**Affected chart/module:** engine `erpChart` & `dashboardCharts`; CHART-007
**File:** `erpChart.js:148-167`; `dashboardCharts.js:190-201`
**Line:** `:150 window.Livewire.on('update-chart-${chartId}', ...)`; `:191 this.$wire.on('update-dashboard-chart-${chartId}', ...)`
**1. Bukti kode aktual**

```js
window.Livewire.on(`update-chart-${chartId}`, (payload) => {...}); // erpChart
this.$wire.on(`update-dashboard-chart-${config.chartId}`, ...);    // dashboardCharts
```

Grep seluruh repo (`app`, `resources/views`) tidak menemukan `dispatch('update-chart-*')`, `dispatch('update-dashboard-chart-*')`, `$dispatch('update-...')`.

**2. Kondisi aktual**
Listener terpasang tetapi tidak ada producer → update chart "tanpa reload" yang diklaim tidak dapat berjalan via event Livewire. Update data chart Advanced Analytics hanya terjadi saat Livewire render ulang (morph) — yang dapat **dihancurkan** `wire:ignore` atau memicu re-init.

**3. Root cause**
Desain event-aware tidak diimplementasikan; `x-erp.chart` memakai `wire:ignore`, jadi morph Livewire tidak memperbarui chart.

**4. Failure scenario**
Ganti store/date di Analytics → data Livewire baru tersedia, tetapi `x-erp.chart` `wire:ignore` tidak di-render; listener yatim tidak dipicu → grafik tetap data lama (stale).

**5. Dampak pengguna**
Filter Advanced Analytics tampak berubah (data tabel) tetapi chart trend tetap nilai lama.

**6. Dampak bisnis**
Salah membaca tren pasca-filter.

**7. Bukti keterhubungan**
`x-erp.chart` (`chart.blade.php:16 wire:ignore`) → `erpChart listener`; tidak ada `$this->dispatch` di `AdvancedAnalyticsDashboard`.

**8. Cara reproduksi/verifikasi**
Static: grep dispatch. Runtime: ubah date preset di Analytics dan bandingkan garis — tidak dijalankan.

**9. Rekomendasi perbaikan**
Cabut `wire:ignore` (plot chart pakai `wire:ignore` tetapi bungkus data via `x-effect`/`Alpine.effect`), atau dispatch `update-chart-{id}` dari Livewire `$this->dispatch('update-chart-'.$id, options:...)` setelah render dan listen di `erpChart`. Hapus listener yatim atau implementasikan producer-nya.

**10. Acceptance criteria**

- Ubah filter → chart update tanpa re-init (test E2E / browser observer).
- No dead event listener (grep), `wire:ignore` teruji tidak menghalangi update.

---

### [CHT-006] — Copy subjudul chart tidak akurat (label "settlement"/"trajectory")

**Severity:** P3 · **Verification:** CODE-CONFIRMED · **Confidence:** MEDIUM
**File:** `volume-profitability.blade.php:29-30`; `revenue-analytics.blade.php:26-27`
**Bukti:** subjudul _"Daily settlement breakdown"_ (payment chart) sebenarnya menampilkan **payment amount per hari** (bukan settlement), dan _"Gross vs. net revenue trajectory"_ untuk series harian. **Dampak:** pembaca mengasosiasikan "settlement" dengan rekonsiliasi kas padahal tidak. **Rekomendasi:** sesuaikan copy atau istilah teknis ("payment mix per day"). **Acceptance:** copy konsisten dengan agregasi.

---

### [CHT-014] — Endpoint chart mengabaikan `companyId` (executive tahu company, API tidak)

**Severity:** P2
**Verification:** CODE-CONFIRMED
**Confidence:** MEDIUM
**Affected chart/module:** CHART-001 (saat `?company_id=` aktif)
**File:** `revenue-analytics.blade.php:11-19`; `DashboardChartApiController.php:32-52`
**Line:** mount `storeId`, tanpa `companyId`; `revenueSeries()` hanya kirim tenant/store

**1. Bukti kode aktual**

```blade
x-data="dashboardEcharts({type:'revenue', ... storeId:{{ $activeStoreId ?? 'null' }}})"  // tanpa companyId
```

```php
$data = $this->overviewQueryService->getRevenueSeries($tenantId,$storeId,$period,$granularity,$hasMargin); // tanpa companyId
```

**2. Kondisi aktual**
Data awal (`executiveData`) dihitung dengan `companyId` (`ExecutiveDashboardService:122`), tetapi fetch filter ke `revenue-series` tidak membawa `company_id`; `getRevenueSeries` menerima `?int $companyId = null` → filter company hilang.

**3. Root cause**
Parameter company context tidak diteruskan ke endpoint/frontend.

**4. Failure scenario**
Tenant multi-company: dashboard awal company A; klik filter 7D → chart dihitung lintas company.

**5. Dampak pengguna**
Setelah interaksi, angka berubah konteks.

**6. Dampak bisnis**
Laporan entitas legal salah.

**7. Bukti keterhubungan**
`DashboardController:109-124` → `executiveData.company_id` → endpoint tidak memakainya.

**8. Cara reproduksi/verifikasi**
Static: compare parameter usage. Runtime: `?company_id=2` → filter → assert request payload includes company.

**9. Rekomendasi perbaikan**
Teruskan `company_id` (authorized — validasi tenant/company ownership) di mount dan endpoint; simpan konteks di URL.

**10. Acceptance criteria**

- Interaksi filter mempertahankan `company_id`; test query builder memastikan `where company_id`.

---

### [CHT-015] — Race condition: fetch tanpa abort/sequence

**Severity:** P2
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-001/002/003
**File:** `dashboardEcharts.js:789-841`
**Line:** `:823-834 fetch`; tidak ada `AbortController` / `requestSeq`
**1. Bukti kode aktual**

```js
async fetchFilteredData(){ this.loading=true;
  const res = await fetch(url,{headers:{Accept:'application/json'}});
  if (res.ok){ this.chartData = await res.json(); this.renderCurrentChart(); }
}
```

Tidak ada token urutan; response yang datang lebih lambat (mis. 30d > 7d) akan menimpa hasil 7d.

**2. Kondisi aktual**
Klik cepat 7D→14D→30D menghasilkan response tidak berurutan; yang terakhir datang menimpa graph meski filter terakhir berbeda.

**3. Root cause**
Tidak ada cancellation/sequencing.

**4. Failure scenario**
Koneksi lambat; klik 7D lalu 30D; response 30D tiba, lalu response 7D (stale) tiba terakhir → chart 7D padahal filter UI=30D.

**5. Dampak pengguna**
Chart vs filter tidak sinkron; desync.

**6. Dampak bisnis**
Interpretasi periode salah.

**7. Bukti keterhubungan**
`setPeriod/setGranularity/setMetricType` → `fetchFilteredData`.

**8. Cara reproduksi/verifikasi**
Conceptual race: throttle network, rapid clicks; not run. Static sufficient for CODE-CONFIRMED.

**9. Rekomendasi perbaikan**
Gunakan `AbortController` per fetch (abort previous) + `requestSeq` compare sebelum render.

**10. Acceptance criteria**

- Rapid filter change → chart = last selection (test).

---

### [CHT-016] — Hex hardcoded pada opsi chart Advanced (theme reliance)

**Severity:** P2
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-007
**File:** `ExecutiveDashboardService.php:383,397,403,408`
**Line:** `:383 '#18181B'`; `:397 '#E4E4E7'`; `:403 '#10B981'`; `:408`
**1. Bukti kode aktual**

```php
'itemStyle'=>['color'=>'#18181B']; areaStyle color rgba(24,24,27); // :383-392
splitLine lineStyle color '#E4E4E7' // :397
margin line color '#10B981' // :408
```

Sementara `erpChart.applyDesignTokens` hanya meng-override `itemStyle.color` jika nilainya `'#18181B'/'#09090B'` (:322), dan **tidak** mengganti warna line `#10B981` (margin), splitLine `#E4E4E7`, maupun areaStop rgba.

**2. Kondisi aktual**
Dark mode: garis area Net memakai hex ink gelap hampir tidak terlihat di background gelap; margin line hijau terang kontras ok tapi tema tidak konsisten. Klaim token komplian gagal.

**3. Root cause**
Opsi dibuat di backend dengan hex, bukan token CSS; no re-theming.

**4. Failure scenario**
Toggle dark → chart Advanced: area gelap di latar gelap.

**5. Dampak pengguna**
Chart eye-strain / tidak terbaca.

**6. Dampak bisnis**
Konsistensi brand & aksesibilitas.

**7. Bukti keterhubungan**
Service payload → `x-erp.chart @js → erpChart setOption`.

**8. Cara reproduksi/verifikasi**
Static: hex muncul; applyDesignTokens tidak override `#10B981`/`#E4E4E7`.

**9. Rekomendasi perbaikan**
Kirim `colorToken` (`var(--chart-accent)` etc) atau bentuk options di frontend via `applyDesignTokens`; tukar hex hardcode.

**10. Acceptance criteria**

- Dark mode net/margin chart kontras ≥3:1; grep hex tak ditemukan di chart options.

---

### [CHT-017] — Sparkline/dashboardCharts: tidak ada distinguish "0" vs "No data" & normalize tidak jalan pada payload update

**Severity:** P2
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** CHART-006 & `dashboardCharts`
**File:** `dashboardCharts.js:190-201,677-716`
**Line:** `:193 this.chartData = payload.data || payload; this.normalizeData()` — normalize silang; `:681-685` rawVals empty → clear

**1. Bukti kode aktual**

```js
this.chartData = payload.data || payload; this.normalizeData(); render();
...
renderSparklineSvg(){ const rawVals=...; if(!rawVals||len===0){ innerHTML=''; return; } // :681-685
const vals = rawVals.map(v => Number.isFinite(Number(v))?Number(v):0);
```

Service returns zero-filled arrays untuk hari tanpa order (e.g. `computeSparklines`), sehingga empty vs nol tidak dapat dibedakan; sparkline zero-fill menghasilkan garis datar di 0 (menyesatkan "flat trend" padahal no data).

**2. Kondisi aktual**
KPI sparkline 7 hari akan menggambar garis datas datar untuk cabang tanpa transaksi (bukan empty state).

**3. Root cause**
Backend mengirim zero-fill; frontend tidak dapat membedakan.

**4. Failure scenario**
Cabang baru tanpa sales → sparkline garis rata di bawah, menyiratkan data stabil 0.

**5. Dampak pengguna**
Kesimpulan "penjualan flat 0" vs "belum ada aktivitas".

**6. Dampak bisnis**
Bias evaluasi launch.

**7. Bukti keterhubungan**
`computeSparklines` (`DashboardOverviewQueryService.php:573-596`) arrays zero; kpi-grid `@js` → dashboardChart.

**8. Cara reproduksi/verifikasi**
Static: no-marker path.

**9. Rekomendasi perbaikan**
Kirim `null` untuk hari tanpa data; frontend render gap + empty state "No data for period".

**10. Acceptance criteria**

- Data kosong memperlihatkan empty state, data semua 0 memperlihatkan baseline (assert visual).

---

### [CHT-018] — Dead chart builders (waterfall/heatmap/sparkline ECharts) & duplication

**Severity:** P3
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Affected chart/module:** engine
**File:** `dashboardEcharts.js:565-786`
**Line:** `buildWaterfallOption :565`, `buildHeatmapOption :670`, `buildSparklineOption :760`
**1. Bukti:** switch `buildOption` `:196-218` hanya reachable `type` yang dipakai (revenue/stacked-bar/profitability); grep `dashboardEcharts(` menunjukkan 3 mount.
**2. Root cause:** Fitur CSS menggantikan ECharts heatmap/waterfall/sparkline, builder tidak dimigrasi/dihapus.
**3. Dampak:** Pemeliharaan membingungkan; risiko regresi; dua sumber kebenaran (CSS vs ECharts).
**4. Rekomendasi:** Hapus atau hapus dari switch & dokumentasikan.
**5. Acceptance:** grep builder tidak ada; bundle size turun.

---

### [CHT-020 & CHT-021] — Performance (SUSPECTED) & kontrak payload ambigu

- **CHT-020 Performance:** `ExecutiveDashboardService::getMetrics` (`:122-225`) menjalankan beberapa full-scan agregat (`computeAccrualDailySales` ×2, `computeDailyCogsMap`, `getDemandHeatmap`, `getProductUnitEconomics`, `getSalesMix`, `getRecentTransactions`) + cache 180s. Apa SLA <200ms **tidak dapat diverifikasi tanpa profiling**. Klaim SLA di komentar controller (:20) tidak terbukti. **Rekomendasi:** profiling Laravel Debugbar/Telescope & index `orders(tenant_id, store_id, order_date, order_status)`.
- **CHT-021 Kontrak payload ambigu:** `payload.data || payload` (`dashboardCharts.js:193`) & `payload.options || payload` (`erpChart.js:152`) mengizinkan dua bentuk data; contractor mengirim `stacked_bar` envelope. Fragilkan; tetapkan schema JSON tunggal.

## BAB 9 — SECURITY DAN DATA INTEGRITY RISK ASSESSMENT

### 9.1 Risiko TERBUKTI (CODE-CONFIRMED)

| Risiko                                  | Bukti                                                                                                                                                                     | Status              |
| --------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------- |
| Analitik lintas-cabang (branch leakage) | `selectedStoreId` `#[Url]` tanpa `canAccessStore`; `getOutletComparison` tanpa scope (`AdvancedAnalyticsDashboard.php:44`, `DashboardOperationsQueryService.php:157-179`) | CODE-CONFIRMED (P1) |
| Inkonsistensi drilldown (cross-branch)  | `DashboardChartApiController::resolveAuthorizedStoreId` fallback `$allowed[0]` (:196) berbeda dengan cabang aktif header                                                  | CODE-CONFIRMED      |
| Salah agregasi finansial                | Gross basis `subtotal_amount`, COGS fallback, Waterfall inter-step                                                                                                        | CODE-CONFIRMED (P0) |
| Aggregasi volumeTx ganda                | split-payment double `day_tx`                                                                                                                                             | CODE-CONFIRMED      |
| Antarmetrik tidak konsisten             | status set `paid+completed` vs `paid`; heatmap `created_at` vs `order_date`                                                                                               | CODE-CONFIRMED      |
| Tenancy (tenant)                        | Semua query memakai `tenant_id` eksplisit; fail-closed `TenantContext::requireTenantId` — **TIDAK ada cross-tenant slope** teridentifikasi                                | PASS (statis)       |
| Misleading visualization                | heatmap intensity wrong conditional; sparkline `--accent`; gross/Net vs labels                                                                                            | CODE-CONFIRMED      |
| Insecure drilldown                      | status order tidak dipantau; tx grain payment                                                                                                                             | CODE-CONFIRMED      |
| Filter enforcement                      | granularity diabaikan; metric UI-only; period tidak sinkron                                                                                                               | CODE-CONFIRMED      |

### 9.2 Risiko memerlukan validasi tambahan

- **Cache isolation** (`ExecutiveDashboardService:107-114`): key berisi tenant/company/store/role/perm/period + `dash_ver` → secara statis benar; verifikasi **failover cache** dan `invalidateCache` (gap: inactive cache key `pos:dashboard:*` tidak ada di versi baru, `invalidateCache` :426-443 memakai key lama) → **SUSPECTED cache stale**.
- **XSS di tooltip:** seluruh formatter memakai `escapeHtml` untuk `axisValue`, `seriesName`, `it.color`, label (`dashboardEcharts.js:56-63,251-266,373-401,475-489,696-704`), dan string user (label) di `textContent` (dashboardCharts). Data label berasal dari server (date labels), bukan input user bebas. Tidak ditemukan sink `innerHTML` dengan nilai **non-escaped** user-controlled di chart; `innerHTML` untuk SVG hover (`dashboardCharts.js:633,639,650`) hanya memakai angka terformat. **Risiko XSS chart: LOW / tidak ditemukan exploitable path** — perlu review manual lebih lanjut untuk tooltip field lain.
- **Payload exposure:** drilldown recent tx mengirim `id`, `order_code`, `customer_name`, `store`, `amount` — perlu otorisasi per-user; `getDateSalesDrilldown` menampilkan 15 order (dengan customer) — layak untuk role `reports.view` (tidak diverifikasi).

### 9.3 Kesimpulan keamanan

- **Tenant isolation:** secara statis terpenuhi (predikat `tenant_id` konsisten; `Store::withoutTenantScope()` tetap difilter `tenant_id`).
- **Branch isolation:** **GAGAL** (CHT-004) pada jalur Analytics & Outlet; API endpoint **lebih baik** daripada Livewire.
- **XSS:** tidak ditemukan jalur eksploitatif di chart (escapeHtml + textContent); status **PARTIAL/aman**.
- **Cache:** key terisolasi tetapi invalidation menyentuh key legacy → perlu verifikasi.

---

## BAB 10 — QUALITY SCORECARD

Metode: `Weighted = Σ (score/5 × weight)`; weight: Data 25, Tenant/Branch 20, Lifecycle 15, Security/A11y 15, Visual 10, Performance 10, Maintainability 5.

### 10.1 Skor per chart (bobot)

| Chart         | Data(25) | Tenant(20) | Lifecycle(15) | Sec/A11y(15) | Visual(10) | Perf(10) | Maint(5) | Weighted |
| ------------- | -------- | ---------- | ------------- | ------------ | ---------- | -------- | -------- | -------- |
| CHART-001     | 1        | 3          | 4             | 2            | 3          | 3        | 4        | **2.45** |
| CHART-002     | 2        | 3          | 4             | 2            | 3          | 3        | 3        | **2.75** |
| CHART-003     | 2        | 3          | 4             | 2            | 3          | 3        | 3        | **2.75** |
| CHART-004     | 1        | 3          | 4             | 3            | 2          | 3        | 3        | **2.35** |
| CHART-005     | 2        | 3          | 4             | 2            | 2          | 3        | 2        | **2.55** |
| CHART-006     | 2        | 2          | 4             | 1            | 1          | 3        | 2        | **2.10** |
| CHART-007     | 3        | 1          | 2             | 2            | 3          | 2        | 2        | **2.30** |
| CHART-008-010 | 3        | 1          | 4             | 3            | 3          | 4        | 3        | **2.55** |

### 10.2 Skor agregat sistem

- Rata-rata tertimbang ≈ **2.48 / 5** (setara **NEEDS MAJOR IMPROVEMENT**, kualitatif "berfungsi tetapi cacat material").
- **Dimensi belum terverifikasi:** Performance (runtime profiling), Resilience (failure network), Responsiveness (viewport). Diberi skor provisional 3 (netral) — tidak boleh dianggap tervalidasi.

### 10.3 Critical Findings (tidak ditutupi rata-rata)

- **CHT-001 (P0)** — kesalahan basis Gross Revenue finansial. Skor sistem tidak merefleksikan dampak P0 ini; harus ditangani sebagai blocker utama.

---

## BAB 11 — PRIORITIZED REMEDIATION ROADMAP

### P0 — Immediate Containment

| Field             | Content                                                                                                                |
| ----------------- | ---------------------------------------------------------------------------------------------------------------------- |
| FIX-001 (CHT-001) | Gross Revenue basis + label                                                                                            |
| Records           | `SalesAndPosMetricProvider.php`, `DashboardOverviewQueryService.php`, `kpi-grid.blade.php`                             |
| Action            | Tetapkan formula `gross_sales` (order_amount/gross-inclusive) atau perbaiki label ke excl tax; agregasi service charge |
| Dependency        | Definisi bisnis dari product/finance owner (SUSPECTED ambiguity)                                                       |
| Risk              | Keputusan salah terus berlanjut                                                                                        |
| Acceptance        | gross == order_amount / formula; test fixture tax+service                                                              |
| Regression        | Unit MetricRegistry gross/net                                                                                          |

### P1 — Core Integrity & Reliability

- FIX-002 (CHT-002): shared `FINAL_STATUS` constant; test all paths.
- FIX-003 (CHT-003): implement granularity bucket + shared Alpine period store.
- FIX-004 (CHT-004): `canAccessStore` di Livewire & `getOutletComparison` store filter; tests 403.
- FIX-005 (CHT-005): distinct order count / metric semantics; split-payment test.
- FIX-006 (CHT-007): align drilldown predicate & count grain.
- FIX-007 (CHT-008): COGS BOM primary; waterfall arithmetic; test.
- FIX-008 (CHT-009): normalized WIB time columns / portable query.
- FIX-009 (CHT-010): dual intensity in payload or endpoint-metric; test.

### P2 — Product Quality & Platform

- FIX-010 (CHT-011): register aria module + per-chart aria label.
- FIX-011 (CHT-012): token `--chart-accent` for sparklines + contrast test.
- FIX-012 (CHT-013): wire Livewire chart update OR remove dead listener; `x-effect`.
- FIX-013 (CHT-014): propagate company_id.
- FIX-014 (CHT-015): AbortController + sequence.
- FIX-015 (CHT-016): tokenized ECharts options.
- FIX-016 (CHT-017): null for no-data + empty state.
- FIX-017 (CHT-020): profiling & composite indexes.

### P3 — Refinement

- FIX-018 (CHT-018): delete dead builders.
- FIX-019 (CHT-021): unify JSON schema contract (envelope vs data).
- FIX-020 (CHT-006 copy): label copy alignment.

**Urutan dependency:** FIX-001 → FIX-002 (definisi metrik sama) → FIX-008/009/010 (sumber data) → FIX-003/004/005/006/007 (perilaku) → FIX-011..016 (UI), FIX-017.

---

## BAB 12 — FINAL COVERAGE AND LIMITATIONS

1. **Seluruh repository relevan diperiksa?** Ya untuk discovery statis: `resources/js`, `resources/views` (semua file berchart), `app/Modules/Reporting` (services, controllers), `app/Livewire/Reports`, `routes`, `Migrations`, `resources/css/tokens.css`, `app/Modules/Sales` (money composition). **Tidak** diperiksa: seluruh modul lain (Sales pos pages) yang mungkin punya sparkline CSS yang belum di-deep trace — dicatat sebagai gap.
2. **Chart aktif ditemukan:** 10 family (≈16 representasi termasuk 6 sparkline).
3. **Ditrace end-to-end (statis):** 10/10 (semua dapat dipetakan lineage).
4. **Hanya statis:** 10/10 — tidak ada runtime.
5. **Belum diverifikasi:** seluruh perilaku runtime (rendering, network, a11y screen reader).
6. **Area belum diperiksa:** viewport responsiveness (tidak dijalankan), performance profiling.
7. **Pengujian tidak dijalankan:** PHPUnit, Playwright, build, DB — sengaja (safety).
8. **Perubahan working tree akibat audit:** TIDAK ADA perubahan kode; hanya file laporan baru di `docs/audit/`. Working tree pengguna (12 modified, 6 untracked) tidak disentuh.
9. **Bukti belum cukup:** cache invalidation keys (legacy vs current), XSS lebih dalam pada formatter lain, driver-DB differences.
10. **Sebelum declare siap:** implementasi FIX-001…016 + test coverage; runtime validation; feature test untuk tenant/branch.

**Status akhir: PARTIAL.** Discovery, data integrity, tenancy, lifecycle, security, UX dilakukan statis; runtime/reproduksi dan perf tidak. Gate Discovery/Data Integrity/Security/Evidence **terpenuhi statis**, namun Reliability/UX-Performance tidak diverifikasi runtime.

---

## LAMPIRAN — CROSS-CHECK MATRIX (BAB 7 mandate)

| Check                          | Objek                         | Hasil         | Catatan                                                                          |
| ------------------------------ | ----------------------------- | ------------- | -------------------------------------------------------------------------------- |
| C1 Chart vs KPI                | Revenue Chart vs KPI Net      | FAIL          | Gross basis label mismatch (CHT-001); status set konsisten di executive saja     |
| C2 Chart vs Report/Advanced    | Executive vs Analytics        | FAIL          | status set paid vs paid+completed (CHT-002)                                      |
| C3 Chart vs Transaction Detail | drilldown                     | FAIL          | drilldown payment status & count gram (CHT-007)                                  |
| C4 Chart vs Export             | export job tidak diverifikasi | NOT VERIFIED  | —                                                                                |
| C5 Chart vs date filter        | granularity                   | FAIL          | CHT-003                                                                          |
| C6 Branch filter               | Analytics                     | FAIL          | CHT-004                                                                          |
| C7 All Branches                | outlet comparison             | PARTIAL       | menampilkan tenant-wide; tidak gagal untuk owner, gagal untuk manager restricted |
| C8 Tenant context              | semua query                   | PASS (statis) | tenant_id eksplisit                                                              |
| C9 Vertical consistency        | F&B/Retail                    | NOT VERIFIED  | semantics (orders vs sales) ambigu                                               |
| C10 Light/Dark                 | collapsed                     | FAIL          | hex + --accent (CHT-012/016)                                                     |
| C11 Navigation lifecycle       | wire:navigate                 | PARTIAL       | `livewire:navigating` cleanup ada; `x-erp.chart wire:ignore` berisiko            |
| C12 Rapid filter race          | dashboardEcharts              | FAIL          | CHT-015                                                                          |
| C13 Narrow viewport            | —                             | NOT VERIFIED  | tidak dijalankan                                                                 |
| C14 Empty/null data            | sparkline                     | FAIL          | CHT-017                                                                          |
| C15 Large dataset              | —                             | NOT VERIFIED  | tidak dijalankan                                                                 |

---

_Dokumen dihasilkan dengan inspeksi read-only; tidak ada perubahan repository selain file ini._
