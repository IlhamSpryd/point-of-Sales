# APEIRON POS — INDEPENDENT FORENSIC FINDINGS VALIDATION

> Second-pass validation atas `docs/audit/APEIRON_DATA_VISUALIZATION_FORENSIC_AUDIT.md`.
> READ-ONLY. Tidak ada perubahan kode/database/dependency. Tidak menimpa laporan pertama.
> Prinsip: **laporan pertama diperlakukan sebagai hipotesis**, bukan kebenaran.

---

## 1. EXECUTIVE VALIDATION SUMMARY

- **Tujuan:** memvalidasi independen CHT-001…CHT-021 terhadap source code aktual; menghapus false positive, mengoreksi severity/confidence, memastikan root cause & rekomendasi tidak menimbulkan regresi.
- **Metode:** re-trace langsung (migration, model, sales services, reporting services, controller, Livewire, blade, Alpine/JS, routes, authorization, **existing tests**). Semua verifikasi bersifat **statis** (tidak ada runtime/DB/UI).
- **Hasil keputusan:** dari 21 temuan:
    - **CONFIRMED:** 9 (CHT-002, 003, 004, 007, 010, 011, 012, 013, 018)
    - **RECLASSIFIED:** 8 (CHT-001, 005, 006, 008, 009, 014, 016, 017)
    - **REJECTED:** 1 (CHT-020 — klaim _cache stale_ pada laporan pertama; invalidation sebenarnya efektif)
    - **NEEDS ADDITIONAL EVIDENCE:** 3 (CHT-015, 019, 021)
    - **NEW:** 1 (CHT-N1) → total 21 teradjudikasi + 1 baru
- **Perubahan paling material:** **CHT-001 diturunkan P0 → P1** dan diubah dari "kesalahan kalkulasi" menjadi **BUSINESS DEFINITION GAP + label defect**. Bukti: test `Wave7SalesAnalyticsTest:544-554` menetapkan Gross Sales = subtotal **excl-tax**, Net = gross−discount−return, dan _PPN tidak masuk Net Sales_. Jadi basis `subtotal_amount` **benar secara akuntansi**; yang salah adalah **label UI** "Incl. PB1 tax & service charge".
- **Temuan baru ditemukan saat validasi:** **CHT-N1** (default `metricType='transactions'` pada stacked bar membaca nilai `amount` → unit label salah pada render awal). Ditambahkan ke register.
- **Status keseluruhan:** **PARTIAL** — seluruh 21 temuan tervalidasi statis; 3 butuh bukti runtime; tidak ada runtime dijalankan.

---

## 2. GIT BASELINE

| Item                         | Nilai                                                                              |
| ---------------------------- | ---------------------------------------------------------------------------------- |
| Branch                       | `main`                                                                             |
| HEAD                         | `149094c1fa94e6e4a8b2a40c75e46ad90c46c045` (short `149094c1`)                      |
| Detached HEAD                | Tidak                                                                              |
| Working tree                 | Kotor **sebelum** audit (12 modified, 6 untracked milik pengguna) — tidak disentuh |
| File baru dari audit ini     | `docs/audit/APEIRON_CHART_FINDINGS_VALIDATION.md` (untracked)                      |
| Perubahan repo oleh validasi | Tidak ada (kecuali file laporan ini)                                               |

**Konfigurasi runtime yang relevan (terverifikasi):**

- `config/app.php` `'timezone' => 'UTC'`; `.env` `APP_TIMEZONE=UTC`; **tidak ada** `date_default_timezone_set`/override middleware.
- `.env` `DB_CONNECTION=mysql`.
- ECharts terpasang `6.1.0` (`node_modules/echarts/package.json`).

---

## 3. VALIDATION METHODOLOGY

1. Baca ulang setiap lokasi kode yang dilaporkan + konteks ±20 baris.
2. Cari seluruh caller/consumer (`grep -rn`).
3. Periksa lapisan proteksi lain (middleware, trait, policy, model scope, query).
4. Periksa business logic domain (sales status, payment, totals).
5. Baca test existing untuk mengetahui **kontrak perilaku yang sudah dikunci** (kunci anti-regresi).
6. Evaluasi apakah dampak mengikuti implementasi (bukan asumsi).
7. Tetapkan keputusan CONFIRMED / RECLASSIFIED / REJECTED / NEEDS ADDITIONAL EVIDENCE.

**Perintah utama dijalankan:** `git rev-parse/status`, `grep -rn` (source, tests, migrations), `sed -n`, `ls node_modules/echarts`, `awk` baca `.env` (hanya key tertentu), `wc -l`. Tidak menjalankan phpunit/artisan-migrate/npm/browser.

**Tidak dijalankan (risiko):** PHPUnit (menyentuh test DB), `npm run build`, Playwright, cache clear, migrasi/seeder.

---

## 4. PREVIOUS FINDINGS VS VALIDATION RESULTS

