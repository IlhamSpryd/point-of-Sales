# LAPORAN AUDIT FORENSIK NAVIGASI, ISOLASI VERTIKAL & TABLE MANAGEMENT — APEIRON POS

> Dokumen ini adalah audit independen dalam **mode READ-ONLY**. Tidak ada source code, konfigurasi, dependency, atau database yang diubah. Satu-satunya artefak baru adalah dokumen Markdown ini.

---

## SECTION 1 — AUDIT EXECUTION SUMMARY

### 1.1 Identitas Repositori & Kondisi Git

| Item                               | Nilai                                                                                                                                                                                                           |
| ---------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Workspace root                     | `/home/ilhamspryd/Projects/apeironSystem`                                                                                                                                                                       |
| Repository root (aplikasi Laravel) | `/home/ilhamspryd/Projects/apeironSystem/point-of-Sales`                                                                                                                                                        |
| Branch                             | `main`                                                                                                                                                                                                          |
| HEAD                               | `c9f9fa22` (working tree)                                                                                                                                                                                       |
| Working tree                       | **TIDAK bersih** sejak sebelum audit: 10 file termodifikasi pre-existing + file laporan audit frontend sebelumnya (lihat lampiran `.s` 1.2 di laporan frontend). **Tidak ada file yang diubah oleh audit ini.** |
| Arsitektur framework               | Laravel 13 + Livewire 4.4 + Alpine 3 + Tailwind 4                                                                                                                                                               |
| Tipe sistem                        | Multi-tenant SaaS POS/ERP, multi-cabang, dual-vertical (F&B/Retail/Hybrid)                                                                                                                                      |

> **Batas validitas:** Analisis dilakukan terhadap _working tree aktual_. Bila `HEAD` bergeser setelah audit, nomor baris dapat berubah. Karena `app/Enums/KitchenStation.php`, `app/Livewire/Kds/Board.php`, `resources/views/livewire/pos/partials/product-grid.blade.php` berada dalam keadaan modified, file tersebut dibaca pada versi working tree.

### 1.2 Skill Discovery

Sumber dibaca: `APEIRON_AI_SKILLS_INDEX.md` (root) dan direktori `.agents/skills/`.

| Skill                                                                        | Lokasi            | Berhasil Dibaca       | Relevansi                                            | Digunakan                              |
| ---------------------------------------------------------------------------- | ----------------- | --------------------- | ---------------------------------------------------- | -------------------------------------- |
| `apeiron-tall-frontend-standards`                                            | `.agents/skills/` | ✅ (penuh)            | Rubrik kontrol frontend/navigation lifecycle         | ✅ sebagai rubrik (teardown, wire:key) |
| `livewire-development`                                                       | `.agents/skills/` | ✅ (penuh)            | Semantik Livewire 4 (`wire:navigate`, `wire:target`) | ✅                                     |
| `frontend-ui-engineering`                                                    | `.agents/skills/` | ✅ (penuh)            | A11y & state management checklist                    | ✅ (ringan)                            |
| `laravel-best-practices`, `security-and-hardening`, `testing-best-practices` | index             | ❌ tidak dibaca penuh | Authorization/multi-tenancy/testing                  | Prinsip diterapkan manual              |
| `audit-context-building`, `differential-review`                              | index             | ❌                    | Pemetaan audit                                       | Tidak dipakai sebagai file             |

Tidak ada skill khusus "navigation" atau "multi-tenancy" tersedia. Keterbatasan ini dicatat secara eksplisit; kerangka audit dibangun manual berbasis source code.

### 1.3 Tooling yang Tersedia & Aman

| Tool                                        | Status              | Penggunaan dalam audit                                                           |
| ------------------------------------------- | ------------------- | -------------------------------------------------------------------------------- |
| `php artisan route:list --json`             | ✅ dijalankan       | Inventaris seluruh route (read-only, tidak menyentuh DB)                         |
| `vendor/bin/phpunit` via `php artisan test` | ✅ dijalankan       | 3 suite relevant (Table isolation, Navigation governance, Vertical) — semua PASS |
| Grep/glob static inspection                 | ✅                  | Seluruh tracing wajib                                                            |
| Browser runtime                             | ❌ tidak dijalankan | Tidak ada klaim visual/responsive runtime                                        |

`route:list` dijalankan dan menghasilkan `/tmp/routes.json` (dibuang setelah analisis; bukan bagian repo). Tidak ada HTTP request ke production; tidak ada manipulasi role/tenant/Database.

### 1.4 Metodologi

Empat lapisan (Recon → End-to-End Trace → Failure Investigation → Evidence Validation) dijalankan berurutan. Setiap temuan diklasifikasikan `VERIFIED` (runtime) / `CODE-CONFIRMED` (tracing) / `SUSPECTED` / `UNVERIFIED`. Bukti runtime diperoleh untuk klaim isolasi kutip (lihat 1.5).

### 1.5 Bukti Runtime yang Benar-Benar Dijalankan

```
$ php artisan test tests/Feature/TableManagement/BranchTableIsolationTest.php
 Tests: 5 passed (24 assertions)   ← TC-01 tenant isolation, TC-02 branch isolation,
                                     TC-03 forged table id, TC-04 cross-branch FK,
                                     TC-05 per-branch numbering

$ php artisan test tests/Feature/Navigation/NavigationGovernanceTest.php \
                   tests/Feature/Vertical/Wave7DualVerticalOnboardingAndNavigationTest.php
 Tests: 9 passed (224 assertions)  ← G1–G6 governance + dual-vertical visibility & /kds 403
```

Ini mengubah sejumlah klaim dari "CODE-CONFIRMED" menjadi "VERIFIED" pada pilar Table Management branch/tenant isolation dan governance navigasi. Yang **tidak** dibuktikan oleh test tersebut dicatat sebagai gap (SECTION 12).

---

## SECTION 2 — EXECUTIVE VERDICT

