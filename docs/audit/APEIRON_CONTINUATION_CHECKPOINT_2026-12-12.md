# Checkpoint kelanjutan remediasi Apeiron POS — 2026-12-12

Mandat: tinjau perubahan/migrasi lokal, sediakan review bukti retur oleh Finance, bangun rekonsiliasi berbasis bukti, jaga tanggal/HPP/GL historis, dan verifikasi ekspor, aksesibilitas, serta performa. Pertahankan perubahan lokal dan staging; pengujian tulis hanya pada fixture terisolasi. Tidak ada persetujuan perubahan kebijakan refund/pajak/custody/periode atau interaksi dengan bank/provider.

## Baseline

- Root `/home/ilhamspryd/Projects/apeironSystem/point-of-Sales`, branch `main`, HEAD `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`; staging kosong.
- 244 entri perubahan: 193 tracked, 51 untracked. Delapan kelompok pembukaan: Reporting/ekspor 76, migrasi/trigger/test 51, lainnya 46, Sales 29, Finance/GL 23, otorisasi 7, retur 7, inventori/HPP 5. Diff unstaged pembukaan tercatat dengan SHA-256 `d9ed1ede39b8e69c5d70f825049f61f82648e657c52f4e9715778bfd3a63e681`. Snapshot mentah di `/tmp` hilang saat host restart. Pengukuran pembukaan dan bukti yang tercetak tetap tercatat dalam riwayat sesi; snapshot audit sebelumnya ada di `~/.local/state/apeiron-chart-audit/checkpoint.EcgtLN` dan berasal dari pembukaan yang berbeda.
- PHPUnit default memaksa TCP `127.0.0.1:3306` dan `yovel_pos_test`. Jangan gunakan konfigurasi asli untuk pengujian tulis; siapkan socket/instance privat dan konfigurasi PHPUnit terpisah.
- Snapshot audit sebelumnya: 11 CHT VERIFIED, 15 PARTIAL. Tidak diwariskan sebagai hasil pengujian sesi ini.

## Skill dan irisan

Dimuat: `apeiron-systems-auditor`, `audit-context-building` (pemetaan alur), `engineering-tools-usage-policy`, `laravel-best-practices`, `security-and-hardening`, `systematic-debugging`, `brainstorming` (mandat kerja mandiri), `incremental-implementation`, `test-driven-development`.

| Prioritas | Status | Acceptance tahap |
|---|---|---|
| 1 — perubahan dan migrasi | PARTIAL | Fresh, upgrade dua order legacy, rollback/reapply dan verifier `mysql` lulus. Setelah koreksi cabang driver, fresh/rollback/reapply dan verifier 13 cek juga lulus dengan `mariadb`. Skema yang telah mencatat migrasi 2027-04-07 tetap perlu inspeksi/perbaikan tersendiri. |
| 2 — retur Finance | VERIFIED untuk peninjauan; PARTIAL untuk resolusi finansial | Daftar cabang/company, sumber bukti, audit aktor/waktu, retry dua proses, dan pemisahan efek finansial/stok. Nota kredit terbukti di service; konversi Store Credit ditahan. |
| 3 — rekonsiliasi | PARTIAL; produksi BLOCKED | Evaluator satu payment leg: payout parsial, fee/refund/chargeback dan bukti bank/GL terpisah. Writer settlement replay pada fixture; ingestion dan atribusi provider/bank belum tersedia. |
| 4 — histori | PARTIAL | Fallback UTC retur serta chart/detail capture WIB konsisten terhadap zona sesi pada fixture TIMESTAMP. BI/CSV mencatat basis; cakupan GL membutuhkan snapshot; reversal periode tertutup ditahan. HPP tanpa bukti tetap unknown. |
| 5 — ekspor/UI/performa | PARTIAL | No-store status/download, browser Finance, Dashboard, drawer dan worker CSV BI. AT/perangkat, matriks izin lengkap, dan data produksi belum tersedia. |

Berkas mandat saat pembukaan: checkpoint ini.

### P1 — skema dan cara verifikasi

`/tmp/opencode/apeiron-continuation-2026-12-12.M7qUS3/run` memaksa `APP_ENV=testing`, Laravel `mysql`/PDO MySQL, MariaDB 13.1.2 dengan `@@skip_networking=1`, socket privat `maria.sock`, basis `yovel_pos_test`, `yovel_pos_test_schema` atau `yovel_pos_test_browser`, storage di direktori yang sama, cache array dan queue sync untuk PHPUnit. Browser memakai file cache/sesi, queue database sintetis dan hanya loopback. Konfigurasi PHPUnit privat mencegah override ke TCP/instance default. `.ai/rules` tidak ditemukan; Boost `search-docs` tidak terpapar, API diperiksa lewat paket Laravel 13.40.0 terpasang.

Fresh `migrate --force --no-interaction`, `pos:verify-database --no-interaction`, rollback `--step=4` (keempat migrasi bukti, skema tanpa histori), dan reapply lulus (0). Verifier setelah rollback gagal sesuai harapan (1); verifikasi akhir kembali 13 cek lulus. Log/exit/command: `schema-*`. Mengganti `down()` memengaruhi rollback yang mengeksekusi file PHP tersebut walaupun migrasi sudah tercatat; mengganti `up()` tidak mengubah skema yang sudah terpasang tanpa migrasi susulan. Guard `down()` memerlukan jendela tanpa concurrent writers; DDL MySQL/MariaDB tidak atomik lintas statement.

### P2 — kontrak implementasi

Gunakan audit hold yang sudah ada sebagai sumber kasus; jangan membuat order return/penerimaan/refund/credit note saat review. Satu kasus menurut tenant/cabang/company review/order/alasan; percobaan dari operator berbeda tidak menambah kasus; audit lama yang duplikat tetap dipertahankan. Review dapat menambah catatan bertipe hasil dan referensi dokumen internal yang dibatasi format; penulis/timestamp dicatat melalui `ImmutableAuditWriter`. Kunci order kanonis untuk menserialisasi retry. Browse dan catat hanya dari cabang aktif yang dapat diakses dengan ability Finance berlingkup company; snapshot company hukum dipakai saat tersedia, company review audit sebagai partisi kerja untuk legacy, tanpa mengisinya ke order. Referensi publik order + kode alasan untuk tindakan web. Acceptance: tampilan, replay tanpa log duplikat, isolasi dan tanpa mutasi Sales/Inventory/GL.

### Hasil sebelum restart

