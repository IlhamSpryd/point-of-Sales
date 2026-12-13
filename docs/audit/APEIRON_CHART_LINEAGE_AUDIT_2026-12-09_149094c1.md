# Audit forensik chart dan visualisasi Apeiron POS

**Status: PARTIAL · 9 Desember 2026 · checkout `point-of-Sales`, `main` @ `149094c1`.**

**Cakupan statis:** 33 desain visual dengan jalur render di sumber, 13 entri pendukung/kandidat/exclusion dalam ledger, 26 temuan, 14 paket remediasi. **Skor sementara: 38,27/100.** Belum ada temuan berstatus `VERIFIED` melalui eksekusi.

## BAB 1 — Ringkasan eksekutif

Risiko utama adalah angka dan status yang tampak meyakinkan tetapi berubah definisi antarpermukaan. Indikator GL dapat menyatakan “Match 100%” tanpa membandingkan nominal; grafik laba mengubah kerugian menjadi nol; retur berdiskon dikurangkan sebelum pembalikan diskon diperhitungkan. Pada batas otorisasi, dashboard server, API refresh, drawer, BI dan unduhan menerapkan aturan yang berbeda. Yang terbukti secara statis adalah perbedaan cabang dan izin di dalam tenant. Tidak ada insiden teramati atau bukti pembacaan data lintas tenant.

| Keputusan | Bukti utama | Awal backlog |
|---|---|---|
| Satukan scope dan masking sebelum memperluas penggunaan analitik cabang | Margin waterfall, ranking, BI/export, produk dan receipt menggunakan jalur otorisasi yang berbeda (`CHT-001`–`007`). | `FIX-001`–`004` |
| Jadikan hasil rekonsiliasi dapat dibuktikan | GL status, retur, laba, target, dan hari bisnis berbeda dari label atau pembanding (`CHT-008`–`012`, `023`). | `FIX-005`–`007` |
| Pulihkan kontrak yang dipakai pengguna | Granularity, klik chart, legenda, drawer dan filter BI dapat menunjukkan konteks berbeda (`CHT-012`–`018`, `022`). | `FIX-007`–`010`, `012` |
| Pisahkan klaim kesiapan dari bukti runtime | Canvas, fokus drawer, status gagal, kuota, dan budget beban belum lulus verifikasi aktual. | `FIX-011`–`014` |

## BAB 2 — Baseline, metode dan batas bukti

### 2.1 Identitas checkout

- Baseline `2026-12-09T01:21:13+07:00`. `git --no-optional-locks rev-parse --show-toplevel HEAD --short=8 HEAD`, exit **0**: `/home/ilhamspryd/Projects/apeironSystem/point-of-Sales`, `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`, `149094c1`. `git --no-optional-locks status --porcelain=v1 --branch --untracked-files=all`, exit **0**: `## main...origin/main [ahead 26]`, sehingga HEAD berada pada branch `main`. Informasi ahead berasal dari tracking ref lokal; tanpa fetch.
- Direktori induk bukan repo (`fatal: not a git repository (or any of the parent directories): .git`, exit **128**). `marketingPageApeironSystem/` checkout terpisah, di luar ruang lingkup POS.
- Snapshot awal: **12 modified unstaged, 10 untracked**. Kedua audit chart yang sudah ada dibiarkan utuh dan tidak dijadikan sumber temuan. Referensi baris di sini menunjuk **working tree**, termasuk tes yang sudah dimodifikasi pengguna.
- Acuan metode: skill `apeiron-systems-auditor`; inventaris berdasarkan route/call site, lineage dan perbandingan perilaku aktual sumber. Dokumentasi, komentar, nama simbol dan nama tes hanya petunjuk pencarian.

<details>
<summary>Daftar perubahan yang sudah ada sebelum audit</summary>

```text
 M app/Enums/KitchenStation.php
 M app/Livewire/Kds/Board.php
 M app/Modules/Catalog/Models/Category.php
 M app/Modules/Catalog/Models/Product.php
 M app/Modules/Sales/Services/Printing/KitchenPrinterService.php
 M app/Support/bcmath_polyfill.php
 M docs/audit/APEIRON_WAVE10B_CLOSURE_REPORT.md
 M docs/audit/APEIRON_WAVE10C_CLOSURE_REPORT.md
 M docs/audit/APEIRON_WAVE11B_FRONTEND_CLOSURE_REPORT.md
 M docs/audit/APEIRON_WAVE12_NAVIGATION_AND_TABLE_CLOSURE_REPORT.md
 M resources/views/livewire/pos/partials/product-grid.blade.php
 M tests/Unit/Reports/MetricRegistryTest.php
?? app/Casts/KitchenStationCast.php
?? docs/architecture/analytics/README.md
?? docs/audit/APEIRON_CHART_FINDINGS_VALIDATION.md
?? docs/audit/APEIRON_DATA_VISUALIZATION_FORENSIC_AUDIT.md
?? docs/audit/INDEPENDENT_FORENSIC_FRONTEND_AUDIT.md
?? docs/audit/INDEPENDENT_FORENSIC_NAVIGATION_TABLE_AUDIT.md
?? docs/audit/SIMULATION_2026_DISCOVERY.md
?? scripts/generate_enterprise_sim_2026.php
?? tests/Feature/Catalog/KitchenStationCompatibilityTest.php
?? tests/Feature/Pos/ProductGridPartialRenderTest.php
```

</details>

### 2.2 Fingerprint dan penemuan

| Lapisan | Bukti repositori |
|---|---|
| PHP/backend | `composer.json:21–29`, `composer.lock:1867–1868,2989–2990,3680–3681`: Laravel **13.40.0**, Livewire **4.4.8**, Carbon **3.15.1**. `php -n -v`, exit **0**: PHP CLI **8.5.13**; `node --version`, exit **0**: **v26.13.1**. Keduanya hanya inspeksi versi tooling. |
| JavaScript/CSS | `package.json:11–28`, `package-lock.json:736–737,1094–1095,2070–2071,2222–2223,2703–2704`: ECharts/zrender **6.1.0**, Tailwind **4.3.3**, Vite **8.2.2**, Alpine npm **3.17.2**; Alpine yang tertanam dalam distribusi Livewire lokal menyatakan **3.17.5** (`vendor/livewire/livewire/dist/livewire.esm.js:4459–4465`). `resources/views/layouts/app.blade.php:49–53,314` memasang asset Vite dan skrip Livewire. |
| Renderer & build yang tersedia | `resources/js/app.js:11–60,98–200,278–284` mendaftarkan proxy Alpine untuk impor dinamis. `resources/js/components/erpChart.js:8–41,105–111` memuat modul dan Canvas; `dashboardEcharts.js:109–121` memakai loader yang sama. `public/build/manifest.json:29–67` menunjuk tiga chunk dan vendor ECharts. Pencarian dependency, impor, template, bundle manifest dan call site tidak menemukan renderer aktif Chart.js/ApexCharts/D3/Highcharts. Manifest menunjukkan artifact lokal tersedia; kesetaraan byte terhadap sumber dan asset yang disajikan di produksi belum dibuktikan. |
| DB dan waktu | `config/app.php:58–68` menyetel UTC; layanan Executive banyak mengambil kalender Jakarta. `config/database.php:47–102` mendefinisikan driver `mysql` dan `mariadb`; `docker-compose.yml:146–161` menentukan image MariaDB 11.4. Koneksi dan skema terpasang tidak diperiksa. |

Discovery dilakukan dari dua arah: (1) manifest, impor engine, Canvas/SVG dan gaya dinamis; (2) route, archetype, adapter, tabel sumber, provider, kontrak event, test references, dan nama payload tanpa konsumen. Permukaan Blade, Livewire, JavaScript, `packages/`, migrations, artefak build dan suite tes diperiksa lewat pembacaan. Pencarian penggunaan kosong berarti *tidak ditemukan pada sumber yang ditelusuri*, bukan bukti bahwa pelanggan tidak memiliki ekstensi sendiri.

### 2.3 Aturan verifikasi

- `CODE-CONFIRMED`: alur, cabang logika, formula atau kontradiksi terbukti dari sumber. `NEEDS-RUNTIME`: kondisi mungkin berdasarkan kode tetapi hasil spesifik bergantung pada bundle/config/driver/perangkat atau perilaku browser. `VERIFIED`: pengamatan eksekusi yang dapat ditelusuri; jumlah **0**.
- Severity menilai dampak (`Kritis`, `Tinggi`, `Sedang`, `Rendah`), confidence menilai kekuatan kesimpulan, dan **P0–P3 hanya urutan pengerjaan**. Contoh numerik dan kondisi uji adalah fixture konseptual untuk regresi setelah remediasi berizin.
- Tidak ada bootstrap aplikasi, Artisan, test runner, browser, network probe, pengukuran koneksi SQL, data pengguna, file konfigurasi lokal sensitif, instalasi, format, build atau perubahan Git. Status repositori dan validasi dokumen menggunakan perintah baca saja.

## BAB 3 — Inventaris chart dan visualisasi aktif di sumber

Unit hitung adalah **desain dengan render site dan makna sendiri**. Tiga visual per baris outlet tetap tiga desain, voucher di tiap baris tetap satu, 105 sel tetap satu, alternatif Line/Bar tetap satu. Delta yang berada di kartu/drawer sama dan mewakili sinyal yang sama dicatat sebagai bagian visual induk. Daftar atau status record yang tidak mengodekan tren, skala, proporsi, atau klaim kesehatan agregat dicatat sebagai pendukung. **A** berarti jalur aktif di sumber ketika route/kondisi terpenuhi; **K** berarti aktif bersyarat. Keduanya berstatus **runtime belum diamati**.

Alias path untuk tabel dan bukti berikut; nomor setelah alias selalu nomor working tree pada path ini:

| Alias | Path | Alias | Path |
|---|---|---|---|
| DC | `app/Modules/Reporting/Controllers/DashboardController.php` | API | `app/Modules/Reporting/Controllers/DashboardChartApiController.php` |
| EX | `app/Modules/Reporting/Services/ExecutiveDashboardService.php` | OV | `app/Modules/Reporting/Services/DashboardOverviewQueryService.php` |
| OP | `app/Modules/Reporting/Services/DashboardOperationsQueryService.php` | DD | `app/Modules/Reporting/Services/DashboardDrilldownQueryService.php` |
| SAL | `app/Modules/Reporting/Services/Providers/SalesAndPosMetricProvider.php` | FIN | `app/Modules/Reporting/Services/Providers/FinanceAndCashflowMetricProvider.php` |
| ANA | `app/Modules/Reporting/Services/Analytics/SalesAnalyticsService.php` | BI | `app/Livewire/Reports/AdvancedAnalyticsDashboard.php` |
| WV | `resources/views/dashboard/partials/executive-workspace.blade.php` | KPI | `resources/views/dashboard/partials/executive/kpi-grid.blade.php` |
| REV | `resources/views/dashboard/partials/executive/revenue-analytics.blade.php` | VOL | `resources/views/dashboard/partials/executive/volume-profitability.blade.php` |
| BR | `resources/views/dashboard/partials/executive/bridge-and-demand.blade.php` | OUT | `resources/views/dashboard/partials/executive/outlet-comparison.blade.php` |
| GL | `resources/views/dashboard/partials/executive/gl-status-notice.blade.php` | HEAD | `resources/views/dashboard/partials/executive/header-bar.blade.php` |
| EJ | `resources/js/components/dashboardEcharts.js` | GJ | `resources/js/components/erpChart.js` |
| SJ | `resources/js/components/dashboardCharts.js` | BV | `resources/views/livewire/reports/advanced-analytics-dashboard.blade.php` |
| MV | `resources/views/dashboard/partials/manager-workspace.blade.php` | MS | `app/Modules/Reporting/Services/ManagerDashboardService.php` |
| CV | `resources/views/dashboard/partials/cashier-workspace.blade.php` | CS | `app/Modules/Reporting/Services/CashierWorkspaceService.php` |
| SUB | `app/Livewire/Subscription/SubscriptionPortal.php` | SV | `resources/views/livewire/subscription/subscription-portal.blade.php` |
| VOU | `app/Livewire/Pricing/VoucherManager.php` | VV | `resources/views/livewire/pricing/voucher-manager.blade.php` |