| #   | Aspek                      | Penilaian                                      | Alasan & Bukti                                                                                                                                                                                                                                                                                                                                               |
| --- | -------------------------- | ---------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| 1   | Navigation architecture    | **GOOD**                                       | Registry `config/navigation/domains/*.php` → `NavigationRegistry` → `NavigationVisibilityResolver` adalah _single source of truth_ nyata: sidebar, L2 sub-nav, breadcrumb, command palette semuanya diproyeksikan dari satu algoritma. Bukan menu hardcode tersebar.                                                                                         |
| 2   | Route discoverability      | **GOOD**                                       | Dari 75 route yang dideklarasikan registry, **100% ada** di routing table (0 phantom). Sebaliknya, uji reverse terhadap seluruh GET route staff menemukan **0 orphan sejati** setelah klasifikasi contextual.                                                                                                                                                |
| 3   | Sidebar integrity          | **GOOD**                                       | Registry-driven, tenant/branch-aware via resolver; hub dirender bila ≥1 page visible (Hukum R-4). Tidak ada item hardcode di `navigation.blade.php`.                                                                                                                                                                                                         |
| 4   | Sub-navigation consistency | **GOOD**                                       | `module-sub-nav.blade.php` dirender dari `visiblePagesFor()`; legacy `partials/sub-nav/*` adalah _thin wrapper_ ke registry (tidak drift). L2 otomatis disembunyikan bila ≤1 page (R-5).                                                                                                                                                                     |
| 5   | Command Palette integrity  | **ACCEPTABLE**                                 | Endpoint `/navigation/command-palette` memakai `resolver->commandPaletteItems($user)` (terotorisasi). **Namun positif cache TTL 120s dengan key `t{tenant}:s{store}:u{user}` — tidak memuat role/entitlement** → stale window bila role/capability berubah (CACHE-001, P2). Recents _di-validasi ulang_ terhadap item saat ini (baik).                       |
| 6   | Breadcrumb accuracy        | **GOOD**                                       | `breadcrumbsForRoute()` dirender dari registry; tes G-6 membuktikan terminasi & "zero 403 dashboard link" untuk 10 role.                                                                                                                                                                                                                                     |
| 7   | Vertical isolation         | **ACCEPTABLE**                                 | `vertical:fnb` middleware server-side mengembalikan 403 untuk retail (dibuktikan untuk `/kds`). **Tetapi** halaman admin `/tables` hanya dijaga `vertical:fnb` + `role`, **tanpa `enforce.entitlement:table_management`** walau registry mengiklankan entitlement itu (VERT-001, P2).                                                                        |
| 8   | RBAC consistency           | **ACCEPTABLE**                                 | G-2 memverifikasi paritas `roles` registry vs `role:` middleware (PASS). **Namun** `NavigationVisibilityResolver::passesRole()` membuka bypass Owner/Admin kecuali `isPrivilegedExcluded`; kasus tepi (list role non-Owner yang dikecualikan) tidak tertutup tes. `canViewConsolidatedStores` Owner-only tapi Manager dapat "switch" (lihat BRANCH-001, P3). |
| 9   | Entitlement enforcement    | **NEEDS IMPROVEMENT**                          | `EnforceEntitlement` middleware ada dan dipakai untuk banyak route, **tetapi tidak di `/tables`**. `CapabilityManager` (pemeta `fnb.table_management` → entitlement) **tidak dipakai oleh route/policy mana pun** — hanya dataset generator. Enforcement Table Management ada di POS (`isTablesEnabled`) tapi tidak di halaman admin.                        |
| 10  | Tenant isolation           | **EXCELLENT**                                  | `TenantScope` fail-closed; TC-01 membuktikan read/update/delete/order cross-tenant ditolak (403/404) + FK komposit.                                                                                                                                                                                                                                          |
| 11  | Branch isolation           | **EXCELLENT**                                  | `StoreScope` fail-closed (`WHERE 1=0` bila store null); TC-02 & TC-04 membuktikan manipulasi/baca lintas cabang ditolak; FK komposit `(tenant_id,store_id,table_id)` menolak injeksi raw.                                                                                                                                                                    |
| 12  | Cache consistency          | **ACCEPTABLE**                                 | Vertical cache key `t{tenant}:s{store}` benar (vertical hanya bergantung tenant+store). Sidebar memo **per-request in-memory** (tidak lintas-user). `SetTenantContext` cache store list 60s — window kecil bila user-store assignment berubah. Palette cache tanpa role (CACHE-001).                                                                         |
| 13  | Table Management readiness | **PARTIALLY IMPLEMENTED / FUNCTIONALLY READY** | Lihat SECTION 6. Fitur lengkap (CRUD, QR rotate, move, merge, release) + DB integrity + isolasi terbukti. **Gap**: entitlement admin tidak ditegakkan; `viewAny` selalu `true` (UI guard hanya via vertical+role).                                                                                                                                           |
| 14  | POS Dine-In integration    | **GOOD**                                       | `activeTables` di-_double-scope_ (tenant+store) + `isTablesEnabled`; order ke meja cabang lain ditolak service + FK (TC-03/04).                                                                                                                                                                                                                              |
| 15  | Automated test coverage    | **GOOD**                                       | Guardrail kuat: G1–G6, branch isolation TC01–05, dual-vertical. **Gap**: tidak ada tes `/tables` HTTP 403 untuk retail/hybrid-tanpa-entitlement; tidak ada tes branch-switch state; tidak ada tes parity route→navigation otomatis penuh.                                                                                                                    |

**Ringkasan:** Fondasi information architecture & isolasi data **kuat dan terbukti runtime**. Masalah nyata bukan "fitur hilang", melainkan **drift enforcement entitlement** (VERT-001) dan **teknik cache/stale window** (CACHE-001), plus celah guardrail (TEST-001/002). **Tidak ada P0/P1** yang ditemukan.

---

## SECTION 3 — ARCHITECTURE MAP

```mermaid
flowchart TD
    A[routes/*.php<br/>middleware: auth, tenant.context, role:, vertical:, enforce.entitlement:] --> B[Route target<br/>Controller / Livewire / resource]
    C[config/navigation/domains/*.php] --> D[NavigationRegistry<br/>byId / byRoute / pagesByHub]
    D --> E[NavigationVisibilityResolver]
    F[TenantContext<br/>tenant/company/store] --> E
    G[EntitlementGateInterface] --> E
    H[User.role / hasPermission] --> E
    E --> I[sidebar]
    E --> J[subNavForRoute]
    E --> K[breadcrumbsForRoute]
    E --> L[commandPaletteItems]
    I --> M[layouts/navigation.blade.php]
    J --> N[erp/module-sub-nav]
    K --> O[erp/context-breadcrumbs]
    L --> P[GET /navigation/command-palette -> Cache 120s]
    B -.->|fail-closed| Q[TenantScope]
    B -.->|fail-closed| R[StoreScope]
    B -.->|vertical:fnb| S[EnsureVerticalCapability]
    B -.->|enforce.entitlement| T[EnforceEntitlement]
```

**Catatan:** Panah `.->` putus-putus menandai enforcement yang _ada tetapi tidak diterapkan pada semua jalur_. Bukti: `vertical:` diterapkan di `/tables` (sales.php:80), tetapi `enforce.entitlement:` **tidak** diterapkan di `/tables`.

---

## SECTION 4 — REPOSITORY & AUDIT COVERAGE

| Subsystem | Files Found | Files Inspected | Deep Inspection | Remaining Gap |
|---|---:|---:|---|---|
| Navigation registry (`app/Platform/Navigation/`) | 4 (`NavigationRegistry`, `NavigationNode`, `NavigationVisibilityResolver`, `NavigationController` di Http) | 4 | DEEP | — |
| Navigation domain config (`config/navigation/domains/`) | 4 (`core`, `operations`, `finance_insights`, `settings`) | 4 | DEEP | `warehouse`/`admin` domain bila ada — hanya 4 file ditemukan |
| Navigation Blade (`layouts/navigation`, `erp/module-sub-nav`, `erp/context-breadcrumbs`, `ui/command`, `erp/command-palette`, `ui/header-search`) | 6 | 6 | DEEP | Notifikasi, breadcrumbs varian modul — INSPECTED |
| Command Palette JS (`resources/js/components/commandPalette.js`) | 1 | 1 | DEEP | — |
| Routes (`routes/*.php`) | 9+ | semua diberi `route:list --json` + grep for tables/hr/invitations | DEEP (ke seluruh permukaan) | Detail action phone/driver dll INSPECTED |
| Table artifacts (`Controllers`, `Services`, `Models`, `Requests`, `Policy`, `migrations`, `views/tables/*`, tests) | ~20 | ~18 | DEEP | `TableSession` traversal parsial |
| Store/branch context (`SetTenantContext`, `StoreSwitchController`, `StoreResolver`, `branch-switcher`) | 4 | 4 | DEEP | `CompanyContext` INSPECTED |
| Authorization (`TablePolicy`, `VisibleResolver`, `RoleMiddleware`, `CapabilityManager`, `EnforceEntitlement`, `EnsureVerticalCapability`) | 7 | 7 | DEEP | `AbilityEvaluator` INSPECTED |
| Migrations tables/orders constraint | 4 | 4 | DEEP | — |
| Tests (navigation, table, vertical) | ~10 | 4 dibaca penuh + 3 suite dijalankan | DEEP | Test lain tidak dijalankan (diluar scope; tidak memutasi) |