- **Git:** sepuluh jalur tracked terdampak perubahan sejajar sebelum penutupan: `ResolvedPriceDto`, `CustomerCreditService`, `AppliedPromotionDto`, `CatalogPriceResolverService`, evaluator `BundlePackage`, `BxgyReward` dan `HappyHourSchedule`, `PromotionCombinationEngine`, `SalesOrderService`, dan `Money`. `PromotionCombinationEngine` juga menerima koreksi eksplisit untuk nilai 0 bertipe string. Periksa per hunk sebelum staging. Daftar berkas mandat direkonstruksi dari hasil tool dan disimpan ulang di bukti persisten.
- **P1:** `schema-legacy-upgrade-clean.log` mencatat upgrade keempat migrasi pada dua order sintetis. Fingerprint sebelum/sesudah sama; dua company/tanggal unknown, nol flag HPP terkonfirmasi, verifier 13 cek lulus. Dua percobaan penyiapan fixture sebelumnya menghasilkan order mismatch atau penolakan immutable update. Driver `mariadb` sebelumnya 3 failure dari 22 tes/77 assertion karena migrasi 2027-04-07 melewatkan dua trigger; setelah koreksi driver, 23 tes/89 assertion lulus. Jangan menyetarakan hash trigger lama dengan definisi kanonis.
- **P2:** `return-red.log` 404 sebelum route, `finance-cash-focused.log` 15 tes/147 assertion, `credit-note-focused.log` 4/47. `return-race-a.log` dan `return-race-b.log`: dua proses selesai setelah lock order, `return-race-count.log`: satu audit review. `SalesCreditNoteService` memulihkan jalur domain yang hilang dengan kode rujukan dari snapshot audit (`audit-reference/`), memakai handler restock aktif; jalur hold Finance tidak memanggil writer nota. `DiscountAllocationService` memakai key input skalar (`allocation-red.log`); `ShiftManagementService` diperbaiki dari union `int` ganda; `MenuCacheService` memakai pembulatan decimal tanpa TypeError.
- **P3:** `settlement-red.log` menunjukkan retry sebelumnya menabrak unique constraint; writer kini memakai referensi stabil yang diberikan pemanggil, kunci kedua rekening sebelum replay, nilai konflik ditolak. `PaymentSettlementEvidence` membandingkan baris yang sudah dinormalisasi dan ditautkan oleh pemanggil tepercaya; tidak ada endpoint penerimaan file, tidak ada klaim jurnal/statement produksi terverifikasi. Minimum data: tenant/legal entity, branch jika dapat diatribusikan, merchant/provider account dan payment leg, provider transaction/event ID, mata uang, gross, timestamp + zona, payout batch dan bagian per transaksi, fee/chargeback/refund ID serta nominal/mata uang/cutoff, bank statement account/line/ref/value date, dan GL journal ID/period/currency/debit/credit/reversal state. Bukti nol wajib eksplisit.
- **P4:** fallback retur pada MariaDB diuji dengan +00/+07/+08; 22 tes/158 assertion pada kelompok histori. Regresi capture terpisah gagal di +07 karena drawer menampilkan `07:00` alih-alih `23:59` pada salah satu leg. Query window sekarang mengubah batas epoch menjadi waktu sesi untuk perbandingan `TIMESTAMP`; bucket dan drawer menggunakan instan tersimpan yang sama. Untuk reversal, 4 tes/13 assertion menunjukkan jalur posting dan manual berhenti pada periode asal tertutup. `SOFT_CLOSED` tetap mengikuti `isPostingAllowed`. Biaya memakai snapshot atau restock movement yang tertaut. Instan yang tersimpan akibat sesi tulis yang keliru tidak dikoreksi dari asumsi.
- **P5:** Chromium 159/Playwright 1.65.1: keyboard/Escape/fokus kembali, 403/422/500/offline dan retry, sel heatmap ≥44 CSS px, empat workspace HTTP 200 dan paritas CSV/tabel 30/30 lewat worker database. Finance review: keyboard dan penyimpanan terbukti, 390 px, reduced motion, axe nol temuan pada daftar review di tema terang/gelap. Cakupan ini terbatas pada jalur dan mesin yang diuji.
- **Gate sebelum restart:** inti 73/514 exit 0; Arch/Unit 301/4.436 exit 0 tanpa menaikkan ratchet; Sales/Inventory/Payment 185/1.021 exit 0; Exports/Security/Tenancy 228/977 exit 0 dengan satu notice PHPUnit; ekspor terpilih 42/780 exit 0. Reports/Finance 332/2.709 exit 2 dengan lima error CoreTax; fixture bank sudah diperbaiki setelah mengganti context dan store secara eksplisit. Perbaikan format sementara menyentuh enam berkas di luar mandat karena `pint --dirty` mengabaikan argumen jalur; seluruh enam berkas dikembalikan dan isinya dibandingkan dengan snapshot awal. Uji format akhir memakai jalur eksplisit tanpa `--dirty`.

Skill lanjutan dimuat: `testing-best-practices`, `apeiron-tall-frontend-standards`, `impeccable`, `playwright-best-practices`, `performance`, `accessibility`, `livewire-development`, `code-review-and-quality`, `verification-before-completion`. Tidak ada skill bernama dalam mandat yang berstatus tidak tersedia; DevTools/Boost khusus tidak digunakan karena tidak terpapar.

### Putusan CHT/FIX

Matriks [audit awal](chart-forensic-audit-2026-12-12/matrix.md) tetap menjadi riwayat (11 CHT VERIFIED, 15 PARTIAL). Bukti kelanjutan memperluas acceptance berikut; tidak ada promosi status keseluruhan ketika syarat yang tersisa belum terpenuhi.

| CHT / FIX | Status dan acceptance yang masih terbuka |
|---|---|
| CHT-003/017/018 | **VERIFIED** untuk seri BI, izin ekspor yang diuji dan paritas snapshot. FIX-002/010 **PARTIAL**: audit kombinasi jenis/aktor/company, realtime multi-device dan histori company. |
| CHT-008, FIX-005 | **PARTIAL**. Nilai agregat sama tidak cukup tanpa bukti tanggal dan klasifikasi jurnal. Aturan koreksi GL antarperiode dan klasifikasi pajak/service perlu persetujuan. CHT-026 tetap **VERIFIED** untuk pembedaan state outbox. |
| CHT-009/010/020, FIX-006 | **PARTIAL**. Hold/review dan kasus retur beralokasi sah terverifikasi di fixture. Penerimaan fisik, persetujuan, pajak/promo/ongkir/rounding, dan konversi Store Credit masih terbuka. HPP tanpa bukti tetap `unknown`. |
| CHT-014, FIX-009 | **PARTIAL**. Chart/drawer capture dan evaluasi pembayaran sintetis teruji. Rekonsiliasi payout produksi **BLOCKED** sampai tersedia sumber terautentikasi, atribusi per leg, dan kebijakan akuntansi. |
| CHT-023, FIX-007 | **PARTIAL**. Snapshot/legacy UTC dan capture WIB diuji terpisah. Cutoff historis, Delivery/B2B, zona sesi penulisan lama, dan driver di luar lingkup uji masih terbuka. |
| CHT-004/019/021/022, FIX-001/008/011/012 | **PARTIAL**. Masker dan fallback, fokus, retry, reduced motion dan ukuran interaksi teruji terbatas. Matriks kombinasi izin/field, pembaca layar, touch fisik, zoom native 200%, engine lain dan Redis belum diverifikasi. |
| CHT-025, FIX-014 | **PARTIAL**. Profil lokal memberi ukuran perubahan dan rencana kueri; rasio cache, long-lived heap, p95/SLA dan distribusi produksi belum diketahui. CHT/FIX lain mengikuti matriks awal. |

### Opsi Finance dan kontrak bukti

