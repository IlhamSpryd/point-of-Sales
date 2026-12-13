# Verifikasi remediasi chart dan visualisasi Apeiron POS

**Putusan: PARTIAL.** Kontrak penjualan net menurut tanggal bisnis POS, bukti posting GL per event, pembatasan data, dan ekspor seri BI kini punya bukti yang dapat diperiksa. Rekonsiliasi settlement bank/gateway, pengakuan Delivery/B2B, histori biaya dan tanggal yang tidak terekam, serta seluruh cakupan aksesibilitas masih terbuka. Hasil audit ini tidak menetapkan kepatuhan PSAK/IFRS.

## Dasar bukti

- Penomoran mengikuti [audit lineage 9 Desember](APEIRON_CHART_LINEAGE_AUDIT_2026-12-09_149094c1.md). `VERIFIED` berlaku untuk acceptance yang disebut pada baris tersebut. `PARTIAL` berarti ada implementasi/bukti tetapi masih ada skenario penting yang terbuka. `BLOCKED` berarti hasil memerlukan sumber bukti atau keputusan yang belum ada.
- Referensi `path:line` di bawah relatif terhadap `point-of-Sales`. Pemeriksaan dilakukan pada working tree di atas `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`, memakai PHP 8.5.13, Laravel 13.40.0, MariaDB 13.1.2 melalui socket privat (`@@skip_networking=1`), dan Chromium. Browser memakai 5.760 order sintetis, 60 hari, dua tenant, dua company dan empat cabang pada tenant Owner; PHPUnit memakai skema privat terpisah. Direktori fixture dari sesi awal hilang saat restart; fixture dan bukti verifikasi di bawah dibangun ulang.
- Empat tanggal/jenis event harus tetap dibedakan: penyerahan/kontrol penjualan, capture tender, penerimaan retur, dan refund. Tanggal posting GL dan settlement bank/gateway adalah kalender lain. Cakupan cabang laporan juga tidak mengganti cabang kerja.

## Matriks temuan CHT