**Status:** DEEP untuk seluruh pilar kritikal. Tidak ada klaim coverage 100%; phone-driver detail action, `TableSession` lifecycle, dan `Company` context tidak dikupas sedalam pilar utama (dinyatakan sebagai gap, bukan dipakai untuk klaim).

---

## SECTION 5 — COMPLETE ROUTE–NAVIGATION PARITY MATRIX

### 5.1 Executive parity summary (dihasilkan dari route:list + registry)

```
PHANTOM_REGISTRY_ROUTES=0     ← semua node registry punya route nyata
EXISTING_REGISTRY_ROUTES=75   ← 75 route registry valid
REAL_ORPHAN_CANDIDATES=2      ← hr.index (301 redirect, bukan orphan), users.invitations.index (dapat diakses dari tab /users)
```

Setelah verifikasi deps:
- `hr.index` (`GET /hr`) → **301 redirect** ke `hr.employees.index` (bukan fitur, bukan orphan).
- `users.invitations.index` (`GET /users-invitations`) → ditautkan dari halaman `/users` (tab) → **CONTEXTUAL BY DESIGN**, bukan orphan.

**Kesimpulan: 0 orphan sejati, 0 dead link.**

### 5.2 Matriks per modul

| Route | Module | Vertical | Classification | Sidebar | Sub-Nav | Palette | Breadcrumb | Guard | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| `dashboard` | Core | shared | Primary | ✅ | — | ✅ | ✅ | `role:Owner,Manager` | OK |
| `transaction.create` | Core (POS) | shared | Primary | ✅ | — | ✅ | ✅ | `role:Owner,Manager,Kasir,Waiter` | OK |
| `orders.index` / `orders.show` | Frontline | shared | Primary / Contextual | ✅ / — | ✅ | ✅ | ✅ | `role:Owner,...,Supervisor` | OK |
| `shifts.*` | Frontline | shared | Secondary | ✅ | ✅ | ✅ (~) | ✅ | `role:Owner,Manager,Kasir,Supervisor` | OK |
| `tables.index` (admin) | Frontline | **fnb** | Secondary (exclusive) | ✅ (fnb only) | ✅ | ✅ | ✅ | `role:Owner,Manager` + `vertical:fnb` | **VISIBILITY OK / ENTITLEMENT DRIFT** (VERT-001) |
| `tables.{create,edit,show,destroy,rotate-qr,release,move,merge,regenerate-token}` | Frontline | fnb | Contextual/Action | — | — | — | — | `role:Owner,Manager` + `vertical:fnb` + Policy | OK |
| `kds.index` | Frontline | **fnb** | Secondary | ✅ (fnb only) | ✅ | ✅ | ✅ | role + `vertical:fnb` | OK |
| `products.*`, `categories.*`, `brands.*`, `units-of-measure.*` | Catalog | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role + `catalog.view` | OK |
| `inventory.modifiers` | Catalog | **fnb** | Secondary | ✅ (fnb only) | ✅ | ✅ | ✅ | role | OK |
| `retail.barcodes.*`, `retail.shelf-labels.*`, `retail.exchanges.*` | Catalog | **retail** | Secondary | ✅ (retail only) | ✅ | ✅ | ✅ | role + `catalog.view`/`sales.manage` | OK |
| `price-lists/discounts/promotions/vouchers` | Catalog | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role + `pricing.manage` | OK |
| `inventory.*` (stock, transfers, opname, adjustments, receipts, returns, ledger) | Inventory | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role + `inventory.*` | OK |
| `purchasing.*` (orders, suppliers, grns, invoices, returns) | Supply | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role | OK |
| `manufacturing.orders.index` | Supply | **fnb** | Secondary | ✅ (fnb only) | ✅ | ✅ | ✅ | role | OK |
| `sales.*`, `customers.*` | Sales | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role | OK |
| `finance.*` | Finance | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role | OK |
| `hr.*` (employees, attendance, schedules, leaves, payroll, commissions) | Workforce | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role:Owner,Manager | OK |
| `reports.*` | Analytics | shared | Secondary | ✅ | ✅ | ✅ | ✅ | role:Owner,Manager | OK |
| `stores.*`, `devices.*`, `users.*`, `roles.*`, `settings.*`, `subscription.*`, `activity-logs.*` | Settings/Admin | shared | Secondary | ✅ (pinned) | ✅ | ✅ | ✅ | role:Owner,Admin(,Manager berkondisi) | OK |
| `integrations.channel-mapping` | Settings | (cond) | Secondary | ✅ | — | ✅ | ✅ | `role:Owner,Admin,Manager` + `enforce.entitlement:omnichannel` | OK |
| `integrations.ofd-channels` | Settings | **fnb** | Secondary | ✅ (fnb) | — | ✅ | ✅ | role + `vertical:fnb` | OK |
| `erp.workflow.approvals` | Core | shared | Secondary | ✅ | — | ✅ | ✅ | role | OK |
| `hr.index` | Workforce | shared | **System redirect (301)** | — | — | — | — | role | NOT APPLICABLE |
| `users.invitations.index` | Settings | shared | **Contextual (tab /users)** | — | — | — | link dari /users | role:Owner,Admin | CONTEXTUAL BY DESIGN |
| `customer.menu.index` (`GET /menu/{token}`) | Public self-order | **fnb** | System/Public | — | — | — | — | token + entitlemen self-order | NOT APPLICABLE (public path) |
| `offline.html`, health, api, qz cert/sign, `pos.offline.sync`, midtrans webhook | — | — | System/Utility | — | — | — | — | throttle/auth | NOT APPLICABLE |

> Catatan metrik: "✅" pada Palette dihitung untuk node page yang lolos `commandPaletteItems` (hanya page/hub dengan route valid). Route action (POST/action) memang **tidak** masuk palette (bukan navigable).

---

## SECTION 6 — TABLE MANAGEMENT FORENSIC REPORT

### 6.1 Feature Existence — **IMPLEMENTED**

Artifact ditemukan dan terhubung: `TableController` (index/create/store/show/edit/update/destroy/updateStatus/updatePosition/rotateQr/release/regenerateToken/move/merge), `TableService`, `TableManagementService` (checkInTable, moveTable, mergeTables, generateProformaBill, releaseTableAfterPayment), `Table` model (scopes, QR token, route binding multi-token), `TablePolicy`, `StoreTableRequest`/`UpdateTableRequest`, migration constraint, view `resources/views/tables/*`, navigation node `nav.frontline.desk.tables`.

### 6.2 Database Integrity — **CORRECT** (VERIFIED sebagian runtime)

