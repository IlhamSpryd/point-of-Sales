# Eksekusi remediasi chart Apeiron POS

Audit sumber: `docs/audit/APEIRON_CHART_LINEAGE_AUDIT_2026-12-09_149094c1.md`.

## Baseline implementasi

`/home/ilhamspryd/Projects/apeironSystem/point-of-Sales`, `main`, HEAD `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`, `main...origin/main [ahead 26]`. `git --no-optional-locks diff --cached --name-status` kosong. `git --no-optional-locks status --porcelain=v1 --branch --untracked-files=all`: 12 modified unstaged dan 11 untracked, termasuk audit sumber. Daftar path awal cocok dengan daftar Bab 2 audit sumber ditambah file audit sumber; tidak ada target aplikasi remediasi dalam baseline yang berubah. `.ai/rules` tidak ada; `AGENTS.md`, aturan engineering yang ditautkan, `CLAUDE.md`, dan `README.md` ditinjau.

`composer.lock` dan `package-lock.json`: Laravel 13.40.0, Livewire 4.4.8, Carbon 3.15.1, ECharts 6.1.0, Alpine npm 3.17.2 (bundle Livewire 3.17.5), Tailwind 4.3.3, Vite 8.2.2. PHP CLI 8.5.13. `phpunit.xml` menunjuk `yovel_pos_test` pada localhost; verifikasi database hanya menggunakan instance MariaDB baru di tmpfs dengan socket privat dan TCP dimatikan.

## Matriks kerja sebelum perubahan

Path pada kolom bukti merujuk pada file dengan nama tersebut di checkout POS; path lengkap untuk perubahan akhir dicatat terpisah. Status di sini adalah hasil validasi baseline, bukan hasil implementasi.