| ID | Status | Bukti dan batas |
|---|---|---|
| CHT-001 | VERIFIED | Izin margin dipakai SSR, chart API dan detail langkah waterfall. `app/Modules/Reporting/Controllers/DashboardChartApiController.php:36`, `tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php:205` membuktikan akses positif dan masker negatif. |
| CHT-002 | VERIFIED | Ranking memakai set cabang yang diizinkan dan cache Executive mengikuti cakupan/izin. `app/Modules/Reporting/Services/ReportingAccess.php:47`, `app/Modules/Reporting/Services/DashboardOperationsQueryService.php:153`, `tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php:205–241`. |
| CHT-003 | VERIFIED | BI memeriksa scope dan izin tipe; job, polling, status dan unduhan memeriksa pemilik serta scope lagi. Regresi report Braga dari sesi Dago: RED pada `app/Core/Traits/AssignsStore.php:31`, GREEN pada `tests/Feature/Reports/Wave7ExportAndDashboardTest.php:110`; Owner kedua dan tenant lain ditolak. Cabut izin cabang/role setelah enqueue dan cabut hak paket diuji; worker tidak membuat file jika izin sudah dicabut (`tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php:264–331`, `tests/Feature/Reports/Wave7ExportAndDashboardTest.php:148`). |
| CHT-004 | PARTIAL | Unit economics/BOM menyaring HPP, ingredient cost dan distribusi cabang; tab inventori BI memerlukan izin inventory dan HPP (`app/Modules/Reporting/Services/DashboardOperationsQueryService.php:395`, `app/Modules/Reporting/Services/ReportingAccess.php:98`). Belum ada pemeriksaan browser atas semua kombinasi izin di HTML dan setiap jenis CSV. |
| CHT-005 | VERIFIED | Receipt memeriksa tenant/company/cabang order; pelanggan dan GL punya izin tersendiri. Jurnal harus berasal dari outbox POS kanonis yang selesai, tipe dokumen/entitas cocok dan memiliki baris akun. `app/Modules/Reporting/Controllers/DashboardController.php:432`, `app/Modules/Reporting/Services/DashboardOperationsQueryService.php:638–724`; negatif dan positif di `tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php:243` serta `tests/Feature/Reports/E2e/Tier1/RecentTransactionsAndReceiptDrawerTest.php:146`. |
| CHT-006 | PARTIAL | SSR/API mempertahankan company; tes membuktikan dua company dan penolakan scope yang bertentangan (`tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php:325`). Tren BI memakai company sebagai filter independen. Histori company kosong tidak dapat direkonstruksi dari cabang saat ini, dan inventori berjalan memakai penempatan cabang sekarang. |
| CHT-007 | VERIFIED | Resolver membedakan cabang kerja, konsolidasi dan pilihan eksplisit; set cabang terbatas tidak menerima data tenant-wide (`app/Modules/Reporting/Services/ReportingAccess.php:47–89`, `app/Modules/Reporting/Controllers/DashboardController.php:70–108`). Ekspor menyimpan scope laporan terpisah dari cabang pemilik task. |
| CHT-008 | PARTIAL | `Cocok` memerlukan selisih decimal nol **dan** bukti per event, periode, company, cabang, sumber serta klasifikasi gross/diskon/retur. `app/Modules/Reporting/Services/PosGlPostingCoverage.php:17`, `tests/Feature/Reports/Wave7SalesAnalyticsTest.php:323`. Kasus nol agregat dengan akun tidak terklasifikasi tidak lulus. Kebijakan reversal lintas periode dan aturan historis belum disahkan. |
| CHT-009 | PARTIAL | Penjualan 400.000−40.000 dan retur net −360.000 pada hari bisnis terpisah lulus (`tests/Feature/Sales/SalesReturnAndCreditNoteIntegrationTest.php:338`). Checkout menghitung diskon item dan order sekali. Dua writer retur masih menggunakan prorata diskon header pada item parsial (`app/Modules/Sales/Domain/Services/ReturnProportionCalculatorService.php:18–80`, `app/Modules/Sales/Services/ReturnRefundService.php:369,926`); retur item dengan profil diskon tidak seragam, pajak/service/pembulatan serta histori tanpa alokasi belum ditutup. |
| CHT-010 | PARTIAL | Profit signed dan HPP unknown dipertahankan; hanya disposition restock yang membalik HPP dalam fixture (`app/Modules/Reporting/Services/HistoricalCogsQuery.php:18–73`, tes retur di atas). Snapshot nol yang sah berbeda dari data kosong; biaya aktual/histori yang tidak terekam tidak bisa dipastikan. |
| CHT-011 | PARTIAL | Target Executive dibatasi ke bulan yang sesuai; kartu menampilkan status no-target dan tidak menyajikan target rolling seolah target bulanan (`app/Modules/Reporting/Services/DashboardOverviewQueryService.php:136–174`, `app/Modules/Reporting/Services/DashboardOperationsQueryService.php:207–235`). Branch Ops tidak menyatakan target harian dari prorata rekaan. Kebijakan alokasi target lintas bulan/cutoff belum ditetapkan. |
| CHT-012 | VERIFIED | Anchor prior dense, bucket mingguan dengan batas ISO dan resolver akhir bulan/tahun kabisat (`app/Modules/Reporting/Services/DashboardOverviewQueryService.php:136–222,544–569`, `tests/Feature/Reports/E2e/Tier1/RevenueAndVolumeAnalyticsTest.php:113`). |
| CHT-013 | VERIFIED | Drawer menerima key tanggal/batas bucket, menghitung net POS dan memisahkan nilai tiket (`app/Modules/Reporting/Services/DashboardDrilldownQueryService.php:28`, `resources/views/dashboard/partials/executive/chart-data-table.blade.php:1`). Bukti kontrak pada suite revenue/drilldown; bukti akses keyboard dibatasi pada aksi yang dijalankan. |
| CHT-014 | PARTIAL | Capture bertanggal capture, channel dan payment leg dibedakan; chart/drawer diuji dengan beberapa leg dan capture hari berbeda (`tests/Feature/Reports/E2e/Tier1/RevenueAndVolumeAnalyticsTest.php:288–335`). Komposisi dilabeli capture. Settlement, MDR efektif, pencairan dan reversal/refund gateway belum dapat direkonsiliasi dari sumber ini. |
| CHT-015 | VERIFIED | Panel menyertakan filter lokal dan key tahap/metode/date ke drawer, ringkasan payment mengambil dataset aktif (`resources/js/components/dashboardEcharts.js:130–167,873–915`, `resources/views/dashboard/partials/executive/bridge-and-demand.blade.php:36–53,97`). |
| CHT-016 | PARTIAL | KPI Gross/Net dan Active Orders mengambil basis berbeda; tren histori active tidak dibuat-buat. Cashier mengikuti shift; Branch Ops menampilkan penjualan net dan dokumen diakui pada hari bisnis (`resources/views/dashboard/partials/executive/kpi-grid.blade.php:15–158`, `app/Modules/Reporting/Services/ManagerDashboardService.php:43–138`). Jam pesanan yang dibayar tetap berbasis jam dibuat 07.00–23.00 WIB dan diberi label tersendiri. |
| CHT-017 | VERIFIED | `wire:key` berdasarkan opsi memicu pemasangan ulang Canvas (`resources/views/livewire/reports/advanced-analytics-dashboard.blade.php:224–229`); browser Dago→Braga menunjukkan data berbeda, Inventory 0 Canvas BI, Sales kembali 1. |
| CHT-018 | VERIFIED | Tren net POS dan CSV seri memakai snapshot yang sama; ringkasan CSV dan kartu MoM diberi kontrak berbeda. `app/Livewire/Reports/AdvancedAnalyticsDashboard.php:148–195,264–310`, `app/Jobs/ProcessAnalyticsExportJob.php:115–132`, `tests/Feature/Reports/Wave7ExportAndDashboardTest.php:42`. Browser membandingkan 30/30 pasangan tanggal dan nominal dari unduhan aktual. |
| CHT-019 | PARTIAL | Heatmap mengubah warna, share dan peak menurut metrik, dengan domain jam yang dinyatakan (`app/Modules/Reporting/Services/DashboardOperationsQueryService.php:36–148`, `resources/views/dashboard/partials/executive/bridge-and-demand.blade.php:148–233`). Suite menguji matriks 7×15; cakupan browser peak yang berbeda pada dua metrik, sel nol dan touch penuh belum ditunjukkan. |
| CHT-020 | PARTIAL | Outlet mengikuti net/retur, tren memakai bucket; kategori memakai ID, diskon item/alokasi dan penyebut semua kategori. Tes tujuh kategori dan dua label sama membuktikan top lima, Other serta share 25% atas penyebut penuh (`tests/Feature/Reports/E2e/Tier1/OutletComparisonAndSalesMixTest.php:94`). Kategori adalah mix barang terjual setelah diskon; atribusi retur per kategori historis masih terbuka. |
| CHT-021 | PARTIAL | Data HTML, tombol receipt native, fokus trap dan Escape tersedia (`resources/views/dashboard/partials/executive/chart-data-table.blade.php:1`, `resources/views/dashboard/partials/executive/digital-receipt-drawer.blade.php:4`). Chromium membuktikan Enter→receipt→Escape→fokus kembali, 320 px tanpa overflow halaman, reduced-motion, judul Revenue 19,44:1 terang dan 13,28:1 gelap, dan smoke pada CSS zoom 200%. Belum ada bukti pembaca layar, kontras seluruh status, zoom native browser 200%, touch fisik, atau perangkat lintas browser. |
| CHT-022 | PARTIAL | Abort dan pemeriksaan request aktif, error/retry, cleanup dan versi cache ada (`resources/js/components/dashboardEcharts.js:873–928`, `resources/js/components/erpChart.js:8–40`, `app/Modules/Reporting/Services/ExecutiveDashboardService.php:492`). Bukti lifecycle/invalidasi suite; belum menguji seluruh 403/422/offline, kegagalan import, BFCache dan kombinasi TTL/perubahan izin di semua cache backend. |
| CHT-023 | PARTIAL | Snapshot tanggal bisnis penyerahan/retur, cutoff Makassar, bucket capture dan posting GL terpisah (`app/Modules/Organization/Services/StoreBusinessCalendar.php:16`, `app/Modules/Sales/Services/OrderHandoverService.php:22`, `app/Modules/Reporting/Services/Providers/SalesAndPosMetricProvider.php:388`). Manual/legacy, effective cutoff lama, Delivery/B2B, settlement dan portabilitas lintas driver belum tersertifikasi. |
| CHT-024 | PARTIAL | Sentinel unlimited, finite 1.000 dan nol diuji; meter voucher menyatakan penggunaan committed (`tests/Feature/Subscription/SubscriptionPortalTest.php:125`, `resources/views/livewire/pricing/voucher-manager.blade.php:92–101`). Reservasi, konflik slot, release dan expiry diuji pada service; meter bukan indikator ketersediaan realtime. Cross-check denominator terhadap penegakan untuk semua plan/override dan uji pembaca layar masih terbuka. |
| CHT-025 | PARTIAL | COUNT yang tidak dipakai, query/payload duplikat dan field receipt SSR dikurangi (`app/Modules/Reporting/Services/DashboardOperationsQueryService.php:572`, `resources/views/dashboard/partials/executive/recent-transactions.blade.php:4–10`). Hasil ukur terpisah di bawah; tidak ada SLA, heap plateau, atau EXPLAIN pada distribusi data produksi. |
| CHT-026 | VERIFIED | Finance menghitung pending, processing, failed dan dead letter tanpa “100% Synchronized”. `app/Modules/Finance/Controllers/FinanceDashboardController.php:24–47`, `tests/Feature/Reports/DashboardOperationalWiringTest.php:590`. |