| Aspek | Temuan |
|---|---|
| Ownership | `tables.tenant_id` + `tables.store_id` **NOT NULL** (migration 2026_12_15_000003). |
| Composite FK | `tables(tenant_id, store_id)` → `stores(tenant_id, id)` `ON DELETE RESTRICT`. |
| Unique identity per branch | Aktiv sur `(tenant_id, store_id, table_name, table_name_uniqueness_key)`; `table_name_uniqueness_key` = **generated virtual column** (`0` saat aktif, `NULL` saat soft-deleted) — jadi uniqueness **aktif** untuk baris aktif dan membebaskan nilai untuk arsip. **Saya hampir menandai false positive**; dikoreksi setelah membaca migration `harden_soft_delete_unique_constraint_on_tables.php:51-58`. |
| Orders FK | `orders(tenant_id, store_id, table_id)` → `tables(tenant_id, store_id, id)` `ON DELETE RESTRICT ON UPDATE CASCADE`. TC-04 membuktikan raw insert mismatch store **ditolak** (QueryException). |
| `table_number` snapshot | Ada, immutable saat status `pending`/`paid` (trigger). |
| Race duplikasi | Unique index level DB menutup race antara 2 insert paralel → tidak dapat menghasilkan dua "01" aktif di cabang yang sama. |

Verdict DB: **Correct ownership model, uniqueness sesuai invariant bisnis, referential integrity kuat.**

### 6.3 Vertical Isolation — **PARTIALLY ENFORCED**

- **UI**: registry node `verticals: ['fnb']` + `entitlement: 'table_management'`; resolver menyembunyikan untuk retail (dibuktikan test `Wave7` line 185-187: `assertFalse(isVisible(tables))`).
- **Route middleware**: `Route::middleware(['role:Owner,Manager', 'vertical:fnb'])` (sales.php:80). `EnsureVerticalCapability` mengembalikan 403 bila activeVertical = retail (bukan hybrid). **Runtime dibuktikan untuk `/kds`** (`Wave7` line 211: `assertStatus(403)`), tetapi **tidak** ada tes yang memukul `/tables` untuk retail/hybrid tanpa entitlement.
- **Entitlement**: registry mengiklankan `table_management`, tetapi route `/tables` **tidak** memiliki `enforce.entitlement:table_management`. `CapabilityManager` (yang memetakan `fnb.table_management` → entitlement) tidak direferensikan oleh route/policy. → **VERT-001 (P2)**.

### 6.4 Branch Isolation — **CORRECT** (VERIFIED)

- `index()`: `$tables` dari `getFilteredQuery()` = `Table::query()` (StoreScope aktif → branch only); `$allStoreTables = Table::where('is_active', true)->...->get()` **juga** melalui StoreScope (fail-closed `WHERE 1=0` bila store null). TC-02 mengonfirmasi index tidak memuat meja cabang B.
- `move()` / `merge()`: `Table::forBranch($storeId)->whereIn(...)->lockForUpdate()` → target di cabang lain tidak ditemukan → `DomainException`. `target_table_id` defaulting `storeId = context ?? $table->store_id` benar karena meja sumber sudah di-scope cabang aktif.
- `store()`: `StoreTableRequest` hanya memvalidasi `table_name,capacity,area,is_active,operational_status` (**bukan `store_id`**), dan `AssignsStore::creating` **melempar RuntimeException** bila `store_id` tidak cocok / ambigu, atau mengisi dari context. Maka `$this->input('store_id')` pada request **tidak dapat** menyuntik store lain (tidak ada di `validated()`, dan trait menolak mismatch). → tidak ada cross-branch create.

### 6.5 All-Branches Behavior — **SAFE (fail-closed)**

- Saat mode `all`, `SetTenantContext` menyetel `storeId = null` (pada `wantsAllStores`). Untuk `AssignsStore::creating`: context store null, user-store lookup hanya bila user punya store; jika tidak, fallback tenant=1 store; jika ambigu → **throw** (`Tidak dapat menentukan store...`). Tidak ada implicit `store_id=1`.
- Listing meja di mode `all`: `StoreScope` dengan store null → `WHERE 1=0` (fail-closed) → daftar kosong, bukan data campur lintas cabang. (Catatan: ini berarti Table Management di mode All-Branches **tidak menampilkan apa pun** — konsisten dengan desain fail-closed; bukan bug.)
- Update/delete: route model binding `{table}` (qwer/secure token/id) melalui `resolveRouteBindingQuery` yang tetap tunduk `StoreScope` → pada mode `all`, binding menghasilkan 404 (tidak menemukan) — aman.

### 6.6 Authorization — **ADEQUATE**

`TablePolicy`: `viewAny` **selalu `true`** (interface route sudah dibatasi `role:Owner,Manager` + `vertical:fnb`, jadi ini dapat diterima, tetapi bergantung pada lapisan route). `create/update/delete` memerlukan role Owner/Manager + `hasStoreAccess` (tenant+store). Jadi tidak ada role lain yang bisa POST.

### 6.7 Navigation Integration — **TERINTEGRASI**

Node `nav.frontline.desk.tables` ada di hub Frontline Desk, visible untuk fnb, roles Owner/Manager, entitlement `table_management`, alias lengkap (`meja`, `table`, `dine in`). Bukan orphan.

### 6.8 POS Dine-In Integration — **CORRECT**

`activeTables` computed scope eksplisit `where('tenant_id')->where('store_id')` + `isTablesEnabled()` gate; selector hanya meja cabang aktif; `TransactionService::createTransaction` memvalidasi meja (TC-03/04). `releaseTableAfterPayment` dicek ada order unpaid (logic terlihat konsisten).

### 6.9 Final Feature Readiness

**Verdict: PARTIALLY IMPLEMENTED / FUNCTIONALLY READY WITH ONE ENFORCEMENT GAP.**

Fitur fungsional, DB benar, isolasi tenant/cabang terbukti. Tidak layak dinyatakan *FUNCTIONALLY READY tanpa catatan* karena **entitlement admin tidak ditegakkan** (VERT-001) dan `viewAny` permissive (defence-in-depth hilang bila middleware berubah).

---

## SECTION 7 — AUTHORIZATION & VERTICAL MATRIX

Role aktual dari `RoleService`/seeder: `Owner, Admin, Manager, Finance, Sales, Kasir, Waiter, Barista, Inventory, Supervisor, Cook` (CANONICAL_ROLES di resolver + role middleware). Entitlement nyata: `table_management`, `self_order`, `omnichannel`, `multi_branch_assortment`, `max_stores`.

| Role | Vertical | Capability (contoh) | Entitlement | Store Context | Navigation | Direct Access `/tables` | Expected Behavior |
|---|---|---|---|---|---|---|---|
| Owner | fnb/hybrid | `tables.view` (role), semua | table_management (jika plan) | all/specific | Sidebar ✅ | **200 (200 bila fnb)** | Manage semua cabang; **seharusnya 403 bila plan tanpa table_management** (saat ini 200 → VERT-001) |
| Manager | fnb/hybrid | role Manager | table_management (jika plan) | assigned store | Sidebar ✅ | **200 bila fnb** | Manage cabang sendiri; entitlement sama (VERT-001) |
| Kasir | any | `orders.create` | — | single store | Tidak ada | **403** (role gate) | Tidak boleh manage meja |
| Waiter | fnb | `orders.view` | — | single | Tidak ada | **403** | Order-only |
| Cook/Barista | fnb | `kds.access` | — | single | Tidak ada | **403** | KDS only |
| Inventory | any | `inventory.*` | — | assigned | Inventory hub | **403** | Tidak manage meja |
| Finance | any | `finance.*` | — | assigned | Finance hub | **403** | Tidak manage meja |
| Sales | any | `sales.*` | — | assigned | Sales hub | **403** | Tidak manage meja |
| Retail owner | retail | — | table_management NOT applicable | — | Sidebar hidden | **403** (vertical:fnb) | Ditolak (dibuktikan analog `/kds`; `/tables` belum ada tes eksplisit → TEST-001) |
| Hybrid owner | hybrid | — | tergantung plan | — | Sidebar ✅ | **200** (hybrid bypass vertical) | Bila plan tanpa table_management → **seharusnya 403**, saat ini 200 (VERT-001) |