| FIX / urutan | CHT | Status baseline dan area | Dependensi, acceptance, tes awal |
|---|---|---|---|
| 001 / 1 | 001, 004 | **Still valid**: `DashboardChartApiController`, `ExecutiveDashboardService`, `DashboardDrilldownQueryService` dan `DashboardOperationsQueryService` belum berbagi izin biaya; DTO produk/BOM masih berisi angka biaya. | `DashboardRbacAndTenantIsolationTest` dan Tier1 `RevenueAndVolumeAnalyticsTest` baru membuktikan masker tertentu. Pakai ability terdaftar; user tanpa izin tidak mendapat field atau step sensitif. |
| 002 / 2 | 002, 003, 006, 007 | **Still valid**: ranking tenant-wide, BI memilih ID/null langsung, job dan `ExportTaskPolicy` belum menerapkan scope cabang. | FIX-001 untuk pembatasan field; uji dua tenant/cabang, konsolidasi, pencabutan akses job/download dan cache scope. `Wave11BranchIsolationAndIntegrityTest` mencakup beberapa entry point. |
| 003 / 3 | 004, 005 | **Still valid**: DC receipt/BOM meneruskan tenant dan objek saja; query receipt `o.id` tanpa pembatasan cabang dan mengirim seluruh payment row. | FIX-001/002; uji penolakan objek di luar cakupan dan allowlist payload; tes Tier1 BOM/Receipt menguji service path. |
| 004 / 4 | 006, 007 | **Still valid**: cache memuat company, tapi sejumlah query tidak; middleware punya fallback cabang walau sesi menyebut All. | FIX-002; scope/label awal, refresh dan drawer harus identik. Uji company mismatch dan All aktual. |
| 005 / 5 | 008, 026 | **Still valid**: indikator Executive hanya menghitung shift/draft, dashboard Finance hanya `PENDING`. | FIX-006/007 untuk basis rekonsiliasi; state variance/unavailable dan status failed/dead-letter/in-flight. `Wave7SalesAnalyticsTest` punya fixture GL/reversal. |
| 006 / 5 | 009, 010, 020 | **Still valid**: reversal diskon tidak digunakan di agregat; clamp laba menyembunyikan rugi; ranking dan kategori punya denominator berbeda. **Needs decision** untuk histori biaya nol/legacy dan kebijakan pembalikan HPP menurut disposition. | Uji net retur berdiskon, laba bertanda, kategori dan outlet. Jangan mengubah kebijakan biaya historis tanpa kontrak. |
| 007 / 5 | 011, 012, 023 | **Still valid**: bucket selalu harian, prior sparse dirapatkan, target sekarang dibagi panjang preset; driver/UTC-WIB tidak sepadan. **Needs decision** untuk migrasi makna `order_date` historis dan atribusi target harian jika tidak ada aturan produk. | Uji lebar kalender, leap-year, boundary midnight, dan driver yang didukung; `RevenueAndVolumeAnalyticsTest` hanya memeriksa shape granularity. |
| 008 / 6 | 013, 015, 021 | **Still valid**: label `d M` dipakai sebagai key; handler type berbeda; periode detail hilang; Canvas tidak menyajikan padanan keyboard. | FIX-006/007/009; key ISO/kanal/step, scope panel, alternatif HTML dan uji client/server. |
| 009 / 6 | 014, 015 | **Still valid**: metode sah jatuh ke Cash, leg vs order diperlakukan sama, MDR hardcode. **Needs decision** untuk refund settlement net dan tanggal capture sebagai metrik tersendiri. | Pisahkan tender dari net sales; tegakkan grain/metric yang tertera dan uji split, noncash, unknown. |
| 010 / 7 | 016, 017, 018 | **Still valid**: delta sintetis, `wire:ignore` dengan ID tetap, CSV summary saja. **Needs decision** untuk fallback GL parsial dan apakah CSV wajib mengekspor seri harian. | FIX-006/007 untuk definisi, perbaiki mount Canvas/angka palsu secara independen. `Wave7SalesAnalyticsTest` belum menguji morph. |
| 011 / 8 | 019, 020, 021 | **Still valid**: heatmap revenue mempertahankan warna/share transaksi, outlet row klik-only, drawer tanpa fokus terkendali. | FIX-006/008 untuk denominator/aksi; uji dua metric bertolak belakang, fokus, keyboard dan viewport. |
| 012 / 8 | 022 | **Still valid**: fetch tanpa ordering atau error state, timestamp memakai waktu render, jalur invalidasi berbeda. | Scope/key stabil dari FIX-002/004; uji race, retry, cache freshness dan cleanup. |
| 013 / 9 | 024, 021 | **Still valid**: finite 1.000 ditulis Unlimited, fallback bar buatan, voucher belum membedakan komit/reservasi dalam label. | `SubscriptionPortalTest` dan tes reservasi voucher; uji sentinel, nol, finite besar dan arti counter. |
| 014 / 10 | 025 | **Still valid**: ada kerja berlebih, tetapi pencarian ulang menemukan sejumlah field `sparkline` dan opsi punya tes kontrak; tidak boleh dicabut dari service publik begitu saja. | Kurangi pemanggilan pada caller yang tidak membutuhkan field; ukur dengan fixture aman jika tersedia; tidak menetapkan SLA tanpa data. |

Urutan batch: masker server → akses objek dan scope analitik → nominal dan kalender → kontrak interaksi → reaktivitas dan state → meter/payload. Keputusan bisnis yang terbuka tidak menghalangi perbaikan yang punya kontrak eksplisit.

## Hasil eksekusi

Remediasi menutup inkonsistensi akses margin, ranking, ekspor dan receipt pada jalur yang diuji. Executive menggunakan pembanding kalender, nilai laba bertanda, dan rincian dengan ID stabil. Tender ditampilkan sebagai **leg pembayaran tercatat sebelum refund menurut tanggal order**, terpisah dari penjualan net. Perbandingan POS–GL menyatakan nominal dan kondisi jurnal tanpa menganggap data lengkap. Cakupan masih parsial: penutupan penuh membutuhkan keputusan atas histori perusahaan/HPP, GL parsial, dan basis tanggal transaksi lama, serta pengujian browser dan kinerja yang lebih luas.