| Keputusan terbuka | Opsi dan contoh sintetis |
|---|---|
| Hak retur, penerimaan dan refund | Pertahankan hold sampai dokumen sumber ditemukan, atau catat custody sebagai kejadian terpisah lalu gunakan persetujuan maker–checker. Barang Rp60.000 bisa diterima fisik ketika Rp60.000 refund masih disengketakan. Review `source_located` hanya mencatat rujukan; tidak membuat receiving, approve, disbursement, atau GL. |
| Alokasi diskon/pajak/ongkir | Gunakan alokasi transaksi asli atau adjudikasi Finance dengan bukti. Dua barang Rp100.000 dengan diskon Rp20.000 hanya pada barang A: nilai net retur A Rp80.000 dan B Rp100.000; prorata header akan memberi Rp90.000 masing-masing. Pajak, promo bersyarat, ongkir dan residu rounding memerlukan aturan tersendiri. |
| Nota kredit dan Store Credit | Aplikasikan nota ke invoice yang memenuhi syarat, atau rancang konversi berpasangan dan atomik. Nota Rp100.000 yang dikonversi harus memiliki kewajiban Store Credit Rp100.000 dan bukti pengurangan nota; mengurangi nota saja ditahan. |
| Capture, fee, cash bank dan GL | Fase awal bisa memakai rekonsiliasi manual dengan rujukan stabil; otomatisasi menyusul setelah schema feed diterima. Capture Rp1.000.000 − refund Rp100.000 − chargeback Rp50.000 − fee Rp20.000 = Rp830.000. Payout Rp400.000 menyisakan Rp430.000; hanya dua payout yang seluruh bagiannya memiliki bukti bank dan GL dapat menutup fixture. Payout masuk bank Rp829.000 menyisakan selisih Rp1.000 walaupun nilai jurnal Rp830.000. |
| HPP dan periode historis | Pulihkan hanya dari dokumen biaya/kalender yang bertanggal dan tertaut. Sumber Rp0 yang terkonfirmasi berbeda dari biaya kosong. Jurnal Rp350.000 dari periode tertutup: tunggu pembukaan resmi atau transaksi koreksi Rp350.000 di periode terbuka dengan referensi asal dan tanggal eksplisit. Tidak ada pemindahan otomatis. |

| Bukti per sumber | Field minimum sebelum adapter produksi |
|---|---|
| POS/capture | Tenant, legal entity, cabang jika diketahui, payment leg, mata uang, gross, referensi provider/merchant dan `captured_at` beserta zona. |
| Provider/payout | Akun merchant/provider, event/transaction ID unik, batch payout dan alokasi untuk tiap leg, net, tanggal/zona, ID dan nominal refund, fee, serta chargeback; cutoff konsisten dan angka nol eksplisit. |
| Bank | Akun rekening koran, statement ID dan baris stabil, rujukan deposit/payout, nilai dan mata uang, value date dan bukti bagian yang dipakai. |
| GL | Jurnal/line ID, company, periode/tanggal, akun clearing/bank, debit/kredit, mata uang, status posted/reversal, dan kaitan ke alokasi payout. |

### Ekspor dan persiapan staging

| Kelompok | Jalur aktif/batas verifikasi |
|---|---|
| BI, sales report, inventori | `AdvancedAnalyticsDashboard` → `ProcessAnalyticsExportJob`, dan `ReportService` → `ProcessSalesReportExportJob` / `ProcessInventoryLedgerExportJob`; status/unduh lewat `ExportTaskController`. Uji pemohon/tenant, scope dan revokasi izin/entitlement pada jalur yang memakai task. CSV BI snapshot juga membawa `date_basis`; snapshot dua kolom lama menghasilkan `unknown`. |
| Daftar master, pelanggan, arsip | `AsyncExportDispatcherService` → `ProcessMasterListExportJob` untuk produk/users/roles/kategori; aturan biaya katalog dan izin master diuji. Customer statement memakai scope tersendiri. Arsip Finance yang bisa diminta ulang memeriksa cabang dan `finance.reports`. `GenerateFinancialStatementExportJob` dan `ProcessMonthlyExportJob` belum ditemukan mempunyai dispatcher produksi. CoreTax/e-Faktur masih gagal di suite Finance dan tidak dinilai siap. |

Urutan tinjauan tanpa staging aktual:

1. **DDL dan invariant:** tinjau empat migrasi `2027_05_03_00000{1..4}_*`, patch driver 2027-04-07, verifier/topologi, tes rollback. Uji hash instance yang telah mencatat 2027-04-07 sebelum menyiapkan migrasi perbaikan maju. Perlakukan DDL lintas statement sebagai nonatomik; minta jendela tanpa concurrent writers, dan jangan rollback bukti yang sudah terisi.
2. **Sales/retur dan Finance review:** bundel controller/route, ability, log hold/review, exception, Blade, policy, handler nota/refund, dan tes. Jangan bawa penggunaan role atau helper dari perubahan sejajar tanpa review. Ambil perubahan Pricing yang diperlukan runtime sebagai bagian kecil terpisah dengan tes.
3. **Finance settlement/reversal:** bundel evaluator + replay helper dengan writer/jurnal dan tes satu leg/retry. Log transaksi dan GL dipertahankan; jalur provider nyata memerlukan persetujuan terpisah.
4. **Reporting/ekspor/UI:** bundel bucket/range/query dan konsumen BI/CSV beserta `date_basis`, akses cache privat, regresi browser dan tenant. File untracked yang diimpor dari tracked adalah dependensi satu irisan, bukan artefak opsional.
5. **Perubahan sejajar:** tinjau per hunk dan pisahkan laporan Wave atau perubahan dari luar mandat. Gunakan `evidence/mandate-paths.txt` untuk lingkup, bukan sebagai daftar staging seluruh file. Tahan rilis sampai gate global diselesaikan dan keputusan bisnis dicatat.

### Verifikasi penutupan — 2026-12-13

Bukti persisten: `~/.local/state/apeiron-continuation-2026-12-13/evidence/`. `run` dan `phpunit.xml` di direktori induknya memaksa fixture privat dengan `@@skip_networking=1` dan socket `/tmp/opencode/apeiron-continuation-restart/db.sock`. Browser memakai `chart_browser`, tes skema `chart_schema`; tes ekspor streaming 100.000 baris memakai `yovel_pos_test` **pada instance privat** agar memenuhi guard nama database. Seluruh koneksi browser selain loopback diblokir. Verifikasi ulang dan tinjauan kode menggunakan `engineering-tools-usage-policy`, `verification-before-completion`, dan `code-review-and-quality`.

Untuk PHPUnit, `P` di tabel berarti `sh "$s/run" ./vendor/bin/phpunit -c "$s/phpunit.xml" --do-not-cache-result` dengan `s=$HOME/.local/state/apeiron-continuation-2026-12-13`. `.command` dan `.log` mencatat argumen lengkap dan output.