**Enforcement matrix (fitur Table Management):**

| Feature | UI Visibility | Route Middleware | Controller | Policy | Service | Verdict |
|---|---|---|---|---|---|---|
| List tables (`index`) | fnb only | role + vertical:fnb | `authorize('viewAny')` (always true) | — | TableService (StoreScope) | **Entitlement tidak ditegakkan** |
| Create/Update/Delete | fnb only | role + vertical | `authorize` | canManage + store | AssignsStore guard | OK (role+store) |
| Move/Merge | fnb only | role + vertical | `authorize('update')` | store scope | `forBranch` lock | OK |
| Rotate/Release/Regen | fnb only | role + vertical | `authorize('update')` | store scope | service | OK |
| POS table select | fnb only | POS route | — | — | `isTablesEnabled` + double scope | OK (entitlement ditegakkan di POS) |

---

## SECTION 8 — CACHE & BRANCH SWITCH REGRESSION REPORT

| Component | Expected Behavior | Actual Implementation | Finding | Verification |
|---|---|---|---|---|
| `NavigationVisibilityResolver` | cache per (user, store), tidak bocor lintas user | `sidebarCache` in-memory per request, key `userId\|storeId`; `verticalCache` per tenant:store | OK | CODE-CONFIRMED |
| `StoreSwitchController` | validasi cabang, reset cart/table, invalidate cache | `allowedStoreIdsFor` + Gate + reset session keys + `Cache::forget` dashboard | OK (lihat BRANCH-001 minor) | CODE-CONFIRMED |
| `SetTenantContext` | store dari session/validasi server, bukan input | resolve via `StoreResolver::resolve`; caches 60s | OK, cache window kecil | CODE-CONFIRMED |
| Branch switcher (UI) | aksi penuh reload + konfirmasi cart dirty | POST form full page reload | OK (state reset penuh) | CODE-CONFIRMED |
| Command Palette endpoint | hanya item terotorisasi | `commandPaletteItems($user)` + cache `t..:s..:u..` 120s | **CACHE-001: key tanpa role/entitlement** | CODE-CONFIRMED |
| `commandPalette.js` recents | recents tidak boleh melewati authz | recents di-*filter* terhadap `this.items` (server-authorized) | OK | VERIFIED (code) |
| Sidebar refresh | ikut context terbaru | full reload pada switch → resolve ulang | OK | CODE-CONFIRMED |
| Sub-Nav refresh | ikut context | dirender server per request dari resolver | OK | CODE-CONFIRMED |
| Livewire state sync | tidak pertahankan state cabang lama | switch = full POST reload (bukan `wire:navigate`) | OK | CODE-CONFIRMED |

**Verdict khusus:** Branch switch **aman dari stale state** karena memakai full page reload (bukan SPA nav). Satu-satunya jendela stale adalah **CACHE-001** (palette 120s tanpa role) dan **cache store-list 60s** pada `SetTenantContext` (bila assignment user berubah, maksimal 60s stale). Keduanya *advisory*; route tetap re-authorize.

---

## SECTION 9 — COMPLETE FINDINGS MATRIX

| ID | Severity | Pillar | Verification | Confidence | File:Line | Finding | Impact |
|---|---|---|---|---|---|---|---|
| VERT-001 | **P2** | Vertical/Entitlement | CODE-CONFIRMED | HIGH | `routes/sales.php:80-87`; `app/Platform/Navigation/NavigationVisibilityResolver.php:181`; `config/navigation/domains/core.php:85-95`; `app/Modules/Organization/Services/Capability/CapabilityManager.php:144-171` | Route admin `/tables` dijaga `vertical:fnb`+role tetapi **tanpa `enforce.entitlement:table_management`**, padahal registry mengiklankan entitlement tsb. `CapabilityManager` pemeta entitlement tidak dipakai route/policy. | Tenant/hybrid dengan plan tanpa `table_management` tetap dapat mengakses halaman manajemen meja. Bukan cross-tenant; operasi tetap role-gated. |
| CACHE-001 | **P2** | Cache/Command Palette | CODE-CONFIRMED | HIGH | `app/Http/Controllers/NavigationController.php:25-49` | Cache key `apeiron:cmd_palette:t{tenant}:s{store}:u{user}` TTL 120s **tidak memuat role/permission/entitlement**. Setelah role/permission berubah, palette dapat menyajikan item lama. | Discoverability drift ≤120s; navigasi ke item lama tetap ditolak route (bukan eskalasi). |
| AUTH-001 | **P3** | RBAC | CODE-CONFIRMED | MEDIUM | `app/Platform/Navigation/NavigationVisibilityResolver.php:198-236` | `passesRole` bypass Owner/Admin via `isPrivilegedExcluded` hanya mengecualikan list role yang strict-subset Owner. Node dengan roles campuran (mis. `['Owner','Manager']` tapi tanpa Admin) **memberi akses Admin**; perilaku ini disengaja untuk privileged, tetapi tidak diuji untuk kombinasi non-Owner. | Risiko *false positive UI* (menu muncul untuk Admin di node yang seharusnya Owner-only) bila registry ditulis keliru. |
| BRANCH-001 | **P3** | Branch/RBAC | CODE-CONFIRMED | MEDIUM | `app/Modules/Organization/Controllers/StoreSwitchController.php:42` + `app/Modules/Organization/Models/User.php:442-452` | `canSwitch` mengizinkan **Manager**, sementara opsi **"All Branches"** hanya dirender untuk `$isOwner` dan `canViewConsolidatedStores()` Owner-only. Konsisten di UI, tetapi `switch` POST ke `store_id=all` oleh Manager akan ditolak (403) — *defence OK*, namun tidak ada test yang menegaskan penolakan ini. | Tidak ada eskalasi; celah dokumentasi/guardrail. |
| TABLE-001 | **P3** | Table AuthZ | CODE-CONFIRMED | MEDIUM | `app/Policies/TablePolicy.php:43-46` | `viewAny()` selalu `true`; keamanan bergantung 100% pada `role:` + `vertical:` middleware. Bila middleware berubah, tidak ada defence-in-depth pada policy. | Fragile-by-design; bukan bug aktif. |
| TEST-001 | **P2** | Test/Guardrail | VERIFIED (gap) | HIGH | `tests/Feature/Vertical/Wave7DualVerticalOnboardingAndNavigationTest.php:202-211` | Test vertical memeriksa visibility `tables` di resolver dan `/kds` 403, tetapi **tidak** memukul `GET /tables` untuk retail/hybrid-tanpa-entitlement. Akibatnya VERT-001 lolos dari suite. | Regresi enforcement tidak terdeteksi otomatis. |
| TEST-002 | **P3** | Test/Guardrail | VERIFIED (gap) | MEDIUM | `tests/Feature/Navigation/NavigationGovernanceTest.php` (G-5 `$staffPages`) | Parity route→navigation diuji terhadap daftar `$staffPages` manual, bukan otomatis seluruh GET route. Route baru ber-`->name()` yang lupa didaftarkan tidak akan menggagalkan G-5 (kecuali ditambahkan manual ke array). | Orphan baru dapat lolos. |
| NAV-001 | **P3** | Navigation | VERIFIED | MEDIUM | `config/navigation/domains/*` | Semua route navigable sudah terdaftar; **0 orphan sejati**. Temuan ini dicatat sebagai **PASS** (bukan defect), dimasukkan untuk transparansi karena audit awalnya menduga orphan `hr.index`/`users.invitations.index`. | Tidak ada dampak. |