| Status | FIX | CHT |
|---|---:|---:|
| FIXED AND VERIFIED | 4 | 11 |
| FIXED, VERIFICATION BLOCKED | 3 | 8 |
| NEEDS PRODUCT DECISION | 6 | 6 |
| NOT FIXED | 1 | 1 |

### Status FIX

Status di bawah menilai kontrak keseluruhan, bukan sekadar keberadaan perubahan pada file.

| FIX | Status akhir | Bukti, perubahan yang dirasakan pengguna, dan sisa |
|---|---|---|
| FIX-001 | FIXED AND VERIFIED | `ReportingAccess`, `DashboardChartApiController`, `ExecutiveDashboardService`, `DashboardOperationsQueryService`: ability `dashboard.metric.profit_margin` konsisten untuk seri, waterfall, date drilldown, tabel produk dan BOM. Regresi RBAC menguji Manager tanpa ability, Owner dan respons tanpa nominal biaya. |
| FIX-002 | FIXED AND VERIFIED | Scope cabang yang efektif dipakai ranking/BI dan disimpan pada `ExportTask.store_id`; cache ranking dipartisi per himpunan cabang; worker memverifikasi pemohon lagi, policy menjaga akses unduhan/status. Tes dua tenant/cabang, perubahan akses setelah antre dan ekspor positif (`DashboardRbacAndTenantIsolationTest`, `Wave7ExportAndDashboardTest`). |
| FIX-003 | FIXED AND VERIFIED | Drawer BOM menerapkan aturan katalog per cabang, scope distribusi dan masker biaya; receipt mengunci cabang dan tenant, memisahkan izin GL, dan menyaring kolom tender. `DashboardRbacAndTenantIsolationTest` dan `Wave1ExecutiveEndpointsTest` menguji akses positif/negatif; objek di luar scope mengembalikan 404. |
| FIX-004 | NEEDS PRODUCT DECISION | Executive SSR dan API memakai daftar cabang company saat ini; URL panel/drawer membawa scope yang sama; mismatch ditolak, Owner All tetap terkonsolidasi. Lulus fixture dua company. Skema `orders` tidak menyimpan `company_id`: histori atribusi legal saat cabang pindah entitas belum dapat dipastikan. BI/CSV memakai filter cabang; tidak menawarkan selector company baru. |
| FIX-005 | NEEDS PRODUCT DECISION | GL Executive menunjukkan belum tersedia, pending, selisih, atau kesamaan nominal; status akhir tidak menyatakan rekonsiliasi lengkap. Receipt hanya menyebut status jurnal; Finance mengelompokkan pending, processing, failed, dead letter. PHPUnit membuktikan hari kosong, open shift, selisih, kesamaan nominal dan keempat status outbox. Bukti completeness posting pada GL parsial tetap memerlukan keputusan. |
| FIX-006 | NEEDS PRODUCT DECISION | Net barang mengurangi subtotal retur setelah reversal diskon; laba rugi dipertahankan dan margin dengan net ≤0 tidak diciptakan pada chart/produk. Ranking menjumlah retur; kategori mencakup diskon order teralokasi dan remainder dengan denominator semua kategori, pada grain baris penjualan sebelum atribusi retur per kategori. Fixture rugi dan retur berpasangan dengan GL lulus. Arti HPP nol/legacy serta reversal biaya menurut disposition belum ditentukan. |
| FIX-007 | NEEDS PRODUCT DECISION | Daily/weekly/monthly memakai bucket aktual, pembanding sparse sesuai tanggal, resolusi periode dibagi, leap-year dan akhir bulan diperbaiki; omzet plan memakai MTD untuk target bulan berjalan. Referensi grafik/outlet memakai prorata hari kalender per bulan dengan sen utuh dan tanpa fallback pada bulan tak bertarget. Atribusi historis `order_date` dan metode bobot target operasional tetap perlu keputusan; hanya driver MariaDB kompatibel MySQL yang diuji. |
| FIX-008 | FIXED, VERIFICATION BLOCKED | Key ISO start/end, tender dan waterfall stabil; drawer tanggal memakai basis akrual; tabel chart punya tombol detail. SSR/API teruji, tetapi klik Canvas sampai drawer dan operasi keyboard pada halaman autentikasi belum teruji menyeluruh. |
| FIX-009 | NEEDS PRODUCT DECISION | Chart dan drawer berbagi classifier, status dan scope. Gift card, store credit, e-wallet dan Other terpisah; legenda ikut refresh; MDR perkiraan dihapus. Fixture split memastikan nominal/count sepakat. Net settlement pasca-refund, tanggal capture, dan reconciliation gateway tetap metrik produk tersendiri. |
| FIX-010 | NEEDS PRODUCT DECISION | Hapus delta dan tren order sintetis, kartu Cashier memakai label shift, BI mengganti chart ketika opsi berubah, axis waktu mempertahankan gap, CSV dilabeli ringkasan. Livewire server dan ekspor lulus; morph Canvas nonempty→nonempty pada halaman riil belum diuji. Keputusan otoritas GL parsial dan format seri CSV tetap terbuka. |
| FIX-011 | FIXED, VERIFICATION BLOCKED | Heatmap menggunakan intensitas/share per metrik, domain jam yang terlihat, label order dan nominal. Outlet memakai tautan, chart menyediakan tabel, drawer memakai trap dan Escape, Canvas Executive menghormati reduced motion. Kontras lintas tema, pembaca layar, fokus/restore pada halaman riil dan perangkat touch belum divalidasi. |
| FIX-012 | FIXED, VERIFICATION BLOCKED | Request usang dibatalkan/diabaikan; filter gagal mempertahankan angka lama beserta keterangannya; detail bisa retry; timestamp berasal dari snapshot cache; perubahan target mengganti versi cache backend umum. Chromium memvalidasi Canvas, respons terbalik, HTTP 500/retry dan disposal pada komponen. Rentang status HTTP, remount Livewire, dan cache lintas driver belum teruji penuh. |
| FIX-013 | FIXED AND VERIFIED | Sentinel `PHP_INT_MAX` adalah unlimited; 1.000 tetap finite dan nol tanpa bar. Register memakai maksimum pemakaian per outlet dan kode enforcement `max_devices_per_store`. Voucher menyatakan pemakaian **committed** dan reservasi dapat mengurangi ketersediaan; meter tidak menjanjikan sisa realtime. `SubscriptionPortalTest` membuktikan batas 1.000/unlimited/nol; algoritme reservasi tidak berubah. |
| FIX-014 | NOT FIXED | Caller Executive/waterfall melewatkan kueri sparkline KPI tanpa memutus kontrak lama. Tidak ada baseline p95, EXPLAIN, query budget representatif atau pengukuran heap navigasi. Vite masih melaporkan chunk ECharts >500 kB. |