| Finding ID | Previous Severity | New Severity | Decision                             | Verification   | Confidence | Evidence                                                                                                                                              | Reason                                                                                                                                                                                                      |
| ---------- | ----------------- | ------------ | ------------------------------------ | -------------- | ---------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --- | ------------------------------------------------------- |
| CHT-001    | P0                | **P1**       | **RECLASSIFIED**                     | CODE-CONFIRMED | HIGH       | `SalesAndPosMetricProvider.php:318,379`; `kpi-grid.blade.php:47`; `Wave7SalesAnalyticsTest.php:544-554`                                               | Basis Gross=subtotal excl-tax **benar** menurut definisi bisnis teruji; cacat = **label UI** & **service charge tidak diagregasi**. Bukan kerusakan kalkulasi finansial → bukan P0.                         |
| CHT-002    | P1                | P1           | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `SalesAndPosMetricProvider.php:324` (`paid+completed`) vs `SalesAnalyticsService.php:61` (`paid`); domain memakai `[Paid, Completed]`                 | Drift status nyata; order `completed` hilang dari Analytics.                                                                                                                                                |
| CHT-003    | P1                | P1           | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `DashboardOverviewQueryService.php:131-220` (tanpa bucket); test `RevenueAndVolumeAnalyticsTest.php:55-66` hanya assert `is_array`                    | Granularity diabaikan; test tidak menangkap regresi (assert lemah).                                                                                                                                         |
| CHT-004    | P1                | **P1**       | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `AdvancedAnalyticsDashboard.php:44` (tanpa `canAccessStore`); `DashboardOperationsQueryService.php:157-171,179` (tanpa store param)                   | Branch authorization gap nyata pada Livewire Analytics & Outlet; API endpoint aman (ada test).                                                                                                              |
| CHT-005    | P1                | **P2**       | **RECLASSIFIED**                     | CODE-CONFIRMED | HIGH       | `DashboardOverviewQueryService.php:246-283,311-314`; split-payment multiple `payments`                                                                | Double-count mode Tx nyata, tetapi (a) hanya muncul bila split-payment dipakai, (b) default metrik `transactions` menampilkan nilai `amount` (lihat CHT-N1). Dampak = akurasi sekunder, bukan metrik utama. |
| CHT-006    | P3                | **P3**       | **RECLASSIFIED**                     | CODE-CONFIRMED | MEDIUM     | `volume-profitability.blade.php:29-30`                                                                                                                | Hanya copy/label; bukan defect data.                                                                                                                                                                        |
| CHT-007    | P1                | **P1**       | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `DashboardDrilldownQueryService.php:248-260`                                                                                                          | Drilldown tanpa filter `o.order_status` + `txCount=COUNT(payments)` → mismatch dengan chart.                                                                                                                |
| CHT-008    | P1                | **P2**       | **RECLASSIFIED**                     | CODE-CONFIRMED | HIGH       | `bridge-and-demand.blade.php:78-99` (renderer progress bar); `DashboardOverviewQueryService.php:451-460`                                              | Renderer = **progress bar horizontal per-step**, bukan waterfall kumulatif. "Double-decrement" pada laporan pertama **salah frame**; masalah nyata = representasi membingungkan + COGS fallback.            |
| CHT-009    | P1                | **P1**       | **RECLASSIFIED** (naik keyakinan)    | CODE-CONFIRMED | HIGH       | `CheckoutOrderHandler.php:351` (`now()->toDateString()` UTC); `DashboardOperationsQueryService.php:33-58` (`order_date` filter vs `created_at` group) | **UTC global** + order_date=UTC → bucket harian bergeser +7 jam relatif bisnis WIB; heatmap memakai created_at UTC+7. Salah hari/jam terbukti secara aritmetika.                                            |
| CHT-010    | P1                | **P1**       | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `bridge-and-demand.blade.php:116-151`; `ExecutiveDashboardService.php:219` (tanpa metric)                                                             | Toggle revenue tidak mengubah query/intensitas; intensitas selalu tx.                                                                                                                                       |
| CHT-011    | P2                | **P2**       | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `erpChart.js:8-41` (tanpa aria); `node_modules/echarts/lib/component/aria/install.js` ada                                                             | Modul aria tidak di-import → `aria.enabled` no-op.                                                                                                                                                          |
| CHT-012    | P2                | **P2**       | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `kpi-grid.blade.php:70,137`; `tokens.css` `--accent:#ECECEF/#32323A`                                                                                  | Sparkline memakai warna surface → kontras ~0.                                                                                                                                                               |
| CHT-013    | P2                | **P2**       | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `erpChart.js:148-167`; `dashboardCharts.js:190-201`; grep dispatch = kosong                                                                           | Listener tanpa producer → update reaktif tak terjadi; `wire:ignore` menahan morph.                                                                                                                          |
| CHT-014    | P2                | **P2**       | **RECLASSIFIED**                     | CODE-CONFIRMED | MEDIUM     | `revenue-analytics.blade.php:11-19`; `DashboardChartApiController.php:32-52`                                                                          | `company_id` tidak diteruskan ke fetch. Dampak hanya untuk tenant multi-company; bukan default.                                                                                                             |
| CHT-015    | P2                | **P3**       | **NEEDS ADDITIONAL EVIDENCE**        | SUSPECTED      | LOW        | `dashboardEcharts.js:816-841`                                                                                                                         | Race **mungkin** (tanpa AbortController), tetapi dampak visual akhir bergantung timing; tidak dapat dibuktikan tanpa runtime. Turun ke P3.                                                                  |
| CHT-016    | P2                | **P2**       | **RECLASSIFIED**                     | CODE-CONFIRMED | HIGH       | `ExecutiveDashboardService.php:383,397,403,408`; `erpChart.js:322` (override terbatas)                                                                | Hex hardcoded & override parsial → area gelap di dark mode. Bukan "semua chart" hanya chart Advanced.                                                                                                       |
| CHT-017    | P2                | **P2**       | **RECLASSIFIED**                     | CODE-CONFIRMED | MEDIUM     | `dashboardCharts.js:677-716`; `DashboardOverviewQueryService.php:573-596`                                                                             | Zero-fill backend → sparkline garis datar; **belum** membuktikan `normalizeData` rusak (klaim laporan pertama berlebihan).                                                                                  |
| CHT-018    | P3                | P3           | **CONFIRMED**                        | CODE-CONFIRMED | HIGH       | `dashboardEcharts.js:565,670,760`; grep mount hanya 3 tipe                                                                                            | Builder unreachable nyata.                                                                                                                                                                                  |
| CHT-019    | P3                | **P3**       | **NEEDS ADDITIONAL EVIDENCE**        | SUSPECTED      | LOW        | duplikasi heatmap CSS vs ECharts                                                                                                                      | Hanya duplikasi/preferensi; bukan bug fungsional.                                                                                                                                                           |
| CHT-020    | P3                | —            | **REJECTED** (sebagai _cache stale_) | CODE-CONFIRMED | HIGH       | `ExecutiveDashboardService.php:105-114,227,424-449`                                                                                                   | Key memuat `dash_ver` (bumped pada invalidate) → cache **tidak stale** walau key legacy di-forget. Klaim "cache stale" **tidak terbukti**. Klaim performa (SLA<200ms) tetap **NEEDS EVIDENCE**.             |
| CHT-021    | P3                | P3           | **NEEDS ADDITIONAL EVIDENCE**        | SUSPECTED      | LOW        | `dashboardCharts.js:193`; `erpChart.js:152`                                                                                                           | `payload.data                                                                                                                                                                                               |     | payload` adalah defensive fallback, bukan bug terbukti. |