**Lifecycle:** E = Canvas Executive, Alpine init/JS + resize/theme observer + dispose pada navigasi/pagehide; S = SVG Executive, Alpine buat SVG/resize observer/destroy; D = Blade/DOM atau SVG inline, regenerasi saat navigasi halaman, Alpine hanya bila disebut; B = Livewire BI lazy/morph, Canvas mengelola dirinya di `wire:ignore`; L = Livewire Blade rerender. Global Executive `Today/7D/14D/30D` via `wire:navigate` dan cabang via session/query; `company_id` hanya parsial. Workspace diikutkan dari `resources/views/dashboard.blade.php:136–138`.

| ID | Visual dan render site | Lineage/payload, grain dan kontrol/event | Status / lifecycle |
|---|---|---|---|
| V01 | Revenue Analytics, Canvas line/bar, REV:9–19,31–103 | `orders`+`order_returns` via SAL → OV:131–219 → `revenue_series`; gross/net/prior/target ber-index per hari. Global scope; toggle seri/style, request granularity → `revenueSeries`; klik → `open-dashboard-drilldown` bertipe `revenue`. | A / E |
| V02 | Payment Method Volume, Canvas bertumpuk, VOL:14–88 | `payments` JOIN `orders` → OV:227–333 → `stacked_bar.labels/series`, `items/total_volume`. Hari×kanal; periode lokal dan Revenue/Tx → `paymentVolume`; klik → `payment-method`; ringkasan tetap SSR. | A / E |
| V03 | Sales & Profit Margin Evolution, Canvas bar/line dua sumbu, VOL:91–175 | SAL + `order_items.hpp_snapshot`/`products.standard_cost` → OV:339–426 → `labels/gross_profit_series/margin_pct_series`; harian; periode lokal, Daily/Weekly → `profitabilityCombo`; klik → `date`. | K: SSR margin / E |
| V04 | Revenue-to-Gross-Profit Waterfall, bar DOM, BR:25–111 | OV:435–463 memakai KPI SAL+COGS; `steps[]` per komponen, bukan temporal bucket. Periode lokal → `waterfallBridge`; klik → `waterfall-step`. Lebar relatif absolut terhadap gross, tidak memvisualkan posisi kumulatif. | A; tahap sensitif bersyarat SSR / D+Alpine |
| V05 | Demand by Day and Hour, heatmap DOM, BR:113–228 | `orders.created_at`, `order_date`, `order_amount` → OP:30–149 `cells/peak/quiet/dayparts`; 7×15 WIB dan empat daypart. Periode global, metric lokal, hover dan klik → `hourly`; tidak fetch API heatmap. | A / D+Alpine |
| V06 | Gross Revenue, sparkline + delta, KPI:15–28,33–50 | V01 `data[].gross` harian; kartu `kpi.gross_sales` tetapi delta `net_sales_delta`; global; parent button `grossRevenue` ke drawer. | A / S |
| V07 | Net Revenue, sparkline + delta, KPI:15–28,54–71 | V01 `data[].net` dan KPI `net_sales`/delta via OV; hari dan pembanding periode; parent button `netRevenue`. | A / S |
| V08 | Transactions, sparkline + delta, KPI:15–28,75–92 | V01 `data[].tx`, KPI count order `paid/completed`; hari dan pembanding periode; parent button `transactions`. | A / S |
| V09 | Average Ticket, sparkline, KPI:15–24,96–110 | Harian `net/tx` dari V01; angka total `aov`, detail ATV dari WV:96–105; parent button `atv`. | A / S |
| V10 | Gross Profit, sparkline + persentase margin, KPI:15–24,114–138 | `day.net × margin keseluruhan`, angka utama dari FIN via OV; parent button `grossProfit`; angka kartu dilindungi SSR, SVG tetap dibuat. | A; nominal K / S |
| V11 | Active Orders, sparkline + Live, KPI:22–23,142–158 | Jalur query `orders` OV:600–608 menghitung snapshot, tetapi kartu memakai `openOrdersCount` dan drawer literal. Array sintetis/fallback; parent button `activeOrders`. | A / S |
| V12 | Outlet Net Revenue, bar relatif, OUT:5–11,46–89 | `stores` + `orders` → OP:157–193,218–278; maksimum bar per ranking; klik row → `store_id` (navigate). Drawer KPI memakai ranking yang sama. | A / D |
| V13 | Outlet Target Attainment, meter berpenanda 100%, OUT:104–112 | `store_targets` bulan berjalan dan `day_net` → OP:195–202,218–261; capped visual 120%, label attainment; klik row → cabang. | A / D |
| V14 | Outlet Trend, SVG inline, OUT:58–72,114–122 | OP:219–236 mengambil satu hari setiap langkah; min/max per outlet, urutan waktu; path Blade per baris. Klik row → cabang. | K: `count > 1` / D |
| V15 | Revenue by Category, ranked bar, OUT:145–169 | `order_items`, `orders`, `products`, `categories` → OV:471–501 `by_category`; top 5, denominator subtotal top 5; global. | A / D |
| V16 | Settlement Tender Mix, ranked bar, OUT:172–197 | V02 `items` SSR → OV:504–506; `share_pct` pakai nominal, `count` pakai payment leg; urutan kategori tetap. Global. | A / D |
| V17 | BI Sales Trend, Canvas line, BV:184–198 | `orders`+`order_returns`+`journal_entries/lines`+COA → ANA:45–206; `period_key/net_sales` → BI:196–229; filter cabang/tanggal Livewire. Fixed DOM ID `advanced-analytics-sales-trend`; listener `update-chart-${chartId}`. | K: tab Sales + seri nonkosong / B |
| V18 | BI MoM Revenue, delta, BV:131–142 | ANA:656–671,727–778 → `momComparison.current_revenue/revenue_growth_pct`; dua bulan kalender menurut `endDate`; cabang Livewire. | K: tab Sales / L |
| V19 | BI MoM Orders, delta, BV:144–153 | Sumber V18, `current_orders/orders_growth_pct` berbasis `paid`; bulan×cabang. | K / L |
| V20 | BI MoM ATV, delta, BV:155–164 | Sumber V18, `current_aov/aov_growth_pct`, pembagi count POS; bulan×cabang. | K / L |
| V21 | BI Revenue Variance, delta, BV:166–179 | Sumber V18, `bcsub(current_revenue,previous_revenue)` serta growth yang sama; dua bulan×cabang. | K / L |
| V22 | Today Branch Sales, delta, MV:27–35 | `orders` dan retur → MS:80–115,176–199 → `todayStoreSales`; basis hari WIB, cabang aktif; delta legacy tidak dikirim ke view. | K: `branch_ops` / D |
| V23 | Completed Transactions Manager, delta, MV:36–42 | `orders` tenant/cabang/hari → MS:86–115,180–182 `todayTransactionCount`; tampilan memakai fallback `weekDeltaFormatted`. | K: `branch_ops` / D |
| V24 | Active Drawer Cash, delta, MV:43–49 | `shifts.expected_cash` → MS:119–139,180–182; snapshot shift terbuka; delta literal. | K: `branch_ops` / D |
| V25 | My Today's Sales, delta, CV:33–41 | Shift aktif milik kasir → `orders.order_amount` tenant/cabang/shift → CS:60–96,192–198; bukan filter tanggal; delta literal. | K: `cashier_workspace` / D |
| V26 | Shift Transactions, delta, CV:42–48 | Sumber V25 `COUNT(id)` jalur shift; delta literal. | K / D |
| V27 | Expected Drawer Cash, delta, CV:49–55 | CS:81,98–140,189–192, opening balance + tender dan pergerakan kas; grain shift; delta literal. | K / D |
| V28 | Physical Stores, meter, SV:62–76 | `stores` tenant count / `EntitlementGateInterface::getQuota(max_stores)` → SUB:138–155. Tenant/paket; Livewire rerender. | A: portal subscription / L |
| V29 | POS Registers, meter, SV:80–94 | `devices` tenant `allStores` / kode `max_devices` → SUB:141–155. Tenant/paket; Livewire rerender. | A / L |
| V30 | Staff & Users, meter, SV:98–112 | `users` tenant count / kode `max_users` → SUB:144–155. Tenant/paket; Livewire rerender. | A / L |
| V31 | Voucher Usage / Limit, meter, VV:65–69,90–101 | `vouchers.used_count/max_uses` → VOU:196–219; suatu voucher pada 10 row/page; search/status/pagination Livewire, tanpa polling yang terlihat; meter hanya untuk batas positif. | K / L |
| V32 | GL Accounting Trust, indikator tiga label, GL:4–59 | `shifts` terbuka + `journal_entries` draft → EX:300–356 `glTrustIndicator`; snapshot tenant/cabang, periode global tidak menjadi input. | A / D |
| V33 | Finance Outbox Integrity, badge agregat, `resources/views/finance/index.blade.php:36–42` | `financial_event_outbox` → `app/Modules/Finance/Controllers/FinanceDashboardController.php:24–47`; count `PENDING`, tenant, snapshot saat render `/finance`; tanpa filter visual. | A / D |

**Total desain:** 4 Canvas, 7 SVG, 10 visual ber-encoding DOM (bar/meter/heatmap), 12 delta/indikator teks dan warna. Subtotal bersyarat tidak menambah total. Daftar path lengkap drawer dan konsumen non-chart ada di BAB 4–5.

## BAB 4 — Peta alur, kontrak dan histori data

### 4.1 Sumber ke renderer

1. **Executive:** `routes/reports.php:18–40` → `SetTenantContext`/`RoleMiddleware` → DC:55–146 → EX:58–229 → registry/provider/OV/OP → `dashboard.blade.php` → WV:282–322 → Alpine/ECharts/SVG/DOM. Refresh panel kembali melalui API:32–106; drilldown lewat API:109–165 → DD. Session store diinisialisasi oleh middleware, query numerik diotorisasi terpisah.
2. **BI:** `/analytics` route lazy → `RequiresTenantContext` dan BI:70–127 → `SalesAnalyticsService`/service tab lain → BV:85–126,184–198 → `components/erp/chart.blade.php:8–22` → GJ. Livewire tetap memperbarui markup sekitar chart; Canvas terlindungi dari morph. Dispatch export BI:132–176 → `app/Jobs/ProcessAnalyticsExportJob.php:31–99` → CSV → `ExportTaskController` dan policy. Reaktivitas antar-tenant bukan inferensi dari elemen dropdown; lihat scope di BAB 7.
3. **Subscription dan Pricing:** `routes/settings.php:23,39,58–61`, `routes/pricing.php:16–22`; keduanya Livewire di bawah context tenant. SUB:41–45 juga memeriksa `subscription.manage`. `app/Providers/AppServiceProvider.php:84–87` mengikat kontrak portal ke `EntitlementService`. Implementasi ini memakai override/paket dan cache (`app/Modules/Subscription/Services/EntitlementService.php:136–179,531–538`), sedangkan beberapa jalur enforcement memakai kode kuota berbeda; semantik perangkat/user perlu diselesaikan per jenis kuota. Voucher dipakai melalui commit di checkout (`CheckoutOrderHandler.php:424–426` dalam direktori `app/Modules/Sales/Application/Handlers/`) dan `VoucherService.php:269–307,366–396` dalam `app/Modules/Pricing/Services/`; ketika validasi ketersediaan memasukkan reservasi aktif, meter tetap mengukur yang telah dipakai.

### 4.2 Grain, tipe dan waktu