### Status CHT

| CHT | FIX | Status akhir | Bukti sesudah / risiko tersisa |
|---|---|---|---|
| CHT-001 | 001 | FIXED AND VERIFIED | SSR dan chart API menerapkan `AbilityEvaluator`; regresi masked series, bridge dan date. |
| CHT-002 | 002 | FIXED AND VERIFIED | Ranking efektif per himpunan cabang, ikut cache key; tes scope Manager. |
| CHT-003 | 002 | FIXED AND VERIFIED | BI, policy dan worker mengikuti cabang yang dibolehkan, termasuk pencabutan akses setelah enqueue. |
| CHT-004 | 001, 003 | FIXED AND VERIFIED | BOM menolak assortment cabang yang tidak tersedia dan memasker biaya; tabel produk memakai izin sama. |
| CHT-005 | 003 | FIXED AND VERIFIED | Receipt cabang lain ditolak; allowlist tender, GL terpisah. |
| CHT-006 | 002, 004 | NEEDS PRODUCT DECISION | Company diselesaikan melalui relasi store saat ini; atribusi legal historis belum ada. |
| CHT-007 | 002, 004 | FIXED AND VERIFIED | SSR dan API sepakat pada All untuk aktor berizin dan cabang konkret untuk yang terbatas. |
| CHT-008 | 005 | NEEDS PRODUCT DECISION | Tidak ada klaim 100% dari shift/draft; perbandingan nominal ada, bukti semua posting lengkap belum ada. |
| CHT-009 | 006 | FIXED AND VERIFIED | Retur Rp30.000 dengan diskon balik Rp5.000 menghasilkan retur net Rp25.000 dan penjualan net Rp425.000 pada fixture. |
| CHT-010 | 006 | NEEDS PRODUCT DECISION | Laba −20 dan margin −25% terbukti; biaya historis/snapshot 0 dan reversal biaya belum ditetapkan. |
| CHT-011 | 007 | NEEDS PRODUCT DECISION | Perbandingan MTD/target bulan dan prorata diberi dasar kalender; bobot hari bisnis belum disahkan. |
| CHT-012 | 007 | FIXED AND VERIFIED | Tes mingguan sparse dan tahun kabisat lulus; ISO start/end disediakan. |
| CHT-013 | 008 | FIXED, VERIFICATION BLOCKED | Payload tanggal berbasis bucket dan service drawer akrual aktif; klik UI riil belum diuji. |
| CHT-014 | 009 | FIXED AND VERIFIED | Dua leg noncash dihitung sebagai dua pembayaran; drawer dan stack konsisten pada grain tersebut. |
| CHT-015 | 008, 009 | FIXED, VERIFICATION BLOCKED | Filter/key SSR, chart, legend dan drawer terhubung; pengujian ujung-ke-ujung panel belum lengkap. |
| CHT-016 | 010 | FIXED, VERIFICATION BLOCKED | Tren order buatan, delta tanpa sumber dan label Today pada data shift dikoreksi; belum ada matriks browser semua archetype. |
| CHT-017 | 010 | FIXED, VERIFICATION BLOCKED | Key wrapper Livewire dari payload chart; remount nonempty→nonempty belum diuji di browser halaman BI. |
| CHT-018 | 010 | NEEDS PRODUCT DECISION | Axis waktu dan label CSV lebih eksplisit; basis GL parsial lintas grain dan isi CSV seri harian butuh keputusan. |
| CHT-019 | 011 | FIXED, VERIFICATION BLOCKED | Intensitas visual dan share mengikuti pilihan metrik; perbandingan kontras dan peak pada halaman riil belum diuji. |
| CHT-020 | 006, 011 | FIXED, VERIFICATION BLOCKED | Ranking menambahkan retur net dan mengagregasi per bucket tanpa melewatkan hari; kategori mengalokasikan diskon order dan kelompok Other. Belum ada fixture lengkap >5 kategori/nama sama/semua nilai bertanda. |
| CHT-021 | 008, 011, 013 | FIXED, VERIFICATION BLOCKED | Alternatif HTML, tautan/tombol, focus trap, meter bernama, reduced motion Executive; belum ada bukti setara untuk seluruh SVG dan pengujian AT/touch. |
| CHT-022 | 012 | FIXED, VERIFICATION BLOCKED | Canvas lulus race/retry/cleanup; cache snapshot serta penanganan drawer/waterfall tersedia, belum semua skenario diuji. |
| CHT-023 | 007 | NEEDS PRODUCT DECISION | Heatmap dan drawer berbagi konversi WIB; retur dan posting GL memakai basis masing-masing. Histori `order_date` UTC dan DB lintas driver belum tuntas. |
| CHT-024 | 013 | FIXED AND VERIFIED | Batas 1.000/nol/sentinel dibedakan; voucher berlabel committed. |
| CHT-025 | 014 | NOT FIXED | Penghematan sparkline KPI diterapkan, namun budget baseline/dampak pada konsumen lain belum diukur. |
| CHT-026 | 005 | FIXED AND VERIFIED | Fixture Finance menguji keadaan kosong dan semua status. Empat status tertunda/bermasalah muncul; `PROCESSED` tidak ikut dihitung. |