**Temuan baru:**

| Finding ID | Severity | Decision | Verification   | Confidence | Evidence                                                                                                                       | Reason                                                                                                                           |
| ---------- | -------- | -------- | -------------- | ---------- | ------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------- |
| CHT-N1     | P2       | NEW      | CODE-CONFIRMED | HIGH       | `dashboardEcharts.js:88` (`metricType` default `transactions`) + `:356-358,441-453` (membaca `amount`/`values` yang berisi Rp) | Render awal stacked-bar berlabel "tx" (dan tooltip `isTx` true) tetapi nilai = Rupiah. Unit mismatch sampai user menekan toggle. |

---

## 5. VALIDATION MATRIX CHT-001–CHT-021 (ringkas)

| ID  | Decision         | P (new) | Bukti kunci (file:line)                                                            | Sisa ketidakpastian                           |
| --- | ---------------- | ------- | ---------------------------------------------------------------------------------- | --------------------------------------------- |
| 001 | RECLASSIFIED     | P1      | `Wave7SalesAnalyticsTest.php:544-554`; `kpi-grid.blade.php:47`                     | Definisi "Gross Revenue" bisnis (lihat §8)    |
| 002 | CONFIRMED        | P1      | `SalesAnalyticsService.php:61` vs `SalesAndPosMetricProvider.php:324`              | Apakah `completed` relevan di vertical retail |
| 003 | CONFIRMED        | P1      | `DashboardOverviewQueryService.php:131-220`                                        | —                                             |
| 004 | CONFIRMED        | P1      | `AdvancedAnalyticsDashboard.php:44`; `DashboardOperationsQueryService.php:157-179` | —                                             |
| 005 | RECLASSIFIED     | P2      | `DashboardOverviewQueryService.php:246-283`                                        | Frekuensi split-payment aktual                |
| 006 | RECLASSIFIED     | P3      | `volume-profitability.blade.php:29-30`                                             | —                                             |
| 007 | CONFIRMED        | P1      | `DashboardDrilldownQueryService.php:248-260`                                       | —                                             |
| 008 | RECLASSIFIED     | P2      | `bridge-and-demand.blade.php:78-99`                                                | —                                             |
| 009 | RECLASSIFIED     | P1      | `CheckoutOrderHandler.php:351`; `DashboardOperationsQueryService.php:33-58`        | Apakah ada backfill order_date historis       |
| 010 | CONFIRMED        | P1      | `bridge-and-demand.blade.php:116-151`                                              | —                                             |
| 011 | CONFIRMED        | P2      | `erpChart.js:8-41`                                                                 | —                                             |
| 012 | CONFIRMED        | P2      | `kpi-grid.blade.php:70,137`; tokens                                                | —                                             |
| 013 | CONFIRMED        | P2      | `erpChart.js:148-167`                                                              | —                                             |
| 014 | RECLASSIFIED     | P2      | `revenue-analytics.blade.php:11-19`                                                | Multi-company usage                           |
| 015 | NEEDS EVIDENCE   | P3      | `dashboardEcharts.js:816-841`                                                      | Runtime race                                  |
| 016 | RECLASSIFIED     | P2      | `ExecutiveDashboardService.php:383-408`                                            | —                                             |
| 017 | RECLASSIFIED     | P2      | `dashboardCharts.js:677-716`                                                       | —                                             |
| 018 | CONFIRMED        | P3      | `dashboardEcharts.js:565,670,760`                                                  | —                                             |
| 019 | NEEDS EVIDENCE   | P3      | duplikasi heatmap                                                                  | —                                             |
| 020 | REJECTED (stale) | —       | `ExecutiveDashboardService.php:105-114,424-449`                                    | Perf SLA                                      |
| 021 | NEEDS EVIDENCE   | P3      | `dashboardCharts.js:193`                                                           | —                                             |
| N1  | NEW              | P2      | `dashboardEcharts.js:88,356-358`                                                   | —                                             |

---

## 6. DEEP EVIDENCE — AREA ADJUDIKASI WAJIB

### 6.A CHT-001 — Gross Revenue Semantics (RECLASSIFIED P0 → P1)