> Ringkasan: **0 P0, 0 P1, 3 P2 (VERT-001, CACHE-001, TEST-001), 4 P3 (AUTH-001, BRANCH-001, TABLE-001, TEST-002)**, plus NAV-001 sebagai konfirmasi PASS.

---

## SECTION 10 — DEEP FORENSIC ANALYSIS

### [VERT-001] Entitlement `table_management` tidak ditegakkan pada halaman admin Table Management

**Severity:** P2 — MEDIUM
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Location:** `routes/sales.php:79-87`; registry `config/navigation/domains/core.php:85-95`; `app/Modules/Organization/Services/Capability/CapabilityManager.php:144-171`; `app/Modules/Subscription/Services/EntitlementService.php:332-408`

**Actual Code:**
```php
// routes/sales.php:80
Route::middleware(['role:Owner,Manager', 'vertical:fnb'])->group(function () {
    Route::post('tables/{table}/rotate-qr', ...)->name('tables.rotate-qr');
    ...
    Route::resource('tables', TableController::class);   // ← TIDAK ada enforce.entitlement:table_management
});
```
```php
// core.php (registry)
'id' => 'nav.frontline.desk.tables',
'route' => 'tables.index',
'entitlement' => 'table_management',
'verticals' => ['fnb'],
```
```php
// CapabilityManager.php:144-148  (pemeta yang TIDAK dipakai route/policy)
$entitlementFeatureMap = [
    'fnb.table_management' => EntitlementService::FEATURE_TABLE_MANAGEMENT,
    ...
];
```

**Dependency Trace:**
- `EnsureVerticalCapability` (alias `vertical`) → hanya cek vertical tenant/store (`hybrid` bypass).
- `EnforceEntitlement` (alias `enforce.entitlement`) → **ada**, dipakai pada `integrations.channel-mapping` (sales.php:90) dan route lain, tetapi **tidak** di grup `tables`.
- `TablePolicy::viewAny` → `true`; tidak memanggil `isTablesEnabled`/`CapabilityManager`.
- `isTablesEnabled()` hanya dipanggil dari POS (`ManagesPosShiftAndTables::isTablesEnabled`) → gate POS benar, admin tidak.

**Technical Analysis:** Terdapat tiga lapisan (vertical, role, entitlement) yang seharusnya membentuk pertahanan berlapis. Untuk `/tables`, hanya dua yang aktif. Registry *mengklaim* entitlement, tetapi tidak ada middleware yang menegakkan; akibatnya untuk **hybrid store** (vertical middleware bypass) pada tenant yang plan-nya menonaktifkan `table_management`, halaman admin tetap 200. Untuk **retail murni**, `vertical:fnb` sudah menolak (403) — sehingga eksposur nyata terbatas pada hybrid/plan-disabled.

**Root Cause:** Enforcement entitlement tidak dipasang pada route group `tables`; `CapabilityManager` (sumber kebenaran pemeta capability→entitlement) diadopsi hanya sebagian (dataset generator), tidak dijadikan middleware/policy.

**Failure Scenario:** Tenant hybrid berlangganan paket yang tidak mencakup `table_management` → Owner membuka `/tables` → 200 (bukan 403), dapat CRUD meja; POS tetap menolak pemakaian meja (`isTablesEnabled=false`), menciptakan inkonsistensi konfigurasi (data meja ada, fitur POS mati).

**User Impact:** Owner melihat fitur yang seharusnya tidak tersedia untuk paketnya; kebingungan billing/feature gating.

**Business Impact:** Inkonsistensi enforcement paket; potensi keluhan "saya bayar untuk fitur yang tidak jalan" atau sebaliknya. Tidak ada kebocoran lintas-tenant/cabang.

**Recommended Remediation:**
1. Tambahkan `enforce.entitlement:table_management` pada grup route `tables` (sales.php:80) **atau** panggil `CapabilityManager::evaluateEligibility('fnb.table_management')`/`isTablesEnabled()` di `TableController` (index/store/update/destroy) dan `TablePolicy::viewAny`.
2. Jadikan `TablePolicy::viewAny` mengembalikan `isTablesEnabled($tenant,$store)` (defence-in-depth), bukan `true` konstan.
3. Tambahkan test regresi (lihat TEST-001).

**Regression Risk:** Rendah — perubahan middleware/policy terlokalisasi; harus memastikan tenant fnb dengan plan default (yang mengaktifkan table_management) tetap 200.

**Acceptance Criteria:**
- Hybrid tenant dengan plan `table_management=false` → `GET /tables` = 403.
- Retail tenant → `GET /tables` = 403 (sudah via vertical).
- F&B tenant dengan entitlement aktif → `GET /tables` = 200.

---

### [CACHE-001] Cache Command Palette tidak memuat dimensi role/entitlement

**Severity:** P2 — MEDIUM
**Verification:** CODE-CONFIRMED
**Confidence:** HIGH
**Location:** `app/Http/Controllers/NavigationController.php:25-51`

**Actual Code:**
```php
$cacheKey = "apeiron:cmd_palette:t{$tenantId}:s".($storeId ?? 'all').":u{$user->id}";
...
$items = ! app()->runningUnitTests()
    ? Cache::remember($cacheKey, 120, $buildItems)
    : $buildItems();
```

**Dependency Trace:** `commandPaletteItems($user)` menggunakan `visiblePagesFor()` yang bergantung pada role/ability/entitlement/vertical. Cache key hanya tenant/store/user.

**Technical Analysis:** Cache key tidak memasukkan role/permission/entitlement. Jika peran user berubah (promosi/demosi) atau entitlement/plan berubah dalam ≤120s, palette dapat menyajikan item yang kini tidak boleh diakses (atau menyembunyikan item baru). Item palette **advisory**: klik tetap melalui route yang re-authorize (403 bila tak berhak), jadi bukan eskalasi akses — hanya discoverability drift.

**Root Cause:** Cache key dirancang untuk isolasi tenant/store/user, tetapi tidak untuk *authorization-state*.

**Failure Scenario:** Admin menurunkan role Kasir→Staff lalu Kasir membuka ⌘K dalam ≤2 menit → masih melihat menu lama; mengkliknya berujung 403.

**User Impact:** Menu menampilkan opsi yang menghasilkan 403 (frustrasi), atau tidak menampilkan menu baru yang seharusnya muncul.

**Business Impact:** UX drift jangka pendek; tidak ada kebocoran data.

**Recommended Remediation:**
1. Tambahkan versi otorisasi ke cache key, mis. `:r{roleId}:p{permissionHash}` atau `:v{user->updated_at timestamp}`.
2. Alternatif: kurangi TTL ke ~30s, atau invalidasi cache pada role/entitlement change (`Cache::forget` pada `user:{id}` prefix).
3. Pertahankan re-validasi recents (sudah baik).

**Regression Risk:** Rendah.