### Berkas yang diubah

| Area | Path relatif ke `point-of-Sales/` |
|---|---|
| Entry point dan otorisasi | `app/Jobs/ProcessAnalyticsExportJob.php`, `app/Livewire/Reports/AdvancedAnalyticsDashboard.php`, `app/Modules/Reporting/Controllers/DashboardChartApiController.php`, `app/Modules/Reporting/Controllers/DashboardController.php`, `app/Modules/Reporting/Models/ExportTask.php`, `app/Modules/Reporting/Services/ReportingAccess.php` (baru), `app/Policies/ExportTaskPolicy.php` |
| Query dan metric | `app/Modules/Reporting/Services/Analytics/SalesAnalyticsService.php`, `app/Modules/Reporting/Services/DashboardDrilldownQueryService.php`, `app/Modules/Reporting/Services/DashboardOperationsQueryService.php`, `app/Modules/Reporting/Services/DashboardOverviewQueryService.php`, `app/Modules/Reporting/Services/DashboardTenderQuery.php` (baru), `app/Modules/Reporting/Services/ExecutiveDashboardService.php`, `app/Modules/Reporting/Services/MetricRegistry.php`, `app/Modules/Reporting/Services/Providers/FinanceAndCashflowMetricProvider.php`, `app/Modules/Reporting/Services/Providers/SalesAndPosMetricProvider.php` |
| Aset interaksi | `resources/js/app.js`, `resources/js/components/dashboardEcharts.js`, `resources/js/components/erpChart.js` |
| Dashboard | `resources/views/dashboard/partials/cashier-workspace.blade.php`, `resources/views/dashboard/partials/executive-workspace.blade.php`, `resources/views/dashboard/partials/manager-workspace.blade.php` |
| Panel Executive | `resources/views/dashboard/partials/executive/bridge-and-demand.blade.php`, `resources/views/dashboard/partials/executive/chart-data-table.blade.php` (baru), `resources/views/dashboard/partials/executive/gl-status-notice.blade.php`, `resources/views/dashboard/partials/executive/header-bar.blade.php`, `resources/views/dashboard/partials/executive/kpi-grid.blade.php`, `resources/views/dashboard/partials/executive/outlet-comparison.blade.php`, `resources/views/dashboard/partials/executive/product-economics.blade.php`, `resources/views/dashboard/partials/executive/revenue-analytics.blade.php`, `resources/views/dashboard/partials/executive/volume-profitability.blade.php` |
| Drawer Executive | `resources/views/dashboard/partials/executive/date-detail-drawer.blade.php`, `resources/views/dashboard/partials/executive/digital-receipt-drawer.blade.php`, `resources/views/dashboard/partials/executive/drawer-error.blade.php` (baru), `resources/views/dashboard/partials/executive/hourly-orders-drawer.blade.php`, `resources/views/dashboard/partials/executive/kpi-drilldown-drawer.blade.php`, `resources/views/dashboard/partials/executive/payment-detail-drawer.blade.php`, `resources/views/dashboard/partials/executive/product-recipe-bom-drawer.blade.php`, `resources/views/dashboard/partials/executive/waterfall-step-drawer.blade.php` |
| BI, Finance dan kuota | `resources/views/livewire/reports/advanced-analytics-dashboard.blade.php`, `app/Modules/Finance/Controllers/FinanceDashboardController.php`, `resources/views/finance/index.blade.php`, `app/Livewire/Subscription/SubscriptionPortal.php`, `resources/views/livewire/pricing/voucher-manager.blade.php`, `resources/views/livewire/subscription/subscription-portal.blade.php` |
| Tes | `tests/Feature/Reports/DashboardOperationalWiringTest.php`, `tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php`, `tests/Feature/Reports/E2e/Tier1/DashboardQueryServicesTest.php`, `tests/Feature/Reports/E2e/Tier1/OperationalAlertsAndRolePerspectivesTest.php`, `tests/Feature/Reports/E2e/Tier1/RevenueAndVolumeAnalyticsTest.php`, `tests/Feature/Reports/Wave1ExecutiveEndpointsTest.php`, `tests/Feature/Reports/Wave7SalesAnalyticsTest.php`, `tests/Feature/Subscription/SubscriptionPortalTest.php`, `tests/Unit/Dashboard/DashboardServicesTest.php` |
| Laporan | `docs/audit/APEIRON_CHART_REMEDIATION_2026-12-09_149094c1.md` (baru) |