| Sumber fisik | Writer/kontrak dan implikasi chart |
|---|---|
| `orders`: `order_date`, `created_at`, status, subtotal/discount/dpp/service/tax/rounding/amount | `database/migrations/2026_09_10_000003_create_orders_table.php:11–21`, `2026_09_18_060846_harden_currency_columns_on_orders_table.php:16–24`, `2026_09_19_101240_add_discount_fields_to_orders_table.php:15–20`. `CheckoutOrderHandler.php:307–316,346–368` menyimpan subtotal terpisah dari nominal checkout; `app/Modules/Sales/Domain/Services/OrderTotalsCalculatorService.php:24–108` memperlakukan pajak inklusif/eksklusif dan cash rounding berbeda. `order_amount` adalah ticket value, bukan padanan otomatis revenue net akrual. |
| `order_items`, produk/kategori, `product_stock_balances` | `database/migrations/2027_01_08_000001_add_open_price_and_order_item_snapshots.php:22–38`; `app/Modules/Sales/Domain/Services/OrderLinePreparationService.php:213–219,285–297` menyimpan subtotal/discount dan `hpp_snapshot` dari `standard_cost`. Checkout:428–451 menyimpan alokasi diskon order dan `net_line_total`. OV:339–355/OP:315–322 mengganti snapshot 0 dengan harga standar terbaru; ini basis rapor operational, tidak membuktikan FIFO jurnal. |
| `order_returns`, `order_return_items`, `payment_refunds` | `database/migrations/2026_12_12_000001_create_returns_and_payment_refunds_tables.php:31–49,107–119,159–178`. `app/Modules/Sales/Services/ReturnRefundService.php:264–266,361–396,617–648` membedakan subtotal, pembalikan diskon, pajak, service dan refund. Full return dicatat sebagai tipe retur; tidak ada cabang `order_status='refunded'` pada writer ini atau `app/Enums/OrderStatus.php:7–15`. Void punya writer berbeda (`VoidAndRestoreOrderHandler.php:84–119` dalam direktori checkout di atas). |
| `payments` per leg, captured time dan reference | `database/migrations/2026_09_22_020000_create_payments_table.php:21–53`, `2027_01_08_000005_add_gift_card_and_store_credit_to_payment_methods.php:15–27`. Checkout:465–511 menyimpan leg dan `captured_at`; `app/Enums/PaymentMethod.php:15–22` mencakup `gift_card` dan `store_credit`. Jumlah leg, order unik, captured tender, refund dan kas bersih adalah ukuran berbeda. |
| GL posted/reversed, `accounting_periods`, `chart_of_accounts`; target bulanan | `database/migrations/2027_01_06_000003_create_journal_entries_lines_and_balances_tables.php:17–54,102–125`; ANA:99–153 mengecek status, reversal, posting day, akun revenue dan scope cabang. `database/migrations/2027_04_04_000002_create_store_targets_table.php:14–29`: `target_period` dan nilai decimal per tenant/store/bulan, dengan `company_id`; writer DC:368–414. |
| `stores`, `devices`, `users`, `vouchers`, entitlement, snapshot persediaan | V28–V31 menghitung objek tenant saat render. `database/migrations/2027_01_05_000008_create_vouchers_gift_cards_and_store_credits_tables.php` mendefinisikan tabel; VOU:196–219 dan `app/Modules/Pricing/Models/Voucher.php:71–77,145–151` membaca counter/batas. `InventoryAnalyticsService.php:44–62` di `app/Modules/Reporting/Services/Analytics/` membaca snapshot untuk kartu valuation BI; tidak ada bukti snapshot itu menjadi input chart penjualan. |

`app/Modules/Reporting/Services/MetricRegistry.php:95–105,159–194` mendelegasikan definisi ke SAL dan FIN; SAL:314–391 memakai dua agregasi harian `UNION ALL`. Executive memakai kontrak decimal string lalu sebagian disalin sebagai `float`; angka parsial di PHP/JS, `Math.round`, `id-ID` dan `number_format(...,0)` hanya cocok sebagai presentasi IDR setelah agregasi decimal. Kontrak data yang direkomendasikan: `asOf`, rentang bisnis, zona, tenant/company/store yang efektif, status freshness, `bucketStart/bucketEnd`, unit, source basis, `decimal` mentah, `display`, status missing/zero/restricted dan key aksi stabil. Tidak ada bukti line chart utama membaca tabel materialisasi penjualan.

### 4.3 Rekonsiliasi lintas permukaan

| Permukaan pembanding | Yang terlihat dari sumber | Bukti / akibat |
|---|---|---|
| Gross/net KPI, chart, waterfall dan drawer | Gross akrual memakai subtotal; net mengurangi diskon dan `subtotal_returned`. Drawer tanggal memberi `SUM(order_amount)` di bawah `net_sales`. Drawer KPI memakai satu ranking dan satu tender breakdown bagi semua tipe kartu. | SAL:314–391; OV:435–463; DD:26–62,111–133; `resources/views/dashboard/partials/executive/kpi-drilldown-drawer.blade.php:61–125`. `CHT-009/013/016/020`. |
| Laba KPI, combo, outlet, produk, drawer | KPI FIN mempertahankan signed profit; combo/outlet/produk memotong negatif. Snapshot 0 beralih ke biaya standar saat ini; sparkline profit memakai margin global. | FIN:83–103; OV:339–355,396–407; OP:263–272,348–371; KPI:21. `CHT-010/016`. |
| Tender chart, mix, receipt dan cash collected | Chart dari tanggal order dan subset status; detail memakai filter metode lain dan leg count; receipt menampilkan leg sumber; `cash_collected` menjumlah tender dengan `created_at` dan himpunan status lain. | OV:234–333,509–518; DD:236–298; OP:606–635. `CHT-014/015/023`; jangan samakan total dengan penjualan akrual. |
| BI trend, MoM & CSV | Trend mengambil jurnal jika ada pada grain bucket; tanpa jurnal menggunakan POS. MoM memilih GL pada grain bulan dan rentang dari bulan `endDate`; CSV sales menghitung bucket dan mengekspor top produk. | ANA:145–205,656–671,738–775; BI:196–233; `app/Jobs/ProcessAnalyticsExportJob.php:89–99`. `CHT-017/018`. |
| Laporan `/reports/sales`, CSV dan EOD | Route lain, periode `Carbon` serta filter cabang berbeda; detailed summary mengurangi `payment_refunds.amount` dan clamp nol; export REPORT bukan snapshot V01. | `app/Modules/Reporting/Controllers/ReportController.php:35–73`; `app/Modules/Reporting/Services/ReportService.php:47–96,381–415`. Kesamaan nominal baru sah sesudah kontrak/tanggal/status disamakan. |
| Klaim GL | Service pembanding `reconcileNetSalesWithGl` menghitung selisih; indikator Executive tidak memanggilnya. | ANA:264–322; EX:300–356. `CHT-008`. |

## BAB 5 — Interaksi, lifecycle dan coverage ledger

| Jalur | Producer → consumer | Pergantian state, data kosong dan teardown |
|---|---|---|
| Global, cabang, target | HEAD:26–45 `wire:navigate`/reload; OUT:23–27,74–76 navigasi row; `resources/views/components/branch-switcher.blade.php:23–26,93–105` label session; `dashboard.blade.php:84–109` save → reload. | SSR memilih workspace dan membangun payload; cache dapat dikembalikan. Explicit reset store menghapus query. `CHT-007/011/022/025`. |
| V01–V03 | `app.js:136–200` → EJ:91–192,789–855; period/granularity/metric lewat `fetch`; tooltip HTML string memakai `escapeHtml` untuk label; click dispatch window event. | `setOption(..., true)`, observer ukuran/tema; destroy pada Alpine, `livewire:navigating` dan `pagehide`. Tidak ada bukti leak; reload BFCache, import yang gagal dan balapan masih perlu runtime. |
| V04/V05 | BR:28–53,78–101,115–149,175–203 → WV:198–280. | V04 request lokal; V05 toggle client-only dan hover, event slot. Keduanya punya affordance button. V05 105 tombol kecil; keterbacaan mobile belum diukur. |
| V06–V14 | SJ:168–203,237–242,253–306,661–718 dan OUT:58–72,114–122 → kartu/row; WV:47–54 membuka drawer KPI. | SVG kecil non-interaktif (parent button pada kartu). SVG outlet tidak punya loop JS. `update-dashboard-chart-${config.chartId}` ada pada kit SVG tetapi keenam mount tidak mengirim `chartId`. Resize cleanup hanya yang dipakai pada jalur itu. |
| Drawer tanggal dan jam | WV:202–237 → API:109–137 → DD:26–233 → `resources/views/dashboard/partials/executive/date-detail-drawer.blade.php:49–129` dan `hourly-orders-drawer.blade.php:49–129`. | Ringkasan + subset ticket 15/12; `hourly` pada respons date tidak dirender. Slot dan nominal tidak diikat ke kontrak yang sama dengan V01. |
| Drawer payment dan waterfall | WV:238–275 → API:140–165 → DD:236–324 → `resources/views/dashboard/partials/executive/payment-detail-drawer.blade.php:49–112`, `waterfall-step-drawer.blade.php:47–76`. | Drawer payment memuat summary, MDR literal dan contoh transaksi; waterfall menjelaskan satu step. Tidak ada UI status gagal pada cabang fetch ini. |
| Drawer KPI, BOM, receipt | WV:47–125,129–175; `resources/views/dashboard/partials/executive/kpi-drilldown-drawer.blade.php:47–125`, `product-recipe-bom-drawer.blade.php:47–134`, `digital-receipt-drawer.blade.php:48–140`; endpoint dari `routes/reports.php:24–25`. | KPI menggunakan payload SSR. BOM/receipt berstatus loading dan success, memakai `x-text` pada data. Detail merupakan pembanding financial/security untuk chart, bukan renderer chart baru. |
| V17–V21 | BV:82–126,131–198; BI:88–119,179–233; GJ:85–200. | Loading wrapper Livewire, Canvas mount jika seri isi; ketika node tetap ada, `wire:ignore`, ID tetap dan tidak ditemukan pengirim event update. Pindah tab/empty dapat membongkar dan mount ulang. GJ membersihkan listener, observer, instance. |
| V22–V33 | MV/CV dari archetype; SUB/VOU dari Livewire; V32/V33 kartu SSR. | Rerender pada boundary masing-masing. Tidak ada bukti polling/realtime chart untuk V11 atau meter voucher. Text label bisa dibaca HTML walau meter portal tidak memberi semantik progress. |

### Ledger kandidat, pendukung dan pengecualian

