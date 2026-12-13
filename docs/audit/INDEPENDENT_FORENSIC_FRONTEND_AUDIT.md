# LAPORAN AUDIT FORENSIK FRONTEND — APEIRON POS

> Dokumen ini disusun dalam Bahasa Indonesia teknis. Seluruh temuan berstatus **READ-ONLY**; tidak ada satu pun file proyek yang diubah selama audit.

---

## SECTION 1 — AUDIT EXECUTION SUMMARY

### 1.1 Identitas Repositori

| Item                               | Nilai                                                                                 |
| ---------------------------------- | ------------------------------------------------------------------------------------- |
| Workspace root                     | `/home/ilhamspryd/Projects/apeironSystem`                                             |
| Aplikasi sebenarnya (root Laravel) | `/home/ilhamspryd/Projects/apeironSystem/point-of-Sales`                              |
| Branch                             | `main` (dikonfirmasi via `git branch --show-current`)                                 |
| Framework                          | Laravel `^13.17`, Livewire `^4.4`, Alpine.js `^3.4`, Tailwind CSS `^4.0`, Vite `^8.0` |
| Charting                           | Apache ECharts `^6.1` (lazy) + SVG kit kustom (`dashboardCharts.js`)                  |
| Motion                             | GSAP `^3.15` (lazy)                                                                   |
| Real-time                          | Laravel Reverb `^1.14` / laravel-echo `^2.6` / pusher-js `^8.6`                       |
| Printer                            | qz-tray (self-hosted `public/vendor/qz-tray.js`) + escpos-php                         |
| Tipe sistem                        | Multi-tenant SaaS POS & ERP (tenant/company/store/warehouse/device)                   |

> **Catatan penting:** Direktori `apeironSystem` root _bukan_ aplikasi Laravel. Seluruh source frontend yang diaudit berada pada `point-of-Sales/`. Working tree status, jumlah file, dan command di bawah dijalankan di direktori tersebut.

### 1.2 Status Working Tree

Status git (`git status --porcelain`, `git branch`, `git rev-parse HEAD`) dijalankan pada awal sesi untuk direktori `point-of-Sales`.

- **Branch:** `main`
- **HEAD:** `c9f9fa22`
- **Working tree TIDAK bersih saat audit dimulai:** terdapat **10 file termodifikasi yang sudah ada sebelumnya** (pre-existing, bukan dari audit) dan file baru dari audit ini.
    - `app/Enums/KitchenStation.php`
    - `app/Livewire/Kds/Board.php`
    - `app/Modules/Catalog/Models/Category.php`
    - `app/Modules/Catalog/Models/Product.php`
    - `app/Modules/Sales/Services/Printing/KitchenPrinterService.php`
    - `app/Support/bcmath_polyfill.php`
    - `docs/audit/APEIRON_WAVE10B_CLOSURE_REPORT.md`
    - `docs/audit/APEIRON_WAVE10C_CLOSURE_REPORT.md`
    - `resources/views/livewire/pos/partials/product-grid.blade.php`
    - `tests/Unit/Reports/MetricRegistryTest.php`

> **Implikasi:** `app/Livewire/Kds/Board.php` dan `resources/views/livewire/pos/partials/product-grid.blade.php` yang dianalisis adalah **versi working tree** (bukan HEAD murni). Nomor baris dirujuk dari versi yang terbaca. Bila Anda menginginkan audit terhadap HEAD murni, perlu dijalankan ulang pada snapshot bersih.

Komitmen integritas:

- Audit dilakukan terhadap **working tree aktual** (bukan asumsi HEAD bersih).
- **Tidak ada** perubahan branch, commit, edit file, migrasi, `composer install`, `npm install`, atau formatter yang dijalankan.
- Satu-satunya file yang dibuat adalah **dokumen laporan ini** (`docs/audit/INDEPENDENT_FORENSIC_FRONTEND_AUDIT.md`), yang tidak memengaruhi runtime aplikasi.
- Runtime browser **tidak dijalankan** selama audit (lihat 1.6). Tidak ada klaim visual/interaksi yang diuji langsung.

### 1.3 Metodologi

Audit dilakukan berlapis sesuai direktif: Reconnaissance → Critical Path → Deep Domain → Regression → Evidence Validation. Setiap temuan diklasifikasikan memakai empat status verifikasi:

- **VERIFIED** — terbukti dari kode _dan_ jalur eksekusi ditelusuri sampai akar; kondisi pemicu jelas.
- **CODE-CONFIRMED** — kelemahan terbukti dari implementasi, tetapi belum direproduksi pada runtime.
- **SUSPECTED** — indikasi kuat, sebagian kondisi belum terverifikasi.
- **UNVERIFIED / NOT APPLICABLE** — tidak dapat diperiksa dengan akses tersedia / tidak relevan.

Confidence: **HIGH / MEDIUM / LOW**.

### 1.4 Skill Discovery Result

Sistem skill ditemukan pada `point-of-Sales/.agents/skills/` dikelola oleh `APEIRON_AI_SKILLS_INDEX.md` (root). Hasil:

| Skill                                                                                                         | Ditemukan  | Dibaca                  | Digunakan                                                                                         |
| ------------------------------------------------------------------------------------------------------------- | ---------- | ----------------------- | ------------------------------------------------------------------------------------------------- |
| `frontend-ui-engineering`                                                                                     | ✅         | ✅ (penuh, 341 baris)   | ✅ sebagai checklist quality-gate (a11y, anti-AI aesthetic, responsive, states)                   |
| `livewire-development`                                                                                        | ✅         | ✅ (penuh)              | ✅ (default SFC v4, `wire:key`, `wire:model.lazy`, `node_modules/.bin/livewire` note)             |
| `apeiron-tall-frontend-standards`                                                                             | ✅         | ✅ (penuh)              | ✅ sebagai **rubrik kepatuhan** (WCAG AAA, token law, wire:key, indexeddb partitioning, teardown) |
| `tailwindcss-development`                                                                                     | ✅ (index) | ❌ (tidak dibaca penuh) | Sebagian (tokens dibaca langsung dari `tokens.css`)                                               |
| `security-and-hardening`, `code-review-and-quality`, `systematic-debugging`, `verification-before-completion` | ✅ (index) | ❌                      | Tidak dipakai sebagai file (prinsipnya diterapkan manual)                                         |

Skill tambahan di `/home/ilhamspryd/.codegpt/skills/` (`browser-automation`, `game-development`) ditemukan tetapi **tidak relevan** dengan audit ini dan tidak digunakan. `browser-automation` dimungkinkan, tetapi menurut 2.2 read-only, menjalankan server/Livewire dev = tidak mutatif; namun environment runtime (DB seeded, `.env` production settings) tidak terverifikasi aman, sehingga **tidak dijalankan** dan dicatat sebagai limitation.

### 1.5 Available Tooling yang Benar-Benar Ada

| Tool                                                   | Status                            | Catatan                                                                                                                          |
| ------------------------------------------------------ | --------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| PHPUnit `^12.5`                                        | ✅ terpasang (dev)                | Test suites `Arch/Unit/Feature` tersedia                                                                                         |
| Larastan `^3.13`                                       | ✅                                | Static analysis                                                                                                                  |
| Pint `^1.27`                                           | ✅                                | Style                                                                                                                            |
| Playwright `^1.65` + `@axe-core/playwright`            | ✅                                | E2E + a11y                                                                                                                       |
| `tests/e2e/journeys/06-offline-pos-resilience.spec.ts` | ✅                                | Journey offline POS (dibaca penuh)                                                                                               |
| `tests/e2e/accessibility.spec.ts` (656 baris)          | ✅                                | Suite a11y (dibaca penuh)                                                                                                        |
| Build artifacts (`public/build/`)                      | ⚠️ **tidak ditemukan** saat audit | Artifact CSS/JS hasil `vite build` tidak tersedia di working tree → verifikasi kelas token di CSS compiled tidak dapat dilakukan |

### 1.6 Audit Limitations (Eksplisit)

1. **Tidak ada browser runtime verification.** Seluruh temuan visual (responsive, clipping, kontras aktual, CLS runtime) berbasis static analysis kode, bukan pengujian langsung. Karena 2.2 melarang start dev server / interaksi yang memengaruhi state sistem dan environment belum dipastikan aman.
2. **`public/build/assets/*.css` tidak ada** di working tree saat audit → klaim "kelas Tailwind X tergenerate" hanya dapat ditelusuri secara statis ke definisi token `@theme`, bukan dikonfirmasi pada output compiled.
3. **Working tree HEAD hash** diambil pada sesi ini; laporan tidak boleh dianggap berlaku bila HEAD berubah.
4. Coverage tidak 100%. Lihat SECTION 3 untuk matriks cakupan.

---

## SECTION 2 — EXECUTIVE VERDICT