**Acceptance Criteria:**
- Mengubah role user → palette dalam request berikutnya tidak memuat item lama (setelah invalidasi).
- Tidak ada regresi performa signifikan (cache tetap ada).

---

### [TEST-001] Tidak ada test yang menegakkan `/tables` 403 untuk retail/hybrid-tanpa-entitlement

**Severity:** P2 — MEDIUM
**Verification:** VERIFIED (gap terkonfirmasi dari isi suite + run)
**Confidence:** HIGH
**Location:** `tests/Feature/Vertical/Wave7DualVerticalOnboardingAndNavigationTest.php:185-211`; tidak ada assertion `GET /tables` di suite.

**Technical Analysis:** Suite memverifikasi `assertFalse(resolver->isVisible(tablesNode))` (UI) dan `/kds` 403 (vertical middleware), tetapi **tidak** memukul `/tables` (yang justru tidak punya entitlement middleware). Inilah mengapa VERT-001 tidak terdeteksi.

**Root Cause:** Test coverage berhenti di visibility resolver + satu route contoh (`/kds`), tidak menguji setiap route F&B-exclusive secara simetris.

**Recommended Remediation:** Tambah test (lihat SECTION 12, TEST-ARCH-03) yang meng-*iterate* daftar route F&B-exclusive (`kds.index`, `tables.index`, `inventory.modifiers`, `manufacturing.orders.index`, `integrations.ofd-channels`) dan menegaskan 403 untuk retail + 403 untuk hybrid tanpa entitlement terkait.

**Regression Risk:** N/A (penambahan test).

---

## SECTION 11 — CROSS-CUTTING ROOT CAUSE

**RC-A — Enforcement berlapis tidak diterapkan seragam (Primary).**
Vertical, role, dan entitlement adalah tiga lapisan independen. Vertical & role diterapkan konsisten; entitlement **tidak** diterapkan pada beberapa surface (paling jelas `/tables`). CapabilityManager sebagai "pemeta capability→entitlement" tidak menjadi sumber kebenaran runtime (hanya dataset generator). → Menyebabkan VERT-001 dan menyamarkan TEST-001.

**RC-B — Cache key tidak lengkap terhadap dimensi otorisasi (Secondary).**
Pola `t:s:u` diterapkan pada palette; role/entitlement tidak masuk key. Berbeda dengan `verticalCache` yang key-nya tepat (hanya t+s, karena vertical memang hanya bergantung keduanya). → CACHE-001.

**RC-C — Guardrail parity berbasis daftar manual (Secondary).**
G-5 memakai `$staffPages` hardcode, bukan enumerasi route. → TEST-002; route baru berisiko orphan tanpa alarm.

**RC-D — Defence-in-depth pada policy tipis (Contributing).**
`TablePolicy::viewAny` = `true` konstan; keamanan sepenuhnya di middleware. → TABLE-001; membuat efek VERT-001 lebih luas bila middleware berubah.

**Gejala vs Akar:** "Menu meja muncul untuk hybrid tanpa paket" = gejala; akar = RC-A. "Palette menampilkan menu 403" = gejala; akar = RC-B. "Tidak ada test yang menangkap" = gejala; akar = RC-C/RC-A.

---

## SECTION 12 — AUTOMATED TEST & GUARDRAIL BLUEPRINT

| Test ID | Objective | Preconditions / Input | Expected Result | Failure Condition | Suggested Location |
|---|---|---|---|---|---|
| TEST-ARCH-01 | Route→Navigation parity otomatis | Bootstrap app + route:list; iterasi seluruh GET route ber-`->name()`, skip api/system/contextual action list eksplisit | Setiap route navigable ada di registry; route non-navigable ada di allowlist contextual | Ada route bernama GET yang bukan navigable & bukan di allowlist | `tests/Arch/NavigationRouteParityTest.php` |
| TEST-ARCH-02 | Navigation destination integrity | registry all() | `Route::has(node->route)` untuk semua node non-null | Dead link | `tests/Feature/Navigation/NavigationGovernanceTest.php` (perkuat G-5 dengan enumerasi route) |
| TEST-ARCH-03 | Vertical isolation per-route | Tenant retail; iterasi `[kds.index, tables.index, inventory.modifiers, manufacturing.orders.index, integrations.ofd-channels]` | Semua `GET` → 403 | Ada yang 200 | `tests/Feature/Vertical/VerticalRouteIsolationTest.php` |
| TEST-ARCH-04 | Entitlement isolation `/tables` | Tenant **hybrid** dengan plan `table_management=false`; Owner | `GET /tables` → 403; `GET /kds` sesuai; POS selector kosong | 200 | `tests/Feature/TableManagement/TableEntitlementGateTest.php` |
| TEST-ARCH-05 | Branch isolation (sudah ada, diperluas) | Manager cabang A; tabel cabang B | index tidak memuat B; edit/rotate/move/merge ke B = 403/404/exception | Ada yang lolos | `tests/Feature/TableManagement/BranchTableIsolationTest.php` (perluas move/merge target cabang B) |
| TEST-ARCH-06 | All-Branches write safety | Owner mode `all`; POST `tables.store` tanpa store valid | Ditolak (RuntimeException/redirect error) atau wajib store eksplisit | Terbuat dengan store_id=1 default | `tests/Feature/TableManagement/AllBranchesTableWriteTest.php` |
| TEST-ARCH-07 | Branch switch state | Aktif di cabang A, cart dirty; POST switch ke B | Cart/table session direset; sidebar/palette B; tidak ada data A | Data A tersisa | `tests/Feature/Organization/StoreSwitchStateTest.php` |
| TEST-ARCH-08 | Command palette authz & cache | User role berubah; panggil endpoint sebelum/sesudah invalidasi | Item sesuai role; cache tidak menyajikan item lama pasca invalidasi | Item lama tersaji > TTL | `tests/Feature/Navigation/CommandPaletteAuthorizationTest.php` |
| TEST-ARCH-09 | Recents tidak melewati authz | localStorage recents berisi route yang kini tak berhak | Recents difilter dari `items` (server-authz) | Recents menyajikan route tak berhak | `tests/e2e/command-palette-recents.spec.ts` |
| TEST-ARCH-10 | POS Dine-In table scoping | POS cabang A; meja B | Selector hanya A; submit order ke meja B ditolak | Order terbuat dengan meja B | `tests/Feature/TableManagement/PosDineInTableScopingTest.php` |
| TEST-ARCH-11 | DB integrity unique per branch (sudah ada) | Dua cabang "01" | Keduanya sukses; duplikat dalam cabang → error | Duplikat lolos | `tests/Feature/TableManagement/BranchTableIsolationTest.php` (TC-05) |
| TEST-ARCH-12 | RBAC matrix | Iterasi role × route sensitif | Hanya role berwenang yang 200 | Ada role tak berwenang 200 | `tests/Feature/Authorization/RoleRouteMatrixTest.php` |

Tidak ada test yang diimplementasikan dalam audit ini (sesuai mandat).

---

## SECTION 13 — REMEDIATION ROADMAP: WAVE 12

### PHASE 0 — Critical Containment
Tidak ada temuan P0/P1. **Tidak ada task containment wajib.** (Roadmap dimulai dari Phase 1.)