### Bukti regresi dan review per batch

- **Otorisasi dan scope (FIX-001–004):** RED awal menemukan `data.0.margin`, outlet tambahan dan `gl_journal` masih tersedia; GREEN **8 tes, 50 assertions**. RED BI menemukan `Branch South Jakarta` pada dropdown Manager; setelah perubahan, **11 tes, 83 assertions** di RBAC + Wave7 export. Tes baru: `test_dashboard_chart_endpoints_use_the_same_margin_ability_as_the_page`, `test_executive_ranking_only_includes_stores_the_viewer_may_read`, `test_receipt_uses_order_store_authorization_and_omits_financial_journal_without_ability`, `test_analytics_export_resolves_the_branch_and_rechecks_access_in_the_worker`, `test_company_scope_agrees_between_dashboard_and_chart_api`, `test_bom_masks_cost_and_respects_branch_assortment`. Tes semula memasukkan kolom order `company_id` yang tidak ada; fixture dikoreksi untuk menguji relasi company–store yang sebenarnya. Ekspektasi foreign receipt/BOM `200 + null` diubah menjadi `404`.
- **Nominal dan kalender (FIX-005–007):** RED menunjukkan data GL kosong dinyatakan cocok dan laba negatif dipotong. GREEN lokal **7 tes, 54 assertions**. `test_profitability_series_preserves_a_loss_and_does_not_invent_margin_when_net_is_zero`; `test_weekly_revenue_aligns_sparse_prior_days_and_exposes_iso_bucket_bounds` awalnya menghasilkan 14 titik, kini dua bucket. `test_t_rbi_01_net_sales_reconciles_with_general_ledger_4_10000_including_reversals_discounts_and_returns` menambah diskon balik, kesamaan nominal dan selisih Executive. `test_gl_trust_indicator_does_not_claim_a_match_when_no_journal_is_available`, tes pending shift dan `test_finance_dashboard_counts_outstanding_outbox_states_without_claiming_synchronization` menutup klaim yang tidak didukung. Guardrail query outlet sempat gagal **5 > 4** setelah retur; query order dan retur kemudian digabung `UNION ALL` agar tetap memenuhi batas **≤4** pada fixture lima outlet.
- **Chart dan interaksi (FIX-008–012):** `test_payment_chart_and_drawer_use_the_same_tender_legs` membuktikan gift card + store credit pada satu order dihitung dua leg; rincian store credit Rp75.000 dan tidak memiliki `fee_rate`. `node --input-type=module` menjalankan Playwright Chromium terpasang dengan aset build lokal dan fixture terintersep, tanpa akses jaringan aktual; output: `Chromium isolated: Canvas, response order, stale filter, retry scope and disposal passed.` E2E aplikasi terautentikasi, screen reader, tema dan perangkat asli belum diverifikasi.
- **Kuota dan kerja tambahan (FIX-013–014):** `test_quota_meter_distinguishes_large_finite_unlimited_and_zero_limits` RED pada `1 / 1000`, lalu lulus. Pemanggil yang tidak mengonsumsi sparkline menonaktifkan kueri itu melalui flag; kontrak default tetap diuji suite Dashboard. Tidak dilakukan klaim penurunan latensi produksi.