| #   | Aspek                    | Penilaian             | Alasan & Bukti Ringkas                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| --- | ------------------------ | --------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Arsitektur frontend      | **NEEDS IMPROVEMENT** | Design system primer (tokens.css) _sangat_ matang dan konsisten; namun arsitektur jangka hidup (lifecycle SPA) rapuh: router event listener global terdaftar tanpa teardown, lazy-proxy Alpine menduplikasi state, dan coverage test arsitektur parsial.                                                                                                                                                                                                                                                                                                  |
| 2   | Kematangan design system | **GOOD**              | `resources/css/tokens.css` (523 baris) mendefinisikan primitives → semantic → component, dark staircase bertingkat, status token AAA, z-index scale, radius scale, motion token. **Kelemahan**: ada double definition/duplikasi block pada `@theme inline` (baris 489–506 mengulang token yang sudah didefinisikan), sebagian "legacy alias" masih dipakai, dan e2e a11y hanya memindai tag WCAG `aa` (bukan klaim AAA).                                                                                                                                  |
| 3   | Konsistensi visual       | **NEEDS IMPROVEMENT** | Prioritas warna semantik sudah dipakai hampir di seluruh POS (mis. `product-grid.blade.php`), **tetapi** masih ditemukan `text-... / bg-... / border-...` token yang dilarang seperti `bg-[var(--chrome-surface)]` (layouts/app:138,141), `border-t-gray-700` (kds/ticket:131,145), `bg-primary/90` (banyak), `text-shell-foreground` (mis. notification-dropdown), dan hardcoded `#09090b` (app.css:710). Drift belum nol.                                                                                                                               |
| 4   | Keandalan interaksi      | **NEEDS IMPROVEMENT** | Komponen checkout & cart sudah sangat defensif (idempotency, `submitting` guard, offline fallback, `destroy()`). Namun ada race/berisiko: `startNav()` setInterval tanpa clear pada path non-navigated, checkout mengandalkan `this.$wire` di dalam komponen teleport, dan docstring/implementasi IDB name berbeda dari standard.                                                                                                                                                                                                                         |
| 5   | Ergonomi POS             | **ACCEPTABLE**        | Touch target sudah dijaga (banyak `min-h-[44px] min-w-[44px]`), keyboard shortcuts F2/F4/F5/F8/F9 + barcode scanner queue sudah ada, ruang katalog & cart proporsional. **Cacat**: semua shortcut F ada di level global tanpa guards (`@keydown.window`), sehingga bar yang menampilkan "F2 Search Products" di `keyboard-shortcuts.blade.php` **berbeda** dari tray aktual (F2 Search, F4 Pay, F5 Exact Cash, F8 Park, F9 Parked); juga ada shortcut F3/F6/F7 di doc tidak terimplementasi. Tidak ada reflow untuk tablet portrait 768px di POS 3-kolom. |
| 6   | Keandalan offline        | **NEEDS IMPROVEMENT** | Offline queue (IndexedDB) sudah tenant+user partition, idempoten server-side, logout guard sinkron, dan auto-sync on `online`. **Risiko**: (a) `enqueueOrder` menulis ke IDB lalu UI langsung menutup modal — tidak ada verifikasi apakah record benar-benar tersimpan (lihat F-04); (b) sinkronisasi batch tunggal berisi semua pending → partial failure membalikkan seluruh batch (F-05); (c) tidak ada guard "tenant mismatch" saat halaman dimuat ulang dengan user lain di device fisik sama (lihat F-15).                                          |
| 7   | Aksesibilitas            | **NEEDS IMPROVEMENT** | Sudah kuat: skip link, `aria-live` cart, role region/status, `x-trap.inert.noscroll` pada modal, focus restore pada command palette & confirm dialog. **Cacat**: (a) `x-ui.modal` melakukan `document.body.style.overflow = ''` pada setiap close — berpotensi membuka scroll saat modal lain masih terbuka (F-12); (b) beberapa tombol ikon tanpa accessible name pada partial POS (F-11 diperiksa); (c) e2e memakai `withTags(..., 'wcag22aa')` bukan AAA seperti diklaim skill.                                                                        |
| 8   | Integritas responsive    | **NEEDS IMPROVEMENT** | Class responsive standard dipakai (`grid-cols-2 md:grid-cols-3 xl:grid-cols-4`). **Namun** `index` POS tidak melakukan reflow: `create-order.blade.php` memaksa `flex flex-row ... overflow-hidden` dengan cart-sidebar di kanan; mobile drawer ada, tetapi layout internal tetap 2-kolom pada tablet 768–1024 (tidak dapat diverifikasi runtime). Header app menyembunyikan search pada `md:`, tetapi deret breadcrumb + branch switcher + theme + notification di 768px berisiko overlay.                                                               |
| 9   | Performa                 | **NEEDS IMPROVEMENT** | Kode sudah memisahkan ECharts/GSAP/echo secara dinamis. **Cacat**: (a) `product-grid` mengikat `x-show="matchesCategory(...)"` per baris dan me-render ulang seluruh grid setiap perubahan qty; (b) `dashboardCharts.updateTooltip` memakai `innerHTML` + `offsetWidth` (force reflow) per pointermove; (c) `startNav` memiliki `setInterval` + `setTimeout`; (d) tidak ada virtualisasi grid katalog. Tidak ada pengukuran LCP/INP/CLS aktual (dilarang mengarang).                                                                                      |
| 10  | Keamanan sisi klien      | **NEEDS IMPROVEMENT** | CSRF sudah disertakan di fetch sync; idempotency server-side; raw output `{!! !!}` terbatas ke `$safeOnClose` (whitelist). **Namun**: `dashboardCharts.updateTooltip` & `renderLineSvg` menyuntikkan `${label}` / `${lbl}` via `innerHTML` (berpotensi XSS bila label berasal dari input pengguna / data kategorİ), QZ endpoint cert/sign ada di bundle, dan `x-data` siswa menyuntikkan `{{ $var }}` tanpa `@js` (teks field/ID). Lihat Domain F.                                                                                                        |

**Ringkasan:** Frontend ini **jauh di atas rata-rata codebase AI-generated** — struktur token, POS state flow, dan offline architecture menunjukkan pekerjaan engineer yang serius. Akan tetapi, **bukan berarti siap produksi tanpa syarat**: ia masih memiliki **4 temuan P1** dengan dampak langsung ke keandalan transaksi/checkout dan navigasi, serta belasan P2 arsitektural yang menumpuk sebagai technical debt.

---

## SECTION 3 — REPOSITORY & AUDIT COVERAGE

### 3.1 Peta Arsitektur Frontend

```
point-of-Sales/
├── resources/css/
│   ├── app.css (714 baris)         ← base + tables + utilities + fluid rem + @layer
│   └── tokens.css (523 baris)      ← @theme inline, light/dark semantic tokens
├── resources/js/
│   ├── app.js (288 baris)          ← proxy lazy chart, echo, theme, Alpine registration
│   ├── echo.js (25)                ← Reverb/Pusher
│   ├── vendor/swal-bridge.js
│   ├── components/
│   │   ├── commandPalette.js (214)  ← fuzzy rank, recents per-tenant
│   │   ├── erpChart.js (339)        ← ECharts lifecycle + token adaptation
│   │   ├── dashboardCharts.js (975) ← SVG custom kit, innerHTML, a11y
│   │   └── dashboardEcharts.js
│   ├── motion/erp-motion.js (538)   ← GSAP + directives + cleanup global
│   └── navigation/sidebar-persistence.js (98)
├── public/js/pos-offline-queue.js (413)  ← IndexedDB partition tenant+user
├── public/sw.js (87)                     ← cache strategy
├── resources/views/
│   ├── layouts/app.blade.php (309) → sidebar, header, main shell
│   ├── layouts/navigation.blade.php (314) → registry-driven
│   ├── kds/index.blade.php (53) → standalone KDS shell
│   ├── components/ui/* (~? files)   ← modal, command, toast, table, button, badge, kbd
│   ├── components/erp/* (~? files)  ← confirm-dialog, notification-dropdown, context-breadcrumbs, command-palette, slide-over
│   ├── components/qz-print.blade.php (85)  ← window.ApeironPrint
│   ├── components/branch-switcher.blade.php
│   ├── livewire/kasir/create-order.blade.php (246 + includes POS partials)
│   ├── livewire/pos/partials/*.blade.php (checkout-modal 1017, product-grid 252, cart-summary, cart-items, ...)
│   └── livewire/kds/board.blade.php (157) + partials/ticket.blade.php (150)
├── app/Livewire/
│   ├── Kasir/CreateOrder.php (246) + Concerns/ (ManagesPos*)
│   └── Kds/Board.php (258) + Concern RequiresTenantContext
├── tests/
│   ├── Arch/FrontendHygieneGuardrailTest.php (169)  ← hex tokens, native confirm, dead tokens
│   └── e2e/accessibility.spec.ts (656) + journeys/06-offline-pos-resilience.spec.ts (110)
└── package.json / composer.json / vite.config.js
```

### 3.2 Matriks Cakupan

| Subsystem                                                        | Files ditemukan | Files inspected |                                                                                     Deep inspected | Status verifikasi       | Remaining gap                                                                    |
| ---------------------------------------------------------------- | --------------: | --------------: | -------------------------------------------------------------------------------------------------: | ----------------------- | -------------------------------------------------------------------------------- |
| Entry bootstrap (`app.js`, `echo.js`)                            |               2 |               2 |                                                                                                  2 | DEEP                    | —                                                                                |
| CSS (tokens, app, theme)                                         |               2 |               2 |                                                                                                  2 | DEEP                    | compiled output hilang                                                           |
| Layouts (app, navigation, KDS)                                   |               3 |               3 |                                                                                                  3 | DEEP                    | responsive runtime tidak diuji                                                   |
| `ui/*` — modal, command, toast, table, header-search             |              ≥5 |               5 |                                                                                                  5 | DEEP                    | sisa `ui/*` (button, badge, kbd, icon) hanya terbaca lewat pemakaian; bukan deep |
| `erp/*` — confirm-dialog, notification-dropdown, command-palette |              ≥3 |               3 |                                                                                                  3 | DEEP                    | komponen erp lain (breadcrumbs, slide-over) riset parsial                        |
| POS partials                                                     |             ~15 |              12 | 7 (product-grid, cart-items, cart-summary, checkout, variant, manual-discount, keyboard-shortcuts) | DEEP (mayoritas kritis) | park-list/parked-modal/mobile-cart-drawer/modifier-modal hanya cek melintas      |
| POS Livewire class + concerns                                    |               6 |               6 |                                                                     3 (CreateOrder, Payment, Cart) | DEEP                    | shift/promotions concern belum dibaca penuh                                      |
| KDS (board + ticket + layout + Board.php)                        |               4 |               4 |                                                                                                  4 | DEEP                    | —                                                                                |
| `public/js/pos-offline-queue.js`                                 |               1 |               1 |                                                                                                  1 | DEEP                    | —                                                                                |
| `public/sw.js`                                                   |               1 |               1 |                                                                                                  1 | DEEP                    | —                                                                                |
| `qz-print.blade.php`                                             |               1 |               1 |                                                                                                  1 | DEEP                    | —                                                                                |
| Test suite frontend (Arch, e2e a11y, offline journey)            |              ≥3 |               3 |                                                                                                  3 | DEEP                    | spec lain (journeys 01-05, helpers) tidak dibaca penuh                           |
| Email / auth Blade / public assets / e2e config                  |  tidak dihitung |               0 |                                                                                                  0 | **BLOCKED**             | tidak diperiksa (di luar critical path)                                          |

**Kesimpulan coverage:** **Melewati** area kritis POS/offline/KDS/design-system/lifecycle. **Belum lengkap** untuk komponen `ui/*` sekunder, seluruh partial POS non-kritis, dan semua Blade ERP di luar navigasi. **Tidak** boleh diklaim 100%.

---

## SECTION 4 — FINDINGS MATRIX