## Matriks FIX

| ID | Status | Jejak dan batas acceptance |
|---|---|---|
| FIX-001 | PARTIAL | CHT-001/004: satu pemeriksaan margin pada jalur chart; verifikasi lintas seluruh markup/ekspor inventori belum lengkap. |
| FIX-002 | PARTIAL | CHT-002/003/006/007: resolver, allowlist dan ekspor berdasarkan aktor serta hak paket; masih ada batas pada lineage company historis dan verifikasi kombinasi seluruh tipe ekspor. |
| FIX-003 | VERIFIED | CHT-004/005: objek receipt/BOM tunduk pada scope; DTO menyaring nama pelanggan dan GL/biaya berdasarkan izin. |
| FIX-004 | PARTIAL | CHT-006/007: perubahan scope konsisten untuk data dengan lineage; contract company historis/posisi inventori berbeda. |
| FIX-005 | PARTIAL | CHT-008/026: coverage GL dan outbox dibuktikan; reversal antarperiode belum diputuskan. |
| FIX-006 | PARTIAL | CHT-009/010/020: net signed, pembalikan diskon/biaya dan split aman tertutup sebagian; harga/diskon parsial per item dan cakupan histori masih terbuka. |
| FIX-007 | PARTIAL | CHT-011/012/023: bucket, prior dan timezone baru teruji; target harian dan kalender legacy belum pasti. |
| FIX-008 | PARTIAL | CHT-013/015/021: bucket/key typed dan alternatif HTML; seluruh aksi via AT/keyboard belum dikonfirmasi. |
| FIX-009 | PARTIAL | CHT-014/015: capture/leg dan filter konsisten dalam jalur diuji; dasar settlement dan fee `BLOCKED`. |
| FIX-010 | PARTIAL | CHT-016/017/018: lifecycle BI dan CSV seri teruji; MoM dan beberapa workspace memiliki basis/coverage terpisah. |
| FIX-011 | PARTIAL | CHT-019/020/021: encoding, kategori/outlet dan fokus diperbaiki; audit WCAG lintas perangkat belum lengkap. |
| FIX-012 | PARTIAL | CHT-022: request aktif, cleanup, retry/cache; matriks transport dan long-lived/back-forward belum lengkap. |
| FIX-013 | PARTIAL | CHT-024: boundary kuota dan reservasi dibuktikan; cakupan semua kode penegakan, restore dan a11y meter belum lengkap. |
| FIX-014 | PARTIAL | CHT-025: query/payload dipangkas dan diukur pada fixture, tanpa SLA/p95 yang dapat digeneralisasi. |