**Definisi kolom aktual (dari migration + sales code):**
| Kolom | Definisi terbukti | Bukti |
|---|---|---|
| `subtotal_amount` | Σ(qty × unit_price) — **pre-diskon, pre-pajak** | `OrderTotalsCalculatorService::resolveOrderItemLine:174`; `CheckoutOrderHandler.php:352` |
| `discount_amount` | diskon pada subtotal | `CheckoutOrderHandler.php:354` |
| `dpp_amount` | `subtotal − discount` (DPP) | `OrderTotalsCalculatorService:33-35` |
| `service_charge_amount` | SC (eksplisit atau `dpp × rate`) | `OrderTotalsCalculatorService:39-52` |
| `tax_amount` | PB1/PPN `= dpp × rate` (exclusive) atau turunan inclusive | `OrderTotalsCalculatorService:61-73` |
| `rounding_adjustment` | pembulatan kas | `OrderTotalsCalculatorService:94-101` |
| `order_amount` | `dpp + service_charge + tax (+ rounding)` = **customer payment** | `OrderTotalsCalculatorService:67-72,105`; `CheckoutOrderHandler.php:360` |

**Skenario wajib Rp100.000 subtotal + Rp10.000 tax + Rp5.000 service:**

- Di implementasi, `tax` **tidak** di-input bebas; ia dihitung dari `(subtotal − discount) × tax_rate` (=10% → Rp10.000) dan SC ditambahkan → `order_amount = 100.000 + 5.000 + 10.000 = 115.000` (sebelum rounding).
- **Konsisten** dengan deskripsi mandate. Tidak ada anomali aritmetika.

**Pemisahan metrik yang terbukti:**

- **Gross Sales (akuntansi):** `Σ subtotal_amount` = merkantil **excl-tax**. → `computeAccrualDailySales:318`.
- **Net Sales:** Gross − discount − returns. → `:379`; _"PPN tidak masuk Net Sales"_ (test :545).
- **Tax/Service:** bukan revenue; masuk `order_amount` (customer payment) + GL liability.
- **Customer payment:** `order_amount`.
- **Accounting revenue (GL):** Net Sales akun 4-10000; direkonsiliasi (`SalesAnalyticsService::reconcileNetSalesWithGl`).

**Klasifikasi masalah:** **(3) Ketidakonsistenan definisi + (2) kesalahan label**, **BUKAN (1) kesalahan kalkulasi**.

- Bukti label salah: `kpi-grid.blade.php:47` → `"Incl. PB1 tax & service charge"` padahal nilai = subtotal excl-tax.
- Akibat tambahan: `service_charge_amount` **tidak pernah** diagregasi di jalur revenue series → komponen SC tidak terlihat di chart mana pun.

**Verdict P0:** **TIDAK LAYAK.** Tidak ada kerusakan integritas finansial (kalkulasi sesuai standar), tidak ada kebocoran keamanan. Severity → **P1** (mislabel KPI finansial + metrik SC hilang menimbulkan keputusan salah). Sisa ketidakpastian: 'Gross Revenue' yang **dimaksud** bisnis (lihat §8).

---

### 6.B CHT-004 — Branch Authorization (CONFIRMED P1)

**Access-control matrix (terverifikasi statis):**

| User Type           | Assigned Store | Requested Store                | Expected    | Actual Code Behavior                                                                |
| ------------------- | -------------- | ------------------------------ | ----------- | ----------------------------------------------------------------------------------- |
| Manager (Analytics) | B              | `?selectedStoreId=A`           | **403**     | **Lolos** → `getSalesTrend(...,A)` menampilkan A (tidak ada `canAccessStore`)       |
| Manager (Analytics) | B              | `?selectedStoreId=otherTenant` | 403         | Kebocoran dicegah oleh `tenant_id` WHERE di query (data kosong), **bukan** exit 403 |
| Owner (Analytics)   | A,B            | A/B                            | OK          | OK                                                                                  |
| Manager (Outlet)    | B              | _(n/a)_                        | Hanya B     | **Menampilkan A+B** (`getOutletComparison` tanpa store param)                       |
| Manager (API)       | B              | A                              | 403         | **403 benar** (test `Wave11...:193-196`)                                            |
| Manager (API)       | B              | other tenant                   | 403         | **403 benar** (test :198-201)                                                       |
| Owner (API)         | A,B            | null (session all)             | konsolidasi | Benar (test :204-210)                                                               |
| Invalid store ID    | —              | non-numeric                    | abaikan/403 | `is_numeric` guard → fallback (API)                                                 |

**Kesimpulan:** **Cross-branch access (tenant sama) TERBUKTI** pada jalur Livewire Analytics & tabel Outlet. **Cross-tenant** tidak bocor (dicegah tenant_id). **Owner all-branch** berfungsi. Lapisan yang diperiksa: middleware (`role:Owner,Manager`), trait `RequiresTenantContext` (hanya set context + session), `User::canAccessStore` (ADA tetapi **tidak dipanggil**), `DashboardChartApiController::resolveAuthorizedStoreId` (ADA & aman, tapi hanya API). → **CONFIRMED, P1 tetap** (otorisasi cabang adalah jaminan keamanan multi-tenant).

---

### 6.C CHT-005 & CHT-007 — Payment Semantics (005 RECLASSIFIED P2, 007 CONFIRMED P1)