| Perintah/grup | Exit dan bukti |
|---|---|
| `P --testsuite=Arch,Unit` | **0**, `OK (301 tests, 4436 assertions)`; plafon arsitektur tetap. |
| `P` (inti, `core.command`) | **0**, `OK (73 tests, 514 assertions)`; retur, settlement, reversal, bank, legacy date, BI dan Pricing. |
| `P tests/Feature/Reports` | **0**, `OK (209 tests, 1241 assertions)`. |
| `P tests/Feature/Finance` | **2**, 124 tes/1.483 assertion, lima error `Undefined variable $taxId` pada `CoreTaxDjpGateway` (dua `CoreTaxInvoiceGeneratorTest`, tiga `EFakturExportValidationTest`). Tidak ada sumber yang menyetujui pemetaan pajak baru. |
| `P` (Sales/Inventory/Payment, `sales-inventory.command`) | **0**, `OK (185 tests, 1021 assertions)`. |
| `P --display-phpunit-notices tests/Feature/Exports tests/Feature/Security tests/Feature/Tenancy` | **0**, 228 tes/977 assertion dan satu PHPUnit notice dari mock lama. |
| `P` (retur + ekspor terpilih, `return-export-default.command`) | **0**, `OK (69 tests, 965 assertions)`, termasuk CSV/XLSX streaming 100.000 baris. Percobaan awal pada `chart_schema` exit 1 karena guard nama database; pengulangan memakai `yovel_pos_test` privat. |
| `FIXTURE_DB=chart_schema FIXTURE_DRIVER=mariadb P` (`schema-tests.command`) | **0**, `OK (61 tests, 275 assertions)`; guard rollback, topologi, date dan dashboard. Rerun `--filter=test_tender` setelah koreksi tipe koneksi: **0**, 2 tes/18 assertion. |
| `migrate` → `pos:verify-database` → `migrate:rollback --step=4` → `pos:verify-database` → `migrate` → `pos:verify-database` (opsi lengkap di `fresh.command` dkk.) | Exit **0/0/0/1/0/0**. Verifier akhir: 13 cek lulus. Verifier sesudah rollback mendeteksi empat trigger bukti yang sengaja dilepas. |
| `./vendor/bin/phpstan analyse --no-progress --error-format=raw --memory-limit=1G` lewat `run` | **1**, 25 diagnostik (`phpstan-private.log`), termasuk CoreTax, Pricing dan Sales/AR. Tidak ada temuan dari perubahan capture atau class review. |
| `./vendor/bin/pint --test` dengan `pint-paths.txt`; tanpa jalur | Mandat **0** (`pint-final.log`); global **1** (`pint-global.log`), satu pelanggaran EOF `app/Casts/KitchenStationCast.php` saat rerun. |
| `git diff --check` dengan `mandate-paths.txt`; tanpa jalur | Mandat **0**; global **2**, empat blank line EOF dari laporan Wave 10B, 10C, 11B, 12 yang sudah ada saat pembukaan. |
| `node "$s/browser-final.cjs"`; `node "$s/browser-review.cjs"` | **0/0**. Dashboard: keyboard, retry, 44,22×44 CSS px, empat workspace. BI: status dan unduh aktual 5.095 byte, 30/30 tanggal/nominal, kolom basis terbaca. Finance: keyboard, simpan, muat ulang, tanpa overflow di 390 px, reduced motion, nol temuan axe-core 4.14.1 pada daftar dalam dua tema; bukan sertifikasi WCAG. |
| `npm run build -- --outDir /tmp/opencode/apeiron-continuation-restart/public/build --emptyOutDir` | Build tersedia (`build.log`); ECharts 594,50 kB (gzip 199,54 kB), asal impor statis/dinamis `erpChart.js` masih tercampur. |
| Retry terkunci pada fixture (`race-hold*`, `race-review*`) | **0/0**, dua proses terpisah untuk masing-masing aksi; setelah lock order dilepas kedua pemanggil selesai dan SQL menghitung tepat satu audit hold dan satu audit review per identitas aksi. Ini membuktikan dua pemanggilan identik, bukan semua pola kontensi. |

Tes regresi utama: `BusinessEvidenceMigrationRollbackTest` (tujuh guard dan DDL), `LegacyReturnBusinessDateTest::test_legacy_return_day_does_not_follow_database_session_timezone` dan `::test_indexable_date_range_preserves_snapshot_precedence_and_legacy_eligibility`, `RevenueAndVolumeAnalyticsTest::test_tender_chart_and_drawer_share_the_same_wib_day_across_database_session_zones`, `SalesReturnAndCreditNoteIntegrationTest::test_http_holds_an_ambiguous_return_and_audits_once_without_creating_documents`, `::test_finance_reviews_a_legacy_hold_without_receiving_goods_or_authorizing_a_refund` dan `::test_unproven_conversion_to_store_credit_preserves_the_credit_note_balance`, `CashBankTransferAndSettlementTest::test_settlement_retry_returns_existing_posting_and_refuses_conflicting_evidence`, kedua tes `PaymentSettlementEvidenceTest`, `ManualJournalAndReversalTest::test_a_closed_original_period_does_not_post_a_reversal_in_the_next_period`, `Wave7SalesAnalyticsTest` dan `Wave7ExportAndDashboardTest` untuk marker/coverage/cache, dan `LargestRemainderAllocationTest::test_decimal_string_line_nets_are_normalised_to_minor_units`.

### Performa

Pasangan baseline → run terakhir sebelum restart (fixture yang sama, 5.760 order; waktu median dalam ms, rentang min–maks dalam kurung, byte respons tanpa kompresi). Status `cold` berarti cache aplikasi dibersihkan; `browser` diukur hingga Canvas/DOM siap sesuai jalur. Hanya satu observasi untuk SSR dan hydration.

| Jalur | n | SQL | Server ms | Browser ms | Byte |
|---|---:|---:|---|---|---:|
| Dashboard cold | 5 | 45 → 45 | 254,64 (230,23–347,26) → 246,33 (226,23–261,19) | 817 (669–1.013) → 738 (623–855) | 544.819 → 545.017 |
| Dashboard warm | 5 | 18 → 18 | 106,27 (95,47–124,66) → 109,47 (96,88–120,64) | 546 (517–744) → 658 (555–760) | 544.819 → 545.017 |
| BI SSR | 1 | 10 → 10 | 116,95 → 87,07 | 308 → 266 | 115.862 → 115.862 |
| BI hydration | 1 | 25 → 25 | 207,77 → 200,11 | 817 → 703 | 37.505 → 43.895 |
| BI ganti cabang | 10 | 23 → 23 | 94,78 (91,29–102,06) → 82,16 (76,24–134,12) | 158,5 (143–190) → 145 (129–204) | 37.286 → 43.676 |

Satu run antara menunjukkan Dashboard cold 860 ms dan warm 764 ms. `EXPLAIN` MariaDB sintetis: filter dengan indeks cabang memberi estimasi 193 baris pada predikat rentang, sedangkan konsolidasi masih `ALL` (5.712 baris estimasi). Predikat dan proyeksi diuji setara pada enam kasus bukti. Rerun setelah restart di `perf-restart.json` (`node "$s/bench.cjs"`, exit 0) memakai setup cache/sesi berbeda: cold 45 query/212,15 ms server/747 ms browser/552.209 byte, warm 14/83,94/621/552.209, ganti cabang 22/76,54/156/43.674. Jangan gunakan run lintas setup, atau angka 569→616 ms dari audit terdahulu, untuk mengatribusikan efek perubahan tertentu.

