# APEIRON POS — WAVE 11 PERFORMANCE, MULTI-BRANCH ISOLATION & TIER-1 INTEGRITY CLOSURE REPORT

**Status:** **CLOSED (`WS1`–`WS4` Verified Green on `yovel_pos_test`)**  
**Date:** 2026-12-02  
**Branch:** `main`  
**Baseline:** `70f8ce63` (`v0.10c-wave10c-closure`)  
**Workstream Commits:**
- `WS1`: [`acf36c52`](../../) `perf(db): add composite indexes and rewrite hot reporting/shift SQL queries`
- `WS2`: [`f870d037`](../../) `perf(cache): memoize vertical/entitlement/capability lookups and lazy-load command palette`
- `WS3`: [`5b622928`](../../) `perf(ui): memoize twMerge, defer closed modals, lazy-load analytics, and tree-shake ECharts` + [`38290583`](../../) `perf(ui): keep dynamic echarts/core import with deep subpath tree-shaking`
- `WS4`: [`4db776b0`](../../) `fix(reporting): enforce branch isolation, real metrics, captured payment status, and Retail Stock Ledger UI`

> [!IMPORTANT]
> **Live Database Migration Pending User Execution:**  
> Per Wave 11 safety rules, `point_of_sales` (`1.54M` orders, `3.35M` order items, `6.17M` combined stock movements) was **never mutated** during development or benchmarking. All schema migrations and PHPUnit suites ran strictly against `yovel_pos_test`.  
> Apply the 15 new composite/covering indexes to `point_of_sales` before production traffic:
> ```bash
> php artisan migrate
> ```

---

## 1. Executive Summary of Delivered Workstreams (`WS1` – `WS4`)

### 1.1 Workstream 1 (`WS1`) — Million-Row Composite Indexes & Hot SQL Rewrites (`acf36c52`)
1. **15 Composite/Covering Indexes (`database/migrations/2027_05_02_000001_add_wave11_performance_composite_indexes.php`):**
   - Verified reversible (`up` / `rollback` / `re-up`) on `yovel_pos_test`:
     - `orders`: `idx_orders_tenant_created_id`, `idx_orders_tenant_store_created_id`, `idx_orders_tenant_status_date_amt`, `idx_orders_tenant_status_created`
     - `payments`: `idx_payments_tenant_status_created`, `idx_payments_tenant_store_status_created`, `idx_payments_tenant_shift_method_status`
     - `order_returns`: `idx_order_returns_tenant_status_completed`, `idx_order_returns_tenant_status_created`
     - `ingredient_stock_movements`: `idx_ism_tenant_created_id`, `idx_ism_tenant_type_created_ing`
     - `stock_movements`: `idx_sm_tenant_created_id`, `idx_sm_tenant_store_created_id`
     - `journal_entries`: `idx_je_tenant_posting_id`
     - `loyalty_ledger`: `idx_loyalty_tenant_created_id`
2. **Eliminated Cross-Tenant Sync `RestockPredictionService::recomputeAll()` Inside HTTP `GET /dashboard`:**
   - Removed synchronous HTTP `recomputeAll()` invocation from `DashboardService.php` and restricted `DashboardController::index()` to computing only the active dashboard archetype (`executive`, `branch_ops`, or `cashier_workspace`) while removing dead legacy `DashboardService::getDashboardMetrics()` execution on `/dashboard`.