| ID | Bukti inklusi/eksklusi | Klasifikasi dan tindak lanjut |
|---|---|---|
| L01 | EJ:194–214,562–787 memiliki builder waterfall/heatmap/sparkline; call site REV:11–19/VOL:17–25,93–101 hanya revenue, stacked-bar, profitability. | Implementasi alternatif tanpa mount produksi yang ditemukan; BR/SJ adalah jalur yang dirender. |
| L02 | SJ:665–674,721–1070 mencakup line/stacked/combo; call site pada KPI hanya `type:'sparkline'`. | Support umum tanpa caller produksi yang ditemukan; beberapa tes membaca atau memanggil kit. |
| L03 | `app/Modules/Reporting/Services/DashboardService.php:224–244,409–418,512–573,614–653`; DC:37,114–125,348,414. | Histogram dan SVG lama tidak dipakai oleh action render sekarang; class masih direferensikan untuk invalidasi cache dan oleh tes. |
| L04 | EX:186–218,364–418 mengisi `sales_chart_options`/`chartOptions`. REV merender `revenue_series`; pencarian konsumen menemukan tes kontrak, bukan mount lain. | Payload builder ganda; cek kontrak eksternal sebelum melepas. |
| L05 | OV:110–111,540–597 menghitung sparklines 7 hari; KPI:15–23 memakai `revenue_series.data`. OP:324–371 menghasilkan sparkline produk; `product-economics.blade.php:114–128` tidak merendernya. | Hasil query tanpa konsumen visual di jalur yang ditelusuri. |
| L06 | ANA:574–645 heatmap 24×7, dipanggil `tests/Feature/Reports/Wave7SalesAnalyticsTest.php:269–314`; API demand heatmap `routes/reports.php:33` terdaftar, BR tidak memanggilnya. | Service alternatif/test dan API callable; tidak dihitung sebagai panel terpisah. |
| L07 | DD:64–86,111–123 menghasilkan distribusi 24 jam; drawer tanggal menampilkan ringkasan, order dan top produk. | Payload `hourly` tanpa render saat ini. Hourly drawer lain memakai event V05. |
| L08 | `resources/views/components/erp/rbi/chart-card.blade.php:9–61` slot dan `period-changed`; `components/erp/sub/quota-meter.blade.php:9–34` meter; `components/ui/progress/index.blade.php` komponen umum. | Chart-card/quota-meter muncul di preview `tests/Feature/Ui/TailAdminPhaseFiveAdoptionTest.php:15–25,67–76`; tidak ditemukan mount POS untuk ketiganya. |
| L09 | EX:237–292 `planVsActual`; `dashboard.blade.php:16–22` prefill `target_revenue`; OUT:104–112 meter ranking memakai perhitungan OP sendiri. | DTO plan/projection dan formulir konfigurasi; tidak ditemukan chart attainment agregat dari DTO. |
| L10 | MV:125–141, CV:58 dan seterusnya, BV:200–273,278–374,432–458,511–566; EX:221–224 tabel ekonomi/inventory/receipt/alerts. | Daftar/tabel, ringkasan kategori, bucket aging/snapshot, RFM, POS tender shift, inventori dan indikator record; tidak ada encoding skala tambahan. Dipertahankan sebagai pembanding, termasuk kualitas scope data. |
| L11 | `resources/views/finance/index.blade.php:13–35`; HEAD:16–19; GL:4–59. | Status periode/akun/jumlah jurnal dan jam render adalah konteks; dua klaim kesehatan agregat V32/V33 dihitung karena menyatakan verifikasi lintas record. |
| L12 | `routes/finance.php:25`, `resources/views/tables/index.blade.php:139–186`, `resources/views/layouts/app.blade.php:151–157`, `resources/views/components/ui/toast/index.blade.php:149`; `packages/devdojo-components/resources/components/progress/examples/basic.blade.php`. | Chart of accounts adalah tabel; tabel F&B memiliki badge status, bukan denah analitis; logo/barcode/icon, scroll/loader, toast progress, Monaco dan contoh package bukan chart bisnis POS. |
| L13 | `public/build/manifest.json:29–67`, distribusi editor di `packages/devdojo-components/public/devdojo/`, direktori build dan vendor. | **Kandidat tidak pasti:** parity artifact terpasang terhadap working tree/deploy, penggunaan integrasi atau template di luar checkout. Tidak menaikkan hitungan desain; ukur pada build/deploy berizin. |

Tidak ada kandidat *render site* sumber dalam entry point yang ditelusuri yang belum diklasifikasikan. L13 tetap terbuka di lapisan distribusi/runtime; ledger bukan daftar setiap ikon atau badge transaksi.

## BAB 6 — Temuan correctness, waktu, kontrak dan rekonsiliasi

### CHT-008 — “GL Match 100%” tanpa rekonsiliasi
**Tinggi · CODE-CONFIRMED · confidence tinggi · V32 · FIX-005.** Bukti: EX:300–333,344–355: `$isReconciled = ($unclosedShifts === 0 && $draftJournals === 0)`; variance/POS/GL selalu `0`. GL:11–34 menulis `POS Subledger & GL Match 100%` dan “Variance: Rp 0”. Pembanding ANA:304–322 benar-benar menghitung `bcsub`. **Akar/skenario:** kondisi operasional dipakai sebagai bukti kesamaan nilai; dua ledger tidak seimbang walau tidak ada shift/draft. **Dampak:** selisih tidak terlihat dan state variance tidak dapat dihasilkan oleh service ini. **Validasi:** fixture POS ≠ GL, shift/draft kosong, lalu fixture GL belum tersedia dan fixture benar-benar match; masing-masing harus punya state berbeda.

### CHT-009 — Retur berdiskon mengurangi net dua kali pada basis barang
**Tinggi · CODE-CONFIRMED · confidence tinggi · V01,V04,V06–V10,V17–V21,V32 · FIX-006.** Bukti: SAL:314–355,373–387 dan ANA:80–97,169–183,754–769 mengambil `SUM(subtotal_returned)` tanpa `discount_reversed`. `app/Modules/Sales/Services/ReturnRefundService.php:264–266,377–395` menulis keduanya; `app/Modules/Sales/Domain/Services/ReturnProportionCalculatorService.php:50–80` mengurangi pembalikan diskon dari subtotal diretur sebelum pajak/service. **Akar/skenario:** pada jalur POS operasional, penjualan 100 diskon 20 dan retur penuh 100 dengan reversal diskon 20 menjadi `100−20−100 = −20`; basis barang net yang dibalik adalah 80, sehingga total jual+retur 0. Jalur GL pada BI dapat menutupi perbedaan pada grain yang punya jurnal. Teks V06 mengklaim PB1/service termasuk (`KPI:37–47`, `WV:65–74`), tetapi SAL menjumlah subtotal dan writer menyimpan kolom pajak/service terpisah; V04 melabeli `Retur & Void` untuk nilai retur sementara order void dikeluarkan dari penjualan. **Dampak:** net, pertumbuhan, margin, AOV dan bridge bias; beda antarlaporan. **Validasi:** full/partial return dengan diskon, pajak inklusif/eksklusif, retur lintas hari dan void diuji terpisah pada basis akrual POS vs GL.

### CHT-010 — Laba negatif, satuan sumbu dan basis HPP menyimpang
**Tinggi · CODE-CONFIRMED · confidence tinggi · V01,V03,V04,V10,V12–V14 · FIX-006.** Bukti: FIN:83–103 `return bcsub($net,$cost,2)`; OV:186–187,396–407 `max(0.0, $net - $cogs)`; OP:263–272,348–369 memakai clamp serupa; EJ:65–70,520–535 `Math.abs` pada axis IDR dan sumbu margin `min:0,max:100`. OV:339–355 `COALESCE(NULLIF(oi.hpp_snapshot, 0), p.standard_cost, 0)`; VOL:173–175 mengklaim valuasi FIFO BOM. **Akar/skenario:** kalkulasi chart/table sendiri, mengabaikan signed profit dan revisi biaya historis. Net 80 dan HPP 100 memberi KPI −20, combo 0. Snapshot 0 dapat berubah dari waktu ke waktu jika standard cost diubah, tanpa bukti itu memang biaya historis. **Dampak:** kerugian tersembunyi, profit harian tidak menjumlah ke KPI, representasi axis tanda salah. **Validasi:** signed decimal, diskon besar, hari retur saja, reversal biaya sesuai disposition, snapshot nol/legacy, dan cost update; cocokkan total dengan definisi finance yang disepakati.

### CHT-011 — Target bulanan digunakan pada horizon yang berbeda
**Tinggi · CODE-CONFIRMED · confidence tinggi · V01,V13 · FIX-007.** Bukti: OV:160–166 `monthlyTarget / $range['days']` untuk bulan *sekarang*; EX:163,237–287 memasukkan net preset ke proyeksi berdasar hari berjalan bulan ini; OP:159–165,195–228 memakai target bulan berjalan untuk rasio rolling. **Akar/skenario:** target September 300 dan Oktober 310, periode 7 hari melintasi bulan tetap diberi total target Oktober 310. `today` bisa menerima satu target bulan. **Dampak:** keputusan staffing/attainment bias; cabang tanpa target tampil 0%. **Validasi:** target bulan berbeda, rolling lintas bulan, bulan lampau, nol vs belum disetel, dan jumlah bucket terhadap target parsial yang didefinisikan.

### CHT-012 — Granularity dan prior tidak mengikuti kalender
**Tinggi · CODE-CONFIRMED · confidence tinggi untuk grain dan sparse, sedang untuk efek overflow konfigurasi · V01–V03,V12–V14,V17–V21 · FIX-007.** Bukti: REV:78–87 dan VOL:122–136 menawarkan granularity; OV:131–142 menerima argumen tetapi OV:154–208 tetap `addDay()`, API:66–82 tidak menerima granularity combo. `$prevValues = array_values(...)` lalu `$prevValues[$i]` memajukan hari kosong; SAL:369–391 hanya mengembalikan tanggal dengan row. OV:614–637 mengunci tahun 365, memakai `subMonth()` pada tanggal sekarang dan `diffInDays($end)+1` pada end-of-day; Carbon 3 mengembalikan `float` (`vendor/nesbot/carbon/src/Carbon/Traits/Difference.php:286–309`). OP:159–165 default 30 hari untuk preset kalender, terpisah dari resolver OP:731–743. **Akar/skenario:** dua seri tidak berbagi kalender dense atau ID bucket; tanggal prior yang hanya berisi hari terakhir terplot pada posisi pertama. Risiko tambahan: hari ekstra pada pembanding, overflow akhir bulan, hari terakhir tahun kabisat hilang dari seri. **Dampak:** perbandingan period misleading, rentang chart dan KPI dapat berbeda. **Validasi:** 1/7/14/30 hari, 31 → bulan Februari, tahun kabisat, minggu ISO lintas tahun, hari tanpa penjualan, lookup tanggal batas prior dengan Carbon terpasang.

### CHT-013 — Klik revenue tidak sampai ke drawer; combo dan detail tidak mempertahankan tanggal/basis
**Tinggi · CODE-CONFIRMED · confidence tinggi · V01,V03 · FIX-008.** Bukti: REV:11–19 tidak menetapkan `drilldownType`; EJ:81–89,130–152 mengirim `revenue`; WV:198–220 menangani `date`. Pada combo EJ:146–148 mengirim `params.name`, OV:396–398 memberi `d M`, dan API:109–117 mengharuskan tanggal lalu DD:26–29 mem-parse. DD:57–62 menghitung `totalNet` dari `o.order_amount`; SAL:373–387 dari subtotal, discount dan retur. **Akar/skenario:** label presentasi dijadikan key; titik di Desember tahun lampau tidak membawa tahun, dan gross margin point diberi detail ticket value. **Dampak:** drilldown tidak berfungsi bagi revenue atau salah hari/definisi bagi combo, tanpa rekonsiliasi nilai. **Validasi:** klik bucket lintas tahun dan pada retur tanpa order hari itu; drilldown wajib menampilkan start/end ISO, nominal yang sama, serta basis ticket value terpisah.

### CHT-014 — Tender valid masuk Cash dan `Tx` punya beberapa definisi
**Tinggi · CODE-CONFIRMED · confidence tinggi · V02,V16 · FIX-009.** Bukti: OV:234–252 memakai status/order-date dan `COUNT(*)` serta `COUNT(DISTINCT o.id)`; OV:254–295 `?? 'Cash'`, menjumlah order unik per raw method menjadi kanal; `app/Enums/PaymentMethod.php:17–22` mendefinisikan gift card/store credit. DD:240–284 punya peta berbeda, `COUNT(*)`, tidak membatasi status order seperti chart, dan `fee_rate` literal. EJ:45–49,441–445 memberi warna yang sama pada Card/Invoice. **Akar/skenario:** satu order dengan beberapa leg/metode dan voucher tender tersimpan; hasil cash, volume dan count per kanal tidak setara satu sama lain, walau di UI sama-sama berlabel `tx`. **Dampak:** rekonsiliasi terhadap laci, settlement dan jumlah order misleading; MDR tampil seperti fakta. **Validasi:** split cash+card, multi-leg same method, qris+ewallet, gift card dan store credit, refund, status nonfinal, capture di hari berbeda, tarif efektif/tidak dikenal. Periksa invariant untuk count yang memang dapat dijumlah.