## Matriks visual V dan jalur baru

| ID | Status | Lineage/stimulus yang diverifikasi dan batas |
|---|---|---|
| V01 | VERIFIED | Revenue gross/net/prior → `DashboardOverviewQueryService.php:136` → Canvas/tabel; ISO bucket dan saldo net drawer. |
| V02 | PARTIAL | Payment Volume → capture/payment leg → Canvas+ringkasan+drawer; settlement/refund tidak termasuk. |
| V03 | PARTIAL | Profit combo → net dan historical COGS; HPP unknown sengaja tidak memberi angka; histori aktual terbuka. |
| V04 | PARTIAL | Waterfall bruto→net→laba; filter lokal dan masker biaya; tax/service dan HPP unknown dapat membatasi rekonsiliasi. |
| V05 | PARTIAL | Heatmap 7×15 aktivitas order menurut jam dibuat WIB; pilihan count/nominal, bukan kalender penyerahan/capture. |
| V06 | VERIFIED | Gross POS dan seri bruto; bukan nilai tiket dengan pajak/service. |
| V07 | PARTIAL | Sparkline dan net POS memakai retur net tersimpan; alokasi retur parsial lama masih terbuka. |
| V08 | VERIFIED | Dokumen penjualan diakui dan pembanding dari basis penjualan, tidak dihitung dari payment leg. |
| V09 | VERIFIED | ATV/AOV dari net per dokumen; pembagi kosong ditangani; tidak dipakai sebagai nilai capture. |
| V10 | PARTIAL | Gross profit asli dengan tanda dan masker; nilai kosong jika HPP tidak dapat dibuktikan. |
| V11 | PARTIAL | Active Orders adalah snapshot; count riil tanpa tren sintetis, belum ada verifikasi polling realtime. |
| V12 | VERIFIED | Outlet net/ranking memakai cabang yang diizinkan; retur disertakan pada basis laporan POS. |
| V13 | PARTIAL | Target outlet mengacu bulan yang cocok; target harian/rolling lintas bulan belum disahkan. |
| V14 | VERIFIED | Outlet trend memakai agregasi bucket, bukan sampling satu tanggal tiap interval. |
| V15 | VERIFIED | Mix penjualan barang per ID kategori, termasuk dua label sama, Other dan denominator penuh; basis sesudah diskon, sebelum atribusi retur. |
| V16 | VERIFIED | Komposisi **nominal capture**, bukan settlement; definisi kanal mengikuti V02. |
| V17 | VERIFIED | Tren net POS per hari; Canvas Dago↔Braga nonkosong, dibongkar ketika keluar Sales, kembali satu. |
| V18 | PARTIAL | MoM Revenue memakai bulan kalender dengan basis POS; kutub tanggal dan kebijakan MTD belum lengkap. |
| V19 | PARTIAL | MoM Orders memakai dokumen POS; filter company tren tidak mengubah kartu, sesuai kontrol independen. |
| V20 | PARTIAL | MoM ATV memakai revenue/orders pada basis kartu; fixture satu bulan parsial dan nihil pembanding belum lengkap. |
| V21 | PARTIAL | Variance nominal berasal dari dua nilai revenue MoM; bukan variance GL atau seri CSV. |
| V22 | VERIFIED | Branch Ops net menurut tanggal bisnis; handover belum dibayar masuk hitungan, diuji sebelum cutoff Makassar. |
| V23 | VERIFIED | Dokumen penjualan Branch Ops mengambil hitungan dari basis V22. |
| V24 | PARTIAL | Expected drawer shift terbuka; rekonsiliasi live payment/refund drawer lintas shift belum seluruhnya dibuktikan. |
| V25 | VERIFIED | Sales Cashier dilabeli cakupan shift aktif, bukan “hari ini”. |
| V26 | VERIFIED | Hitungan transaksi shift diuji di `tests/Feature/Reports/Wave11BranchIsolationAndIntegrityTest.php:213`. |
| V27 | VERIFIED | Opening cash, tender capture dan cash movements diuji pada jalur cashier/receipt yang sama. |
| V28 | PARTIAL | Jumlah cabang tenant vs kuota plan. Finite/nol/unlimited teruji; perangkat nyata/AT belum. |
| V29 | PARTIAL | Meter register vs kuota yang ditampilkan; validitas denominator per cabang di seluruh plan belum lengkap. |
| V30 | PARTIAL | Meter user tenant vs kuota yang ditampilkan; pemetaan batas employees vs users perlu konfirmasi produk. |
| V31 | PARTIAL | Meter committed per voucher; reservasi tidak ditampilkan sebagai slot bebas, race dan release diuji. |
| V32 | PARTIAL | Trust GL berdasarkan coverage dan variance aktual; histori tanpa event/klasifikasi tetap belum lengkap. |
| V33 | VERIFIED | Outbox Finance snapshot tenant menunjukkan status outstanding, bukan persentase dari pending saja. |
| N01 | VERIFIED | Drawer receipt native → scope/PII masker → tender aktual → GL dengan lineage. Keyboard kembali ke tombol pemicu. |
| N02 | PARTIAL | Product economics, recipe BOM, inventory, BI pelanggan/GL: policy dan masker ada; audit seluruh field di semua ekspor dan browser masih terbuka. |
| N03 | VERIFIED | BI series CSV: anchor task terpisah dari filter, snapshot membekukan set cabang pada konsolidasi, status/unduh 200 pada Owner sah. Browser melewati status antre, worker `database` terpisah, polling dan klik unduh; CSV seri dan tabel 30/30 sama. |
| N04 | PARTIAL | Handover, receiving return, konfirmasi capture/offline dan split: tes POS, FNB, retur dan retry hijau. Split setelah handover/pembayaran aktif dicegah; alokasi pajak/service/rounding pada split by item dan split nominal yang memiliki item belum didukung. |
| N05 | BLOCKED | Settlement bank/gateway, HPP historis tanpa snapshot, Delivery/B2B dan keputusan cutover legacy memerlukan sumber atau kebijakan yang belum tersedia. |