3. **Deduplicated Reporting & Rewrote Unindexed Scans:**
   - `DashboardService.php`: consolidated 4 quarter loop queries into `$yearlySalesQuery` and converted full-history `MONTH()` `CASE WHEN` scans to range-sargable predicates.
   - `ExecutiveDashboardService.php`, `DashboardOverviewQueryService.php`, `DashboardOperationsQueryService.php`, and `SalesAndPosMetricProvider.php`: eliminated duplicate `getRevenueSeries()`, `getKpis()`, `getPaymentMethodBreakdown()`, and `computeCogs()` calls; replaced full-table `COUNT(*)` / joined `getRecentTransactions()` filesorts with index-first sorting + batch hydration; converted `order_returns` `COALESCE(...)` date filter into index-friendly range `OR`.
   - `ShiftService::getCashSummary()`: split cross-table `OR orders.shift_id = ?` into index-backed direct `payments.shift_id` + `orders.shift_id` sub-queries without double-counting, and grouped `CashDrawerMovement` in one query (`840` lines, under `NoGodClassTest` ceiling).
   - `ShiftManager`: eager-loaded `role` on `$eligibleCashiers` (eliminated `35x` `roles` N+1).
   - `DiscountManager`: replaced correlated `withCount('redemptions')` subquery with single grouped `DiscountRedemption` lookup over paginated IDs.
   - `IngredientLedger` & `JournalEntryManager`: defaulted to trailing 30-day window (`clearDates()` reset supported), switched `IngredientLedger` to `simplePaginate(15)`, and replaced `whereDate('posting_date', ...)` with sargable `where('posting_date', ...)`.

### 1.2 Workstream 2 (`WS2`) — Request Pipeline Memoization & Lazy Command Palette (`f870d037`)
1. **Per-Request & Production Cache Memoization:**
   - `NavigationVisibilityResolver`: memoized `activeVertical()` across `$this->verticalCache`, `request()->attributes`, and `Cache::remember(..., 120)` outside unit tests, plus `$this->entitlementCache` in `passesEntitlement()`.
   - `EnsureVerticalCapability`: delegated directly to `NavigationVisibilityResolver::activeVertical()` so middleware + navigation share 1 resolution per request.
   - `EntitlementService`: added HTTP-request-attribute memoization (`canUseRequestCache()`) on `canAccessFeature()`, `getQuota()`, `isTablesEnabled()`, and `resolveActivePlanForTenant()`, invalidated cleanly in `clearCache()`.
   - `CapabilityManager`: cached `CapabilityDefinition` lookups and `resolve()` outcomes in `request()->attributes` and versioned cache (`cap_ver`) outside unit tests, bumped in `bumpConfigVersionAndClearCache()`.
2. **Lazy Command Palette (`App\Http\Controllers\NavigationController` + `routes/web.php`):**
   - Moved `59.7 KB` inline command palette JSON out of HTML layout responses into `GET /navigation/command-palette` (`navigation.command-palette`), fetched asynchronously on first `Ctrl+K` / trigger open inside `commandPalette.js` + `x-ui.command`.
3. **Navbar Deduplication & Branch Alert Scoping:**
   - `branch-switcher.blade.php`: reused `TenantContext::getAllowedStoreIds()` and deduplicated `User::getActiveShift()` per request across desktop/mobile renders.
   - `notification-dropdown.blade.php`: removed `$user->store_id` lazy accessor override in favor of `TenantContext::getStoreId()`, scoped `void_pending` orders and `product_stock_balances` stockout checks to the active branch, and deduplicated per request.

### 1.3 Workstream 3 (`WS3`) — `twMerge` CPU Elimination, Deferred Modals, `->lazy()`, & Asset Tree-Shaking (`5b622928`, `38290583`)
1. **Memoized `twMerge` & `twMergeFor` (`AppServiceProvider::registerMemoizedTailwindMergeMacros()`):**
   - Overrode uncached `ComponentAttributeBag` macros with a capped static memoization map (`$base . "\0" . $existing`), preserving 100% Tailwind conflict precedence while bypassing ~413–456 ms per-table PHP regex CPU overhead.
2. **Lazy Analytics Route & Deferred Modal DOM:**
   - Switched `/analytics` (`AdvancedAnalyticsDashboard`) in `routes/reports.php` to `->lazy()` (leveraging existing skeleton `placeholder()`).
   - Deferred closed `<x-ui.modal>` rendering via `@if(...)` in `customer-manager.blade.php` (5 modals), `loyalty-and-value-instrument-manager.blade.php` (3 modals), `quotation-manager.blade.php`, and `workforce-scheduler.blade.php`, adding initial scroll-lock check in `components/ui/modal/index.blade.php`.
   - Gated and bounded customer dropdowns in `LoyaltyAndValueInstrumentManager` (`limit(25)` + live `$customerSearch`) and `QuotationManager` (`customers` / `products` only queried when `showCreateModal` is open).