### Verifikasi akhir dan isolasi

Perintah PHP yang melakukan bootstrap memakai `env -i`, `APP_ENV=testing`, `APP_CONFIG_CACHE` yang ditunjuk ke direktori sementara, socket privat `/dev/shm/apeiron-chart.desamd/db.sock`, database fixture `yovel_pos_test`, dan password sintetis. MariaDB tanpa TCP (`skip_networking=1`); cache/session/mail array, queue sync, broadcast/log null. Tes ekspor memakai storage fake. Tidak ada koneksi data/kredensial/layanan live. Build diarahkan ke tmpfs tanpa menimpa `public/build`. Instance MariaDB ditutup dengan SIGTERM setelah PID dan socket diverifikasi; log: `mariadbd: Shutdown complete`.

| Perintah (di `point-of-Sales/`) | Hasil |
|---|---|
| `./vendor/bin/phpunit --do-not-cache-result tests/Feature/Reports tests/Unit/Dashboard tests/Feature/Subscription/SubscriptionPortalTest.php` | Exit **0** — `OK (189 tests, 1143 assertions)`. |
| `./vendor/bin/phpunit --do-not-cache-result --testsuite=Arch,Unit` | Exit **0** — `OK (293 tests, 4410 assertions)`. Gate awal menangkap raw journal query dan header tabel; diperbaiki lewat model Finance dan semantik row header yang memenuhi guardrail. |
| `./vendor/bin/phpunit --do-not-cache-result tests/Feature/Reports/DashboardOperationalWiringTest.php tests/Feature/Reports/Wave7SalesAnalyticsTest.php --filter 'test_finance_dashboard_counts\|test_t_rbi_01_net_sales_reconciles'` | Exit **0** — `OK (2 tests, 30 assertions)`. |
| `./vendor/bin/phpstan analyse --error-format=raw --memory-limit=1G --no-progress` | Exit **0**, tanpa diagnostic. Run awal menemukan dua masalah pada constructor dan cabang kontrol; diperbaiki dengan DI dan guard eksplisit. |
| `./vendor/bin/pint --test --format=json` | Exit **1** — satu `single_blank_line_at_eof` pada `app/Casts/KitchenStationCast.php`, berkas untracked pengguna sejak baseline. Koreksi format diterapkan hanya pada tiga berkas PHP remediasi yang muncul pada run awal. |
| `./vendor/bin/pint --test --format=json` dengan daftar 27 berkas PHP remediasi di atas | Exit **0** — `{"tool":"pint","result":"passed"}`. |
| `npm run build -- --outDir /dev/shm/apeiron-chart.desamd/vite-build` | Exit **0** — `✓ built in 2.55s`; ECharts 594,50 kB minified / 199,54 kB gzip, warning chunk >500 kB. |
| `node --check resources/js/app.js`, `node --check resources/js/components/dashboardEcharts.js`, `node --check resources/js/components/erpChart.js`; `git --no-optional-locks diff --check` pada path remediasi | Exit **0**. Global `diff --check` masih menemukan blank line di empat laporan Wave yang sudah dimodifikasi sebelum remediasi. |

### Penjagaan perubahan pengguna dan batas hasil

Baseline **12 modified / 11 untracked** → sesudah **62 modified / 16 untracked** (`git --no-optional-locks status --porcelain=v1 --untracked-files=all`), termasuk 50 berkas tracked remediasi dan lima berkas baru remediasi. Seluruh path awal masih ada; audit sumber dan pekerjaan KitchenStation/POS, polyfill, `MetricRegistryTest`, serta laporan Wave tidak diedit. `main` masih pada `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`; staging kosong. Tidak ada reset, checkout, stash, clean, commit, push, perubahan dependensi atau migrasi repositori.

Sisa keputusan: bagaimana mempertahankan company legal historis, kapan biaya snapshot nol valid dan kapan COGS retur dipulihkan, bukti completeness GL yang boleh memengaruhi BI, serta aturan target/tanggal bisnis dan isi ekspor. Metrik settlement berbasis capture/refund memerlukan kontrak tersendiri. Skor audit statis sumber 38,27/100 tidak dihitung ulang; hasil sesudah dilaporkan sebagai status kriteria dan verifikasi di atas.