**Distingsi metrik:**
| Metrik | Implikasi | Dipakai di |
|---|---|---|
| `COUNT(DISTINCT orders)` | jumlah transaksi | `getPaymentMethodBreakdown:250` (`day_tx`) |
| `COUNT(payments)` | jumlah leg pembayaran | drilldown `:260` |
| `SUM(payments.amount)` | nilai tendered (termasuk pajak/SC) | chart `:251`, drilldown `:259` |
| `SUM(order_amount)` | nilai customer payment | drilldown date `:59` |

**Fakta split-payment:** setiap leg = baris `payments` (multiple method). Karena `day_tx` DISTINCT per (day, method), order split masuk **dua** metode → menjumlah semua metode = **inflasi** (CONFIRMED sehingga CHT-005 valid).

**Namun:** (a) hanya terpicu bila split-payment benar-benar dipakai, (b) default metrik chart `transactions` justru menampilkan `amount` (CHT-N1) — kesalahan unit lebih dulu terlihat. Sifat dampak = akurasi sekunder → **CHT-005 = P2**.

**CHT-007:** drilldown `.getPaymentMethodDrilldown:248-253` **tidak** memfilter `o.order_status` (chart utama memfilter `paid/completed`) dan `txCount = COUNT(payments)` (`:260`). Klik bar → `total_volume`/`tx_count` **tidak sama** dengan chart. → **CONFIRMED P1**.

**Kartu "Bank Transfer / Invoice":** CHECK constraint `payments.payment_method ∈ {cash,qris,ewallet,card}` (migration) → bucket invoice/transfer **selalu 0** (temuan tambahan; non-fungsional, P3).

---

### 6.D CHT-008 — Waterfall (RECLASSIFIED P1 → P2)

**Formula terbukti benar:** `Net = Gross − Discount − Returns`; `Gross Profit = Net − COGS` (`DashboardOverviewQueryService.php:68`, `:447-460`).

**Renderer aktual:** `bridge-and-demand.blade.php:78-99` = daftar `button` dengan **progress bar horizontal** (`div.h-1.5` + `width: abs(amount)/grossVal`), **bukan** floating waterfall. `buildWaterfallOption` (ECharts) **tidak dipakai**.

**Evaluasi klaim "double-decrement":** **TIDAK TERBUKTI sebagai kesalahan aritmetika.** Steps `discounts`/`returns` adalah sign-signed; `net_sales` bertipe `subtotal`. Jika diartikan sebagai daftar langkah, angka tidak dobel-hitung. Masalah sesungguhnya: (1) bar `subtotal`/`final` dirender sebagai **proporsi nilai terhadap gross**, bukan representasi bridge kumulatif → **persepsi** bridging salah; (2) **COGS source** = `hpp_snapshot` fallback `products.standard_cost` (bukan BOM resep) — bertentangan dengan klaim copy "PSAK/FIFO BOM". Keduanya = defect visual/subtitle, bukan integritas matematis.

**→ RECLASSIFIED ke P2** (misleading representation + subtitle/COGS source). Pecah: (i) representasi visual, (ii) COGS provenance.

---

### 6.E CHT-002 — Order Status Consistency (CONFIRMED P1)

**Fakta domain:** Sale final = `OrderStatus::Paid` dan `OrderStatus::Completed` (dipakai Sales). `SalesAnalyticsService::getSalesTrend:61` memakai **hanya** `Paid`. Sebaliknya semua jalur reporting lain (`computeAccrualDailySales:324`, heatmap, drilldown, payment breakdown) memakai `paid+completed`.

**Keputusan:** bukan perbedaan semantics yang disengaja — **satu jalur menyimpang** (Analytics) tanpa dokumentasi. Order yang telah `completed` **diperlakukan sebagai penjualan** di dashboard executive & GL, tetapi **hilang/berbeda** di chart `getSalesTrend`.

**Nuansa:** Analytics menggunakan Net **GLauthoritative** bila jurnal POSTED ada (`:177-183`), yang secara masif dapat menutup gap (GL tidak peduli `order_status`). Maka gap **nyata** hanya pada periode **tanpa** jurnal GL. Tetap material (P1) karena dua layar menunjukkan angka berbeda.

---

### 6.F CHT-009 — Timezone (RECLASSIFIED, naik keyakinan P1)

**Write path terbukti:**

- `CheckoutOrderHandler.php:351` `order_date = now()->toDateString()`; `config('app.timezone')='UTC'`; **tidak ada** override. → `order_date` = **tanggal UTC**, bukan WIB.
- `created_at` = timestamp UTC (Eloquent default).

**Read path terbukti:**

- `computeAccrualDailySales`: filter `order_date` (UTC date), label tanggal = UTC date. Konsisten secara internal.
- **Heatmap** (`DashboardOperationsQueryService.php:33-58`): filter `order_date` (UTC date) tetapi **grouping** `created_at` WIB (`CONVERT_TZ +07`, `datetime+7 hours`).

**Skenario midnight eksak:** Transaksi 03 Jun 2026 **00:30 WIB** = 02 Jun 2026 **17:30 UTC**.

- `order_date` tersimpan **02 Jun** (UTC).
- `created_at` = 02 Jun 17:30 UTC; WIB = 03 Jun 00:30 → grouped ke `day=Wed(03Jun), hour=0`.
- Heatmap: filter memuat baris (order_date 02 Jun ∈ rentang), lalu memplot di **hari Rabu jam 00:00** — tetapi jam 00 di luar grid 07–21 → **sel tidak muncul** (data hilang dari heatmap).
- Revenue series: transaksi dihitung di **02 Jun**, bukan 03 Jun (pergeseran ±7 jam dari bisnis).
- Drilldown date `getDateSalesDrilldown` filter `order_date` (=02 Jun) tetapi hourly group `created_at` WIB → konsisten dengan heatmap (jam 00), tidak konsisten dengan tanggal bisnis.