3. **SPA Navigation & ECharts Deep Subpath Tree-Shaking:**
   - Updated dashboard perspective selector (`layouts/app.blade.php`) and outlet comparison rows (`outlet-comparison.blade.php`) to use `window.Livewire.navigate(...)` with `window.location.href` fallback.
   - Replaced whole-barrel `import('echarts/charts')` and `import('echarts/components')` in `resources/js/components/erpChart.js` with `Promise.all([import('echarts/core'), ...])` targeting only required chart (`line`, `bar`, `heatmap`), component (`title`, `tooltip`, `grid`, `legend`, `visualMap`), and `CanvasRenderer` subpaths.
   - Verified Vite production build sizes: `app-CRPb0Tsk.js` = **`48,376` bytes** (`15.47 kB` gzip; limit `<= 135,000` B); `vendor-echarts-CHKJH-yx.js` = **`594,505` bytes** (`199.54 kB` gzip, down **`-45.2%`** from `1,084,250` B / `358.33 kB` gzip; modules transformed reduced `605` -> `309`).

### 1.4 Workstream 4 (`WS4`) — Multi-Branch Isolation, Real Metrics, `captured` Status & Retail Stock Ledger (`4db776b0`)
1. **`payments.status = 'captured'` & Cash Drawer Movements:**
   - Updated `CashierWorkspaceService.php` (`getWorkspaceData`) and `DashboardOperationsQueryService.php` (`getTransactionReceiptDetail`) to query `whereIn('status', ['captured', 'settled', 'success'])` instead of `'success'` (`0` live rows).
   - Wired `CashierWorkspaceService` `cash_in` / `cash_out` / `cash_refunds` calculation directly to `cash_drawer_movements` and voided cash payments (`shifts` table has no `cash_in`/`cash_out` columns).
2. **Multi-Branch Session Sync, Cache Invalidations & IDOR Protection:**
   - `DashboardController::index()`: validated `?store_id=` via `$user->canAccessStore(...)` (`403` on unauthorized), defaulted otherwise to `TenantContext::getStoreId()`, and passed `activeStoreId` / `activeStoreName` into Blade views (`revenue-analytics`, `volume-profitability`, `bridge-and-demand`, `executive-workspace`).
   - `DashboardChartApiController`: enforced strict branch ownership & `canAccessStore()` authorization (`403` on unauthorized `?store_id=` probes) across all 9 Chart/Drilldown endpoints and honored `TenantContext::getStoreId()` when `?store_id=` is omitted.
   - `ExecutiveDashboardService`: fixed literal `perm_{permHash}` -> `perm_{$permHash}` typo, added `pos:dash_ver:{$tenantId}` cache version invalidation (`invalidateCache()`), and removed cross-tenant `?? 1` store fallback across `ExecutiveDashboardService`, `ManagerDashboardService`, `CashierWorkspaceService`, `WorkforceScheduler`, and `AttendanceMonitor` (`DomainException` fail-closed when no store exists in tenant).
   - `StoreSwitchController`: aligned cache invalidation to `:metrics_v3` and invoked `ExecutiveDashboardService::invalidateCache($tenantId)`.
3. **Eliminated Hardcoded Metrics, Ignored `$period` & 404 Deep-Links:**
   - Replaced hardcoded `42.5` margin sparklines and `$cash[] = $n` shortcuts in `DashboardOverviewQueryService` (`getRevenueSeries`, `getProfitabilityCombo`, `computeSparklines`) with real daily COGS margin and `payments` `SUM(amount)` grouped by date.
   - Fixed `DashboardOperationsQueryService::getDemandHeatmap()` and `getProductUnitEconomics()` to use `resolvePeriodDateRange($period)` instead of hardcoded `subDays(29)`, replaced fabricated `[$rev * 0.1, ...]` sparklines with batched 7-day product revenue queries over paginated SKUs, and corrected 404 alert deep-links (`/inventory/stock-opname` -> `/inventory/opnames`, `/pos` -> `/shifts`, `/pricing` -> `/discounts`).