## Keputusan yang masih terbuka

1. **Retur parsial:** dua jalur writer masih menghitung `discount_reversed` dari proporsi header, sementara detail item hanya menyimpan reversal diskon item. Menggunakan alokasi line yang lengkap dan cocok dengan header memungkinkan nominal retur berdasarkan barang yang dikembalikan; kasus campuran/sebelum snapshot dan residu rounding staged return perlu aturan tersendiri. Kapan pajak/service dibalik dan apakah koreksi berlaku prospektif harus eksplisit agar refund/credit note terdahulu tidak diam-diam berubah.
2. **Settlement/refund:** memilih tanggal capture cocok untuk komposisi tender; memilih tanggal payout/statement menjawab arus masuk bank dan memerlukan identitas settlement, fee, refund dan chargeback terhubung. Keduanya menghasilkan angka harian berbeda.
3. **Company/tanggal legacy dan Delivery/B2B:** tetap unknown bila tidak ada bukti tanggal atau legal entity. Cutover prospektif menjaga histori; backfill hanya layak dengan sumber audit yang dapat direkonsiliasi. Pilihan POD, acceptance atau dokumen invoice untuk Delivery/B2B menentukan kapan penjualan diakui.
4. **HPP dan GL:** HPP aktual historis memerlukan bukti costing/mutasi dan disposition; biaya produk sekarang mengubah angka historis jika dipakai. Perlakuan reversal antarperiode dan klasifikasi COA harus ditetapkan sebelum memperluas klaim `Cocok`.
5. **Split dan target:** multi-tender pada dokumen asli mempertahankan identitas penjualan setelah handover. Split dokumen pada kondisi tersebut membutuhkan kontrak alokasi dan jejak reversal. Untuk target harian, kalender dagang atau bobot hari perlu disepakati sebelum bulan diproyeksikan menjadi beberapa hari.