### Git akhir dan sisa pekerjaan

HEAD tetap `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`, `main...origin/main [ahead 26]`, index kosong. Snapshot akhir: 274 entri (215 tracked, 59 untracked) versus pembukaan 244; delta jumlah mencakup perubahan sejajar. Bukti lokal menyimpan `status-final.txt`, `mandate-paths.txt` (53 jalur), `unstaged-final.diff`, dan `untracked-references.tsv`. Tidak ada reset, stash, clean, staging, commit, push, deploy atau kontak dengan provider/bank.

Urutan lanjut: (1) periksa dan perbaiki skema terpasang yang telah mencatat 2027-04-07; (2) selesaikan gate CoreTax/PHPStan/Pint/diff bersama pemilik perubahan; (3) putuskan custody, refund, alokasi dan posting historis sebelum membuat alur resolusi; (4) sambungkan payout hanya setelah bukti per sumber dan kebijakan disetujui; (5) perluas matriks izin/AT/perangkat dan jalankan profil produksi yang representatif.

## Kelanjutan: Step 3 P1 dan tiga gate teknis

- Baseline aktual: `main...origin/main [ahead 26]`, HEAD `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`, 274 entri, staging kosong. Snapshot dan log tahap ini: `~/.local/state/apeiron-p1.el6AFU/`. Fixture menggunakan socket privat yang sama, MariaDB 13.1.2; schema tambahan `chart_p1_legacy` dan `chart_p1_fresh` hanya pada instance itu. Data operasional tidak dipakai.
- Skill dimuat: `apeiron-systems-auditor`, `laravel-best-practices`, `systematic-debugging`, `brainstorming`, `incremental-implementation`, `test-driven-development`, `testing-best-practices`, `engineering-tools-usage-policy`. Tiga skill yang diminta tersedia; tool Boost `search-docs`/`database-schema` tidak tersedia, gunakan kode framework terpasang dan katalog MariaDB privat.
- Urutan irisan: (1) uji guardrail RED, (2) pulihkan kontrak snapshot CoreTax dan uji Finance, (3) tipe ledger prep & siklus resep, (4) presisi ledger & pemuatan migrasi, (5) perbaikan maju trigger yang fingerprint-nya diketahui, (6) pemetaan akses route dengan pembanding akses lama, (7) gate global dan suite yang terdampak. Jangan melemahkan scope atau fixture agar pengujian lulus.
- RED: Finance asli 124/1.483, lima error `$taxId`; fokus lama 10/33, lima error. PHPStan aktual 25 diagnostik. Role lint: 27 middleware aktual, tiga pemanggilan `hasRole()` dalam dua file; siklus self/two-node/multi-hop serta update diterima oleh kode lama. Baseline invariants tenant lulus dengan pengecualian nullability terbatas pada dua workflow sistem sebelum tenant tercipta (`email_outbox`, `provisioning_steps`); indeks/FK tetap diperiksa. Uji prep awal terbentur fixture saldo duplikat, kemudian setelah fixture dikoreksi gagal karena ledger menerima enum produk. Nilai backing kedua enum sama; schema hanya punya `product_lots`, bukan lot bahan.
- CoreTax fokus sesudah perbaikan: 11 tes/85 assertion exit 0. Manufacturing: 20/96 exit 0. Reproduksi skema lama: migrasi dengan basename asli benar-benar tercatat; `pos:verify-database` mendeteksi dua `TRIGGER_DEFINITION_MISMATCH`, pada `orders` dan `order_items`. Hash sebelum dan versi fresh ada di TSV dalam direktori bukti.

### Putusan dan implementasi Step 3

| Irisan | Implementasi dan batas |
|---|---|
| CoreTax/e-Faktur | Kelima error berasal dari fungsi pembentuk dokumen yang membaca `$taxId` tanpa assignment. Setelah menormalkan input, kode lama juga memanggil getter pada array dan mengabaikan baris model langsung. `InvoiceReaderInterface`, `InvoiceSnapshotDto`, `CustomerInvoice`, `InvoiceExportReader`, dan `CoreTaxDjpGateway` kini berbagi kontrak snapshot, serial tersimpan, dan baris pajak. NPWP mengambil identitas yang sudah ada; input hilang/tidak valid mengikuti marker konsumen akhir yang sudah ada. Perilaku tarif/serial yang sudah ada dipertahankan. Batch dengan lebih dari satu faktur tanpa NSFP tercatat masih membutuhkan kebijakan penomoran lintas proses/otoritas; tes ini bukan sertifikasi pengiriman DJP. |
| Finance batch fixture | Pada skema aktual `cash_bank_accounts` tidak mempunyai `company_id`; percobaan memberi kolom itu menghasilkan SQLSTATE `42S22`, sehingga dikoreksi tanpa menambah kolom/aturan produksi. `BankStatementDuplicateImportTest` sekarang memakai perusahaan dan cabang sah pada tiap tenant dan menegaskan hubungan cabang–perusahaan. Kegagalan itu berbeda dari lima error CoreTax dan dari FK `fk_cba_store` pada checkpoint sebelumnya. |
| GAP-008 | `routes/*.php` memakai `ability:`. Registry memetakan akses masuk, evaluator mempertahankan role efektif cabang serta fallback custom/dashboard, dan Livewire memakai kelas middleware persisten. Pembanding `route:list --json`: **180 route** mempunyai set role dan middleware lain yang sama; Owner, Admin terdelegasi, Manager, Kasir dan role lain tetap berasal dari aturan sebelumnya. `RoleStringLintTest` dan `NavigationRouteParityTest` aktif; pemanggilan `hasRole` yang tidak tersedia pada `User` dihapus dari Pricing dan payroll. |
| GAP-009 | `AppServiceProvider` memuat direktori migrasi modul. Migrasi Inventory melebarkan `stock_movements.quantity` ke `DECIMAL(18,6)` dan snapshot `balance_before/after` ke `DECIMAL(20,6)` agar 14 digit integer lama tetap muat. Ledger menyimpan string BCMath; `StockMovement` dan saldo otoritatif `StockBalance` membaca enam desimal. Format eksak Sales/AR diperbarui hanya pada saldo yang berubah skala. Mirror legacy `products.stock` tetap integer. Rollback menolak data pecahan; fixture `1.234567` tetap utuh setelah percobaan rollback. |
| GAP-010 | `TenantSchemaInvariantTest` menegaskan non-null tenant, leading index, serta FK komposit dengan tenant terdepan. `email_outbox`/`provisioning_steps` boleh belum punya tenant pada workflow global awal; indeks/FK tetap diaudit. Injeksi tabel uji membuktikan all three violations tertangkap; tabel uji dibuang pada fixture privat. |
| GAP-011 | `ManufacturingOrderService` mengirim enum **ingredient** `AdjustmentIn`; ledger menerima backing `adjustment_in` dan balances pecahan terbukti pada `ManufacturingPrepProductionTest`. FEFO lot produk teruji terpisah (1/13). Lot bahan tidak tersedia pada schema; kebijakan expiry/custody output prep belum dapat diverifikasi sebagai lot bahan. |
| GAP-012 | DFS tiga status pada `IngredientRecipeService`; `IngredientRecipe::save()` memeriksa edge baru/berubah dalam transaksi, dengan lock per tenant dan snapshot baca terkunci. Writer dataset memakai guard yang sama. `MultiLevelBomCycleTest` menolak self-loop, dua node, multi-hop dan update siklik; diamond dan shared descendant diterima. Query SQL mentah eksternal tidak ikut kontrak aplikasi ini. |