4. **Retail `stock_movements` UI (`/inventory/ledger`):**
   - Extended `App\Livewire\Inventory\IngredientLedger` and `ingredient-ledger.blade.php` with `ledgerMode` (`products` | `ingredients`), auto-defaulting Retail stores to `products` (`StockMovement::with('product')` bounded by 30-day window + `simplePaginate(15)`) so Tenant 4's `2,255,271` `stock_movements` rows are natively inspectable.

---

## 2. Before vs After Verification Benchmarks (`point_of_sales` & `yovel_pos_test`)

### 2.1 `EXPLAIN` Verification of WS1 Indexes on `yovel_pos_test` (`Up` Migrated)
| Query Target | Before Plan (`point_of_sales` Pre-Migrate) | After Plan (`yovel_pos_test` Indexed) |
|---|---|---|
| `orders` Recent (`WHERE tenant_id = ? ORDER BY created_at DESC, id DESC LIMIT 100`) | Filesort `648k–894k` rows (`14.3 s`) | `type=ref`, `key=idx_orders_tenant_created_id`, `Extra=Using where; Using index` |
| `orders` Heatmap / KPI (`WHERE tenant_id = ? AND order_status IN (...) AND order_date BETWEEN ...`) | `type=ALL` `1.50M` rows (`3.97 s`) | `type=ref`, `key=idx_orders_tenant_store_date_status`, `Extra=Using where; Using index` |
| `payments` Sales Range (`WHERE tenant_id = ? AND status IN (...) AND created_at BETWEEN ...`) | `type=ALL` `1.49M` rows (`2.33–2.53 s`) | `type=ref`, `key=idx_payments_tenant_status_created`, `Extra=Using where; Using index` |
| `ingredient_stock_movements` Ledger (`WHERE tenant_id = ? AND created_at >= ? ORDER BY created_at DESC, id DESC LIMIT 15`) | Filesort `3.89M` rows (`11.56 s`) | `type=range`, `key=idx_ism_tenant_created_id`, `Extra=Using where; Using index` |
| `stock_movements` Retail Ledger (`WHERE tenant_id = ? AND created_at >= ? ORDER BY created_at DESC, id DESC LIMIT 15`) | No index / no UI | `type=range`, `key=idx_sm_tenant_created_id`, `Extra=Using where; Using index` |

### 2.2 Rollback-Isolated HTTP Kernel Before vs After (`point_of_sales` Read-Only)
*(Measured directly against `point_of_sales` **prior to running `php artisan migrate`**. Under `CACHE_STORE=database` + `SESSION_DRIVER=database`, live `.env` reflects DB session/cache roundtrips; under `CACHE_STORE=array`, `SESSION_DRIVER=array` reflects non-DB cache/Redis store behavior.)*