### CHT-015 — Filter panel, ringkasan dan drawer kehilangan konteks
**Tinggi · CODE-CONFIRMED · confidence tinggi · V02,V04 · FIX-008/FIX-009.** Bukti: EJ:130–152 mengirim `name` tanggal dan `method` seri, WV:238–249 memilih `detail.name || detail.method`; DD:240–246 mengarahkan metode tidak dikenal ke kelompok transfer. BR:36–53,78–80 mengirim label step tanpa periode, WV:257–269 memasukkan periode global. VOL:74–87 membaca `pmItems`/`total_volume_formatted` SSR, sementara EJ:829–834 hanya mengganti `chartData`; DD:307–323 mencari label, beberapa label lokal tidak match dengan penjelasan key Inggris. **Akar/skenario:** periode lokal 7D di halaman 30D, klik segmen atau step. **Dampak:** detail mengambil kanal/tanggal/periode salah; legenda Payment tetap angka periode SSR; label tidak stabil lintas bahasa. **Validasi:** pada fixture panel dengan periode global berbeda, cocokkan data point, ringkasan, unit dan detail terhadap payload filter efektif.

### CHT-016 — Tren sintetis, delta dan label KPI tidak didukung lineage
**Tinggi · CODE-CONFIRMED · confidence tinggi · V06,V09–V11,V22–V27 · FIX-010.** Bukti: KPI:15–28,37–49,142–157 `netDelta` untuk Gross, `net × margin` untuk profit, dan `[max(1, $openCount - 2), …]`; OV:106–111,600–608 mengeluarkan `active_orders` tetapi EX:138–160 dan DC:137–145 tidak meneruskannya. WV:96–125 `'+1.8%'`, `'7 Active'`; MV:27–49 dan CV:33–54 default/literal `+0.0%`; `components/erp/stat-card.blade.php:25–41,72–79` memberi panah naik jika `+`. CS:83–96 menghitung keseluruhan shift, walau V25 bertitel Today. **Akar/skenario:** placeholder/atribut legacy digunakan pada grafik final; tidak ada histori open yang dibuktikan. **Dampak:** kartu dan drawer bertentangan; zero palsu/kenaikan palsu; shift lintas tengah malam memengaruhi “Today”. **Validasi:** fixture delta gross/net berlawanan, riil ATV, open count 0 dan >0, shift semalam, baseline tidak tersedia; tampilkan N/A yang jujur ketika tidak ada histori/pembanding.

### CHT-017 — Livewire menghitung opsi baru tanpa menyerahkannya ke Canvas
**Tinggi · CODE-CONFIRMED untuk celah wiring · confidence tinggi · V17 · FIX-010.** Bukti: BI:179–229 menyusun ulang; BV:184–198 mempertahankan ID saat kedua seri berisi; `resources/views/components/erp/chart.blade.php:13–22` menerapkan `wire:ignore`; Livewire lokal `vendor/livewire/livewire/dist/livewire.esm.js:16351–16359` melewati patch node; GJ:147–166 hanya menunggu `update-chart-${chartId}`; pencarian call site tidak menemukan emitter untuk ID tersebut atau `wire:key` berdasarkan filter. **Akar/skenario:** dua cabang memiliki seri berisi, pengguna mengganti filter tanpa berpindah tab. **Dampak:** server dan kartu/tab mendapatkan data baru, Canvas dapat tetap menampilkan seri lama. **Validasi:** ganti cabang/tanggal dari seri nonempty→nonempty, cek pergantian options dan grafik; uji empty, tab switch dan navigasi ulang sebagai pembanding.

### CHT-018 — Trend BI, MoM dan CSV tidak memiliki kontrak harian bersama
**Sedang · CODE-CONFIRMED · confidence tinggi · V17–V21 · FIX-010.** Bukti: ANA:145–205 hanya memakai union key yang memiliki data; BI:204–225 menggunakan axis category berjarak sama. ANA:656–671 memilih bulan kalender dari `endDate`; ANA:771–775 memilih satu basis untuk bulan bila ada jurnal; daily memilih per bucket. BV:131–179 tidak selalu menyatakan cutoff penjualan bulan berjalan. `app/Jobs/ProcessAnalyticsExportJob.php:89–99` hanya mengeluarkan `count($trend)` serta produk. **Akar/skenario:** dua hari berisi yang terpisah lama tampak berdampingan; filter 7 hari dapat tetap menunjukkan dua bulan; satu jurnal tanggal tertentu dapat menimbulkan perbedaan agregat grain. **Dampak:** pembaca menganggap seri dan CSV mencerminkan hari penuh sama. Tidak diasumsikan MoM wajib mengikuti filter start ataupun CSV wajib identik dengan chart tanpa kontrak produk. **Validasi:** seri sparse, MTD dan full month, GL terposting sebagian dan reversal; cocokkan data export yang memang dijanjikan atau beri label summary-only yang eksplisit.

### CHT-019 — Toggle heatmap mengubah angka, bukan makna visual keseluruhan
**Sedang · CODE-CONFIRMED · confidence tinggi · V05 · FIX-011.** Bukti: EX:219 mengirim default transaksi; OP:53–69,132–138 menyediakan dua metric dan dua share; BR:115–124,175–201,210–227 mempertahankan peak/quiet, warna berdasarkan `$txVal` dan `share_pct` ketika revenue dipilih. Footer menyatakan warna transaksi. OP:57 memakai `order_amount`, dan max termasuk sel luar jam tampilan (`:63–69,86–100`). **Akar/skenario:** peak tx jam 08, nominal terbesar jam 19, lonjakan setelah jam 21. **Dampak:** label Revenue mengubah angka tanpa mengubah pola yang dilihat; area tampil bisa jauh kurang kontras, quiet mengabaikan sel nol, empty memberi jam default. **Validasi:** fixture peak tx ≠ peak nilai, peak di luar domain, semua nol, 07–21, dan bandingkan dengan detail slot. Jika encoding ganda dipertahankan, beri label yang dekat dengan kontrol dan daypart.

### CHT-020 — Outlet dan kategori memakai grain/denominator yang tidak sebanding
**Tinggi · CODE-CONFIRMED · confidence tinggi · V06–V08,V12–V15 · FIX-006/FIX-011.** Bukti: OP:175–193 `SUM(subtotal_amount - discount_amount)` tanpa retur; OP:220–237 menambah satu nilai lalu `addDays($stepDays)` tanpa agregasi bucket. OV:471–500 `->limit($limit)` lalu `$rawCats->sum('revenue')`, pengelompokan nama kategori dan hanya item discount. Checkout:428–447 memiliki `allocated_order_discount_amount` dan `net_line_total`. OUT:84–109,150–161 memberi minimum lebar untuk nilai 0. **Akar/skenario:** retur di tengah interval, spike pada hari dilewati, enam kategori bernama/bernominal tumpang tindih, diskon keranjang lintas kategori. **Dampak:** kontribusi outlet/category share tampak lengkap dan tren dapat menghilangkan puncak; net ranking tidak cocok dengan KPI. **Validasi:** fixture >5 kategori/Other, nama sama, bar nol/negatif, return after-sale, dan spike tiap hari; total/remainder dan bucket harus teruji.

### CHT-023 — Kalender order, retur, tender, GL dan driver tidak konsisten
**Tinggi · CODE-CONFIRMED untuk perbedaan implementasi · confidence tinggi; efek produksi belum diketahui · V01–V05,V06–V10,V12–V27 · FIX-007.** Bukti: `config/app.php:68` UTC, `CheckoutOrderHandler.php:351` menyimpan `now()->toDateString()`; SAL:301–312,342–355 memakai kalender Jakarta, UTC range dan konversi tanggal retur hanya untuk driver `mysql`; ANA:81–96,754–761 memakai `DATE(COALESCE(...))` mentah, ANA:114,145–151 memakai posting date GL; OV:234–239,509–518 memakai tanggal order vs timestamp payment yang berbeda. OP:39–51 `mysql`/SQLite punya konversi, fallback `EXTRACT(DOW...)` memakai basis berbeda; DD:65–76,152–156 hardcode fungsi MySQL. MS:80–83,217–225 membangun batas WIB, memformat ke string sebelum konversi slot, dan MV:136 melabeli count order sebagai “customers”. **Akar/skenario:** sale 00:15 WIB, retur 23:50 UTC, capture esok hari, lingkungan `mariadb` yang melaporkan nama driver berbeda. **Dampak:** bucketing/weekday salah atau query gagal pada kombinasi driver; hari bisnis tidak dapat ditentukan dari label saja. **Validasi:** fixture sebelum/sesudah midnight WIB (dan zona tenant bila didukung), business date vs posting date, fallback created time, MariaDB via konfigurasi nyata serta SQLite hanya untuk kontrak yang memang didukung.

## BAB 7 — Temuan tenant, company, cabang dan security

### CHT-001 — Izin margin berbeda antara initial render, refresh dan detail
**Tinggi · CODE-CONFIRMED · confidence tinggi · V01,V03,V04 · FIX-001.** Bukti: EX:92–104 `dashboard.metric.profit_margin` atau wildcard/admin; API:39–49,72–81 menggunakan `reports.view_margins` **atau** nama `Manager` dkk; API:86–95 dan DD:307–316 tidak meneruskan izin, OV:435–463 default `true` dan mengisi COGS/laba. BR:36–46 memasang respons refresh. **Akar/skenario:** Manager terautentikasi yang diizinkan masuk route tetapi tidak mempunyai hak margin SSR; initial response dan API tidak sama. **Dampak:** kerahasiaan nominal HPP, laba, dan margin dalam tenant. **Validasi:** fixture positif dan negatif khusus izin margin di initial HTML, JSON refresh dan detail; assertion bahwa field sensitif tidak muncul pada tiap respons negatif, termasuk markup tersembunyi.

### CHT-002 — Ranking tidak membatasi outlet pada himpunan yang diizinkan
**Tinggi · CODE-CONFIRMED · confidence tinggi · V12–V14; pembanding V06–V11 · FIX-002.** Bukti: DC:89–125 fallback memakai archetype role dan validasi store hanya untuk pilihan eksplisit; EX:168–170 `getOutletComparison($tenantId,$period,$hasMarginPermission)`; OP:157–181,195–215,241–272 mengambil seluruh store aktif tenant, OUT:74–124 dan `kpi-drilldown-drawer.blade.php:78–94` merender hasil. **Akar/skenario:** user bercabang terbatas yang sah masuk workspace Executive (misalnya archetype role Executive) melihat angka outlet lain pada ranking; klik outlet dapat ditolak oleh DC:102–104, tetapi angka sudah muncul. **Dampak:** akses lintas cabang dalam tenant dan cache dapat mewariskan himpunan yang lebih luas jika scope belum dinormalisasi. **Validasi:** fixture dua cabang berotorisasi berbeda dengan angka penanda; cek SSR, drawer, link dan cache untuk dua user role sama dengan daftar outlet berbeda.

### CHT-003 — Scope cabang BI dan export tidak diputuskan di boundary data
**Tinggi · CODE-CONFIRMED · confidence tinggi · V17–V21; juga tab BI non-chart · FIX-002.** Bukti: BI:31–47 `public ?int $selectedStoreId = null`, BI:70–78 hanya nama role, BI:185–198 daftar store tenant dan mengirim null/ID langsung; ANA:47–65,80–88,141–143,738–761 baru memberi predicate cabang ketika ID tidak null. BI:132–154 meneruskan ID ke export, job `app/Jobs/ProcessAnalyticsExportJob.php:74–94` memakainya. `app/Policies/ExportTaskPolicy.php:29–40` membolehkan Manager/Owner satu tenant tanpa uji cabang task; `ExportTaskController.php:43–53` memeriksa Gate dan direktori tenant. **Akar/skenario:** Manager cabang resmi, tanpa hak konsolidasi, menerima query BI tanpa store filter; task dan unduhan punya batas tenant tapi tidak mewarisi otorisasi cabang pemohon. **Dampak:** ringkasan/CSV dapat membawa angka outlet dalam tenant di luar kewenangan. **Validasi:** feature tests negatif untuk daftar/scope All, action export dan download dua Manager berbeda cabang, role direvisi setelah antrean, dua tenant dan Owner konsolidasi yang sah. Middleware Livewire (`RequiresTenantContext.php:82–102`) mengisi tenant dan allowed stores; query yang tercatat tidak menggunakannya sebagai allowlist.