| ID   | Severity | Domain                     | Verification    | File:Line                                                                                                                                                | Finding                                                                                                                                                                                                                                                                                                                                                                                                          | Affected Workflow            |
| ---- | -------- | -------------------------- | --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------- |
| F-01 | **P1**   | Offline Reliability        | CODE-CONFIRMED  | `resources/views/livewire/pos/partials/checkout-modal.blade.php:913-951`                                                                                 | `enqueueOrder()` dianggap sukses sebelum IDB transaction `oncomplete`; UI menutup modal tanpa verifikasi persistensi                                                                                                                                                                                                                                                                                             | Checkout tunai saat offline  |
| F-02 | **P1**   | Offline Reliability        | CODE-CONFIRMED  | `public/js/pos-offline-queue.js:261-331`                                                                                                                 | Sinkronisasi satu batch untuk semua pending; satu respons server gagal membuang seluruh batch (`throw err`), tidak ada per-item retry/backoff                                                                                                                                                                                                                                                                    | Auto-sync saat reconnect     |
| F-03 | **P1**   | Navigation lifecycle       | CODE-CONFIRMED  | `layouts/app.blade.php:100-133, 270-273`                                                                                                                 | `startNav()` menyalakan `setInterval` dan memasang `navigating=true` (yang memberi `opacity-60 pointer-events-none` pada `<main>`) hanya dibersihkan oleh `livewire:navigated`. Jika navigasi `wire:navigate` gagal/abort (network error, 500), event `navigated` tidak dipancarkan → halaman **terkunci non-interaktif dan redup** sampai navigasi berikutnya berhasil, sementara interval 100ms terus berjalan | Semua halaman ERP            |
| F-04 | **P1**   | Checkout / Error surfacing | VERIFIED        | `checkout-modal.blade.php:752-865`; `ManagesPosPaymentAndSplitBill.php:362-373`                                                                          | `wire.call('submitOrder', ...)` **tidak melempar** saat server mengembalikan `ValidationException`/`addError('cart')` — Promise tetap resolve. Akibatnya blok `catch` di `submit()` tidak jalan, `errorMsg` (yang ditampilkan modal di baris 323) tetap kosong, dan user melihat "tidak terjadi apa-apa" padahal order ditolak server. Pesan error hanya muncul di `cart-summary` di belakang modal              | Checkout (kegagalan senyap)  |
| F-05 | **P2**   | Offline / Multi-tenant     | CODE-CONFIRMED  | `pos-offline-queue.js:66-104`                                                                                                                            | Nama DB `apeiron_pos_tenant_${tenantId}_user_${userId}` ≠ standar skill `apeiron_pos_tenant_${tenantId}`. IDB ter-partisi user, tetapi **tidak** dipurge saat logout — logout hanya `closeDatabase()`; record offline milik user sebelumnya tetap ada di disk dan akan ikut sync bila user lain dengan tenant sama login                                                                                         | Shared tablet POS            |
| F-06 | **P2**   | Design System              | VERIFIED        | `resources/css/tokens.css:489-506`                                                                                                                       | Blok token duplikat di `@theme inline` (mis. `--color-success`, `--color-warning`, `--color-info`, `--color-neutral*` didefinisikan dua kali) → sumber drift tersembunyi                                                                                                                                                                                                                                         | Global theme                 |
| F-07 | **P2**   | Design System Token Drift  | VERIFIED        | `layouts/app.blade.php:138,141`; `app.css:710`; `kds/partials/ticket.blade.php:131,145`; `layouts/navigation.blade.php:176,229`                          | Token terlarang: `bg-[var(--chrome-surface)]`, `editorial-surface { background:#09090b }`, `border-t-gray-700`, `focus-visible:ring-inset-0`, `bg-primary/90` (skala alpha bukan token)                                                                                                                                                                                                                          | Global (dark mode)           |
| F-08 | **P2**   | Security (XSS)             | CODE-CONFIRMED  | `resources/js/components/dashboardCharts.js:492-565, 676-679, 765-771`                                                                                   | `innerHTML` menyuntikkan `${label}` / `${s.name}` / `${lbl}` tanpa escaping (tooltip, viewBox label x-axis, sparkline/path). Sumber `labels`/`series.name` saat ini dirender server-side dan tampak bukan user-controlled, tetapi **primitif berbahaya** bila label dinamis (mis. nama pelanggan/produk).                                                                                                        | Dashboard analytics          |
| F-09 | **P2**   | Security (XSS)             | SUSPECTED (LOW) | `resources/views/livewire/kasir/create-order.blade.php:3-38` + grep `x-data="{.*{{`                                                                      | Beberapa ekspresi `x-data` menyisipkan nilai Blade mentah (boolean/int) tanpa `@js()`, melanggar skill §3; risiko nyata rendah karena umumnya numerik/boolean, dicatat sebagai pelanggaran konvensi & potensi injeksi bila tipe berubah                                                                                                                                                                          | POS root                     |
| F-10 | **P3**   | Livewire lifecycle         | VERIFIED        | `resources/js/motion/erp-motion.js:514-522` + `resources/js/app.js:274-287`                                                                              | `registerGsapAlpineDirectives` didaftarkan dua kali (via `initErpMotion()` → `alpine:init`, dan blok `document.addEventListener('alpine:init')` di app.js). Guard `directivesRegistered` mencegah double-register; dampak aktual hanya upaya ganda, tetapi bootstrap Alpine terbelah dua sumber (maintainability)                                                                                                | Alpine bootstrap             |
| F-11 | **P2**   | POS Ergonomics             | VERIFIED        | `resources/views/livewire/pos/partials/keyboard-shortcuts.blade.php:2-16` vs tray di `product-grid.blade.php:233-249` & `create-order.blade.php:121-125` | Dokumen in-UI shortcut tidak konsisten: bar bawah menyebut F2/F4/F8/F9/Esc, tray menyebut F2/F4/F5/F8/F9/Esc, tetapi `@keydown.window.f5` memanggil `fastCashPay(0)` yang **langsung membuat order** (bukan sekadar membuka modal). Tekan F5 (refresh halaman) di browser bisa memicu transaksi                                                                                                                  | POS cashier                  |
| F-12 | **P2**   | A11y / Modal               | CODE-CONFIRMED  | `resources/views/components/ui/modal/index.blade.php:71-87, 127`                                                                                         | `$cleanup` mereset `body.style.overflow=''` saat **komponen apa pun** di-destroy; bila dua modal bersarang (command palette + checkout), menutup salah satu melepas scroll lock modal lain. Juga tidak ada `aria-live` untuk state `modalOpen`                                                                                                                                                                   | Semua modal                  |
| F-13 | **P2**   | Navigation / Auth          | CODE-CONFIRMED  | `layouts/navigation.blade.php:40-41`                                                                                                                     | Overlay mobile `z-40` di dalam `x-show`; pada beberapa browser tanpa `x-cloak` (jika CSS telat), overlay dapat menangkap klik; juga `md:hidden` dipakai dengan overlay `fixed inset-0` dan sidebar `:class` memakai `isMobile` yang diinisialisasi sekali (tidak update pada zoom/resize di bawah 768 tepat setelah mount                                                                                        | Navigasi mobile              |
| F-14 | **P2**   | Performance                | VERIFIED        | `product-grid.blade.php:104-228`                                                                                                                         | Setiap baris produk mengikat `x-show="matchesCategory(...)"` + `aria-label="...Rp ..."` di-generate per produk; pada katalog 200+ produk ini menambah DOM/attributes paralel; tidak ada virtualisasi/paging grid                                                                                                                                                                                                 | POS katalog besar            |
| F-15 | **P2**   | Multi-tenant (offline)     | CODE-CONFIRMED  | `pos-offline-queue.js:355-376`                                                                                                                           | Logout menutup DB (`closeDatabase()`) tetapi tidak menghapus data; tidak ada `indexedDB.deleteDatabase()` sesuai skill §5 (purge on logout). Record pending user sebelumnya tetap tersimpan dan dapat ikut sync oleh user lain di tenant sama pada shared device                                                                                                                                                 | Shared POS device            |
| F-16 | **P2**   | CSP / Security             | CODE-CONFIRMED  | `resources/views/components/qz-print.blade.php:16-42`                                                                                                    | QZ security certificate/sign mengambil route internal tanpa `credentials` eksplisit; `fetch` mengandalkan cookie same-origin (default `same-origin`). Bila CSP ketat memblokir `connect-src localhost`, printing fail tanpa feedback terstruktur (hanya `console.warn`)                                                                                                                                          | Thermal printing             |
| F-17 | **P2**   | Service Worker             | CODE-CONFIRMED  | `public/sw.js:5` + `layouts/app.blade.php:298`                                                                                                           | `CACHE_NAME` snapshot statis (`apeiron-pos-v4`); `sw.js` didaftarkan tanpa versi query. Jika aset berubah namun nama versi tidak naik → **stale assets** persistent sampai SW di-bump manual                                                                                                                                                                                                                     | Semua halaman PWA            |
| F-18 | **P2**   | SW / Sensitive Cache       | CODE-CONFIRMED  | `public/sw.js:69-84`                                                                                                                                     | Cache HTML `/transaction*` menyimpan response ber-auth (header cookie) di Cache Storage. Tidak ada cache key per-user/tenant. Pada shared kiosk, halaman transaksi user A bisa disajikan ke user B saat offline                                                                                                                                                                                                  | Multi-tenant / shared device |
| F-19 | **P2**   | A11y                       | CODE-CONFIRMED  | `resources/views/livewire/kds/partials/ticket.blade.php:97-145`                                                                                          | Tombol `claim`, `markReady`, `release`, `recall` memakai `wire:target="claim({{ $item->id }})"`, bukan hook `wire:target="claim"`; `wire:loading.attr="disabled"` untuk `wire:target` dengan argumen ini **tidak selalu** cocok di Livewire 4 (teori), sehingga tombol tidak di-disable selama request → klik ganda bisa men-trigger dua panggilan. Ini beresiko state KDS.                                      | KDS                          |
| F-20 | **P2**   | Chart a11y                 | CODE-CONFIRMED  | `resources/js/components/erpChart.js:190-241`                                                                                                            | `erpChart.applyDesignTokens()` hanya menyetel `textStyle/tooltip/axis/series`; **tidak ada** konfigurasi `aria: { enabled: true }` pada option maupun atribut `role="img"`/`aria-label` pada container. Akibatnya chart ECharts tidak terekspos ke screen reader (tidak ada deskripsi alternatif).                                                                                                               | Dashboard executive          |
| F-21 | **P3**   | Typography                 | VERIFIED        | `app.css:31-58`                                                                                                                                          | Selector universal `*, font-family: var(--font-sans) !important;` menimpa _semua_ elemen termasuk icon font; kecuali `material-symbols-*` di-_override_. Ini membuat audit typografi sulit dan menutup variasi type scale.                                                                                                                                                                                       | Global                       |
| F-22 | **P3**   | Tokens                     | VERIFIED        | `tokens.css:473-479`                                                                                                                                     | Legacy alias (`--color-apeiron-bg`, `--color-table-header-bg`, ...) masih diekspos; skill §1 melarang pemakaian baru, tetapi beberapa blade masih memakai `text-apeiron-*`.                                                                                                                                                                                                                                      | Global                       |
| F-23 | **P3**   | Input UX                   | VERIFIED        | `checkout-modal.blade.php:192,222,261`                                                                                                                   | `focus:ring-1 focus:ring-ring focus:ring-1 focus:ring-ring` duplikat di kelas input (input berulang); tidak menyebabkan bug, tapi indikasi copy-paste drift.                                                                                                                                                                                                                                                     | Checkout                     |
| F-24 | **P3**   | UX                         | CODE-CONFIRMED  | `checkout-modal.blade.php:191-194`                                                                                                                       | Split fallback saat "no legs" menggabungkan leg manual; beberapa label bahasa (Inggris) bercampur dengan Indonesia (e.g. "Transaksi Sukses", "Pembayaran telah diverifikasi" vs "Complete Payment").                                                                                                                                                                                                             | Checkout                     |
| F-25 | **P3**   | Accessibility / KDS        | VERIFIED        | `kds/index.blade.php:32-38`                                                                                                                              | Badge "Connected" statis (selalu tampil meskipun socket terputus). Skill §5 mewajibkan badge status connect/reconnecting/offline dinamis.                                                                                                                                                                                                                                                                        | KDS realtime                 |
| F-26 | **P3**   | Analytics                  | VERIFIED        | `resources/js/components/dashboardCharts.js:548-563`                                                                                                     | Tooltip diposisikan pakai `offsetWidth` (force reflow) tiap pointer-move; pada dataset besar menambah jank.                                                                                                                                                                                                                                                                                                      | Dashboard analytics          |
| F-27 | **P3**   | Motion                     | VERIFIED        | `erp-motion.js:279-286`                                                                                                                                  | `x-gsap-modal` menambah animasi via GSAP DI ATAS `x-transition` modal yang sudah punya animate opacity/scale → double animate saat buka.                                                                                                                                                                                                                                                                         | Semua modal                  |

> Ringkasan: **0 temuan P0**, **4 temuan P1**, **16 temuan P2**, **7 temuan P3**.

**Catatan koreksi severity dan konfidensi (Quality Control §9):**

- F-03 dipindah dari "listener leak" ke "navigasi terkunci". Jujur: listener `livewire:navigating/navigated` di `document` dari modul global memang tidak dibersihkan, tetapi karena `wire:navigate` menukar konten `body` tanpa reload total, akumulasi listener per-navigasi **tidak terbukti** (berbeda dari `$cleanup` Alpine per-komponen). Yang **terbukti** adalah hazard interval/overlay saat navigasi gagal — itulah yang dicatat.
- F-04 ditandai **P1** setelah validasi ulang: `wire.call()` **resolved** saat server menambahkan error (bukan reject), sehingga `catch` hanya menangkap _network failure_. Kegagalan transaksi (validasi, shift tertutup, total mismatch, error DB) adalah kondisi realistis → **P1** (kegagalan senyap pada alur uang).
- F-01 dan F-02 **P1** karena dampaknya berujung hilangnya transaksi tunai / kegagalan auto-sync berantai; bukan "kemungkinan teoretis".
- F-05, F-15 dipisah karena F-05 menangani partisi IDB sedangkan F-15 menangani purge/logout; keduanya saling terkait tetapi mekanismenya berbeda.
- F-08 dijaga **P2** karena sumber data saat ini tampak server-generated (bukan user-controlled); dinaikkan ke P1 jika label dashboard diterima dari nama produk/pelanggan yang bisa diisi pengguna.
- F-19 **P2** karena berlaku pada skenario klik ganda cepat pada KDS, dan `wire:target` ber-argumen di Livewire 4 dapat valid. Disarankan verifikasi runtime.

---

## SECTION 5 — DEEP FORENSIC FINDINGS

### [F-01] Offline checkout menutup modal sebelum transaksi terkonfirmasi persisten

**Severity:** P1 — HIGH
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Domain:** Offline Reliability

**Location:** `resources/views/livewire/pos/partials/checkout-modal.blade.php:884-956` (queueOfflineOrder); `public/js/pos-offline-queue.js:162-214` (enqueueOrder)

**Actual Code:**

```js
// checkout-modal.blade.php:913-951
const record = await window.ApeironOfflinePos.enqueueOrder({ ... });
this.errorMsg = '';
this.receiptReady = false;
this.idempotencyKey = null;
window.apeironPosCartDirty = false;
window.__apeironQueuedOfflineDraft = true;
window.dispatchEvent(new CustomEvent('pos-offline-order-queued', {...}));
...
if (navigator.onLine && wire) {
    try {
        await wire.call('clearCartAfterOfflineQueue');
        window.__apeironQueuedOfflineDraft = false;
    } catch (wireErr) { /* Server still unreachable */ }
}
window.dispatchEvent(new CustomEvent('close-modal', { detail: 'checkout-payment' }));
return true;
```

```js
// pos-offline-queue.js:200-213
return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_NAME, 'readwrite');
    const store = tx.objectStore(STORE_NAME);
    const req = store.put(record);
    req.onsuccess = () => { ...; resolve(record); };
    req.onerror = (e) => reject(e.target.error);
});
```

**Technical Analysis:**

- `enqueueOrder()` me-resolve di **`req.onsuccess`** (request-level), **bukan** di **`tx.oncomplete`** (transaction-level). IndexedDB menjamin keberadaan record di disk hanya setelah event **`oncomplete`** dari transaction. `req.onsuccess` dapat terpancar sementara transaction masih di-commit — cukup untuk sebagian besar kasus, tetapi mekanisme otoritatif adalah `oncomplete` / `onabort`.
- `queueOfflineOrder()` kemudian langsung men-dispatch `pos-offline-order-queued`, khusus driver `close-modal`, dan mengosongkan `idempotencyKey`, sementara pada `checkout-modal:884-955` **tidak ada** blok `tx.onabort`.
- Jika indeks "created_at"/"sync_status" gagal atau browser melakukan **`blocked`** (mis. tab lain memegang koneksi versi lama), Promise `resolve(req.onsuccess)` dapat terjadi sebelum `tx.oncomplete` dan transaksi dapat abort → UI sudah menutup modal & menghapus cart pattern, sementara record tidak pernah tersimpan.

**Root Cause:** Kontrak penyelesaian transaksi IndexedDB yang salah (request-resolve alih-alih transaction-commit), tanpa verifikasi akhir (`getPendingCount()` read-back) sebelum menandai sukses.

**Failure Scenario:** Kasir offline menekan "Confirm" → IndexedDB `blocked` / abort (mis. koneksi lain di shared tablet sedang upgrade versi, atau quota penuh) → UI menampilkan toast "Offline Mode: order disimpan" + menutup modal, tetapi tidak ada record di IDB.

**User Impact:** Kasir mempercayai order tercatat; saat reconnect, transaksi tidak pernah terkirim → **penjualan tidak tercatat, stok tidak berkurang, uang tunai hilang dari laporan shift**.

**Business Impact:** Kehilangan revenue tercatat, imbalance shift close (cash over/short), kebingungan rekonsiliasi, potensi fraud (operator bisa menyembunyikan).

**Recommended Remediation:**

1. Ganti mekanisme `enqueueOrder()` agar resolve di **`tx.oncomplete`** dan reject di `tx.onabort`/`tx.onerror`.
2. Di `queueOfflineOrder()`, lakukan **read-back** `await window.ApeironOfflinePos.getPendingCount()` dan verifikasi `offline_client_uuid` ada di `getPendingOrders()` sebelum mengosongkan modal/cart. Jika gagal, tampilkan error `errorMsg` yang jelas dan **jangan** kosongkan idempotencyKey.
3. Tambahkan test unit IndexedDB yang memaksa `onabort` dan memastikan UI menolak menutup modal.

**Regression Risk:** Medium — perubahan ini menyentuh alur checkout offline; wajib ditest bersama e2e journey 06 (`06-offline-pos-resilience.spec.ts`) yang saat ini hanya menguji happy-path.

---

### [F-02] Sinkronisasi offline memakai satu batch all-or-nothing tanpa retry/backoff per item

**Severity:** P1 — HIGH
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Domain:** Offline Reliability / Multi-tenant

**Location:** `public/js/pos-offline-queue.js:261-344`

**Actual Code:**

```js
try {
    const response = await fetch('/pos/offline/sync', { method:'POST', ..., body: JSON.stringify({ orders: validBatch, tenant_id: tenantId }) });
    if (!response.ok) { throw new Error(`HTTP error ${response.status}: ${response.statusText}`); }
    const data = await response.json();
    const results = data.data?.results || [];
    for (const res of results) {
        if (res.status === 'synced' || res.status === 'already_synced' || res.status === 'duplicate_skipped' || res.sync_status === 'duplicate_skipped') {
            await this.removeOrder(res.offline_client_uuid);
        }
    }
    ...
} catch (err) {
    console.error('[OFFLINE POS] Gagal melakukan sinkronisasi batch:', err);
    throw err;
}
```

**Technical Analysis:**

- Seluruh payload pending dikirim sebagai **satu** request. Satu record dengan data rusak (mis. produk sudah dihapus, harga berubah) dapat membuat server mengembalikan 400/500 (tergantung kontrak `/pos/offline/sync`), dan `throw err` membuat **tidak ada record** yang ditandai tersinkron, bahkan yang seharusnya sukses.
- Tidak ada `max` batch per request, tidak ada backoff eksponensial, tidak ada pemisahan status `quarantine` untuk item yang selamanya gagal (poison pill).
- Logika menyimpan `results` hanya untuk `removeOrder`; **tidak ada** update status `pending → failed` di IndexedDB untuk item yang gagal. Maka UI badge "pending count" bisa terus > 0 selamanya (queue macet diam-diam).

**Root Cause:** Desain sinkronisasi batch tanpa kontrak per-item; tidak ada klasifikasi error yang dapat dipulihkan vs permanen.

**Failure Scenario:** 10 transaksi offline, salah satunya memakai produk yang sudah dinonaktifkan. Reconnect → batch POST → server membalas 422 karena 1 item invalid → seluruh batch gagal, 9 transaksi valid juga tidak tersinkron. Queue berkembang, badge numpuk.

**User Impact:** Operator melihat "10 pending" tanpa cara membersihkannya. Kasir tidak tahu transaksi mana yang bermasalah.

**Business Impact:** Backlog offline tak terkendali, laporan shift tidak lengkap, stok tidak konsisten. Bila `sw.js` gagal caching, ini dapat berkepanjangan.

**Recommended Remediation:**

1. Kirim **per item** (atau batch kecil ber-chunk ≤5) dan tandai sukses **per record**.
2. Baca struktur `results` server; untuk item `rejected`/`invalid`, pindahkan ke status `failed` di IDB dengan alasan, dan jangan retry otomatis (tampilkan di UI untuk supervisor).
3. Tambahkan backoff eksponensial `setTimeout` dengan `syncPromise` guard (sudah ada) + jitter.
4. Tambahkan test e2e kedua: satu payload invalid + satu payload valid → hanya yang invalid tertahan; yang valid hilang dari queue.

**Regression Risk:** High — mengubah kontrak offline sync; harus diuji terhadap endpoint Laravel `/pos/offline/sync`.

---

### [F-03] Navigasi `wire:navigate` yang gagal mengunci halaman (pointer-events-none + interval berjalan)

**Severity:** P1 — HIGH
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Domain:** Livewire navigation lifecycle

**Location:** `resources/views/layouts/app.blade.php:100-133` dan `:270-273`

**Actual Code:**

```js
startNav() {
    this.navigating = true;
    this.navProgress = 20;
    clearInterval(this.navTimer);
    this.navTimer = setInterval(() => {
        if (this.navProgress < 85) this.navProgress += 12;
    }, 100);
},
endNav() {
    this.navProgress = 100;
    clearInterval(this.navTimer);
    setTimeout(() => { this.navigating = false; this.navProgress = 0; }, 160);
    const main = document.getElementById('main-content');
    if (main) main.scrollTop = 0;
}
```

```blade
x-on:livewire:navigating.window="startNav()"
x-on:livewire:navigated.window="endNav()"
...
<main :class="{ 'opacity-60 transition-opacity duration-150 pointer-events-none': navigating }" ...>
```

**Technical Analysis:**

- `navigating=true` mengaktifkan `pointer-events-none` dan `opacity-60` pada **seluruh** workspace `<main>`.
- Handler hanya memanggil `endNav()` pada `livewire:navigated`. Livewire memancarkan `livewire:navigated` hanya bila navigasi **berhasil**. Jika navigasi gagal (mis. 500, timeout, redirect ke login, atau aset gagal dimuat), event tersebut tidak dipancarkan, dan `navigating` tetap `true` selamanya.
- Tidak ada timeout fallback atau listener `livewire:navigation-failed`.
- Interval `setInterval(..., 100)` dibersihkan di `endNav()`; pada kasus gagal, interval terus berjalan setiap 100ms (walau cap 85), menambah CPU / battery drain di semua perangkat POS (tablet).

**Root Cause:** State machine navigasi tidak memiliki jalur error/cleanup (tidak ada `finally`, tidak ada timeout, tidak ada listener failure).

**Failure Scenario:** Kasir klik menu "Inventory" saat server 502 (mis. deploy) → `livewire:navigating` dipancarkan, `navigating=true`, `pointer-events-none` di seluruh area kerja. User tetap di halaman lama, tidak bisa klik apa pun, dan mencoba refresh manual (F5) → dapat memicu `fastCashPay` (lihat F-11).

**User Impact:** POS praktis **terkunci** sampai user me-refresh halaman, berisiko kehilangan cart.

**Business Impact:** Downtime operator saat server intermittent; potensi pembatalan transaksi.

**Recommended Remediation:**

1. Tambahkan listener `document.addEventListener('livewire:navigate-failed', endNav)` (event gagal Livewire 3/4; jika tidak tersedia, bungkus dengan `Promise.race` timeout 10 detik).
2. Ampuni `navigating=false` di `pagehide` / `visibilitychange`.
3. Ganti `pointer-events-none` dengan `aria-busy` + overlay visual yang bisa dibatalkan via Escape (accessibility + recoverability).

**Regression Risk:** Low-Medium — perubahan lokal pada layout.

---

### [F-04] Kegagalan checkout (validasi/server) tidak muncul di modal checkout

**Severity:** P1 — HIGH
**Verification:** VERIFIED
**Confidence:** HIGH
**Domain:** Checkout / Error surfacing

**Location:** Checkout submit: `resources/views/livewire/pos/partials/checkout-modal.blade.php:752-865`; server `app/Livewire/Kasir/Concerns/ManagesPosPaymentAndSplitBill.php:188-379` (khusus `:362-373`)

**Actual Code:**

```php
// ManagesPosPaymentAndSplitBill.php:362-373
} catch (\Exception $e) {
    DB::rollBack();
    if ($e instanceof ValidationException) {
        $this->addError('cart', collect($e->errors())->flatten()->first());
    } elseif ($e instanceof \DomainException) {
        $this->addError('cart', $e->getMessage());
    } else { ... $this->addError('cart', 'A system error occurred...'); }
    return;
}
```

```js
// checkout-modal.blade.php:851-861
await wire.call('submitOrder', payload, this.idempotencyKey, useMidtransGateway);
...
} catch (err) {
    const offlineQueued = isCashOnly ? await this.queueOfflineOrder(...) : false;
    if (!offlineQueued) { this.errorMsg = err?.message || 'Unable to complete cashier payment...'; }
} finally { this.submitting = false; }
```

**Technical Analysis:**

- Server tidak melempar error ke jaringan; ia menambahkan error ke bag `cart` dan `return` normal. Livewire memproses `wire.call()` sebagai sukses HTTP 200, sehingga **Promise `wire.call()` resolve**.
- `this.errorMsg` (elemen `x-text` di baris 323 **di dalam modal**) hanya diisi di blok `catch`. Karenanya semua penolakan bisnis (validasi, total mismatch, shift closed, cart stale) menghasilkan modal yang **tampak frozen** tanpa pesan.
- Pesan `@error('cart')` dirender di `cart-summary.blade.php:188-192`, yaitu di belakang modal (modal teleport ke body, z-60). Operator mungkin tidak melihatnya sampai modal ditutup.

**Root Cause:** Kontrak kesalahan Livewire disalahartikan sebagai exception JS; tidak membaca `$errors` / `wire.error` setelah `call`.

**Failure Scenario:** Kasir menekan Confirm → server menolak karena shift sudah ditutup kasir lain → Promise resolve → `submitting=false` → modal tidak menampilkan apa pun. Kasir menekan Confirm lagi berkali-kali. (Idempotency key akan mencegah order ganda di server, tetapi UX tetap membingungkan.)

**User Impact:** Kebingungan, retry berulang, keyakinan transaksi berhasil.

**Business Impact:** Antrean kasir melambat, salah diagnosa, potensi klik ganda saat `submitting` selesai cepat (idempotency mitigasi untuk duplikat DB, tetapi membebani server & membingungkan).

**Recommended Remediation:**

1. Setelah `wire.call('submitOrder', ...)`, periksa `document.querySelector('#livewire-pos-root').__livewire...` atau gunakan `await wire.call(...)` lalu baca `wire.get('errors')` / `wire.error` untuk mendeteksi error bag.
2. Sinkronkan `this.errorMsg` dari error bag `cart` server (mis. bersama `@error`), atau pakai `wire.submit()` dengan Promise yang reject pada validation error (form object Livewire `wire:submit`).
3. Tambahkan state loading/disabled yang tidak dilepas sampai sukses (`await` response, tidak di `finally`).

**Regression Risk:** Medium — harus diuji dengan test e2e penolakan (shift tertutup).

---

### [F-11] F5 terikat ke `fastCashPay` dan tidak konsisten dengan UI

**Severity:** P2 — MEDIUM
**Verification:** VERIFIED
**Confidence:** HIGH
**Domain:** POS ergonomics / keyboard

**Location:** `resources/views/livewire/kasir/create-order.blade.php:121-125`; `resources/views/livewire/pos/partials/keyboard-shortcuts.blade.php:2-16`; `resources/views/livewire/pos/partials/product-grid.blade.php:233-249`

**Actual Code:**

```blade
@keydown.window.f5.prevent="$wire.fastCashPay(0)"
```

```php
public function fastCashPay(int $amountTendered = 0): void
{
    ...
    $legs = [[ 'method' => 'cash', 'amount' => $totalDue, 'amount_tendered' => $tendered, 'change_amount' => $change ]];
    $this->submitOrder($legs, (string) Str::uuid());
}
```

```blade
{{-- keyboard-shortcuts.blade.php menampilkan F2/F4/F8/F9/Esc, TIDAK F5 --}}
{{-- product-grid tray menampilkan F2/F4/F5/F8/F9/Esc --}}
```

**Technical Analysis:**

- `fastCashPay()` **langsung menyelesaikan transaksi** (bukan membuka modal); dengan pembayaran tunai penuh sesuai total.
- `@keydown.window.f5.prevent` menangkap F5 secara global, bahkan saat fokus berada di input (tidak ada guard `tagName`), dan mencegah reload browser.
- Asimetri cheat-sheet UI (F5 ada di tray produk, tidak ada di bar bawah) menyesatkan. F5 adalah konvensi universal "Reload".

**Failure Scenario:** Operator menekan F5 untuk refresh (atau pencet tombol fungsi tidak sengaja di keyboard POS), dan transaksi di cart langsung dibayar tunai penuh tanpa konfirmasi.

**User Impact:** Transaksi tidak sengaja; cart dikosongkan; struk tercetak; harus void+recreate.

**Business Impact:** Void/refund manual, salah stock, kebingungan laporan, potensi selisih kas auditor.

**Recommended Remediation:**

1. Ubah handler F5 menjadi hanya membuka checkout modal (`$dispatch('open-checkout-modal', { total, method:'cash' })`), atau gunakan kombinasi non-standar (mis. `Alt+Enter`) untuk fast cash.
2. Tambahkan guard: jangan tangkap F5 bila `event.target` adalah `INPUT/TEXTAREA`/`contenteditable`, atau saat modal apa pun terbuka.
3. Samakan cheat-sheet dengan sumber tunggal (array konfigurasi shortcut) supaya tidak drift.

**Regression Risk:** Low.

---

### [F-05] IndexedDB tidak dipurge saat logout; device shared antar kasir

**Severity:** P2 — MEDIUM
**Verification:** CODE-CONFIRMED
**Confidence:** MEDIUM
**Domain:** Multi-tenant offline / shared device

**Location:** `public/js/pos-offline-queue.js:66-104, 355-376`

**Actual Code:**

```js
function closeDatabase() { if (currentDb) { currentDb.close(); ... } dbPromise=null; currentTenantId=null; currentUserId=null; }
...
document.addEventListener('submit', (e) => {
    ...
    if (action.includes('logout')) {
        ...
        if (count > 0) { if (!confirm(...)) { e.preventDefault(); ...; } }
        ApeironOfflinePos.closeDatabase();    // hanya menutup handle, tidak menghapus data
    }
}, true);
```

**Technical Analysis:**

- `closeDatabase()` hanya `db.close()` dan men reset pointer; DB dengan nama `apeiron_pos_tenant_${tenantId}_user_${userId}` tetap ada di `indexedDB` dan persistent sampai browser storage dibersihkan.
- Jika device dipakai bergantian oleh kasir B (tenant yang sama), user B membuka DB milik user A (`...user_A`) **tidak** — masing-masing login membuat DB terpisah. Ini **mencegah** kebocoran langsung, tetapi record user A tetap tersimpan dan tidak pernah dipurge.
- Skill §5 mensyaratkan "on user logout, session expiry, or tenant mismatch, immediately close **and purge** offline DB connections". Implementasi hanya close.

**Failure Scenario:** Device hilang / dikembalikan ke operator, atau browser tidak dibersihkan; transaksi historis milik kasir A tetap tersimpan secara lokal tanpa batas.

**User Impact:** Baris "pending" user A yang tak selesai dapat menampilkan badge jika ter-select; kebocoran data historis pada device fisik.

**Business Impact:** Risiko privasi data transaksi; kepatuhan; audit multi-tenant.

**Recommended Remediation:**

1. Tambahkan `indexedDB.deleteDatabase(name)` setelah `closeDatabase()` pada logout, atau sajikan tombol "Purge offline cache" di UI.
2. Di `login`/`init`, jika meta `tenant-id` tidak ada atau berbeda dari nama DB (tidak mungkin), tutup.
3. Adaptasi sesuai e2e `06-offline-pos-resilience.spec.ts` yang sudah memakai `getPendingOrders` (harus tetap lulus).

**Regression Risk:** High — perubahan lifecycle IDB; akan memengaruhi sinkronisasi.

---

### [F-07] Token design-system terlarang masih tersebar

**Severity:** P2 — MEDIUM
**Verification:** VERIFIED (grep statis di `resources/views`, tanpa build compiled)
**Confidence:** MEDIUM
**Domain:** Design System / dark mode

**Location (contoh terverifikasi):**

- `resources/views/layouts/app.blade.php:138` → `bg-[var(--chrome-surface)]`
- `resources/views/layouts/app.blade.php:141` → `bg-[var(--chrome-surface)]`
- `resources/css/app.css:710` → `.editorial-surface { background-color: #09090b; }`
- `resources/views/livewire/kds/partials/ticket.blade.php:131,145` → `border-t-gray-700`
- `resources/views/layouts/navigation.blade.php:176,229` → `focus-visible:ring-inset-0` (bukan utilitas valid Tailwind)

**Technical Analysis:**

- `bg-[var(--chrome-surface)]` adalah arbitrary value yang merujuk CSS var — masih bukan utilitas token (`bg-chrome-surface`), sehingga berada di luar kontrol `twMerge` dan lint. Tidak menyebabkan bug langsung, tetapi melanggar hukum token.
- `ring-inset-0` bukan kelas Tailwind (seharusnya `focus-visible:ring-inset` + `ring-0` atau `ring-inset focus-visible:ring-inset`), sehingga efektif dead class; `ring-inset` tidak terpasang.
- `border-t-gray-700` (ticket.spinner) di dark mode memang dikOverrides? Tidak — token `border` di dark sudah ≤0.38 alpha; `gray-700` menimpa dengan abu-abu gelap (rata rendah di dark) dan tidak ikut tema.

**Root Cause:** Drift token; lint/arch test hanya men-target `text-[#...]` bukan arbitrary var / `gray-*` / inset-kelas.

**User Impact:** Dark-mode micro-inconsistency (spinner, border tabel, editor header sidebar). Tidak fatal.

**Business Impact:** Technical debt; biaya restyle di masa depan.

**Recommended Remediation:** Ganti dengan token semantik (`bg-chrome-surface`, `border-border`, `bg-chart-*`). Perluas `FrontendHygieneGuardrailTest` untuk menangkap `(bg|text|border|ring)-\[(?:var\(|#)`, `\b(text|bg|border)-(gray|zinc|...)-\d+`, dan kelas `ring-inset-0`/`ring-.*-0` yang salah.

**Regression Risk:** Low (perubahan CSS), tetapi review visual wajib (dark mode).

---

### [F-08] `innerHTML` pada dashboard SVG menyuntikkan label tanpa escaping

**Severity:** P2 — MEDIUM (potensi naik P1 bila label user-controlled)
**Verification:** CODE-CONFIRMED
**Confidence:** MEDIUM
**Domain:** Security (XSS)

**Location:** `resources/js/components/dashboardCharts.js:492-565` (`updateTooltip`), `:676-679` (`renderSparklineSvg`), `:765-771` (`renderLineSvg` lbl)

**Actual Code:**

```js
content += `<div class="...">${label}</div>`;
content += series.map((s, sIdx) => `... ${s.name || 'Series'} ...`).join('');
this.tipEl.innerHTML = content;                 // ← sink
...
xLabelsHtml += `<text ...>${lbl}</text>`;      // ← sink
this.svgEl.innerHTML = `<g class="chart-grid">${gridHtml}</g>...`;
```

**Technical Analysis:**

- `${lbl}` (x-axis labels) dan `${s.name}` (series names) diinjeksi langsung ke `innerHTML`. Tidak ada `textContent`/sanitasi.
- Sumber `labels` dan `series` = `config.data` yang dirender Blade dari agregasi dashboard. Saat ini tampak server-generated (tanggal, label metrik) → risiko eksploitasi rendah.
- Namun, bila templat dashboard menampilkan label dinamis seperti **nama produk/pelanggan tertinggi**, dan nama itu dapat diisi pengguna (kasir membuat produk dengan nama mengandung `<img onerror=...>`), ini XSS **stored** yang berjalan di browser Owner/Manager saat membuka analytics.
- Bukan hanya `label`; `s.name` bisa berasal dari nama kategori/series.

**Root Cause:** Rendering HTML string di JavaScript tanpa escaping; tidak memakai `document.createElementNS/textContent`.

**Failure Scenario:** Admin membuat produk dengan nama `<svg onload=alert(1)>`; dashboard "Top Products" mengirim label itu ke JS; saat hover → `innerHTML` → skrip berjalan di sesi Owner.

**User Impact:** Potensi pencurian sesi dashboard, CSRF token, dan navigasi paksa.

**Business Impact:** Eskalasi privilege dari kasir (low) ke Owner (high) di dashboard.

**Recommended Remediation:** Ganti konstruksi HTML dengan `createElement`/`textContent`, atau escaping (`.replace(/[&<>"']/g, ...)`) untuk `labels`, `series.name`, `s.name`. Paling aman: simpan data teks di atribut `data-*` dan render via Alpine `x-text`. Tambahkan test Playwright dengan label berisi `<img onerror>`.

**Regression Risk:** Low (perbaikan rendering, tidak mengubah data).

---

### [F-18] Service Worker meng-cache HTML `/transaction*` yang di-autentikasi tanpa isolasi tenant/user

**Severity:** P2 — MEDIUM
**Verification:** CODE-CONFIRMED
**Confidence:** MEDIUM
**Domain:** SW / client storage / multi-tenant

**Location:** `public/sw.js:69-84`

**Actual Code:**

```js
if (event.request.mode === "navigate" || acceptHeader.includes("text/html")) {
    event.respondWith(
        fetch(event.request)
            .then((networkResponse) => {
                if (
                    networkResponse &&
                    networkResponse.status === 200 &&
                    !networkResponse.redirected &&
                    url.pathname.startsWith("/transaction")
                ) {
                    const responseClone = networkResponse.clone();
                    caches
                        .open(CACHE_NAME)
                        .then((cache) =>
                            cache.put(event.request, responseClone),
                        );
                }
                return networkResponse;
            })
            .catch(() => {
                return caches
                    .match(event.request)
                    .then((cached) => cached || caches.match("/offline.html"));
            }),
    );
}
```

**Technical Analysis:**

- Response HTML `/transaction` (dashboard kasir) **berisi data tenant/user** (produk, harga, nama cabang, bahkan mungkin CSRF token dari meta).
- `cache.put` tidak menyertakan variant key per user/tenant; fallback `.catch` akan mengambil HTML cache yang **dibuat user lain** jika URL same dan cache belum di-evict.
- Cache Storage **tidak** dihapus saat logout (`activate` hanya menghapus cache key berbeda; `clearActiveRecents` hanya localStorage).
- Pada device shared terminal, user B offline akan menerima HTML user A, dengan produk/harga tenant A.

**Root Cause:** Cache race antara navigasi HTML dan autentikasi; tidak ada partitioning.

**Failure Scenario:** Kasir A buka `/transaction` → SW cache. Logout. Kasir B (tenant lain) buka `/transaction` saat offline → SW kembalikan HTML A → data tenant A tampil dan mungkin `window.__APEIRON_BOOT__` A.

**User Impact:** Kebocoran lintas tenant nyata; operasi kasir B dapat membuka cart A.

**Business Impact:** Insiden isolasi tenant (P0 jika dipicu). Saat ini dipicu oleh kondisi offline+shared kiosk, jadi P2.

**Recommended Remediation:** Jangan cache HTML ber-autentikasi; hapus kondisi `/transaction`/atau cache response per-header `Vary`/nama cache. Minimal: ketika `offline.html` dipakai, jangan gunakan HTML cache lama dari `/transaction`; pada logout (`sw.js` message) `caches.delete('pos-html-*')`.

**Regression Risk:** Medium (offline fallback UX).

---

## SECTION 6 — POST-WAVE 11 REGRESSION REPORT

| Area                    | Verdict            | Bukti / Catatan                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| ----------------------- | ------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **`wire:navigate`**     | **PASS WITH RISK** | Passing normal: `app.js:260-265` sinkronisasi tema pada semua event; `sidebar-persistence.js:84-94` menyimpan scroll pada `navigating` dan memulihkan pada `navigated` (dengan `requestAnimationFrame` + guard jarak ≤2px). **Risiko terkonfirmasi:** `endNav()` hanya dipanggil pada `livewire:navigated` (F-03); kegagalan navigasi meninggalkan `navigating=true` (pointer-events-none + interval). Listener global tidak dibersihkan, tetapi karena `wire:navigate` mempertahankan `document`, akumulasi tidak terbukti. Runtime tidak diuji.                                                                                                                                                                                                                                   |
| **Delayed `@if` Modal** | **PASS WITH RISK** | Modal yang muncul setelah kondisi `@if` true (mis. `manual-discount-modal.blade.php:2`, `variant-modal.blade.php:2`) tidak di-render server saat halaman dimuat; mereka baru dibuat setelah state Livewire berubah. `<x-ui.modal :open="true">` dipakai, jadi state awal true saat komponen baru di-mount; `x-init` lalu set `body.overflow='hidden'` dan `x-trap`. Ini benar. **Risiko:** `x-teleport="body"` membersihkan isi teleport saat komponen di-destroy, dan `close-modal.window` yang dikirim handler modal lain dapat tidak cocok; scroll lock memakai `$cleanup` yang dapat memicu F-12 saat modal lain masih terbuka. ALpine lifecycle untuk modal delayed tidak punya test khusus. Runtime tidak diuji.                                                              |
| **`commandPalette.js`** | **PASS**           | File `resources/js/components/commandPalette.js` lazy? → tidak, ia di-`import` statis di `app.js:3` dan didaftarkan sebagai `Alpine.data('apeironCommandPalette', commandPalette)`. Fetch lazy `/navigation/command-palette` saat `openPalette()` (catch bolong → items kosong). State dibagikan via `window.apeironCommandPalette` sebagai factory; template memakai `x-data="window.apeironCommandPalette ? window.apeironCommandPalette(...) : {fallback}"`, jadi tidak ada duplikasi berbasis teks. Recents dipartisi tenant+user (DOS/tenant). `x-trap` + `Esc` + focus restore lengkap. **Catatan:** tidak lazy-load script (hanya payload yang lazy), sehingga klaim "lazy-loaded" hanya untuk data.                                                                         |
| **`erpChart.js`**       | **PASS WITH RISK** | Lifecycle lengkap: `loadEcharts` singleton promise, `ResizeObserver`, `MutationObserver` (class pada `html`), subscribe `Livewire.on('update-chart-{id}')` (menyimpan unsub), `destroy()` men-disconnect semua. **Risiko:** (1) `update-chart-*` didaftarkan **setelah** `setOption`; listener tidak selalu di-unsubscribe bila komponen dihancurkan sebelum `loadEcharts` resolve (jarang). (2) `erpChart` di `app.js` adalah **proxy** yang meng-`Object.assign(this, instance)`; panggilan `init()` dari proxy bisa membuat dua `init`? Tidak — instance tidak dipanggil `init()` dua kali karena `init()` hanya di proxy. (3) `applyDesignTokens` tidak memakai `aria:{enabled}` → a11y (F-20). (4) `areaStyle` menimpa `areaStyle` kustom user pada dark. Runtime tidak diuji. |
| **`twMerge`**           | **PASS**           | Override memoisasi di `AppServiceProvider.php:254-302` mengganti `ComponentAttributeBag::twMerge` / `twMergeFor` dengan cache statis per-worker (reset > 2000 entri) yang memanggil `TailwindMerge::instance()->merge()`. Prioritas: base classes dari komponen + `$existing` (user) → menghasilkan user override (benar). Guard `whereDoesntStartWith('x-model')` di modal mencegah atribut `x-model` tercampur. Tidak ada konflik yang ditemukan. Cache key `base\0extra` satu arah. **Risiko minor:** cache per-worker (PHP-FPM) bisa melayani kode lama setelah deploy sampai worker restart (stale cache) → perlu `php artisan optimize:clear`/restart.                                                                                                                        |

**Catatan umum:** Semua verdict "WITH RISK" tidak dapat dicap PASS murni tanpa runtime verification. Verdict PASS untuk `twMerge` berarti substansi benar, bukan bebas risiko deployment.

---

## SECTION 7 — CROSS-CUTTING ROOT CAUSE ANALYSIS

### RC-1 — Kontrak kesalahan Livewire ↔ Alpine tidak evergreen

**Gejala turunan:** F-04 (checkout silent), juga pada KDS (F-19), dan pola serupa di modul lain jika ada.
**Akar:** `wire.call()` dipakai sebagai Promise "berhasil JS", sementara keberhasilan/penolakan bisnis diekspresikan sebagai `addError`. Tidak ada lapisan adapter yang menyatukan `$errors` ke UI Alpine. Di test e2e, penolakan tidak diuji (hanya happy path + offline).

### RC-2 — Lifecycle SPA berbasis event global tanpa teardown kontraktual

**Gejala turunan:** F-03 (navigasi terkunci), F-10 (directives ganda), dan ketergantungan pada `document.addEventListener` di `erp-motion.js:528-535`, `app.js:260-265`, `sidebar-persistence.js:84-89`.
**Akar:** Tidak ada `NavigationLifecycleController` tunggal yang memegang init/dispose; tiap modul memasang listener sendiri dan tidak ada registry yang menghapus saat `navigating`. Sebagian listener di `document` memang aman (survive), tetapi kelotokan penanganan error membuat state mesinnya rapuh.

### RC-3 — Offline queue tanpa status machine per-record

**Gejala turunan:** F-01, F-02, F-05, F-18.
**Akar:** Satu "queue" tetap dianggap array payload, tanpa model record `pending | syncing | failed | quarantined | synced`; tidak ada read-back atau transaction commit contract; tidak ada purge/persist policy per-user; SW cache tidak menyapa endpoint offline. Solusi: satu service queue dengan state machine, event bus (`offline-queue-updated` sudah ada), dan UI yang menampilkan failed items.

### RC-4 — Design token drift tidak tertutup lint

**Gejala turunan:** F-06, F-07, F-22 (dan F-23).
**Akar:** `FrontendHygieneGuardrailTest.php` hanya memeriksa `text-[#...]`/`bg-[#...]` dan `placeholder-slate-`. Ia tidak menangkap `bg-[var(--chrome-surface)]`, `gray-*`, `border-t-gray-*`, `ring-inset-0`, duplicate `@theme`, atau `bg-primary/90` alpha override. Build tidak muncul di working tree sehingga reviewer tidak bisa verifikasi. Solusi: perluas guardrail + forbid arbitrary value dengan `var(`.

### RC-5 — `x-ui.modal` mengelola `body.overflow` secara global non-reference-counted

**Gejala turunan:** F-12.
**Akar:** Setiap modal menulis ke `document.body.style.overflow` tanpa counter / stack. Modal bersarang (checkout → manual discount → supervisor pin) dapat membuka scroll saat salah satu ditutup. `x-trap.noscroll` juga menjadi pertemuan yang sama. Solusi: `useScrollLock()` singkat (counter statis) menggantikan penulisan langsung.

### RC-6 — Bootstrap JS terbelah dua lokasi (module vs inline `@assets`)

**Gejala turunan:** F-04 (`checkout-modal` scripts via `@assets`), F-10 (`app.js`), `erp-motion.js`.
**Akar:** Logika aplikasi sebagian di Vite bundle, sebagian di `@assets` inline per-komponen. Registrasi Alpine global bisa terjadi saat `window.Alpine` belum ada, sehingga jatuh ke guard `document.addEventListener('alpine:init')` (bisa bolong jika script dieksekusi setelah event sudah terjadi: `document.readyState` != loading). Ini sudah ditangani `if (window.Alpine) register... else addEventListener`, tetapi tiga sumber berbeda meningkatkan risiko tidak jalan.

### RC-7 — Error/states tidak seragam lintas partial POS

**Gejala turunan:** F-24, F-19, F-14 (empty/loading), KDS badge static F-25.
**Akar:** Tidak ada "contract" komponen (loading/error/empty/permission) yang di-enforce; tiap partial mengarang state sendiri. Menyebabkan UX inconsistent (id vs en).

---

## SECTION 8 — REMEDIATION ROADMAP

Urutan berdasarkan dampak bisnis → keamanan → integritas data → disrupt workflow → dependensi arsitektur → risiko regresi → kompleksitas.

### PHASE 0 — Critical Containment (lakukan segera, minggu ini)

| Task ID | Finding | Action                                                                                                         | Priority | Dependencies     | Acceptance Criteria                                                                                                          |
| ------- | ------- | -------------------------------------------------------------------------------------------------------------- | -------- | ---------------- | ---------------------------------------------------------------------------------------------------------------------------- |
| T-0.1   | F-03    | Tambah fallback `endNav()` pada timeout 10s + listener `livewire:navigate-failed`/`pagehide`                   | P1       | —                | Test e2e: mock network fail pada navigasi → `#main-content` tidak memiliki `pointer-events-none` dan bisa diklik setelah 10s |
| T-0.2   | F-04    | Sinkronkan `$errors.cart` ke `errorMsg` checkout setelah `wire.call`; jangan lepas `submitting` hingga selesai | P1       | T-0.1 (diagnosa) | Test e2e: submit saat shift tertutup → modal menampilkan pesan, tombol tidak klik-ganda                                      |
| T-0.3   | F-11    | Ubah F5 agar tidak menyelesaikan transaksi; tambah guard target input & modal terbuka                          | P2       | —                | E2E: tekan F5 tidak memanggil `fastCashPay`                                                                                  |
| T-0.4   | F-01    | Ubah `enqueueOrder` resolve di `tx.oncomplete`; read-back sebelum menutup modal                                | P1       | —                | Unit IndexedDB: abort transaksi → Promise reject; modal tetap terbuka                                                        |

### PHASE 1 — Core Reliability (2–3 minggu)

| Task ID | Finding   | Action                                                                                | Priority | Dependencies | Acceptance Criteria                                                                           |
| ------- | --------- | ------------------------------------------------------------------------------------- | -------- | ------------ | --------------------------------------------------------------------------------------------- |
| T-1.1   | F-02      | Rombak sinkronisasi jadi per-item / chunk ≤5 + status `failed` + backoff jitter       | P1       | T-0.4        | E2E: 1 invalid + 1 valid → valid tersinkron, invalid tetap di queue berstatus failed          |
| T-1.2   | F-05/F-15 | Purge IDB + Cache Storage saat logout; tambah tombol "Hapus antrean offline"          | P2       | T-1.1        | E2E: logout lalu login user lain → tidak ada record pending asing                             |
| T-1.3   | F-18      | Hentikan caching HTML `/transaction`; pakai `/offline.html` generik tanpa data tenant | P1       | —            | SW test: navigasi offline ke `/transaction` menampilkan `/offline.html`, bukan HTML user lain |
| T-1.4   | F-17      | Versioning SW otomatis saat build (inject hash)                                       | P2       | —            | Build baru mengganti `CACHE_NAME`; tidak ada stale asset setelah deploy                       |
| T-1.5   | F-12      | Ganti `body.overflow` langsung dengan `scrollLock` counter stack                      | P2       | —            | Modal bersarang: menutup satu tidak mengaktifkan scroll saat modal lain masih terbuka         |

### PHASE 2 — Architecture & Consistency (3–4 minggu)

| Task ID | Finding | Action                                                                                                                   | Priority | Dependencies | Acceptance Criteria                                              |
| ------- | ------- | ------------------------------------------------------------------------------------------------------------------------ | -------- | ------------ | ---------------------------------------------------------------- |
| T-2.1   | F-06    | De-duplikasi blok `@theme inline` di `tokens.css:489-506`                                                                | P2       | —            | `grep -c` tiap token = 1; visual diff dark/light nol             |
| T-2.2   | F-07    | Ganti `bg-[var(--chrome-surface)]`, `border-t-gray-*`, `ring-inset-0`, `editorial-surface #09090b` dengan token semantik | P2       | T-2.1        | Perluas `FrontendHygieneGuardrailTest` → 0 violation (new test)  |
| T-2.3   | F-08    | Ubah rendering tooltip/chart ke `textContent`/`createElement`                                                            | P2       | —            | Test Playwright: label `<img onerror=alert(1)>` tidak dieksekusi |
| T-2.4   | F-19    | Perbaiki `wire:target` KDS ke hook metode (`claim`), tambah `wire:loading.attr="disabled"` yang sesuai                   | P2       | —            | E2E KDS: double-click tidak membuat 2 request                    |
| T-2.5   | F-10    | Satukan bootstrap Alpine di satu entry (`app.js`); hapus duplikasi listener                                              | P3       | —            | Hanya satu tempat registrasi directive; tidak double             |
| T-2.6   | RC-6    | Pusatkan `@assets` modal checkout ke modul JS testable                                                                   | P2       | —            | Modul unit-testable; tidak ada logika di Blade inline            |

### PHASE 3 — UX & Accessibility (2–3 minggu)

| Task ID | Finding | Action                                                                   | Priority     | Dependencies              | Acceptance Criteria                                             |
| ------- | ------- | ------------------------------------------------------------------------ | ------------ | ------------------------- | --------------------------------------------------------------- | --- | ----------------------------------- |
| T-3.1   | F-11    | Cheat-sheet shortcut dari satu konfigurasi; sinkron F2/F4/F5/F8/F9/Esc   | P2           | T-0.3                     | Screenshot: bar & tray nampilkan set sama                       |
| T-3.2   | F-20    | Aktifkan `aria.enabled` pada ECharts / tambahkan ringkasan tabel sr-only | P2           | —                         | Axe tidak menemukan `role=img` tanpa label pada chart           |
| T-3.3   | F-25    | Badge connection KDS dinamis (`connected                                 | reconnecting | offline`) dari Echo state | P3                                                              | —   | E2E: matikan Echo → badge "Offline" |
| T-3.4   | F-24    | Standarisasi bahasa checkout (ID/EN konsisten)                           | P3           | —                         | Copy review sign-off                                            |
| T-3.5   | F-13    | Guard resize/zoom `isMobile`; overlay x-cloak & aria-hidden              | P2           | —                         | 768px viewport: overlay dan sidebar tidak menutupi konten salah |
| T-3.6   | F-14    | Lazy/pagination grid katalog + `x-show` cache                            | P2           | —                         | Katalog 300 produk render < 2s (devtools)                       |

### PHASE 4 — Performance & Refinement (berkelanjutan)

| Task ID | Finding   | Action                                                                 | Priority | Dependencies | Acceptance Criteria                                             |
| ------- | --------- | ---------------------------------------------------------------------- | -------- | ------------ | --------------------------------------------------------------- |
| T-4.1   | F-26      | Posisi tooltip pakai `requestAnimationFrame`/cache lebar               | P3       | —            | Tidak ada force reflow per mousemove (Performance panel)        |
| T-4.2   | F-27      | Hindari double animation modal (`x-gsap-modal` vs `x-transition`)      | P3       | —            | Satu animasi per modal                                          |
| T-4.3   | F-21      | Ganti universal font selector dengan `body` + inherit; ikon di-exclude | P3       | —            | Audit type scale bisa diverifikasi                              |
| T-4.4   | F-09/F-16 | `@js()` untuk x-data; unit test CSP connect-src                        | P2       | —            | Tidak ada inline Blade di `x-data`; QZ test lulus di CSP strict |
| T-4.5   | F-22/F-23 | Hapus legacy alias & duplicate focus class                             | P3       | T-2.2        | Blade grep 0 `text-apeiron-*` baru                              |

> **Prinsip roadmap:** Fase 0–1 tidak butuh redesign; semua perbaikan terlokalisasi. Tidak ada rekomendasi redesign besar. T-2.1/T-2.2 harus didahulukan sebelum visual QA berikutnya.

---

## SECTION 9 — FINAL AUDIT VERDICT

### Keputusan: **CONDITIONALLY PRODUCTION READY**

### Alasan

1. **Tidak ada temuan P0** dalam audit ini.
2. Terdapat **4 temuan P1** yang secara langsung memengaruhi alur uang/keandalan pada POS:
    - **F-01** — checkout offline dapat menandai sukses padahal record tidak tersimpan (kehilangan transaksi tunai).
    - **F-04** — kegagalan checkout tidak terlihat di modal → operator bingung/retry.
    - **F-02** — sinkronisasi offline all-or-nothing tanpa recovery per-item (backlog menumpuk).
    - **F-03** — navigasi gagal mengunci UI (pointer-events-none) hingga reload.
3. Sebagian besar area lain **memadai untuk operasional** (design system token, offline queue multi-tenant, KDS polling, printing fallback, POS ergonomics touch-target).
4. Risiko security: **tidak ada eskalasi kritis sekarang**, tetapi F-08 & F-18 merupakan potensi P0 **bila** dipicu oleh data user-controlled / shared kiosk offline.

### Syarat minimum sebelum menyatakan PRODUCTION READY

Wajib dipenuhi & diverifikasi (runtime, bukan hanya kode):

1. **F-01 & F-04 diselesaikan** dan diuji dengan skenario IndexedDB abort + server menolak order.
2. **F-02 & F-18 diselesaikan** (status per-item sync; SW tidak men-cache HTML tenant lain).
3. **F-03 terselesaikan** (navigasi gagal selalu recover; tidak ada state lock permanen).
4. **E2E suite** `tests/e2e/accessibility.spec.ts` + `06-offline-pos-resilience.spec.ts` **hijau** (tidak boleh hanya happy path).
5. **`FrontendHygieneGuardrailTest` diperluas** + 0 violation; `vite build` dikompilasi & di-commit artifact/hash.
6. **Verifikasi visual manual** 6 breakpoint (1920/1440/1280/1024/768/390) untuk dashboard, POS, KDS, transaction history, inventory ledger.
7. **Pembersihan cache deployment** (twMerge per-worker, SW versioning) dinyatakan di runbook.

Hingga syarat di atas terpenuhi, status tetap **CONDITIONALLY PRODUCTION READY** — boleh digunakan untuk staging/pilot, **tidak** untuk rollout produksi penuh.

### Residual Risks & Yang Belum Terverifikasi

- **Runtime/Browser:** Semua temuan visual, responsive, dan focus/ARIA activation **belum** diverifikasi di browser nyata. Tidak ada pengukuran LCP/INP/CLS aktual.
- **Compiled CSS:** `public/build` tidak ada → semua klaim token/Tailwind hanya statis.
- **Coverage:** `ui/*` (button, badge, icon, kbd), ERP Blade non-navigasi, dan sebagian partial POS belum deep-inspected. Journeys e2e 01–05 tidak dibaca penuh.
- **Livewire 4 semantics:** `wire:target="method(arg)"` (F-19) dan `wire:navigate` failure event perlu verifikasi versi dokumen.
- **Data integrity offline:** perilaku `/pos/offline/sync` Laravel belum diperiksa (backend, di luar scope frontend) — F-02 adalah _asumsi_ kontrak server yang harus dikonfirmasi.

### Catatan Integritas Audit

- Audit **tidak** mengubah kode proyek. Satu-satunya file yang dibuat adalah laporan ini.
- Semua nomor baris mengacu pada snapshot working tree saat sesi berjalan dan dapat bergeser bila file berubah.
- Temuan bertanda **SUSPECTED** (F-09) **tidak** diklaim sebagai bug terbukti.
- Verdict regresi Wave 11 adalah **PASS / PASS WITH RISK** berdasarkan static analysis; klaim PASS murni untuk `twMerge` karena substansinya benar, bukan karena sudah diuji runtime.

---

_Laporan disusun sebagai bagian dari INDEPENDENT FORENSIC FRONTEND AUDIT V2.0 — mode READ-ONLY._