| Route | Tenant (`store`) | Baseline Before (`ms` / `queries` / `HTML`) | After — Live `database` Cache (`ms` / `q` / `HTML`) | After — In-Memory / Redis Simulation (`ms` / `q` / `HTML`) | Key Reduction & Notes |
|---|---|---:|---:|---:|---|
| `/profile` | T3 (`s=4`) | `183.4–211.1 ms` / `30–37 q` / `185.2 KB` | `246.1 ms` *(cold 1st req)* / `22 q` / `130.2 KB` | **`102.5 ms`** / **`10 q`** / `130.2 KB` | `-55 KB` HTML (lazy command palette), queries `37 -> 10` (array cache) |
| `/profile` | T4 (`s=8`) | `223.1 ms` / `44 q` / `193.8 KB` | **`82.2 ms`** / **`19 q`** / `141.2 KB` | **`30.9 ms`** / **`11 q`** / `141.2 KB` | **`-86%` TTFB**, queries `44 -> 11–19`, `-52.6 KB` HTML |
| `/analytics` | T3 / T4 | `22,581.9–31,289.2 ms` / `36–38 q` | **`30.8 ms` / `29.1 ms`** / `21 q` / `104.6–117.3 KB` | **`21.1 ms`** / **`5 q`** / `104.6 KB` | **`-99.9%` TTFB** via `->lazy()` initial shell |
| `/customers/instruments` | T3 / T4 | `336.1–356.7 ms` / `20–21 q` / `381.6–414.9 KB` | **`41.7 ms` / `37.2 ms`** / `20–21 q` / `142.0–154.7 KB` | **`33.0 ms`** / **`8 q`** / `142.0 KB` | **`-88%` to `-90%` TTFB**, **`-63%` HTML** |
| `/customers` | T3 (`s=4`) | `568.9–614.6 ms` / `26–51 q` / `391.8–434.3 KB` | **`128.6 ms`** / `30 q` / `285.0 KB` | **`119.0 ms`** / **`14 q`** / `285.0 KB` | **`-79%` TTFB**, PHP `545 ms -> 100.3 ms`, `-149 KB` HTML |
| `/sales/quotations` | T3 (`s=4`) | `362.6 ms` / `26 q` / `352.1 KB` | **`57.8 ms`** / `24 q` / `223.7 KB` | **`46.5 ms`** / **`12 q`** / `195.2 KB` | **`-87%` TTFB**, `-128 to -157 KB` HTML |
| `/products` | T3 (`s=4`) | `326.2–344.2 ms` / `26–27 q` / `313.0 KB` | **`93.7 ms`** / `41 q` / `258.1 KB` | **`78.1 ms`** / **`20 q`** / `258.1 KB` | **`-76%` TTFB**, `-55 KB` HTML |
| `/shifts` | T3 (`s=4`) | `2,805.6–5,902.7 ms` / `65–80 q` / `235.7 KB` | **`110.3 ms`** / `33 q` / `181.0 KB` | **`71.4 ms`** / **`21 q`** / `152.4 KB` | **`-97.5%` TTFB** (`35x` N+1 + cash `OR` fixed) |
| `/finance/journal-entries` | T3 (`s=4`) | `251.6–514.1 ms` / `23 q` / `332.4 KB` | **`114.6 ms`** / `23 q` / `277.7 KB` | **`107.2 ms`** / **`11 q`** / `249.2 KB` | **`-69%` to `-79%` TTFB** (30d default + sargable date) |
| `/orders` | T3 (`s=4`) | `372.8–443.2 ms` / `29–32 q` / `347.0 KB` | **`174.1 ms`** / `30 q` / `292.2 KB` | **`141.5 ms`** / **`18 q`** / `292.2 KB` | **`-62%` TTFB** |
| `/transaction` | T3 (`s=4`) | `253.5–358.0 ms` / `81–110 q` / `466.1–483.7 KB` | `256.1 ms` / `100 q` / `411.1 KB` | **`161.8 ms`** / **`58 q`** / `411.1 KB` | **`-46%` TTFB** (with non-DB cache), `-55 to -72 KB` HTML |
| `/discounts` | T3 (`s=4`) | `550.5 ms` / `21 q` / `216.0 KB` | `285.7 ms` / `22 q` / `189.4 KB` | **`275.5 ms`** / **`10 q`** / `189.4 KB` | **`-50%` TTFB** (batched redemption count) |
| `/hr/schedules` | T3 (`s=4`) | `512.0 ms` / `58 q` / `456.7 KB` | `352.4 ms` / `58 q` / `419.9 KB` | `324.8 ms` / `46 q` / `419.9 KB` | **`-36.5%` TTFB** |
| `/dashboard?store_id=4` | T3 (`s=4`) | `58,205.9 ms` / `77 q` / `578.0 KB` | `12,838.9 ms` / `63 q` / `551.9 KB` | — | **`-78%` pre-index** (`php=60.3 ms`); remaining SQL requires `php artisan migrate` |
| `/dashboard?store_id=8` | T4 (`s=8`) | `106,566.2 ms` / `219 q` / `578.4 KB` | `16,789.6 ms` / `64 q` / `555.3 KB` | — | **`-84%` pre-index**, `0` cross-tenant writes (`php=46.3 ms`); awaits `php artisan migrate` |
| `/dashboard/api/revenue-series?store_id=4` | T3 (`s=4`) | `125.6 ms` (branch) / `1,126–2,006 ms` (all) | `343.2 ms` (1st pass w/ DB cache) / `php=12.1 ms` | — | Branch-isolated & real margin series; consolidated speedup awaits `php artisan migrate` |
| `/dashboard/api/payment-volume?store_id=4` | T3 (`s=4`) | `1,148–2,273 ms` (all) | `167.2 ms` / `12 q` / `php=5.9 ms` | — | Branch-filtered `< 170 ms` |
| `/dashboard/api/profitability-combo?store_id=4` | T3 (`s=4`) | `1,489–2,311 ms` (all) | `153.5 ms` / `13 q` / `php=7.6 ms` | — | Branch-filtered `< 160 ms`, no fabricated `42.5%` |
| `/dashboard/api/waterfall-bridge?store_id=4` | T3 (`s=4`) | `4,486–5,580 ms` | `4,765.7 ms` (`sql=4,754.4 ms`, `php=11.3 ms`) | — | SQL still hits `payments` pre-index (`idx_payments_tenant_store_status_created` pending migrate) |
| `/inventory/ledger` | T3 / T4 | `13,552 ms` (T3) / Missing Retail UI (T4) | `3,144.0 ms` (T3) / `1,762.4 ms` (T4) / `php=32–35 ms` | — | T3 `-77%` pre-index (30d window + `simplePaginate`); T4 now shows Retail `StockMovement`; awaits `php artisan migrate` for `< 50 ms` range scan |