### Klasifikasi PHPStan

| Berkas baseline | Awal | Akar / koreksi |
|---|---:|---|
| `CoreTaxDjpGateway.php` | 3 | `$taxId` tanpa sumber dan kontrak line bertentangan; snapshot bersama. |
| `CatalogPriceResolverService.php` | 4 | Tiga persentase float ke DTO desimal string dan tuple harga salah anotasi. |
| `DiscountApprovalService.php`, `GiftCardService.php`, `PromotionCombinationEngine.php` | 4 | Scope/store sudah divalidasi; cabang nullable/ID cadangan tak terjangkau. |
| `MarginSimulationService.php`, `UnifiedPricingCalculationPipelineService.php` | 3 | Operasi string desimal bercampur float; perhitungan dinormalisasi di batas dan keluaran legacy dipertahankan. |
| `CheckoutOrderHandler.php`, `OrderLinePreparationService.php` | 4 | Tenant resolver fail-closed bertipe int dan batas nominal Snap/harga desimal dilanggar. |
| `AccountsReceivableService.php`, `SalesOrderService.php` | 5 | Cast tanggal/enum model tidak tercermin di tipe PHPDoc; store order di DB non-null. |
| `InvoiceExportReader.php` | 2 | Null check kolom invoice line yang non-null; dipakai ulang melalui serializer Sales. |

Lima diagnostik berasal langsung dari irisan CoreTax/Sales export; 20 lainnya adalah perubahan kontrak desimal/tipe/scoping pada working tree pembukaan. Tidak ada penambahan suppression atau kenaikan ratchet.

### Bukti trigger dan dampak migrasi

- `chart_p1_legacy`: basename migrasi April asli dari HEAD dipasang dengan driver `mariadb`. Dua body lama berbeda. Test nyata gagal SQLSTATE `45000` saat edit line pending. Setelah `2027_05_04_000002_repair_mariadb_order_update_guards.php`: edit pending dan pending→void diterima; modifikasi line paid ditolak. Fingerprint dan urutan enam guard update sama dengan fresh, termasuk empat guard khusus bukti. Migrasi mengubah hanya hash legacy yang telah dikenal dan menolak definisi tak terduga.
- `chart_p1_legacy_data`: 5.760 order dan line fixture dipertahankan, SHA-256 sebelum/sesudah `2e9394da6fdcab3bbc750c989f7a02aed57136d13dea95c932ee4f70fed6f82b`. Verifier skema lulus; verifier penuh pada dataset benchmark tidak hijau karena fixture ini tidak merekam pembayaran lengkap, dua order sintetis tidak memenuhi total, dan satu mutasi untuk menguji rollback sengaja tidak punya saldo pendamping. Pada fixture skema bersih, 13 cek lulus.
- Driver `mariadb` juga mereproduksi **tujuh** kegagalan Finance yang terpisah dari CoreTax. Migrasi `2027_01_06_000011` hanya menjalankan guard jurnal untuk driver `mysql`. Migrasi baru `2027_05_04_000003_finance_restore_mariadb_journal_guards.php` memasang lima guard kanonis yang hilang; body diambil dari migrasi Finance yang sudah berlaku dengan driver `mysql` dan dicocokkan terhadap fingerprint aktualnya. Verifier sekarang juga memeriksa lima guard jurnal.
- Migrasi guard tidak melepas proteksi pada `down()`: rollback kode/PHP tidak boleh memulihkan drift. DDL memerlukan jendela pemeliharaan dan preflight hash pada skema tujuan; uji dilakukan pada MariaDB 13.1.2 melalui driver Laravel `mysql` dan `mariadb`. Oracle MySQL dan versi MariaDB lain belum diuji.

### Gate akhir Step 3

Runtime PHP 8.5.13, Laravel 13.40.0 dan PHPUnit 12.5.35. `P` di bawah adalah `sh "$o/run" ./vendor/bin/phpunit -c "$o/phpunit.xml" --do-not-cache-result` dengan `o=$HOME/.local/state/apeiron-continuation-2026-12-13`. Bukti di `~/.local/state/apeiron-p1.el6AFU/`: command lengkap per grup (`*.command`), output mentah (`*.log`) dan exit (`*.exit`). `baseline-phpstan.log` menyimpan 25 diagnostik sampai tingkat baris; `phpstan-closure.log` tidak berisi diagnostik.

| Perintah / file bukti | Exit | Output utama |
|---|---:|---|
| `P tests/Feature/Finance/CoreTaxInvoiceGeneratorTest.php tests/Feature/Finance/EFakturExportValidationTest.php` (`verified-focused`) | 0 | `OK (11 tests, 85 assertions)` |
| `P tests/Feature/Finance` (`verified-finance`, driver `mysql`) | 0 | `OK (125 tests, 1537 assertions)` |
| `FIXTURE_DRIVER=mariadb P tests/Feature/Finance tests/Feature/Domain2/VerifyDatabaseTriggerTopologyTest.php tests/Feature/Domain2/OrderUpdateGuardUpgradeTest.php` (`journal-tests`) | 0 | `OK (133 tests, 1564 assertions)` |
| `P tests/Arch` (`closing-arch`) | 0 | `OK (56 tests, 1076 assertions)` |
| `P --testsuite=Arch,Unit` (`verified-arch-unit`) | 0 | `OK (303 tests, 4533 assertions)` |
| `P tests/Feature/Tenancy` (`end-tenancy`) | 0 | `OK (56 tests, 170 assertions)` |
| `P tests/Feature/Manufacturing` (`verified-manufacturing`) | 0 | `OK (20 tests, 96 assertions)` |
| `P tests/Feature/Inventory` (`end-inventory`) | 0 | `OK (99 tests, 488 assertions)` |
| `P tests/Feature/Sales` (`closing-sales`) | 0 | `OK (66 tests, 433 assertions)` |
| `P tests/Feature/Pricing` (`end-pricing`) | 0 | `OK (40 tests, 394 assertions)` |
| `P` Dashboard RBAC + Workforce (`verified-guard-auth`) | 0 | `OK (26 tests, 145 assertions)`; assertion refund payroll memakai BCMath untuk DTO desimal. |
| `FIXTURE_DRIVER=mariadb` fresh dengan ketiga migrasi, verifier, dan suite pilihan skema/ledger (`closure-fresh*`) | 0 / 0 / 0 | Verifier 13 cek; `OK (24 tests, 107 assertions)`. |
| `pos:verify-database` sebelum repair POS, sebelum repair jurnal | 1 / 1 | 2 body mismatch dan 5 trigger jurnal hilang pada tahap yang terpisah. |
| `pos:verify-database` sesudah upgrade/rollback/reapply guard, fixture bersih | 0 | 13 cek lulus; proteksi tidak dilepas oleh `down()`. |
| `./vendor/bin/phpstan analyse --no-progress --error-format=raw --memory-limit=1G` | 0 | **25 → 0** diagnostik. |
| Pint mandat dan `git diff --check` mandat | 0 / 0 | Delta Step 3 bersih. |
| Pint global dan `git diff --check` global | 1 / 2 | Baseline: EOF `app/Casts/KitchenStationCast.php` dan empat laporan Wave; file di luar mandat dipertahankan. |