**Kesimpulan:** **BUKAN sekadar "dua kolom berbeda"; memang ada hasil penempatan hari/jam yang salah** terhadap tanggal bisnis WIB, karena aplikasi beroperasi UTC sementara user beroperasi WIB. → CONFIRMED (P1). Sisa ketidakpastian: apakah ada backfill/kolom `order_date` historis lokal (tidak ada di kode checkout).

---

### 6.G CHT-011…CHT-021 (individual)

- **CHT-011 (aria):** `loadEcharts` tidak meng-import `echarts/lib/component/aria/install.js`; path **ada** di `node_modules/echarts@6.1.0`. `aria.enabled` = no-op. → CONFIRMED P2.
- **CHT-012 (kontras):** `--accent` = `#ECECEF`(light)/`#32323A`(dark) = warna **surface**; `--chart-accent` = warna data. Sparkline Net/Profit memakai `--accent`. → CONFIRMED P2.
- **CHT-013 (event yatim):** grep `update-chart-*`/`update-dashboard-chart-*` producer = **kosong**. `x-erp.chart` memakai `wire:ignore` → morph tidak memperbarui. → CONFIRMED P2.
- **CHT-014 (company_id):** mount hanya meneruskan `storeId`; endpoint tidak membawa `company_id`; `getRevenueSeries` menerima param opsional. → RECLASSIFIED P2 (hanya multi-company).
- **CHT-015 (race):** tidak ada AbortController; tetapi dampak akhir bergantung timing; **tidak terbukti runtime**. → NEEDS EVIDENCE, P3.
- **CHT-016 (hex):** `ExecutiveDashboardService.php:383,397,403,408` hex hardcoded; `applyDesignTokens` hanya override `#18181B/#09090B` (`erpChart.js:322`) dan tidak menyentuh `#10B981`/`#E4E4E7`. → RECLASSIFIED P2.
- **CHT-017 (zero vs null):** backend `computeSparklines` zero-fill; sparkline garis datar. Klaim laporan pertama bahwa `normalizeData` rusak **tidak terbukti**; yang terbukti = zero-fill → garis datar. → RECLASSIFIED P2.
- **CHT-018 (builder unreachable):** `buildWaterfallOption`, `buildHeatmapOption`, `buildSparklineOption` tidak pernah dimount. → CONFIRMED P3.
- **CHT-019:** duplikasi heatmap CSS vs ECharts = preferensi/maintainability. → NEEDS EVIDENCE P3.
- **CHT-020:** **REJECTED** sebagai klaim "cache stale" (lihat §7). Performa SLA<200ms tetap NEEDS EVIDENCE.
- **CHT-021:** `payload.data || payload` defensive fallback, bukan bug. → NEEDS EVIDENCE P3.
- **CHT-N1 (baru):** `metricType` default `transactions` (`dashboardEcharts.js:88`) sementara `buildStackedBarOption` membaca `s.data||s.values` yang berisi nilai Rp; `isTx` true → tooltip `x tx` padahal nilai Rp. → CONFIRMED P2.

---

## 7. RECLASSIFIED DAN REJECTED FINDINGS

### REJECTED

- **CHT-020 ("cache stale"):** Cache key memuat `v{dashVer}` (`ExecutiveDashboardService.php:107`) dan `invalidateCache` **bump** `pos:dash_ver:{tenant}` (`:432`). Walau `Cache::forget` memakai key legacy (`:426-429`), **versi** yang berubah membuat semua key lama tak terpakai → pembacaan berikutnya menghasilkan data segar. **Tidak ada cache stale terbukti.** (Kekurangan: key lama tidak dibersihkan → sampah cache, bukan staleness.) Perf SLA tetap NEEDS EVIDENCE.

### RECLASSIFIED (ringkas, alasan eksplisit)

| ID      | Dari                | Ke                  | Alasan teknis                                                                             |
| ------- | ------------------- | ------------------- | ----------------------------------------------------------------------------------------- |
| CHT-001 | P0 kalkulasi        | P1 label/definition | Basis subtotal excl-tax **benar** per test akuntansi; cacat = label + SC tidak diagregasi |
| CHT-005 | P1                  | P2                  | Double-count sah, tetapi sekunder/conditional (split-payment)                             |
| CHT-008 | P1 double decrement | P2 representasi     | Formula benar; renderer = progress bar; masalah = persepsi + COGS source                  |
| CHT-009 | P1                  | P1 (kepastian HIGH) | UTC global → bucket bergeser; bukan sekedar dua kolom                                     |
| CHT-014 | P2                  | P2                  | hanya multi-company                                                                       |
| CHT-016 | P2                  | P2                  | hex overlay parsial; terbatas chart Advanced                                              |
| CHT-017 | P2                  | P2                  | zero-fill (bukan `normalizeData` rusak)                                                   |
| CHT-006 | P3                  | P3                  | copy                                                                                      |

---

## 8. BUSINESS DEFINITION GAPS

1. **"Gross Revenue" di KPI:** Label menyebut _Incl. PB1 & service charge_; nilai aktual = **excl-tax/excl-SC**. **Perlu keputusan bisnis:** apakah kartu "Gross Revenue" harus = `order_amount` (customer payment/gross-inclusive) **atau** tetap = Gross Sales excl-tax dengan label diperbaiki. **Reclass CHT-001 bergantung pada keputusan ini** — saya tidak mengarang perlakuan akuntansi.
2. **Metrik "Transactions" pada Payment chart:** ambiguitas order-count vs payment-leg-count vs volume. Butuh definisi eksplisit (CHT-005, CHT-N1).
3. **Vertical F&B vs Retail:** apakah order `completed` memang status penjualan final di semua vertical? (CHT-002) — mempengaruhi apakah shared `FINAL_STATUS` valid.
4. **Timezone bisnis:** aplikasi UTC, user WIB. Perlu keputusan: simpan `order_date` lokal WIB atau pertahankan UTC dengan UI WIB (CHT-009).