### CHT-004 — Unit economics/BOM mengekspos field biaya tanpa masker yang dipakai chart
**Tinggi · CODE-CONFIRMED · confidence tinggi · V03,V04,V10,V12; pembanding produk · FIX-001/FIX-003.** Bukti: EX:219–223 memanggil `getProductUnitEconomics` tanpa flag; OP:298–320,364–371 membentuk `unit_cogs/gross_profit/margin_pct`; `resources/views/dashboard/partials/executive/product-economics.blade.php:12–20,121–124` meneruskan dan merender angka. DC:440–445 meneruskan tenant+product, OP:391–424 mengembalikan cost ingredients dan stock distribution seluruh tenant untuk produk itu. **Akar/skenario:** peran yang disembunyikan chart margin melihat biaya melalui tabel atau drawer yang berada pada workflow analitik sama. **Dampak:** otorisasi visual tidak melindungi data sensitif di payload, rincian stok dapat melampaui scope outlet. **Validasi:** fixture produk/BOM dengan biaya dan dua outlet; assertion penghapusan field sensitif serta scope distribusi secara server-side, bukan sekadar kelas CSS.

### CHT-005 — Receipt detail memakai tenant tanpa verifikasi cabang order
**Tinggi · CODE-CONFIRMED · confidence tinggi · pembanding V01/V02/V05 dan tabel Recent Transactions · FIX-003.** Bukti: DC:429–435 memakai `requireTenantId()` + order ID; OP:580–586 memakai `o.tenant_id` dan `o.id` tanpa predicate store; OP:606–635 menyertakan payment rows, nama pelanggan/kasir, dan GL opsional. `routes/reports.php:18–25` melindungi route secara peran; query GL `runAs` memakai cabang context, yang tidak memperbaiki scope query order/tender. **Akar/skenario:** caller resmi berotorisasi cabang A tetapi receipt berada di B dalam tenant yang sama. **Dampak:** data order dan payment detail tidak mengikuti otorisasi drilldown. **Validasi:** policy/feature test positif untuk order di cabang berizin dan tes penolakan order cabang lain / tenant lain; uji allowlist response dan izin terpisah untuk GL.

### CHT-006 — Filter company hanya masuk ke sebagian pembilang/penyebut
**Tinggi · CODE-CONFIRMED · confidence tinggi pada jalur yang memiliki `orders.company_id` · V01–V10,V12–V16,V32 · FIX-002/FIX-004.** Bukti: DC:98–124 mengambil `company_id` numerik tanpa uji korelasi store; SAL:326–355 memfilter company hanya pada query orders, retur hanya tenant/store; EX:122–129,163–184,219–223 membangun COGS, tender, ranking, heatmap tanpa company; API:43–49,76–81 membangun refresh tanpa company. Builder target OV:160–166 pun berbeda dari EX:244–253. **Akar/skenario:** tenant dua entitas, selected company tidak sama dengan cabang aktif atau fixture retur dari dua entitas. **Dampak:** label/filter legal entity berubah antar-render dan angka berpotensi tercampur di dalam tenant; tidak ada kesimpulan pelanggaran ACL company tanpa definisi/fixture kewenangan per entitas. **Validasi:** dua company/toko dalam tenant, satu join mismatch, hasil initial/refresh/drawer/export dan audit predicate per relasi termasuk data legacy.

### CHT-007 — “All Branches” sesi berbeda dari scope dashboard dan API
**Tinggi · CODE-CONFIRMED · confidence tinggi · V01–V16,V32 · FIX-002/FIX-004.** Bukti: `app/Http/Middleware/SetTenantContext.php:234–264` menyimpan `'all'` namun menjalankan `StoreResolver::resolve`, `app/Core/Context/StoreResolver.php:65–75` fallback `$allowed[0]`. `resources/views/components/branch-switcher.blade.php:23–26` memberi label consolidated; DC:98–107/API:189–199 membaca context store. `RequiresTenantContext.php:85–97` mengulang perilaku default berbeda dari BI null; laporan `ReportService.php:47–84` punya jalur baca sesi. **Akar/skenario:** Owner dua cabang memilih All dan tidak mengirim store numerik; KPI memakai cabang konkret, ranking tetap tenant-wide. **Dampak:** KPI dan tabel memberi kesan scope konsolidasi yang salah; hasil berbeda antarhalaman. **Validasi:** matriks session `all`, store aktif, explicit store dan pergantian perusahaan untuk Owner/Manager, termasuk role custom; label dan set ID efektif harus sama.

### Kontrol yang ditemukan dan batas penilaian

- Chart API bukan publik. `routes/reports.php:18–48` menetapkan auth, tenant context, email/onboarding, kelompok peran, dan entitlement download. `RoleMiddleware.php:28–54,63–95` mengakui role efektif per cabang/custom, sementara BI boot memakai nama role utama. API:168–199 memeriksa tenant dan `canAccessStore` pada pilihan cabang eksplisit. `User.php:382–420,442–451` membedakan akses cabang dan hak konsolidasi.
- Mayoritas query utama memiliki predicate tenant serta join komposit; export mempunyai pemeriksaan tenant Gate dan path. Bukti terbatas pada query yang disebut. Tender detail menggunakan join `stores` hanya pada `id` (DD:264–267); perlu invariants skema dan validasi relasi, bukan klaim lintas tenant. Bound SQL sudah digunakan untuk store/time di jalur diperiksa. Tetapkan validasi enum/range dan batas rentang pada boundary, termasuk periode invalid yang saat ini fallback 30 hari dan state tanggal BI yang langsung di-parse.
- Jalur render aktif memakai `@js`, Blade escaped output, `x-text` dan formatter `escapeHtml` (EJ:56–62,249–265); kit SVG memakai `textContent` untuk label (SJ:79–86). Ada `innerHTML` untuk geometri SVG; jalur aktif mengubah nilai menjadi angka sebelum membuat path (SJ:677–718). CSP pada `app/Http/Middleware/SecurityHeaders.php:24–42` masih mengizinkan `unsafe-inline`/`unsafe-eval`, relevan terhadap Alpine aktif; ini tidak membuktikan injeksi yang dapat dijalankan. Uji defensif escaping karakter khusus pada render, payload dan CSV; minimalkan field sensitif yang diterbitkan.

## BAB 8 — Temuan UX, aksesibilitas, performa dan ketahanan

### CHT-021 — Chart Canvas dan drawer belum menyediakan akses setara
**Tinggi · CODE-CONFIRMED untuk wiring/markup · confidence tinggi; konformansi runtime belum diukur · V01–V17,V28–V31 · FIX-011.** Bukti: EJ:130–152,219–224 memasang interaksi click dan `aria.enabled`; GJ:13–35 tidak mendaftarkan installer Aria (`node_modules/echarts/lib/component/aria/install.js:44–49`, `lib/visual/aria.js:134,206`); GJ:97–103 memberi BI fallback `role=img` + label generik. REV:92–103 dan VOL:65–71,145–151 tidak punya data table/focusable points pada kontainer; OUT:74–76 memakai `onclick` pada `<tr>`. WV:279–280 menangani Escape, sementara drawer Executive memakai `aria-modal` (mis. `date-detail-drawer.blade.php:4–23`) tanpa trap/restore yang ditemukan. BR:184–201 memakai `title` dan hover; SJ:268–285,382–395 memberikan petunjuk arrow pada sparkline yang non-interaktif. **Akar/skenario:** pembaca keyboard atau screen reader ingin data dan drilldown yang sama; user touch harus membedakan segmen kecil atau scroll grid. **Dampak:** sebagian aksi/data tidak punya jalur setara; fokus modal berisiko keluar. **Validasi:** jalur keyboard/AT untuk aksi serta data, label/toggle state, fokus trap+return, kontras light/dark termasuk pemisahan Card/Invoice, reduced motion, touch dan 320/768/1366 px dengan label panjang. Jangan menyatakan lulus WCAG dari komentar.

### CHT-022 — Respons lama atau kegagalan meninggalkan UI dalam konteks salah
**Tinggi · CODE-CONFIRMED untuk tidak adanya proteksi · confidence tinggi; frekuensi runtime tidak diketahui · V01–V05,V17 · FIX-012.** Bukti: EJ:789–839 mengubah state sebelum `await`, menerima respons mana saja, hanya memeriksa `res.ok`, dan selalu menghapus loading; BR:36–53 serta WV:129–175,202–275 memakai pola sama. GJ:12–40 menyimpan promise import tanpa reset pada reject. EX:105–113,227 memakai cache 180 detik; HEAD:16–18,38–45 menampilkan `now()` dan reload biasa. DC:414 memakai invalidator legacy; `DashboardService.php:775–797` menghapus key `pos:dash` hanya melalui jalur Redis, berbeda dengan EX:424–447 yang menaikkan versi. **Akar/skenario:** pergantian dua filter cepat, respons pertama pulang paling akhir, atau jaringan gagal/mount gagal; retry bisa memperlihatkan angka lama dengan chip baru dan “Updated” sekarang. **Dampak:** pembacaan data stale tanpa indikasi, drawer kosong, hasil reload tidak dapat dipercaya sebagai refresh. **Validasi:** urutan respons terbalik, abort/unmount, 403/422/500/offline dan import gagal, cache hit target update di store backend yang didukung, cek timestamp actual `asOf`. Cleanup yang sudah ada bukan bukti kebocoran heap.

### CHT-024 — Meter kuota menyamakan batas besar/khusus dengan “Unlimited”; voucher memakai counter commit
**Sedang · CODE-CONFIRMED · confidence tinggi · V28–V31 · FIX-013.** Bukti: SV:70–76,88–94,106–112 `>= 1000 ? 'Unlimited'` dan fallback lebar `15/20/25`, termasuk limit 0. `app/Modules/Subscription/Services/EntitlementService.php:531–538` hanya memakai sentinel `PHP_INT_MAX` untuk unlimited/−1; SUB:138–155 memakai `max_devices/max_users`, sedangkan `EntitlementService.php:60–62,209–242` memakai kode `max_devices_per_store/max_employees` pada method lain. VV:90–101 menunjukkan `used_count`, dan `app/Modules/Pricing/Services/VoucherService.php:105–111,220–227` memasukkan reservasi aktif untuk ketersediaan. **Akar/skenario:** plan finite 1.000 atau 0; voucher masih belum menghabiskan counter commit tetapi slot terakhir sedang direservasi. **Dampak:** bar tidak mewakili kuota, dan penggunaan committed bisa disalahbaca sebagai slot tersedia/realtime. Tidak dinyatakan policy voucher salah; semantik ukurannya berbeda. **Validasi:** limit 0/1/999/1000/unlimited/over-limit, ketiga predikat counter vs enforcement, reservasi, commit/release dan restore voucher.

### CHT-025 — Payload dan query punya kerja tanpa konsumen; budget belum terukur
**Sedang · CODE-CONFIRMED untuk kerja tanpa konsumen · confidence tinggi; biaya aktual belum diketahui · V01–V17 · FIX-014.** Bukti: OV:110–111,540–597 menjalankan query 7 hari; EX:138–160 tidak membawa `sparklines`, KPI:15–23 memakai array lain. EX:186–218 membangun opsi duplikat; OP:324–371 menghitung sparkline produk tanpa render. DD:57–76 membuat banyak agregasi terpisah; ANA:487–511 self-join pasangan item, dengan `minOccurrences=1` di BI:234. **Akar/skenario:** cache miss Executive atau filter BI pada tenant yang mempunyai banyak item/leg per order. **Dampak:** query/transfer tambahan dan risiko beban; tidak ada temuan SLA atau N+1 chart yang diukur. **Validasi:** ukur cold/warm dan payload per route, EXPLAIN untuk date function/join, deadline interaksi dan heap/instance setelah navigasi, serta pastikan penghapusan hanya setelah menemukan semua konsumen lama.