File utama per irisan: GAP-008 `bootstrap/app.php`, `app/Platform/Authorization/{AbilityRegistry,RouteAbilityEvaluator}.php`, pengganti `app/Http/Middleware/RouteAbilityMiddleware.php`, 13 file `routes/`, dan `tests/Arch/{RoleStringLintTest,NavigationRouteParityTest}.php`; GAP-009 `app/Providers/AppServiceProvider.php`, Inventory `StockMovement`, `StockBalance`, `InventoryLedgerService`, migrasi `2027_05_04_000001_*`, tes ledger dan dua tes Sales; GAP-010 `tests/Feature/Tenancy/TenantSchemaInvariantTest.php`; GAP-011 `ManufacturingOrderService` dan `ManufacturingPrepProductionTest`; GAP-012 `IngredientRecipe`, `IngredientRecipeService`, writer dataset, dan `MultiLevelBomCycleTest`. Finance/trigger juga mencakup `BankStatementDuplicateImportTest`, migrasi `2027_05_04_000002_*` dan `2027_05_04_000003_*`, snapshot SQL kanonis, verifier, dan tes topologi/perilaku. Daftar 67 jalur persis ada di `mandate-paths.txt`; `scope-detail.tsv` menandai yang sudah dikembangkan sebelum sesi agar review dilakukan per hunk.

Git akhir: `main...origin/main [ahead 26]`, HEAD `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`, staging kosong; **274 → 316** entri (215 → 239 tracked; 59 → 77 untracked); perubahan tidak di-stage/commit/deploy. Step 4 dapat direncanakan, tetapi acceptance FEFO bahan untuk GAP-011 belum tertutup. Rekomendasi: sepakati kontrak lot bahan prep (sumber tanggal kedaluwarsa, lokasi, dan cara alokasi) sebelum menerapkannya; guard konfigurasi DB dan kebijakan NSFP produksi diverifikasi terpisah.

## Pemeriksaan sebelum integrasi ke `main` — 2026-12-13

- Snapshot yang dapat dipulihkan: `~/.local/state/apeiron-prepush.p0xhhg/` (patch staged/unstaged, arsip file untracked, SHA-256, manifest, perintah, dan log). Titik awal: 316 entri, index kosong, `149094c1fa94e6e4a8b2a40c75e46ad90c46c045`; fetch GitHub menunjukkan `origin/main` di `05bf9be321759d777c684441b922069fa16d5945`, lokal unggul 26 dan tidak tertinggal.
- Perbaikan pra-commit: format EOF pada cast Kitchen Station dan empat laporan Wave. Empat kelas tes di `tests/Feature/Navigation/` kini memeriksa `ability:`, fallback role, batas markup sidebar, dan pemisahan cabang kerja dari cakupan laporan. Halaman review bukti retur tetap ditautkan dari Finance untuk reviewer berizin. Authorization produksi tidak berubah dalam perbaikan ini.
- Regresi Feature/Chaos mengungkap dua kolom diskon line yang menyimpan satuan minor langsung ke kolom `DECIMAL`, sehingga diskon item Rp1.000 tersimpan sebagai Rp100.000. Checkout kini melakukan aritmetika dengan `Money` dan menyimpan keluaran desimal; nominal header/line dan retry diuji. `03_order_totals.sql` sebelumnya mengabaikan `rounding_adjustment`; regresi baru membedakan pembulatan tersimpan yang sah dari selisih tak terjelaskan. Purchasing mempertahankan skala empat pada kontrak reorder yang disimpan, sementara saldo Inventory tetap enam. Tes lama diselaraskan dengan data dan kontrak saat ini: split nominal tanpa lineage ditolak, split per item mempertahankan nilai, tipe harga desimal dan referensi audit Sales diperiksa eksak, fixture Tenancy menegaskan kedua tenant, dan dashboard memeriksa saldo nyata serta struktur render.
- Gate lokal sebelum pembaruan lockfile: Navigation 91 tes/1.758 assertion; Arch/Unit/Integrity 697/8.574; Feature tanpa Chaos 1.741/19.929 (1 notice); Chaos 16/108; verifier pembulatan dan trigger 18/99. `phpstan analyse`, `pint --test`, `git diff --check`, `composer validate`, `composer check-platform-reqs`, `actionlint` dan build frontend lulus. Bundle `app.js` 74.254 byte (plafon CI 135.000). Browser Chromium memverifikasi dashboard, ekspor BI 30/30, dan review retur yang tetap ditahan, termasuk keyboard dan axe pada daftar kasus.
- MariaDB 10.11.20 (image CI) diuji tanpa jaringan, selain MariaDB 13.1.2: driver Laravel `mysql` dan `mariadb` masing-masing lulus fresh install, verifier 13 cek, serta Finance/topologi 133 tes/1.564 assertion. Rollback dan reapply tiga migrasi terakhir di driver `mariadb` lulus; verifier kembali lulus 13 cek. Bukti upgrade database berisi data legacy dan fingerprint transaksi tetap pada bagian Step 3 di atas.
- Gate publikasi awal: `composer audit --locked --no-dev` exit 1 (44 advisory pada 8 paket, 2 high) dan `npm audit --omit=dev --audit-level=high` exit 1 (`ws`, high). Keduanya juga gagal terhadap lockfile `origin/main`. Pengguna menyetujui pembaruan 11 paket Composer dan `ws` ke 8.23.2; perubahan terbatas pada entri yang disetujui di dua lockfile. Workflow `CI` tidak memiliki langkah deployment. Anotasi run terakhir dari `origin/main` membuktikan kegagalan setup untuk Security, Lint dan Tests karena dua SHA action tidak dapat ditemukan; E2E dilewati. Enam referensi diperbaiki ke SHA rilis resmi yang dimaksud (`setup-node` v4.2.0 dan `composer-install` 3.1.0), dengan job dan pemeriksaan yang sama.
- Salinan bersih setelah pembaruan lockfile: `composer install`, validasi/platform Composer, kedua audit dependency produksi, `npm ci`, build, batas bundle, Pint, dan PHPStan exit 0. Laravel terpasang 13.46.0; `ws` terpasang 8.23.2. Migrasi fresh, verifier (13 cek), dan seeder sintetis exit 0. Arch/Unit/Integrity 697/8.574, Chaos 16/108, dan Feature 1.742/19.933 (1 notice) lulus. Chromium mengulang dua alur: Dashboard/BI (CSV 30/30) dan review Finance (keyboard, hold, serta axe light/dark). Bukti mentah tersimpan sebagai `lock-*.{command,log,exit}` di direktori snapshot.
- Playwright dengan cache database mereproduksi HTTP 500 dari panjang kunci lebih dari 255 karakter. Kunci dashboard eksekutif dan hitungan transaksi sekarang menyimpan hash cakupan, dengan tenant tetap sebagai prefiks. Regresi memeriksa TTL, invalidasi, dan pagination dengan cakupan 100 cabang pada cache database. Reporting lulus 210 tes/1.244 assertion; Pint dan PHPStan ulang exit 0. Locator pergantian cabang sekarang menunjuk landmark `banner`; setup dan tiga skenario Playwright autentikasi/navigasi lulus pada namespace loopback privat.
- Dua file lokal simulasi dipisahkan dari kandidat publik: skrip generator dan laporan discovery berisi identifier akun non-fixture dan bergantung pada introspeksi skema operasional. Salinannya tetap ada dalam snapshot privat. Artefak build, data fixture, `.env`, dan output pengujian disimpan di luar commit.
- `pos:dataset:populate-enterprise` berhenti sebelum penulisan pada fixture CI: dua tenant demo seeder tidak memenuhi selector slug/ID legacy. Ini membatasi bukti end-to-end writer dataset; guard BOM dan ledger teruji melalui Manufacturing. PHPUnit lokal menggunakan PHP 8.5 dan Node lokal v26 untuk build; cakupan PCOV dan matriks penuh Playwright CI belum diverifikasi.
- GAP-011 tetap **PARTIAL** untuk FEFO lot bahan. Settlement payout produksi tetap **BLOCKED** sampai bukti provider/bank/GL tersedia. Review Finance tidak melepas hold atau menjalankan refund. Keputusan NSFP, pajak/promo/ongkir, custody, GL beda periode dan Store Credit tetap terbuka.