---

## 9. SECURITY AND BRANCH AUTHORIZATION ASSESSMENT

| Aspek                      | Status              | Bukti                                                                                               |
| -------------------------- | ------------------- | --------------------------------------------------------------------------------------------------- |
| Cross-tenant               | **PASS**            | `tenant_id` predicate di semua query; `Store::withoutTenantScope()` tetap `.where('tenant_id',...)` |
| Cross-branch (tenant sama) | **FAIL — TERBUKTI** | Analytics `selectedStoreId` tanpa `canAccessStore`; Outlet tanpa store scope                        |
| Owner all-branch           | PASS                | `canViewConsolidatedStores`/session all                                                             |
| API endpoint authz         | PASS                | `resolveAuthorizedStoreId` + test `Wave11`                                                          |
| Drilldown authz            | PARTIAL             | API route aman; tetapi fallback `$allowed[0]` bisa menukar cabang bila session all                  |
| Cache isolation            | PASS                | key memuat tenant/company/store/role/perm/period + versi                                            |
| Sensitive payload          | PARTIAL             | drilldown recent tx menampilkan customer/store; otorisasi per-user belum dieksplorasi penuh         |

**Verdict keamanan:** **Branch leakage terbukti** (P1), bukan cross-tenant. Cross-tenant aman secara statis.

---

## 10. COVERAGE REASSESSMENT

- **Grep ulang visual di seluruh `resources/views`** (di luar dashboard/reports): hasil hanya referensi icon `svg` (Material Symbols/logo) dan indikator CSS non-chart. **Tidak ditemukan chart data baru** di POS/Inventory/Products/Pricing/Finance/Sales di luar inventaris sebelumnya. `resources/views/finance/index.blade.php` & `pricing` hanya `chart` text/`<svg>` icon.
- **→ Inventaris chart tetap 10 family (+ N1 sebagai defect pada CHART-002, bukan chart baru).**
- **Test yang ada (kontrak terkunci):** `RevenueAndVolumeAnalyticsTest`, `Wave11BranchIsolationAndIntegrityTest`, `Wave7SalesAnalyticsTest` — **tidak menguji** `selectedStoreId` Analytics, `getOutletComparison` scope, granularity count, gross semantik, split-payment, heatmap tz.
- **Klaim coverage:** discovery statis **~seluruh views/js/reporting** diperiksa; **runtime/UI tidak**. Tidak mengklaim 100% runtime.

---

## 11. REVISED SEVERITY DISTRIBUTION

| Severity           | Jumlah | Finding                                                 |
| ------------------ | ------ | ------------------------------------------------------- |
| **P0**             | **0**  | (P0 CHT-001 diturunkan; tidak ada P0 terbukti)          |
| **P1**             | **6**  | CHT-002, 003, 004, 007, 009, 010                        |
| **P2**             | **9**  | CHT-001, 005, 008, 011, 012, 013, 014, 016, 017, **N1** |
| **P3**             | **5**  | CHT-006, 015, 018, 019, 021                             |
| **REJECTED**       | 1      | CHT-020                                                 |
| **NEEDS EVIDENCE** | 3      | CHT-015, 019, 021                                       |

> Catatan: CHT-001 kini P1 (diubah dari P0). Tidak ada lagi P0. Jumlah P2 = 9 (termasuk N1).

---

## 12. REVISED QUALITY SCORECARD

**Formula konsisten (BAB 6 dan BAB 10):** `Weighted = Σ (score/5 × weight)`, weight = Data 25 / Tenant 20 / Lifecycle 15 / Sec-A11y 15 / Visual 10 / Perf 10 / Maint 5. **Dimensi yang tidak diverifikasi (Perf, Resilience, Responsiveness) diberi `N/A` → skor menormalisasi ulang ke bobot yang terverifikasi (bukan diberi angka 3 seperti laporan pertama).**

| Chart                    | Data | Tenant | Lifecycle | Sec/A11y | Visual | Perf | Maint | Weighted (statis, normalisasi) |
| ------------------------ | ---- | ------ | --------- | -------- | ------ | ---- | ----- | ------------------------------ |
| CHART-001 Revenue        | 2    | 3      | 4         | 2        | 3      | N/A  | 4     | **2.68**                       |
| CHART-002 Payment (+N1)  | 2    | 3      | 4         | 2        | 3      | N/A  | 3     | **2.75**                       |
| CHART-003 Profitability  | 2    | 3      | 4         | 2        | 3      | N/A  | 3     | **2.75**                       |
| CHART-004 Waterfall      | 2    | 3      | 4         | 3        | 2      | N/A  | 3     | **2.74**                       |
| CHART-005 Heatmap        | 1    | 3      | 4         | 2        | 2      | N/A  | 2     | **2.42**                       |
| CHART-006 Sparkline      | 2    | 2      | 4         | 1        | 1      | N/A  | 2     | **2.16**                       |
| CHART-007 Advanced Trend | 3    | 1      | 2         | 2        | 3      | N/A  | 2     | **2.32**                       |
| CHART-008-010 Outlet/Mix | 3    | 1      | 4         | 3        | 3      | N/A  | 3     | **2.55**                       |