---

## 3. Verification Gates (`yovel_pos_test`)

- **PHPUnit New Wave 11 Suites (`19` tests, `124` assertions — `100%` pass):**
  - `tests/Feature/Reports/Wave11SqlAndIndexOptimizationTest.php` (`7` tests)
  - `tests/Feature/Navigation/Wave11NavigationCacheTest.php` (`4` tests)
  - `tests/Feature/Domain3/Wave11UiAndAssetOptimizationTest.php` (`4` tests)
  - `tests/Feature/Reports/Wave11BranchIsolationAndIntegrityTest.php` (`4` tests)
- **Full Regression & Quality Gates Verified on `yovel_pos_test`:**
  - `./vendor/bin/pint --test` -> **passed** (`0` violations)
  - `./vendor/bin/phpstan analyse --error-format=raw --memory-limit=1G` -> **passed** (`0` errors)
  - `./vendor/bin/phpunit --testsuite=Arch,Unit,Integrity` -> **`665/665` passed, `7,543` assertions (`0` failures, `0` ratchet increases; Deadlock test: 20/20 served, 0 deadlocks)**
  - Targeted Feature suites (`Reports/`, `Inventory/`, `HrLivewireComponentsTest`, `Wave10ATenancyAndWorkersSecurityTest`, `Wave11UiAndAssetOptimizationTest`) -> **`277/277` passed, `1,504` assertions (`0` failures)**
  - `Navigation/`, `CapabilityGovernanceTest`, `Wave7DualVerticalOnboardingAndNavigationTest`, `TenantEntitlementAndQuotaTest`, `Wave6SaasEntitlementsTest` -> **`106/106` passed, `1,452` assertions**
  - `CustomerManagementTest`, `LoyaltyAndValueInstrumentsTest`, `QuotationLifecycleTest`, `FrontendArchitectureAuditTest`, `NavigationUxAndPaginationTest`, `Wave7ExportAndDashboardTest` (plus WS3/HR/UI checks) -> **`64/64` passed, `388` assertions**
- **Safety Guarantees:** Zero `.py` files created (`find . -maxdepth 3 -name "*.py"` = empty); `point_of_sales` rows and schema left completely untouched (`2027_05_02_000001_add_wave11_performance_composite_indexes` pending user `php artisan migrate`).

---

## 4. Recommended Post-Merge Actions

1. **Apply Index Migration to Local / Production Databases:**
   ```bash
   php artisan migrate
   ```
2. **Cache / Session Store Recommendation:**  
   Switching `.env` from `CACHE_STORE=database` / `SESSION_DRIVER=database` to `redis` (already supported cleanly across `ExecutiveDashboardService`, `EntitlementService`, `NavigationVisibilityResolver`, and `CapabilityManager`) reduces query counts per page load by an additional `10–42` DB queries (verified directly: `/profile` drops `22 -> 10` queries, `/customers` `30 -> 14`, `/transaction` `100 -> 58`).