### CHT-026 — Finance Outbox menunjukkan 100% dari satu status
**Sedang · CODE-CONFIRMED · confidence tinggi · V33 · FIX-005.** Bukti: `app/Modules/Finance/Controllers/FinanceDashboardController.php:45–47` hanya `PENDING`, `app/Modules/Finance/Enums/OutboxStatusEnum.php:9–13` juga punya `PROCESSING`, `FAILED`, `DEAD_LETTER`; `resources/views/finance/index.blade.php:36–42` memberi `100% Synchronized` jika pending nol. **Akar/skenario:** satu dead letter tanpa item pending. **Dampak:** operator melihat sinyal hijau saat masih ada pekerjaan gagal. **Validasi:** fixture tiap state, kombinasi dan zero workload; sertakan as-of dan definisi penyebut bila menampilkan persen.

### Bukti pendukung performa/UX

- Query outlet set-based: OP:171–215; `tests/Feature/Reports/Wave10CDashboardSqlAndHydrationTest.php:94–158` mengassert ≤4 untuk lima outlet pada fixture. Ini bukti rancangan tes, bukan angka query yang diobservasi sekarang. Migration `2027_05_02_000001_add_wave11_performance_composite_indexes.php:15–54` mengusulkan indeks `orders` date/status, `payments` created, retur completed/created dan `journal_entries` posting date. Pemakaian indeks, N+1 saat akses relasi non-chart dan cardinality aktual belum ditetapkan.
- Asset lokal dari `du -b public/build/assets/{dashboardCharts-nLS9IAwP,dashboardEcharts-B4p7zeui,erpChart-CJ0jCVVv,vendor-echarts-CHKJH-yx}.js`: **21.330 / 17.847 / 5.508 / 594.505 byte** mentah, exit **0**. Tidak termasuk cache network, kompresi atau waktu parse. ResizeObserver dan disposal sudah nyata di kode; dua jalur tema (observer + event) dapat memicu rerender ekstra, perlu pengukuran.
- Legend membedakan nominal dan unit pada tooltip dengan format IDR/tx, tetapi state belum semantik pada segmented controls. Layout heatmap `min-w-[540px]` dan outlet `min-w-[780px]` memakai horizontal overflow, kontainer Canvas memiliki tinggi tetap responsif; keterjangkauan target sentuh, focus-visible, contrast ratio, label panjang, print/CSV alternatif dan reduced motion belum disertifikasi.

## BAB 9 — Matriks C1–C15 dan cakupan regresi

**Kolom:** C1 lineage/entry point; C2 rumus dan unit; C3 periode/zona waktu; C4 grain/relasi/bucket; C5 KPI/tabel/detail/export; C6 tenant/company/cabang; C7 kontrak/normalisasi/serialisasi; C8 state/lifecycle; C9 filter/event/drilldown; C10 UX, format, empty/responsive; C11 aksesibilitas; C12 performa; C13 security dan sensitivitas; C14 resilience/freshness/error; C15 bukti cakupan tes statis.

**Kode:** `S` bukti sumber memadai untuk aspek yang ditinjau (bukan lulus runtime); `F` kegagalan/celah dibuktikan sumber; `U` belum diputuskan atau perlu eksekusi; `–` tidak berlaku langsung. Pada C15, `S` berarti ada assertion relevan dan `U` berarti belum ada assertion yang tepat untuk jalur yang diperiksa; tidak menandakan test pass.

| ID | C1 | C2 | C3 | C4 | C5 | C6 | C7 | C8 | C9 | C10 | C11 | C12 | C13 | C14 | C15 | Temuan utama (CHT-) |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| V01 | S | F | F | F | F | F | F | S | F | F | F | U | F | F | S | 001,006,007,009,011–013,021–023,025 |
| V02 | S | F | F | F | F | F | F | S | F | F | F | U | U | F | S | 006,007,014,015,021–023,025 |
| V03 | S | F | F | F | F | F | F | S | F | F | F | U | F | F | S | 001,004,006,007,010,012,013,021–023,025 |
| V04 | S | F | F | S | F | F | F | S | F | F | F | F | F | F | S | 001,006,007,009,010,015,021–023,025 |
| V05 | S | F | F | F | S | F | S | S | F | F | F | U | U | F | S | 006,007,019,021–023 |
| V06 | S | F | F | S | F | F | S | S | S | U | F | U | U | F | U | 002,006,007,009,016,020,021,023,025 |
| V07 | S | F | F | S | F | F | S | S | S | U | F | U | U | F | U | 002,006,007,009,020,021,023,025 |
| V08 | S | S | F | S | F | F | S | S | S | U | F | U | U | F | U | 002,006,007,020,021,023,025 |
| V09 | S | F | F | S | F | F | S | S | S | U | F | U | U | F | U | 002,006,007,009,016,021,023,025 |
| V10 | S | F | F | F | F | F | S | S | S | F | F | U | F | F | U | 002,004,006,007,009,010,016,021,023,025 |
| V11 | S | F | F | F | F | F | F | S | S | F | F | U | U | F | U | 002,006,007,016,021,022,025 |
| V12 | S | F | F | S | F | F | S | S | F | F | F | S | F | F | S | 002,006,007,010–012,020,021,023 |
| V13 | S | F | F | F | F | F | S | S | F | F | F | S | F | F | U | 002,006,007,011,012,020,021,023 |
| V14 | S | F | F | F | F | F | F | S | F | F | F | S | F | F | U | 002,006,007,012,020,021,023 |
| V15 | S | F | F | F | F | F | S | S | – | F | U | U | U | U | U | 006,007,020,023 |
| V16 | S | F | F | F | F | F | S | S | – | F | U | U | U | U | U | 006,007,014,023 |
| V17 | S | F | F | F | F | F | F | F | F | F | F | U | F | F | S | 003,009,017,018,021–023,025 |
| V18 | S | F | F | F | F | F | S | S | S | U | U | U | F | U | S | 003,009,018,023 |
| V19 | S | S | F | S | F | F | S | S | S | U | U | U | F | U | S | 003,018,023 |
| V20 | S | F | F | F | F | F | S | S | S | U | U | U | F | U | S | 003,009,018,023 |
| V21 | S | F | F | F | F | F | S | S | S | U | U | U | F | U | U | 003,009,018,023 |
| V22 | S | F | F | S | F | S | F | S | – | F | U | U | S | U | U | 016,023 |
| V23 | S | F | F | S | F | S | F | S | – | F | U | U | S | U | U | 016,023 |
| V24 | S | F | S | S | F | S | F | S | – | F | U | U | S | U | U | 016 |
| V25 | S | F | F | F | F | S | F | S | – | F | U | U | S | U | U | 016 |
| V26 | S | F | S | S | F | S | F | S | – | F | U | U | S | U | U | 016 |
| V27 | S | F | S | S | F | S | F | S | – | F | U | U | S | U | U | 016 |
| V28 | S | F | – | S | F | S | F | S | – | F | F | U | S | U | S | 021,024 |
| V29 | S | F | – | F | F | S | F | S | – | F | F | U | S | U | S | 021,024 |
| V30 | S | F | – | F | F | S | F | S | – | F | F | U | S | U | S | 021,024 |
| V31 | S | S | – | S | F | S | S | S | S | F | F | S | U | U | S | 021,024 |
| V32 | S | F | F | F | F | F | F | S | – | F | U | U | U | F | U | 006–009,022 |
| V33 | S | F | – | F | F | U | F | S | – | F | U | U | S | F | U | 026 |

### Tes yang memang ada (dibaca, tidak dijalankan)

| Bukti | Menegaskan secara statis | Gap regresi utama |
|---|---|---|
| `tests/Feature/Reports/E2e/Tier1/RevenueAndVolumeAnalyticsTest.php:25–90,96–157` | Key seri, masking service; Daily/Weekly/Monthly hanya `assertIsArray`, sebagian membaca teks kit SVG. | Tidak membuktikan perubahan bucket, click path Canvas, aria Canvas, SSR/API permission parity atau render chart. |
| `tests/Feature/Reports/E2e/Tier1/DemandHeatmapAndProfitabilityBridgeTest.php:29–104` | Step start/deduction/subtotal, 105 sel, key peak/dayparts. | Tidak menguji persen revenue vs tx, driver/timezone, drilldown periode panel, warna/keyboard, hak HPP. |
| `tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php:202–324,327–425`; `tests/Feature/Reports/Wave10CDashboardSqlAndHydrationTest.php:94–158,205–218` | Service tenant/store, margin masking, archetype, quota query rank dan hydration beberapa komponen. | Jalur negatif per endpoint/body/export, cabang efektif dalam ranking, company dan daftar store BI belum tertutup oleh assertion yang dibaca. |
| `tests/Feature/Reports/Wave7SalesAnalyticsTest.php:55–157,269–314,323–570` | MoM tenant-specific, heatmap alternatif, hasil rekonsiliasi GL dan monthly trend. | Tidak menguji Canvas BI setelah morph, renderer GL badge, parity harian/CSV, peralihan basis per bucket. |
| `tests/e2e/journeys/07-wave11b-frontend-hardening.spec.ts:115–198`, `tests/e2e/accessibility.spec.ts:123–158,295–307` | Skenario escaping kit SVG dari fixture dan pemeriksaan a11y halaman. | Tidak membuktikan chart Canvas aktual atau perilaku drawer lewat keyboard, native touch, tema/live morph atau instance heap. |
| `tests/Feature/Subscription/SubscriptionPortalTest.php:114–165`; `tests/Feature/Pricing/VoucherQuotaConcurrencyTest.php`, `VoucherTwoPhaseReservationTest.php` | Keberadaan label resource, otorisasi portal, konkurensi dan reserver/commit voucher. | Representasi numeric 0/1000/unlimited, konsistensi dimensi kuota, dan usage UI saat reservasi/redeem. |

## BAB 10 — Scorecard sementara

Tujuh dimensi: **D** ketepatan data/finansial **25**; **T** tenancy dan security **20**; **I** kontrak dan interaksi **15**; **A** UX/a11y **15**; **P** performa **10**; **R** ketahanan/lifecycle **10**; **B** bukti tes/observabilitas **5**. Skala **0–5**: `0` perilaku inti tidak didukung atau salah mendasar; `1` gap besar; `2` sebagian; `3` memadai secara statis untuk fungsi dasar; `4` kuat secara statis; `5` terbukti end-to-end termasuk jalur gagal. Skor menggunakan jejak bukti, bukan hitungan `S` mentah. Aspek tidak berlaku pada visual sederhana dinilai dari kontrak yang memang dipakai (contoh tidak ada penalti khusus untuk voucher tanpa drilldown). Ketika hanya inspeksi statis tersedia, skor 5 tidak diberikan.

Rumus per desain `Σ(nilai × bobot / 5)`; agregat rata-rata sederhana per desain, bukan per instance, traffic atau criticality. Temuan Tinggi tetap menjadi gate terpisah dan tidak dapat dikompensasi oleh skor meter.