### Tindak lanjut GitHub Actions

- [Run 49094102396](https://github.com/IlhamSpryd/point-of-Sales/actions/runs/49094102396): Security dan Lint lulus. Core Quality Gate berhenti pada fixture HMAC yang memberi 401 saat `.env.example` disalin menjadi `.env`; E2E berhenti pada SHA `upload-artifact` yang salah.
- Dengan `.env.example` pada salinan privat, tes HMAC mereproduksi 401 sebelum perubahan. Fixture sekarang memuat `config/services.php` dengan nilai uji pada adapter environment yang diprioritaskan Laravel dan memulihkan nilai awal sesudahnya. Perilaku provisioning produksi tidak diubah. Kelas kontrak lulus 10 tes/40 assertion; Arch/Unit/Integrity lulus 697/8.574.
- Pin `actions/upload-artifact` dikoreksi ke commit rilis v4.6.2 yang diverifikasi. Upload laporan, retensi, job, dan gate tetap berlaku. `actionlint` dan Pint terfokus exit 0.

### Verifikasi lanjutan lokal setelah `761200d7`

- [Run 49094817613](https://github.com/IlhamSpryd/point-of-Sales/actions/runs/49094817613): Security dan Lint lulus; Core Quality Gate lulus. Suite paralel berhenti pada serialisasi properti readonly job dan pada guard nama database worker benchmark. Hasil: 2.440 tes, 28.495 assertion, satu error, dua failure, satu notice.
- Round-trip `TenantAwareJob` direproduksi pada PHP 8.3.37 di container tanpa jaringan (exit 255 sebelum perbaikan, 0 sesudah). Scope readonly diinisialisasi pada kelas yang mendeklarasikannya; restore properti lain tetap melalui serializer Laravel. Gabungan tes antrean lulus 32/146 dan Arch/Unit/Integrity 698/8.581. Benchmark 100.000 baris pada `yovel_pos_test_test_2` fixture privat lulus 1/8 dengan batas 64 MiB, setelah guard memastikan environment testing dan nama DB persis sama dengan koneksi parent.
- State awal proxy chart memperbaiki `chartError is not defined`; build lulus dan bundle `app.js` 74.369 byte. Replay Playwright terfokus untuk crawler aksesibilitas lulus 2 tes. Journey 02 masih mendapat `419` sebelum assertion validasi cart. Draft Journey 05 menjaga dialog tetap terbuka saat penutupan ditolak, tetapi teardown Livewire masih menghasilkan error JavaScript; tes Shift PHPUnit lulus 23/119 dan Playwright Journey 05 tetap gagal.
- Hasil final E2E GitHub pada `761200d7`: 76 lulus dan 6 gagal. Crawler aksesibilitas (`chartError`) dan Journey 05 (pesan `UnknownTimeout` tidak tampil) masing-masing gagal di tiga profil. `419` Journey 02 hanya terlihat pada fixture browser lokal; Journey 02 tidak tercatat sebagai kegagalan pada run GitHub.
- Perbaikan lanjutan ini disimpan lokal. Tidak ada push tambahan selama gate browser belum lulus. Bukti: `followup-tests-rest.log`, `php83-{old,new}.*`, `oom-parallel-{red,green}.*`, `ci-second-*`, `chart-retry-focused.*`, dan `shift-browser-diagnostic.*` dalam direktori privat pre-push.

### Perbaikan Journey 05 setelah run 49094817613 — 2026-12-13

- Instrumentasi timing pada salinan privat menunjukkan `pageerror` `Cannot read properties of undefined (reading 'stop')` muncul sekitar 0,5 detik setelah klik konfirmasi pada penutupan yang berhasil, bukan saat modal dibuka atau saat alert tampil. Instrumentasi sementara pada vendor salinan privat menunjuk `span` `x-text` "Counted Physical Cash" yang dilepas Alpine ketika Livewire memorph DOM; tidak ada perubahan vendor yang masuk repo atau commit.
- Kandidat yang diuji dan ditolak: `:teleport="false"` mengubah struktur DOM dan memicu strict-mode pada locator; `wire:ignore` pada span tidak menjangkau klon teleport; `wire:key` pada kartu rekonsiliasi tetap gagal. Probe yang menghapus `x-text` menghilangkan error; probe `wire:model.live` hanya gagal karena locator tes lama tidak lagi cocok.
- Perbaikan final: teks counted cash dan discrepancy dirender Blade lalu disinkronkan oleh `syncCashDisplays()` melalui `x-on:input`, sehingga tidak ada direktif efek Alpine di dalam modal; input tetap `wire:model="closing_balance"`. Dialog tetap terbuka saat `DomainException` (alert `role="alert"` di dalam form) dan hanya ditutup oleh event `shift-closed` saat sukses.
- Bukti: Playwright dengan fixture `chart_prepush_e2e_online` pada Chromium loopback privat, `4 passed (53.8s)` untuk setup dan tiga profil (`Desktop 14-inch Light`, `Desktop 14-inch Dark`, `Tablet POS (iPad)`), exit 0 tanpa pageerror/console error; PHPUnit fokus Shift `OK (23 tests, 119 assertions)`; Pint `app/Livewire/ShiftManager.php` dan PHPStan seluruh proyek exit 0; view target terkompilasi (65.966 byte).
- `php artisan view:cache` global tetap gagal karena `packages/devdojo-components/resources/components/sidebar/container.blade.php` mereferensikan `x-ui.sidebar.trigger` yang tidak ada; kegagalan ini sudah ada sebelum perubahan ini (paket tidak disentuh) dan tidak terkait halaman shift.