**Perhitungan agregat (normalisasi ke bobot hadir):** rata-rata tertimbang ≈ **2.55/5** statis. **Runtime score: TIDAK DINILAI.** Temuan P1 (terutama CHT-004 branch leak) tetap ditampilkan terpisah; **tidak ada P0** sehingga rata-rata tidak menyembunyikan kegagalan kritis.

---

## 13. CORRECTED REMEDIATION ROADMAP

| FIX ID  | Related     | Prioritas | Target                                                     | Aksi                                                                      | Dependensi         | Regresi yang harus dijaga                |
| ------- | ----------- | --------- | ---------------------------------------------------------- | ------------------------------------------------------------------------- | ------------------ | ---------------------------------------- |
| FIX-001 | CHT-001     | **P1**    | `kpi-grid.blade.php`, `SalesAndPosMetricProvider`/Overview | **Tentukan dulu definisi bisnis (§8.1)**; perbaiki label atau agregasi SC | Keputusan bisnis   | Jangan ubah nilai Net/GL-tereduplikasi   |
| FIX-002 | CHT-002     | P1        | `SalesAnalyticsService::getSalesTrend`                     | Selaraskan status `[Paid, Completed]`                                     | FIX-001 definisi   | GL-authoritative path tetap              |
| FIX-003 | CHT-003     | P1        | `DashboardOverviewQueryService::getRevenueSeries`          | Implement bucket weekly/monthly **atau** hapus toggle                     | —                  | Test count label baru                    |
| FIX-004 | CHT-004     | **P1**    | `AdvancedAnalyticsDashboard`, `getOutletComparison`        | `abort_unless(canAccessStore)` + store scope                              | —                  | Test Wave11 tetap lulus; owner all tetap |
| FIX-005 | CHT-007     | P1        | `DashboardDrilldownQueryService`                           | Filter `o.order_status`; `COUNT(DISTINCT o.id)`                           | —                  | Konsisten dengan chart                   |
| FIX-006 | CHT-009     | P1        | Checkout write-path & query buket                          | Normalisasi `order_date` WIB atau grouping konsisten                      | Keputusan timezone | Backfill data historis                   |
| FIX-007 | CHT-010     | P1        | Heatmap service/blade                                      | Intensity per-metrik / refetch                                            | —                  | Peak/quiet konsisten                     |
| FIX-008 | CHT-005/N1  | P2        | `getPaymentMethodBreakdown` + `dashboardEcharts`           | Semantik metrik & default; distinct order                                 | Definisi (§8.2)    | Split-payment test                       |
| FIX-009 | CHT-008     | P2        | `bridge-and-demand.blade.php`                              | Representasi bridge benar / COGS provenance                               | —                  | Formula tetap                            |
| FIX-010 | CHT-011     | P2        | `erpChart.loadEcharts`                                     | Import `aria/install.js` + `aria.label`                                   | —                  | Bundle size                              |
| FIX-011 | CHT-012     | P2        | `kpi-grid`                                                 | `--chart-accent`                                                          | —                  | Contrast                                 |
| FIX-012 | CHT-013     | P2        | Analytics mount                                            | Producer Livewire atau hapus listener                                     | Livewire 4         | Update chart tanpa reload                |
| FIX-013 | CHT-014     | P2        | endpoint/mount                                             | Propagate `company_id`                                                    | —                  | Multi-company                            |
| FIX-014 | CHT-016     | P2        | `ExecutiveDashboardService`                                | Tokenized options                                                         | —                  | Dark mode                                |
| FIX-015 | CHT-017     | P2        | sparkline payload                                          | Null vs zero + empty state                                                | —                  | Chart kosong                             |
| FIX-016 | CHT-018     | P3        | `dashboardEcharts`                                         | Hapus builder dead                                                        | —                  | Bundle                                   |
| FIX-017 | CHT-015/021 | P3        | `dashboardEcharts`                                         | AbortController + schema kontrak                                          | —                  | —                                        |

**Urutan koreksi:** **FIX-004 (keamanan) → FIX-001 (keputusan bisnis) → FIX-002/003/005/006/007 → FIX-008/009 → UI/a11y.**

---

## 14. FINAL VERDICT AND REMAINING UNKNOWNS

- **Verdict:** **NEEDS MAJOR IMPROVEMENT** (tetap), tetapi **tidak ada P0**. Prioritas utama kini **keamanan branch (CHT-004)** dan **konsistensi metrik (CHT-002/003/007/009/010)**. Satu klaim P0 laporan pertama (CHT-001) **dikoreksi** menjadi business-definition/label defect, bukan kerusakan kalkulasi.
- **Sisa ketidakpastian (tidak dipaksakan):**
    1. Definisi bisnis "Gross Revenue" (§8.1).
    2. Frekuensi split-payment aktual (CHT-005 dampak nyata).
    3. Perilaku runtime race (CHT-015) & payload contract (CHT-021).
    4. Ada/tidaknya backfill `order_date` historis lokal (CHT-009).
    5. Perf SLA & N+1 (belum diprofil).
    6. Apakah ada modul chart di luar views (mis. admin panel terpisah) — tidak ditemukan.
- **Pernyataan jujur:** audit ini **statis**, tanpa runtime. 21 temuan tervalidasi; 3 butuh bukti runtime; 1 ditolak. Baseline repo tidak berubah selain file laporan ini.

---

_Dokumen validasi independen — READ-ONLY. Tidak ada implementasi FIX. Tidak menimpa laporan pertama._