## Verifikasi

Perintah dijalankan dari `point-of-Sales`; `sh /tmp/opencode/chart-remediation/run` menetapkan environment dan socket privat untuk PHP.

| Perintah | Exit dan output |
|---|---|
| `./vendor/bin/phpunit --testsuite=Arch,Unit --do-not-cache-result` | **0** — `OK (293 tests, 4410 assertions)`; batas arsitektur tidak dinaikkan. |
| `./vendor/bin/phpunit --do-not-cache-result tests/Feature/Reports tests/Unit/Dashboard tests/Feature/Exports tests/Feature/Subscription/SubscriptionPortalTest.php tests/Feature/Pricing/VoucherTwoPhaseReservationTest.php tests/Feature/Pricing/VoucherQuotaConcurrencyTest.php tests/Feature/Pos/PosMidtransEndToEndTest.php tests/Feature/Pos/OfflinePosSynchronizationTest.php tests/Feature/Sales/SalesReturnAndCreditNoteIntegrationTest.php tests/Feature/FNB/Wave4FnbTest.php tests/Feature/Finance/FinancialOutboxJobConcurrencyTest.php` | **0** — `OK (248 tests, 1611 assertions)`. Cakupan termasuk retry ekspor, outbox, pemisahan cabang/tenant, dan reservasi voucher. |
| `./vendor/bin/phpstan analyse --error-format=raw --memory-limit=1G` | **0** — 1.353/1.353 file, nol error. |
| `./vendor/bin/pint --format agent <14 file PHP yang disentuh setelah checkpoint>` | **0** — `{"tool":"pint","result":"passed"}`. Pemilihan file menjaga file lokal lain dari format ulang. |
| `./vendor/bin/pint --test` | **1** — `app/Casts/KitchenStationCast.php`, `single_blank_line_at_eof`, sudah ada di baseline. |
| `npm run build -- --outDir /tmp/opencode/chart-remediation/verification-build --emptyOutDir` | **0** — `built in 2.48s`; chunk ECharts 594,50 kB (gzip 199,54 kB) dan `INEFFECTIVE_DYNAMIC_IMPORT` pada `erpChart.js`. |
| `git diff --check` | **2** — blank line EOF di empat laporan Wave yang sudah berubah sebelum audit; lihat daftar working tree. |
| `FIXTURE_BASE=http://127.0.0.1:8013 node /tmp/opencode/chart-remediation/browser-async.cjs` | **0** — Chromium: tiga Canvas Dashboard; nominal bruto 14 hari Rp217.152.000 pada 1.344 order (diskon Rp9.216.000, net sebelum retur Rp207.936.000 dalam SQL fixture); respons payment 500 menahan data terakhir, retry 7D berhasil, 30D lambat diikuti 14D, seri Revenue tetap 14D; receipt Enter/Escape/fokus kembali; viewport 320 px tema gelap tanpa overflow halaman. BI berubah Dago↔Braga, Canvas 1→0→1; antrean database, `queue:work database --queue=exports --once --no-interaction` `DONE`, status `completed`, unduhan `200 attachment`, kesetaraan 30/30 tanggal+nominal. Tidak ada `pageerror` pada alur tersebut. |
| `node /tmp/opencode/chart-remediation/browser-workspaces.cjs` | **0** — kelima workspace; heading Revenue kontras 19,44:1 terang / 13,28:1 gelap; CSS zoom 200% smoke; BI isi→kosong→7D isi; Finance tanpa event outstanding; meter Subscription menunjukkan 4/1 cabang, 0/2 register, 6/1 user tanpa menyebut unlimited; halaman Voucher termuat. |