### PHASE 1 — Core Feature Accessibility
| Task ID | Finding | Action | Priority | Dependencies | Acceptance Criteria |
|---|---|---|---|---|---|
| T-1.1 | VERT-001 | Tambah `enforce.entitlement:table_management` pada grup route `tables` (sales.php:80) | P2 | — | Hybrid tanpa entitlement → `GET /tables` 403; fnb entitlement aktif → 200 |
| T-1.2 | TABLE-001 | `TablePolicy::viewAny` mengembalikan `isTablesEnabled($tenant,$store)` | P2 | T-1.1 | Policy 403 untuk plan tanpa entitlement (defence-in-depth) |
| T-1.3 | VERT-001 | Jadikan `CapabilityManager::evaluateEligibility('fnb.table_management')` sebagai sumber cek entitlement (opsional konsolidasi) | P3 | T-1.1 | Satu sumber pemeta capability→entitlement dipakai route/policy |

### PHASE 2 — Table Management & Multi-Branch Integrity
| Task ID | Finding | Action | Priority | Dependencies | Acceptance Criteria |
|---|---|---|---|---|---|
| T-2.1 | (verifikasi) | Perluas `BranchTableIsolationTest` untuk move/merge **target cabang B** (saat ini belum diuji) | P3 | — | `POST tables/{A}/move` dengan target B → exception/404; data tidak berubah |
| T-2.2 | (verifikasi) | Test All-Branches `tables.store` menolak tanpa store eksplisit | P3 | — | POST mode `all` → ditolak / butuh store valid |
| T-2.3 | BRANCH-001 | Dokumentasikan/test bahwa Manager POST `store_id=all` → 403 | P3 | — | Test menegaskan 403 |

### PHASE 3 — Navigation Architecture Consolidation
| Task ID | Finding | Action | Priority | Dependencies | Acceptance Criteria |
|---|---|---|---|---|---|
| T-3.1 | TEST-002 | Ganti `$staffPages` hardcode dengan enumerasi route otomatis + allowlist contextual | P2 | — | TEST-ARCH-01 lulus; route baru orphan → test gagal |
| T-3.2 | AUTH-001 | Tambah test matriks role×node untuk kasus privileged-exclusion campuran | P3 | — | Node non-Owner-only tidak bocor ke Admin bila tidak diinginkan |

### PHASE 4 — Cache & Lifecycle Reliability
| Task ID | Finding | Action | Priority | Dependencies | Acceptance Criteria |
|---|---|---|---|---|---|
| T-4.1 | CACHE-001 | Tambah dimensi otorisasi pada cache key palette (`:r{roleId}` atau `:v{updated_at}`) atau invalidasi on role/entitlement change | P2 | — | TEST-ARCH-08 lulus |
| T-4.2 | (cache store list) | Pertimbangkan invalidasi `user:{id}:stores:v1` saat assignment berubah | P3 | — | Perubahan assignment terlihat ≤ request berikutnya |

### PHASE 5 — UX & Responsive Refinement
| Task ID | Finding | Action | Priority | Dependencies | Acceptance Criteria |
|---|---|---|---|---|---|
| T-5.1 | — | (Tidak ada defect UX kritis ditemukan pada navigasi; opsional audit visual runtime) | P3 | — | Verifikasi manual 6 breakpoint |

### PHASE 6 — Automated Guardrails
| Task ID | Finding | Action | Priority | Dependencies | Acceptance Criteria |
|---|---|---|---|---|---|
| T-6.1 | TEST-001 | Implementasi TEST-ARCH-03 (vertical per-route) & TEST-ARCH-04 (entitlement `/tables`) | P2 | T-1.1 | Kedua test lulus & menggagalkan bila VERT-001 dikembalikan |
| T-6.2 | — | Implementasi TEST-ARCH-01/02/05/06/07/08/09/10/12 | P2/P3 | bertahap | Seluruh blueprint SECTION 12 hijau di CI |

> Tidak ada estimasi waktu palsu; prioritas berbasis dampak. Tidak ada redesign besar disarankan — semua perbaikan terlokalisasi (middleware/policy/cache key/test).

---

## SECTION 14 — FINAL AUDIT VERDICT

### Keputusan: **CONDITIONALLY PRODUCTION READY**

**Alasan:**
1. **Tidak ada P0** dan **tidak ada P1** ditemukan pada pilar navigasi, isolasi vertikal, RBAC, tenant/branch isolation, maupun Table Management.
2. Tenant isolation & branch isolation **terbukti runtime** (test PASS, FK komposit, scope fail-closed).
3. Route→navigation parity **lengkap** (0 phantom, 0 orphan sejati, 0 dead link).
4. **Namun** ada tiga P2 yang harus ditutup sebelum status "PRODUCTION READY" tanpa syarat:
   - **VERT-001**: entitlement `table_management` tidak ditegakkan di halaman admin `/tables` (hybrid/plan-disabled).
   - **CACHE-001**: cache command palette tanpa dimensi role/entitlement (stale ≤120s, advisory).
   - **TEST-001**: tidak ada test yang menangkap VERT-001.

**Blocking Findings:** Tidak ada yang memblokir operasi kritikal (tidak ada akses lintas-tenant/cabang). VERT-001 adalah **feature-gating drift**, bukan kebocoran data.

**High-Risk Findings:** Tidak ada (tidak ada P1).

**Residual Risks:**
- VERT-001: hybrid/plan-disabled dapat mengakses manajemen meja (role-gated), inkonsisten dengan POS.
- CACHE-001: discoverability drift jangka pendek; navigasi tetap ditolak route.
- `SetTenantContext` store-list cache 60s: perubahan assignment user tertunda ≤60s.
- `TablePolicy::viewAny` permissive (TABLE-001) — fragile bila middleware berubah.

**Verification Gaps:**
- Tidak ada browser/runtime visual verification (responsive, focus, overlay) — di luar cakupan bukti.
- Tidak ada HTTP probe ke `/tables` untuk retail/hybrid tanpa entitlement (dilarang memutasi; dan tidak ada test yang menutupnya) → VERT-001 berstatus CODE-CONFIRMED, bukan VERIFIED.
- `TableSession` lifecycle, phone-driver detail actions, `Company` context tidak di-deep-inspect.
- `route:list` snapshot diambil dari working tree (HEAD `c9f9fa22`).

**Syarat minimum sebelum menyatakan PRODUCTION READY penuh:**
1. T-1.1 + T-1.2 selesai; VERT-001 tertutup dan diverifikasi runtime (test TEST-ARCH-04 hijau).
2. T-4.1 selesai; CACHE-001 tertutup (TEST-ARCH-08 hijau).
3. T-6.1 selesai; guardrail TEST-ARCH-01/03/04 aktif di CI.
4. Verifikasi runtime `/tables` 403 (retail + hybrid-tanpa-entitlement) dilakukan pada environment aman.

### Catatan Integritas
- Audit **tidak** mengubah source/config/DB. Satu file baru: dokumen ini.
- Tidak ada klaim HTTP 200/403 yang tidak diuji **kecuali** dinyatakan CODE-CONFIRMED.
- Dua dugaan awal (`hr.index` orphan, `users.invitations.index` orphan, dan potensi bug unique index `table_name_uniqueness_key`) **dikoreksi** setelah bukti tambahan; dicatat transparan (lihat SECTION 6.2 dan SECTION 5.1).

---

*Laporan disusun sebagai bagian dari INDEPENDENT FORENSIC NAVIGATION, VERTICAL ISOLATION & TABLE MANAGEMENT AUDIT V2.0 — mode READ-ONLY.*