| ID | D | T | I | A | P | R | B | /100 |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| V01 | 1 | 2 | 1 | 2 | 2 | 1 | 1 | 29 |
| V02 | 1 | 2 | 1 | 2 | 2 | 1 | 1 | 29 |
| V03 | 1 | 1 | 1 | 2 | 2 | 1 | 1 | 25 |
| V04 | 1 | 1 | 2 | 2 | 1 | 1 | 1 | 26 |
| V05 | 2 | 2 | 2 | 2 | 3 | 2 | 1 | 41 |
| V06 | 1 | 2 | 3 | 2 | 2 | 2 | 1 | 37 |
| V07 | 2 | 2 | 3 | 2 | 2 | 2 | 1 | 42 |
| V08 | 3 | 2 | 3 | 2 | 2 | 2 | 1 | 47 |
| V09 | 2 | 2 | 2 | 2 | 2 | 2 | 1 | 39 |
| V10 | 1 | 1 | 2 | 2 | 2 | 2 | 1 | 30 |
| V11 | 0 | 2 | 1 | 2 | 2 | 1 | 0 | 23 |
| V12 | 1 | 1 | 2 | 2 | 3 | 2 | 2 | 33 |
| V13 | 1 | 1 | 2 | 2 | 3 | 2 | 1 | 32 |
| V14 | 1 | 1 | 2 | 1 | 3 | 2 | 1 | 29 |
| V15 | 1 | 2 | 3 | 3 | 3 | 2 | 1 | 42 |
| V16 | 1 | 2 | 3 | 3 | 3 | 2 | 1 | 42 |
| V17 | 1 | 1 | 1 | 2 | 2 | 1 | 1 | 25 |
| V18 | 2 | 1 | 3 | 3 | 2 | 2 | 2 | 42 |
| V19 | 2 | 1 | 3 | 3 | 2 | 2 | 2 | 42 |
| V20 | 2 | 1 | 3 | 3 | 2 | 2 | 2 | 42 |
| V21 | 2 | 1 | 3 | 3 | 2 | 2 | 2 | 42 |
| V22 | 1 | 3 | 2 | 3 | 2 | 2 | 1 | 41 |
| V23 | 1 | 3 | 2 | 3 | 2 | 2 | 1 | 41 |
| V24 | 1 | 3 | 2 | 3 | 2 | 2 | 1 | 41 |
| V25 | 1 | 3 | 2 | 3 | 2 | 2 | 1 | 41 |
| V26 | 1 | 3 | 2 | 3 | 2 | 2 | 1 | 41 |
| V27 | 1 | 3 | 2 | 3 | 2 | 2 | 1 | 41 |
| V28 | 1 | 4 | 3 | 2 | 3 | 2 | 2 | 48 |
| V29 | 1 | 4 | 3 | 2 | 3 | 2 | 2 | 48 |
| V30 | 1 | 4 | 3 | 2 | 3 | 2 | 2 | 48 |
| V31 | 3 | 3 | 3 | 3 | 3 | 3 | 2 | 59 |
| V32 | 0 | 2 | 2 | 3 | 3 | 1 | 1 | 32 |
| V33 | 1 | 3 | 2 | 3 | 3 | 2 | 1 | 43 |

**Agregat sementara: 1.263 / 33 = 38,27 / 100.** Tidak mencakup chart tanpa call site atau komponen support. C1 mempunyai penelusuran source bagi 33/33 desain; jumlah desain yang telah dicoba melalui browser/DB/AT **0/33**. Dua angka tersebut mengukur hal berbeda.

## BAB 11 — Backlog remediasi dan acceptance

| ID / prioritas / pemilik usulan | Temuan | Acceptance criteria yang dapat diuji | Regression coverage dan dependensi |
|---|---|---|---|
| FIX-001 · P0 · Reporting + Authorization | 001,004 | Satu ability finance digunakan pada initial HTML, API, drawer dan tabel biaya; respons tanpa izin tidak berisi COGS/margin/profit atau ingredient unit cost. | Feature test Owner/Manager/custom + peran yang berbeda antarstore, HTML dan JSON allowlist, cache dengan beda field mask. |
| FIX-002 · P0 · Reporting + Organization | 002,003,006,007 | Pusatkan resolve tenant/company/store dan himpunan cabang; pilihan consolidated hanya sah untuk aktor berizin. Konsisten untuk ranking, BI, async create/worker/status/download. Cache key mengikuti scope efektif. | Matriks tenant×company×cabang×role; null/All, perpindahan role, export reuse/penolakan; fixture positif Owner. Selaraskan dengan FIX-001 sebelum perubahan cache. |
| FIX-003 · P0 · Reporting + Sales/Inventory/Finance | 004,005 | Policy terapkan hak baca objek, distribusi BOM/store, dan detail GL sebelum menghasilkan data; DTO output hanya field yang diperlukan. | Feature tests untuk object di luar scope dan DTO allowlist; receipt authorized tetap menunjukkan tender yang sesuai. Pakai resolver FIX-002 dan masker FIX-001. |
| FIX-004 · P1 · Reporting + Organization | 006,007 | UI dan API mempertahankan dan menyatakan scope yang sama. Company/store mismatch ditolak atau diselesaikan menurut kontrak; semantik All tetap konsisten pada dashboard/laporan/BI. | Perubahan cabang, company, reload, cache hit, GET initial vs refresh/scroll drawer; coverage cross-company return/COGS/targets. Setelah FIX-002. |
| FIX-005 · P1 · Finance + Reporting | 008,026 | Status GL berasal dari selisih nominal dan bukti completeness pada scope/waktu yang sama, dengan state belum ada data. Outbox memperhitungkan failed/dead-letter/in-flight. | Fixture zero, unposted, variance, reversal, pending/processing/dead-letter dan tidak ada event; view assertion pada tiap state; hasil decimal. Selaraskan basis dengan FIX-006. |
| FIX-006 · P1 · Reporting + Finance + Sales | 009,010,020 | Definisi gross/net/retur/COGS standar, signed profit utuh, margin undefined dibedakan dari nol. Satu angka akrual terhubung ke drilldown/produk sesuai grain, dengan basis pajak/service dan kebijakan biaya historis eksplisit. | Golden dataset diskon item/order/voucher, split, full/partial return, void, tax inclusive/exclusive, refund settlement, snapshot 0/NULL, dan biaya negatif; invariant harian→periode, retur lintas hari, GL variance yang dapat dijelaskan. |
| FIX-007 · P1 · Reporting + Sales | 011,012,023 | Satu kontrak tanggal bisnis untuk POS, mapping posting/capture eksplisit. Bucket dense dengan key ISO dan target kalender per tanggal; weekly/monthly sungguh mengagregasi, atau kontrol dihapus sampai didukung. | Unit range/leap/akhir bulan/WIB; integration SQL per driver yang didukung; periode prior equal-length, 7D lintas bulan, company/no target. |
| FIX-008 · P1 · Reporting frontend/API | 013,015,021 | Date/step/method memiliki key typed dan scope/rentang dari snapshot panel. Semua aksi yang ditawarkan Canvas juga tersedia via jalur keyboard/data HTML. Drawer menampilkan basis nilai yang sama atau label yang membedakannya. | Feature contract dan browser click/keyboard pada hari lintas tahun, 7D panel vs 30D page, invalid key, kosong; setelah FIX-006/007. |
| FIX-009 · P1 · Reporting + Sales/Payments | 014,015 | Kanal tender eksplisit, unknown/other tersendiri, amount/leg/order/capture/refund grain jelas. Chart+legend+drawer memakai payload periode dan metric yang sama; tarif hanya ditampilkan jika ada sumber. | Fixture split dan gift/store credit, tanggal capture vs order, cancelled/void/refund, reconciliation sum dan non-additive count, ditambah perubahan metric/filter di browser. |
| FIX-010 · P1 · Reporting frontend/BI | 016,017,018 | Hapus nilai sintetis atau isi dengan data nyata; kartu/drawer menyatakan baseline/freshness. Pada BI, opsi/tanggal baru memperbarui Canvas untuk nonempty→nonempty; MoM dan export mempunyai basis yang jelas dan seri yang dapat direkonsiliasi ketika kontrak export memerlukannya. | Blade/feature assertions untuk active/delta, E2E Livewire update/filter/tab/navigation, sparse/MTD/partial GL, CSV setelah job selesai. |
| FIX-011 · P2 · Frontend + Reporting | 019,020,021 | Heatmap memakai encoding yang sesuai dengan metric atau menulis jelas encoding ganda; bucket/outlet/category punya pembagi yang dapat dijelaskan. Beri alternatif data Canvas, kontrol state bernama, SVG dekoratif yang tidak mengklaim interaksi, fokus modal, touch, kontras, reduced motion dan overflow. | Keyboard-only, perangkat touch, screen reader, pemeriksaan kontras kedua tema dan viewport; fixture label panjang/no data dan peak berbeda. Bagian denominator setelah FIX-006. |
| FIX-012 · P2 · Reporting frontend/platform | 022 | Hanya respons terbaru yang dapat memperbarui state, disposed chart tidak menerima data, fail/error/retry terlihat, dan timestamp menunjukkan asal data. Invalidation berlaku untuk store cache yang didukung. | Browser dengan response reorder, offline/403/422/500, loader retry, back/forward dan unmount; integration test invalidation target serta TTL rollover. |
| FIX-013 · P2 · Subscription + Pricing | 024,021 | Sentinel unlimited eksplisit, batas nol tidak diberi bar buatan, pada finite usage denominator sesuai enforcement yang dimaksud. Voucher membedakan committed dari availability, dengan meter yang dapat dibaca. | Livewire/component test untuk boundary dan entitlement override, state 0/finite/unlimited, reservation/commit/expiry/restore; keyboard/AT untuk label. |
| FIX-014 · P3 · Reporting + Platform | 025 | Setelah konsumen dipastikan, hapus payload/query tanpa pemakai. Catat budget terukur untuk p95 server/client, query count, ukuran payload/chunk, dan instance chart per navigasi. Janji SLA dibuat dengan baseline cold/warm yang dipublikasikan. | Query count, EXPLAIN berizin, fixture multi-cabang dan volume representatif; browser performance/heap serta perbandingan artifact. Kedepankan perubahan ledger/kontrak sebelum optimasi. |

Urutan eksekusi: **otorisasi** P0 → **kontrak data dan waktu** P1 → **event dan reaktivitas** setelah kontrak stabil → **QA UX, resilience dan kuota** → **profiling dan penghapusan kode**. Severity dari suatu temuan tidak berubah hanya karena dependensi pengerjaan. CHT-005 adalah pembanding konsumsi detail; tidak menambah jumlah desain chart.

## BAB 12 — Gate, verifikasi akhir dan keterbatasan

| Gate | Status | Bukti |
|---|---|---|
| Baseline dan integritas working tree | Diperiksa secara read-only | `git --no-optional-locks status --porcelain=v1 --branch --untracked-files=all`, exit **0**: `## main...origin/main [ahead 26]`, **12 modified / 11 untracked**. Selisih dari baseline: satu entri `??` untuk laporan ini. |
| Inventaris aktif + coverage ledger + matriks | Lulus untuk sumber yang ditelusuri | Validasi dokumen dengan `python3 -` (stdin, exit **0**) mencocokkan 12 bab, 33 entri inventaris/matriks/skor, 13 entri ledger, 26 temuan, 14 remediasi, 266 referensi alias/rentang dan 81 path/rentang eksplisit terhadap file sumber; hitung ulang **38,27/100**. |
| Bukti temuan dan backlog | Lulus untuk ruang lingkup statis | CHT-001–026 memakai bukti source, dampak, validasi, severity/status/confidence; FIX-001–014 memetakan acceptance dan cakupan. |
| Validasi DB/browser/AT/operasional | Belum dipenuhi | SQL aktual, akun/role riil, nilai produksi, waktu/heap/ukuran network, parity build dan hasil navigasi belum diperiksa sesuai batas read-only. Regresi, PHPStan dan Pint tidak dijalankan; tidak ada perubahan aplikasi atau tes yang ditulis. |
| Kelulusan chart dan verifikasi runtime penuh | **PARTIAL** | Temuan statis dapat ditindaklanjuti. Aksesibilitas, ketepatan dataset, latensi, cross-environment SQL, dan insiden keamanan aktual tetap belum disimpulkan. |

**Deliverable tunggal:** `docs/audit/APEIRON_CHART_LINEAGE_AUDIT_2026-12-09_149094c1.md`.

**Kesimpulan:** PARTIAL — audit sumber menghasilkan backlog yang dapat diuji; laporan ini tidak menyatakan sistem chart lulus verifikasi runtime.