**Regresi yang ditulis atau diperkuat:** `DashboardRbacAndTenantIsolationTest::test_branch_ops_uses_the_current_business_day_and_includes_handed_over_unpaid_sales` dan `::test_receipt_uses_order_store_authorization_and_omits_financial_journal_without_ability`; `Wave7ExportAndDashboardTest::test_bi_export_can_follow_report_branch_without_changing_working_branch` dan `::test_revoked_export_entitlement_denies_new_jobs_and_stops_pending_csv_creation`; `OutletComparisonAndSalesMixTest::test_category_mix_keeps_identical_labels_separate_and_counts_the_remainder`; `Wave4FnbTest::test_split_after_handover_preserves_the_original_sale`; `PosMidtransEndToEndTest::test_checkout_includes_item_and_order_discounts_in_the_amount_and_reporting_snapshot`; perkuatan rekonsiliasi pada `Wave7SalesAnalyticsTest::test_t_rbi_01_net_sales_reconciles_with_general_ledger_4_10000_including_reversals_discounts_and_returns` dan `RecentTransactionsAndReceiptDrawerTest::test_section_f_receipt_drawer_displays_double_entry_gl_journal_lines`.

**Bukti runtime:** `/tmp/opencode/chart-remediation/{arch-unit-final.log,suite-final.log,phpstan-final.log,pint-target.log,pint-final.log,build-final.log,browser-async.log,browser-workspaces.log,bench.log,series.csv,screens/}`. Dua percobaan sinkron awal sempat memakai disk `local` dari folder `storage` checkout; dua file CSV sintetis yang teridentifikasi dipindahkan ke `file-quarantine/`. Log lokal yang mungkin sudah menerima log fixture dibiarkan utuh. Rerun browser+worker sukses dengan disk privat yang sama dan DB sintetis dari awal sampai akhir. Tidak ada data DB operasional yang ditulis.

### Performa: HEAD vs working tree, fixture yang sama

`node /tmp/opencode/chart-remediation/bench.cjs`: arsip baca-saja dari `HEAD` dibanding working tree pada port fixture berbeda, socket dan dataset sama. Ukuran adalah body respons tanpa kompresi. Waktu server dari `Server-Timing`; waktu browser adalah sampai `load` atau respons selesai, sesuai baris. Angka `median` hanya dihitung untuk warm dan filter.

| Skenario | n per versi | Query HEAD → akhir | Body byte HEAD → akhir | Server ms HEAD → akhir | Browser ms HEAD → akhir |
|---|---:|---:|---:|---:|---:|
| Dashboard 7D cold → load | 1 | 43 → 41 | 519.743 → 550.186 | 140,90 → 276,39 | 459 → 524 |
| Dashboard 7D warm → load | 5 | 7 → 14 | 519.743 → 550.186 | 91,11 → 94,78 | 500 → 454 |
| BI SSR → load | 1 | 6 → 6 | 122.470 → 123.130 | 77,89 → 84,34 | 276 → 212 |
| BI lazy hydration | 1 | 22 → 26 | 21.410 → 36.778 | 163,40 → 329,06 | 464 → 569 |
| BI ganti Dago/Braga → respons | 6 | 23 → 24 | 21.370 → 36.584 | 82,39 → 94,48 | 128 → 154,5 |

Working tree mengurangi query Dashboard cold dalam sampel ini, dengan biaya server dan payload lebih besar. Median BI filter juga lebih lambat. Waktu Dashboard sampai tiga Canvas tidak mempunyai pembanding valid: HEAD tidak mencapai tiga Canvas dalam batas observasi 10 detik. Angka ini tidak mengukur p95 produksi, heap, kapasitas antrean, maupun LCP/INP. Snapshot sebelum irisan optimasi awal tidak bisa direkonstruksi setelah restart; pembanding tabel adalah `HEAD`, yang belum memiliki seluruh perilaku working tree.

### Delta working tree

`HEAD` tetap `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`, `main` ahead 26; index kosong. Snapshot awal mandat yang tercatat: 94 modified / 29 untracked. Snapshot yang dapat dibandingkan ulang setelah restart: 99 modified / 29 untracked. Akhir: **101 modified / 30 entri untracked** (mode default `git status`), `git diff --stat` 3.992 insersi / 2.346 penghapusan untuk keseluruhan working tree tracked; angka itu mencakup pekerjaan lokal yang sudah ada. Tidak ada stage, commit, reset, push, deploy atau migrasi baru. Tiga migrasi lineage pada baseline berhasil saat install kosong fixture; rollback belum diuji.

**File yang disentuh setelah snapshot restart:**

- `app/Jobs/ProcessAnalyticsExportJob.php`, `app/Livewire/Reports/AdvancedAnalyticsDashboard.php`, `app/Modules/Reporting/Controllers/ExportTaskController.php`, `app/Modules/Reporting/Models/ExportTask.php`, `app/Policies/ExportTaskPolicy.php`, `routes/reports.php`, `resources/views/livewire/reports/advanced-analytics-dashboard.blade.php`
- `app/Modules/Reporting/Services/DashboardOperationsQueryService.php`, `app/Modules/Reporting/Services/ManagerDashboardService.php`, `app/Modules/Reporting/Services/ReportingAccess.php` (file untracked sudah ada), `app/Modules/Sales/Application/Handlers/CheckoutOrderHandler.php`
- `tests/Feature/Exports/Wave10CZeroOomExportTest.php`, `tests/Feature/Reports/DashboardRbacAndTenantIsolationTest.php`, `tests/Feature/Reports/E2e/Tier1/OutletComparisonAndSalesMixTest.php`, `tests/Feature/Reports/Wave7ExportAndDashboardTest.php`, dan laporan ini.

Untuk perubahan mandat sebelum restart, jalur utama dan test pendukung tercatat melalui `path:line` dalam matriks. Snapshot/hash awal gagal bertahan melewati restart, sehingga atribusi lengkap setiap hunk sebelumnya tidak dapat dibuktikan ulang. `git diff --check` tetap menunjuk blank EOF pra-audit pada `docs/audit/APEIRON_WAVE10B_CLOSURE_REPORT.md:155`, `docs/audit/APEIRON_WAVE10C_CLOSURE_REPORT.md:95`, `docs/audit/APEIRON_WAVE11B_FRONTEND_CLOSURE_REPORT.md:120` dan `docs/audit/APEIRON_WAVE12_NAVIGATION_AND_TABLE_CLOSURE_REPORT.md:113`.
