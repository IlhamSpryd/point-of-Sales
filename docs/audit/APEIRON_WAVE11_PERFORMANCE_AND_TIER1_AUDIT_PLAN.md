# APEIRON POS — WAVE 11 PERFORMANCE, 1.54M-ROW QUERY PROFILING & TIER-1 FUNCTIONAL INTEGRITY AUDIT PLAN

**Target Baseline:** `main` (`70f8ce63`, tag `v0.10c-wave10c-closure`)  
**Audit Date:** 2026-12-02  
**Live Dataset:** Local MariaDB `13.1.2-MariaDB` (`point_of_sales`) — Read-Only Rollback-Isolated Profiling (`0` mutations)  
**Target SLAs (Global Tier-1 SaaS ERP/POS):**
- Page-to-Page Navigation TTFB: **< 200 ms** (p95 **< 350 ms**) on 1.54M-row dataset
- SQL Queries per Page Load: **≤ 15** queries (0 `N+1`, 0 full-table scans)
- Livewire Snapshot Payload: **< 100 KB** per interaction (achieved: **≤ 1.6 KB**, bottleneck is rendered HTML payload & `twMerge` CPU)

---

## 1. Executive Summary & Live Dataset Topology

Live table inventory verified on `point_of_sales` (`Tenant 3` F&B 4 branches `4,5,6,7` = `648,081` orders; `Tenant 4` Retail 5 branches `8,9,10,11,12` = `893,883` orders):

| Table | Exact / Verified Row Count | Approx Size | Key Tenant Split / Observation |
|---|---:|---:|---|
| `orders` | `1,542,867` (exact) | `2,020.5 MB` | T3: `648,081` · T4: `893,883` |
| `order_items` | `3,352,714` (exact) | `1,947.5 MB` | Primary join target for COGS / Top Products / Basket |
| `payments` | `1,603,327` (exact) | `715.0 MB` | **100% `status = 'captured'`** (`0` `'success'` rows); **0 `created_at` indexes** |
| `ingredient_stock_movements` | `3,886,876` (T3 exact) | `2,330.2 MB` | T3: `3,886,876` · **T4: `0` rows** |
| `stock_movements` | `2,292,570` (exact) | `1,359.2 MB` | T1: `485` · T3: `36,814` · **T4: `2,255,271` rows** (no dedicated UI route) |
| `payment_attempts` | `881,845` | `614.3 MB` | Idempotent online/QRIS attempt log |
| `loyalty_ledger` | `399,626` (exact) | `243.7 MB` | No `(tenant_id, created_at, id)` descending index |
| `order_item_modifiers` | `390,585` | `98.8 MB` | F&B modifier lines |
| `receipt_print_logs` | `199,186` | `66.7 MB` | Thermal receipt prints |
| `journal_lines` / `journal_entries` | `180,737` / `69,846` | `68.7 MB` / `57.8 MB` | `journal_entries` lacks `(tenant_id, posting_date, id)` index |
| `discount_redemptions` | `157,218` | `52.6 MB` | `withCount()` correlated subquery hits `~31,443` idx entries/discount |
| `financial_event_outboxes` | `62,752` | `33.1 MB` | Polled on `/finance` |

**Core Diagnostic Conclusion:** None of the primary transactional pages pass the `< 200 ms` + `≤ 15 queries` Tier-1 target today (even `/profile` with 0 business queries takes **`183.4–223.1 ms`**, **`30–44` queries**, **`184.9–193.8 KB` HTML**). Four compounding systemic bottlenecks cause every slowdown and multi-branch/functional failure:
1. **Unindexed Million-Row Reporting & Operations Queries (`P0`):** `orders` lacks `(tenant_id, order_date, order_status)` and `(tenant_id, created_at, id)`; `payments` lacks any `(tenant_id, created_at)` or `(tenant_id, status, created_at)` index; `ingredient_stock_movements` (`3.89M`) & `stock_movements` (`2.29M`) lack `(tenant_id, created_at, id)`; `ShiftService::getCashSummary()` uses `OR orders.shift_id = ?` forcing a `1.49M`-row `type=ALL` scan (`3.64s–5.60s`).
2. **Synchronous Dashboard Over-Fetching + Cross-Tenant HTTP GET Write Bug (`P0`):** `DashboardController::index()` executes all 4 dashboard services simultaneously (`58.2s` T3 / `106.6s` T4), `DashboardOperationsQueryService::getRecentTransactions()` filesorts `648k–894k` orders (`14.3s`), and when `ingredient_restock_forecasts` is empty for Retail T4, `DashboardService` invokes `RestockPredictionService::recomputeAll()` **inside HTTP GET**, iterating over `Tenant::all()` and rewriting T3 forecasts while scanning `3.89M` T3 rows!
3. **Runtime `TailwindMerge` PHP CPU Bottleneck + Global Layout Query/HTML Tax (`P0`/`P1`):** `gehrisandro/tailwind-merge-php` (`twMerge`) consumes **`456.19 ms` per 150 calls** (`413.58 ms` with OPcache enabled), making simple 15-row tables like `/customers` take **`568.9–614.6 ms`** despite only `18–45 ms` SQL. Combined with `CACHE_STORE=database` + `SESSION_DRIVER=database`, unmemoized `NavigationVisibilityResolver::resolveActiveVertical()` (`8x–20x` `stores` queries), inline `59.7 KB` Command Palette payload, and `$user->store_id` lazy-loading `user_stores` on every access, every page carries **`145–230 ms` PHP layout tax + `18–44` queries + `184–220 KB` HTML overhead**.
4. **Tier-1 Multi-Branch & Data Integrity Defects (`P1`):** `StoreSwitchController` invalidates legacy `:metrics` keys instead of `:metrics_v3`, `ExecutiveDashboardService` has a `{permHash}` missing-`$` cache-key typo, Waterfall/Heatmap/Drilldown JS ignore session `active_store_id`, `DashboardChartApiController` trusts arbitrary `?store_id=` without branch ACL checks, `CashierWorkspaceService` & Receipt Drawer query `payments.status = 'success'` against `'captured'` rows, `$user->store_id` ignores switched branch and falls back to `store_id = 1`, `getDemandHeatmap()` / `getProductUnitEconomics()` ignore `$period` and return hardcoded synthetic sparklines (`42.5%` / `[$rev * 0.1, ...]`), deep-links point to 404 routes (`/inventory/stock-opname`, `/pos`, `/pricing`), and Retail's `2.26M`-row `stock_movements` ledger has **no UI screen** (`/inventory/ledger` only shows `IngredientStockMovement`).

---

## 2. Pillar 1 — Global Middleware, Cache/Session & Layout Overhead

### 2.1 Measured Baseline Light Route (`/profile`, `0` Business Queries)
| Config Variant | Tenant | Status | TTFB (ms) | Queries | SQL (ms) | PHP/Render (ms) | HTML (KB) | Duplicate Queries Observed |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `CACHE_STORE=database` (Live `.env`) | T3 (`u=19, s=4`) | 200 | `183.4–211.1` | `30–37` | `14.9–17.0` | `168.5–194.1` | `184.9–185.2` | `8x stores.store_vertical`, `7x cache SELECT`, `3x cache del/ins`, `2x sessions` |
| `CACHE_STORE=database` (Live `.env`) | T4 (`u=54, s=8`) | 200 | `223.1` | `44` | `64.9` | `158.2` | `193.8` | Same + **`33.5 ms`** `orders WHERE tenant_id=4 AND order_status='void_pending'` |
| `CACHE_STORE=array` (Cold 1st req) | T3 (`u=19, s=4`) | 200 | `157.9` | `15` | `10.2` | `147.8` | `183.6` | Cuts `15` cache table roundtrips immediately |
| `CACHE_STORE=array` (Warm 2nd req) | T3 (`u=19, s=4`) | 200 | `152.0` | `12` | `6.5` | `145.5` | `183.6` | `-18` to `-25` queries total; remaining PHP cost = layout + `twMerge` |
| `OPcache CLI ON` + `CACHE_STORE=database` | T3 (`u=19, s=4`) | 200 | `246.5` | `32` | `17.6` | `228.9` | — | Confirms CLI cold-process warmup isn't the bottleneck; runtime Blade/twMerge is |

### 2.2 Isolated Partial Rendering Breakdown (`point_of_sales` Trace)
1. **`resources/views/components/erp/command-palette.blade.php`:** `14.0 ms`, **`20` SQL queries**, **`59.7 KB` HTML** — serializes the entire searchable navigation tree as inline JSON inside every HTTP HTML response AND repeatedly invokes unmemoized `NavigationVisibilityResolver::resolveActiveVertical()` (`app/Platform/Navigation/NavigationVisibilityResolver.php:90-127`), firing uncached `DB::table('stores')` / `tenants` lookups (`20` queries in isolation, `8x stores.store_vertical` even on `/profile` and `/transaction`).
2. **`resources/views/layouts/navigation.blade.php`:** **`77.9 ms` PHP render**, **`47.3 KB` HTML** (`1` SQL query) — renders dozens of `<x-erp.nav-link>` components calling `twMerge()` on every request.
3. **`resources/views/components/branch-switcher.blade.php`:** `11.5 ms`, `3` SQL queries, `13.9 KB` HTML — bypasses `SetTenantContext`'s cached `user:{id}:stores:v1` (`app/Http/Middleware/SetTenantContext.php`) by re-querying `StoreResolver::allowedStoreIdsFor()` (`app/Core/Context/StoreResolver.php`) and `User::getActiveShift()` uncached on every page.
4. **`resources/views/components/erp/notification-dropdown.blade.php:21-73`:** `6.5 ms` warm / **`33.5–40+ ms`** on 30s DB cache miss, `7` SQL queries (`3` duplicates) — runs `SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND order_status = 'void_pending'` (`33.5 ms` on T4 `893k` orders without store filter or covering index), queries `$user->store_id` on line 21 (invoking `User::getStoreIdAttribute()` query on `user_stores`!), and scans `products.stock <= 0` tenant-wide ignoring `product_stock_balances`.
5. **Synchronous Driver Contention (`SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`):** On `/transaction`, DB cache lookups add **`25x SELECT * FROM cache` + `3x DELETE` + `3x INSERT/UPSERT`** per request (`100` total queries on `point_of_sales`). `SetTenantContext` + `EnsureVerticalCapability` (`app/Http/Middleware/EnsureVerticalCapability.php`) + `CapabilityManager::resolve()` (`app/Modules/Organization/Services/Capability/CapabilityManager.php`) + `EntitlementService` (`app/Modules/Subscription/Services/EntitlementService.php`) issue repeated `cache`, `sessions`, `stores`, `companies`, and `tenant_subscriptions` queries per transition.
6. **Full-Page Navigation Breaks:** Perspective dropdown `<select onchange="window.location.href = this.value">` (`resources/views/layouts/app.blade.php:197`) and Outlet Comparison click (`resources/views/dashboard/partials/executive/outlet-comparison.blade.php:75`) force full browser reloads instead of `wire:navigate`.

---

## 3. Pillar 2 — Full Route Benchmark Matrix (Tenant 3 F&B & Tenant 4 Retail)

### 3.1 Full HTTP & API Route Profiling Table
*(All routes measured via HTTP Kernel under `DB::beginTransaction()/rollBack()` on `point_of_sales` unless noted.)*

| Route / Endpoint | Tenant (`store`) | Status | TTFB (ms) | Queries | SQL (ms) | PHP (ms) | Slowest Query (ms) | HTML / LW Snap | Root Cause Summary |
|---|---|---:|---:|---:|---:|---:|---:|---|---|
| `GET /dashboard` | T4 (`s=8`) | 200 | **`106,566.2`** | `219` | `106,344.6` | `221.6` | `6,462.2` | `578.4 KB` | Sync `RestockPredictionService::recomputeAll()` (`3.89M` T3 rows + `23x UPDATE`) + all 4 dashboard services |
| `GET /dashboard` | T3 (`s=4`) | 200 | **`58,205.9`** | `77` | `58,039.5` | `166.4` | `6,822.2` | `578.0 KB` | Unindexed `orders` all-time scan (`6.82s`), duplicated `SUM`/`COUNT`, sync 4 services + `getRecentTransactions` |
| `GET /analytics` | T4 (`s=8`) | 200 | **`31,289.2`** | `36` | `31,136.8` | `152.4` | `11,633.9` | — | Un-lazy component (`routes/reports.php:40`); `order_items` self-join BasketAnalysis + SalesTrend (`272k+` rows) |
| `GET /analytics` | T3 (`s=4`) | 200 | **`22,581.9–23,393.2`** | `38` | `22,350.5` | `231.4` | `9,895.4` | — | Same `SalesAnalyticsService` heavy 30d self-joins & `COUNT(DISTINCT)` running synchronously in `mount()/render()` |
| `GET /inventory/ledger` | T3 (`s=4`) | 200 | **`13,552.4`** | `25` | `13,370.9` | `181.5` | **`11,561.6`** | — | **0 date default** + missing `(tenant_id, created_at, id)` index -> filesorting `3,886,876` rows |
| `GET /dashboard/api/waterfall-bridge` | T4 / T3 (no `store_id`) | 200 | **`5,579.5` / `4,485.6–5,512.7`** | `13` | `~4,400+` | `<100` | `2,332.1–3,000` | JSON | `payments type=ALL` (`1.49M` rows) + `3x MetricRegistry` + `computeCogs` (`1.47M` idx scan) |
| `GET /shifts` | T3 (`s=4`) | 200 | **`2,805.6–5,902.7`** | `65–80` | `2,628.4+` | `177.2` | `3,638.4–5,597.8` | `235.7 KB` / `—` | `payments type=ALL` (`1.49M` rows due to `OR orders.shift_id`) + **`35x roles`** `N+1` on `$eligibleCashiers` |
| `GET /dashboard/api/demand-heatmap` | T3 / T4 (no `store_id`) | 200 | **`3,974.0–4,154.2`** | `7` | `~3,967+` | `<50` | `3,967.4` | JSON | `orders type=ALL` (`1,500,574` rows), temporary + filesort; also ignores `$period` |
| `GET /reports/sales` | T4 / T3 (`s=8`/`4`) | 200 | **`2,845.8` / `2,615.1–2,722.9`** | `29` | `2,545.2` | `177.6` | `2,463.3–2,534.9` | `207.0 KB` / `0.3 KB` | `payments WHERE tenant_id=? AND store_id=? AND created_at BETWEEN ...` -> **`type=ALL` (`1.49M`)** |
| `GET /dashboard/api/profitability-combo` | T4 / T3 (no `store_id`) | 200 | **`2,310.8` / `1,489.0–1,517.4`** | `8` | `~1,481+` | `<50` | `945.2–1,688` | JSON | `idx_orders_tenant_store_date_status` uses only `tenant_id` (`len=8`, `1.47M` rows) + `MetricRegistry` |
| `GET /dashboard/api/payment-volume` | T4 / T3 (no `store_id`) | 200 | **`2,272.7` / `1,147.6–1,279.9`** | `8` | `~1,270` | `<50` | `686.9` | JSON | Runs 2 separate `orders x payments` aggregations scanning `1.47M` `len=8` index rows |
| `GET /dashboard/api/revenue-series` | T3 / T4 (no `store_id`) | 200 | **`1,126.0–2,006.1`** | `9–17` | `1,110+` | `8–15` | `554.1–629.7` | `5.6 KB` JSON | `computeAccrualDailySales` runs 2x (`525ms+554ms`), `orders` range `259k–284k` + `order_returns type=ALL` |
| `GET /dashboard/api/revenue-series` *(with `?store_id=4`/`5`)* | T3 (`s=4` / `s=5`) | 200 | **`125.6` / `139.3`** | `9` | `111.5 / 132.7` | `14.1 / 6.6` | `~55` | `5.3 KB` JSON | Uses `idx_orders_tenant_store_date_status` (`32k` rows) when `store_id` present — proves missing tenant-date index! |
| `GET /finance` | T4 (`s=8`) | 200 | **`697.3`** | — | — | — | `265.5` | — | `journal_entries` latest `posting_date` without `(tenant_id, posting_date, id)` index + 4 `count()` queries |
| `GET /customers` | T3 / T4 | 200 | **`568.9–614.6`** | `26–51` | `17.8–44.9` | **`545.4–569.7`** | `7.8–19.1` | `391.8–434.3 KB` / `1.3 KB` | **`150+ twMerge()` calls (`~456 ms` CPU)** across 15 rows × action menus + **7 inline modals** (`4,988` HTML lines) |
| `GET /discounts` | T3 (`s=4`) | 200 | **`550.5`** | `21` | `309.7` | `240.7` | **`295.8`** | `216.0 KB` / `0.6 KB` | `withCount('redemptions')` correlated subquery scans `31,443` `idx_dr_tenant_discount_status` rows per discount |
| `GET /hr/schedules` | T3 (`s=4`) | 200 | **`512.0`** | **`58`** | `91.0` | **`421.0`** | `44.9` | `456.7 KB` / `0.4 KB` | Matrix grid renders full employee × 7-day Blade matrix + high `twMerge` / query count |
| `GET /finance/journal-entries` | T4 (`s=8`) / T3 | 200 | **`514.1` / `251.6–344.4`** | `23` | `74.3` | `270.0` | `35.9–86.0` | `332.4 KB` / `0.7 KB` | **0 default date range** (`dateFrom=''`) + `COUNT(*)` + filesort on `69.8k` `journal_entries` |
| `GET /purchasing/orders` | T3 / T4 | 200 | **`381.0–483.0`** | `26–51` | `77.6` | `303.4` | `63.9–66.9` | `366.5 KB` / `0.7 KB` | `WithSorting` / `purchase_orders` `COUNT(*)` (`63.9 ms`) + `twMerge` layout/table overhead |
| `GET /purchasing/grns` | T3 / T4 | 200 | **`432.8` / `476.8`** | `23–24` | `121.8–148.7` | `311.0–328.1` | `76.2–99.4` | `325.5–335.8 KB` / `0.7 KB` | `purchase_orders` query (`76–99 ms`) + Blade render `twMerge` overhead |
| `GET /orders` (`today` / `?datePreset=month`) | T3 / T4 | 200 | **`372.8–443.2`** (`309.8` mo) | `29–32` | `24.8–146.8` | `285.0–296.3` | `19.1` | `347.0–390.3 KB` / `0.8 KB` | Subquery `COUNT(order_items)` per row + 7 eager loads + summary aggregate + `twMerge` (`page=100`: `495.1ms`, `page=5000`: `233.1ms`) |
| `GET /transaction` (POS Cashier) | T3 / T4 | 200 | **`253.5–358.0`** | **`81–110`** | `51.7–65.3` | `201.8–268.6` | `7.8` | `466.1–483.7 KB` / `1.6 KB` | `25x` `cache` DB hits (`MenuCacheService` + settings + nav) + `8x stores` + `467 KB` SSR POS grid |
| `GET /customers/credit` | T3 (`s=4`) | 200 | **`395.8`** | `22` | `17.3` | `378.6` | `2.3` | `315.1 KB` / `0.6 KB` | `twMerge` + large modal/DOM HTML render (`378.6 ms` PHP) |
| `GET /purchasing/invoices` | T3 (`s=4`) | 200 | **`390.3`** | `25` | `58.9` | `331.4` | `22.2` | `321.0 KB` / `0.7 KB` | `supplier_invoices` `COUNT(*)` + `twMerge` render |
| `GET /sales/quotations` | T3 (`s=4`) | 200 | **`362.6`** | `26` | `25.3` | `337.3` | `2.7` | `352.1 KB` / `0.8 KB` | `twMerge` + modal/table HTML (`352.1 KB`) |
| `GET /sales/invoices` / `orders` | T3 / T4 | 200 | **`340.8–354.8`** | `24–25` | `17.0–24.6` | `316.2–330.8` | `2.9–3.1` | `281.0–356.9 KB` / `0.8 KB` | `twMerge` + modal/table HTML |
| `GET /purchasing/suppliers` | T3 (`s=4`) | 200 | **`350.5`** | `23` | `19.6` | `330.9` | `2.2` | `270.0 KB` / `1.1 KB` | `twMerge` + modal/table HTML |
| `GET /hr/employees` | T3 (`s=4`) | 200 | **`347.2`** | `29` | `20.7` | `326.5` | `2.2` | `320.1 KB` / `0.8 KB` | `twMerge` + employee modals/HTML |
| `GET /customers/instruments` | T3 / T4 | 200 | **`336.1` / `356.7`** | `20–21` | `14.6–18.0` | `321.5–338.7` | `3.1–3.6` | `381.6–414.9 KB` / `0.9 KB` | **Unbounded `Customer` `<select>` dropdown** inside gift-card/store-credit modals (`381–415 KB` HTML!) + `twMerge` |
| `GET /finance/chart-of-accounts` | T3 (`s=4`) | 200 | **`330.3`** | `22` | `16.3` | `314.0` | `1.6` | `316.1 KB` / `0.6 KB` | Renders full COA tree + modals + `twMerge` |
| `GET /products` | T3 / T4 | 200 | **`326.2–344.2`** | `26–27` | `15.5–20.6` | `306.7–323.6` | `1.9` | `313.0–355.5 KB` / `—` | `categories`/`brands`/`media` + `<x-erp.data-table>` / `twMerge` PHP CPU (`314–324 ms`) |
| `GET /customers/groups` | T3 (`s=4`) | 200 | **`289.4`** | `40` | `27.9` | `261.5` | `7.1` | `200.1 KB` / `0.5 KB` | `40` queries (`price_lists` + `nav`/`cache`) + `twMerge` |
| `GET /finance/accounting-periods` | T3 / T4 | 200 | **`277.1–284.8`** | `19–31` | `11.5–15.3` | `265.6–269.6` | `1.7` | `251.7–262.5 KB` / `0.5 KB` | Layout + table `twMerge` overhead |
| `GET /inventory/ingredients` | T3 / T4 | 200 | **`279.8` / `176.7`** | `19–21` | `9.5–13.1` | `167.2–266.8` | `1.7` | `207.2–306.3 KB` / `0.6 KB` | Empty on T4 Retail vs full F&B table/modals on T3 |
| `GET /hr/payroll` | T3 / T4 | 200 | **`271.9` / `292.0`** | `24–43` | `14.0–36.7` | `255.3–257.9` | `1.6–19.6` | `258.4–269.2 KB` / `0.5 KB` | `payroll_batches` + T4 `orders` notification query + `twMerge` |
| `GET /hr/attendance` | T3 / T4 | 200 | **`251.4–257.9`** | `26–28` | `26.3–27.8` | `225.1–230.0` | `9.5–12.7` | `236.5–247.4 KB` / `0.5 KB` | `attendance_records` + `twMerge` |
| `GET /inventory/opnames` | T3 (`s=4`) | 200 | **`245.2`** | `26` | `21.1` | `224.1` | `5.8` | `272.1 KB` / `0.7 KB` | Subquery `COUNT(stock_opname_items)` + `twMerge` |
| `GET /shifts` *(after T4, low shift rows)* | T4 (`s=8`) | 200 | `231.9` | **`85`** | — | — | — | — | **`63` duplicate queries** (`roles` + `cache` + `nav`) |
| `GET /workflow/approvals` | T3 (`s=4`) | 200 | **`225.4`** | `19` | `19.6` | `205.7` | `2.7` | `166.3 KB` / `0.5 KB` | Layout + `twMerge` |
| `GET /retail/barcodes` / `shelf-labels` / `exchanges` | T4 (`s=8`) *(T3=403)* | 200 | `152.9–217.2` | `18–46` | `11.7–45.2` | `141.2–202.8` | `1.5–20.4` | `184.4–239.5 KB` / `0.5 KB` | T3 properly blocked (`403` vertical guard); T4 `shelf-labels` hits `46` queries |
| `GET /sales/returns` | T3 (`s=4`) | 200 | **`204.0`** | `20` | `18.4` | `185.6` | `3.2` | `188.0 KB` / `0.5 KB` | Layout + `twMerge` |
| `GET /kds` | T3 (`s=4`) *(T4=403)* | 200 | `192.7` | `25` | `63.6` | `129.2` | `38.6` | `66.7 KB` / `0.3 KB` | Lean dedicated KDS layout (`66.7 KB`); T4 blocked `403`; `order_items` `EXISTS(orders)` `38.6 ms` |
| `GET /inventory/ledger` | T4 (`s=8`) | 200 | `174.0–178.8` | `20` | `15.0` | `163.9` | `3.7` | `221.5 KB` / `0.4 KB` | **Misleadingly fast on T4 ONLY because `ingredient_stock_movements` has `0` rows** (Retail ledger missing!) |
| `GET /hr/leaves`, `/inventory/adjustments`, `/pricing/*`, `/finance/fixed-assets`, `/manufacturing/orders`, `/activity-logs` | T3 (`s=4`) | 200 | `168.7–190.8` | `21–29` | `11.6–18.8` | `151.0–172.9` | `1.4–3.5` | `178.6–222.0 KB` / `0.5–1.3 KB` | Queries > 15 due to shared layout/cache tax |
| **`GET /finance/bank-reconciliation`** (`#[Lazy]`) | T3 (`s=4`) | 200 | **`118.3`** | `17` | `9.0` | `109.3` | `1.7` | `163.4 KB` / `0.6 KB` | **`#[Lazy]` reference benchmark** — fast initial shell |
| **`GET /hr/commissions`** (`#[Lazy]`) | T3 (`s=4`) | 200 | **`134.4`** | `17` | `10.8` | `123.6` | `1.9` | `159.0 KB` / `0.4 KB` | **`#[Lazy]` reference benchmark** — fast initial shell |

---

### 3.2 Direct `ExecutiveDashboardService::getMetrics()` Sub-Call Timing Breakdown (`bypassCache: true`)
Measured across branches:
- **T3 (`b=4`)**: `18,014.9 ms` (`13,066` orders) · **T3 (`b=5`)**: `17,076.6 ms` (`11,245` orders) · **T3 (`b=all`)**: **`42,381.3 ms`** (`50,596` orders)
- **T4 (`b=8`)**: `21,295.1 ms` (`13,629` orders) · **T4 (`b=9`)**: `11,019.4 ms` (`12,061` orders) · **T4 (`b=all`)**: **`47,110.9 ms`** (`69,613` orders)

Isolated sub-call breakdown for **T3 `b=all` (`point_of_sales`)**:

| Sub-Method (`ExecutiveDashboardService` / Helpers) | Time (ms) | Queries | Why It Is Slow (`file:line` & `EXPLAIN`) |
|---|---:|---:|---|
| `DashboardOperationsQueryService::getRecentTransactions(..., 100, 1)` | **`14,304.2`** | `2` | `DashboardOperationsQueryService.php:484-497` — runs `COUNT(*)` across all `648k` orders with 3 `LEFT JOIN`s, then `ORDER BY o.created_at DESC LIMIT 100` filesorting `648k` rows (missing `(tenant_id, created_at, id)` index) |
| `DashboardOperationsQueryService::getOutletComparison()` | **`6,259.9`** | `4` | `DashboardOperationsQueryService.php:157-216` — 30d `orders` scan + `order_items × orders` COGS join lacking `(tenant_id, order_date, order_status)` index |
| `DashboardOverviewQueryService::getRevenueWaterfallBridge()` | **`5,776.1`** | `7` | `DashboardOverviewQueryService.php:421` — **duplicates `getKpis()` in full** (`7` redundant heavy queries!) |
| `DashboardOverviewQueryService::getKpis()` | **`5,714.0`** | `7` | Runs `computeAccrualDailySales()` twice + `payments type=ALL` (`1,490,563` rows, `2.33 s`) + `computeCogs()` (`1.47M` idx scan) |
| `DashboardOperationsQueryService::getDemandHeatmap()` | **`5,115.1`** | `1` | `DashboardOperationsQueryService.php:30-58` — **`type=ALL` `1,500,574` rows**, `Using temporary; Using filesort`; ignores `$period` |
| `DashboardOverviewQueryService::getSalesMix()` | **`3,373.1`** | `3` | `DashboardOverviewQueryService.php:449-483` — `order_items × orders` + calls `getPaymentMethodBreakdown()` redundantly |
| `DashboardOperationsQueryService::getProductUnitEconomics()` | **`3,321.6`** | `2` | `DashboardOperationsQueryService.php:292-322` — `COUNT(DISTINCT product_id)` + `order_items × orders` `GROUP BY` 5 columns; ignores `$period` |
| `DashboardOverviewQueryService::getPaymentMethodBreakdown()` | **`2,220.2`** | `2` | `idx_orders_tenant_store_date_status` (`len=8`, `tenant_id` only = `1,468,130` index rows) joined with `payments` twice |
| `DashboardOverviewQueryService::getProfitabilityCombo()` | **`1,800.1`** | `2` | `MetricRegistry` UNION + `idx_orders_tenant_store_date_status` `len=8` (`1,468,130` rows) COGS join |
| `DashboardOverviewQueryService::getRevenueSeries()` | **`1,331.5`** | `3` | Calls `computeAccrualDailySales()` (`orders_date_status_code_index` `258k–284k` rows + `order_returns type=ALL` `10k` rows) twice |
| `getOperationalAlerts` / `computeGlTrustIndicator` / `getInventoryIntelligence` | `52.8 / 42.4 / 3.1` | `5 / 2 / 2` | Minor (`orders void_pending` + `journal_entries` + `products`) |

---

### 3.3 Verified `EXPLAIN` Plans & Exact Missing Composite Indexes

Measured via `EXPLAIN` and `SHOW INDEX` on `point_of_sales`:

1. **`payments` (`1,603,327` rows — ZERO `created_at` / `status` indexes):**
   - `/reports/sales` & `/dashboard/api/waterfall-bridge` (`WHERE tenant_id = ? AND status IN (?, ?) AND created_at BETWEEN ? AND ?`):
     - `EXPLAIN`: `type=ALL`, `key=NULL`, `rows=1,490,563`, `Extra=Using where` (`2,332.1 – 2,534.9 ms`).
   - `ShiftService::getCashSummary()` (`app/Modules/Sales/Services/ShiftService.php:560-567` — `WHERE payments.tenant_id = ? AND (payments.shift_id = ? OR orders.shift_id = ?) AND payments.payment_method = 'cash' AND payments.status IN ('captured', 'voided')`):
     - `EXPLAIN`: `tbl=payments type=ALL key=NULL rows=1,490,563 Extra=Using where` (`3,638.4 – 5,597.8 ms`). Cross-table `OR orders.shift_id = ?` blocks index use on `payments_shift_id_composite_foreign`.
2. **`orders` (`1,542,867` rows — has `(tenant_id, store_id, order_date, order_status)` ONLY; NO `(tenant_id, order_date, order_status)`, NO `(tenant_id, created_at, id)`, NO `(tenant_id, order_status, created_at)`):**
   - `/dashboard/api/demand-heatmap` (`WHERE tenant_id = ? AND order_status IN (?, ?) AND order_date BETWEEN ? AND ? GROUP BY WEEKDAY(...), HOUR(...)`):
     - `EXPLAIN`: `type=ALL`, `key=NULL`, `rows=1,500,574`, `Extra=Using where; Using temporary; Using filesort` (`3,967.4 ms`).
   - `ProfitabilityCombo` & `PaymentVolume` (`store_id` omitted):
     - `EXPLAIN`: `tbl=o type=ref key=idx_orders_tenant_store_date_status key_len=8 ref=const rows=1,468,130` — `store_id` sits between `tenant_id` and `order_date`, forcing full tenant index scan!
   - `SalesAnalyticsService::getBasketAnalysis()` & `getTopProducts()` (`WHERE tenant_id = ? AND order_status IN (?, ?) AND created_at BETWEEN ? AND ?`):
     - `EXPLAIN`: picks non-tenant `key=orders_status_created_at_index` (`rows=272,217`, `Using temporary; Using filesort`), joining `3.35M`-row `order_items` (`9.88 – 11.63 s`).
   - `DashboardService::getDashboardMetrics()` (`app/Modules/Reporting/Services/DashboardService.php:87-100`):
     - All-time `SUM(order_amount)` + `MONTH(created_at)` `CASE WHEN` scans all tenant rows (`6.82 s` on T3).
   - `DashboardOperationsQueryService::getRecentTransactions()` (`orders WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 100`):
     - Filesorts `648k–894k` rows (`14.3 s`).
   - `notification-dropdown.blade.php:69` (`WHERE tenant_id = ? AND order_status = 'void_pending'`):
     - `33.5 ms` on T4 (`893k` orders) due to missing `(tenant_id, order_status, store_id)`.
3. **`order_returns` (inside `MetricRegistry` / `SalesAndPosMetricProvider.php:334-349`):**
   - `WHERE tenant_id = ? AND status = ? AND COALESCE(completed_at, created_at) BETWEEN ? AND ?`:
     - `EXPLAIN`: `id=3 UNION tbl=order_returns type=ALL key=NULL rows=10,241 Extra=Using where; Using temporary; Using filesort`. `COALESCE(...)` makes `idx_order_returns_tenant_store_status_completed` non-sargable, and there is no tenant-wide `(tenant_id, status, completed_at)`.
4. **`ingredient_stock_movements` (`3,886,876` T3 rows) & `stock_movements` (`2,292,570` rows):**
   - `/inventory/ledger` (`WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 15`): zero `(tenant_id, created_at, id)` index -> filesorts **`3.89M` rows** (`11,561.6 ms`). Same index deficit on `stock_movements` (`2.26M` T4 rows). `ism_forecast_type_date_ingredient_index (type, created_at, ingredient_id)` also omits `tenant_id` prefix!
5. **`journal_entries` (`69,846` rows) & `loyalty_ledger` (`399,626` rows):**
   - `journal_entries` only has `(tenant_id, store_id, posting_date)` — tenant-wide queries (`FinanceDashboardController`, `JournalEntryManager`) filesort `62k–69k` rows (`86.0–265.5 ms`).
   - `loyalty_ledger` has no `(tenant_id, created_at, id)` or `(tenant_id, store_id, created_at)` index (`356k` rows filesort).
6. **`discount_redemptions` (`157,218` rows):**
   - `/discounts` (`DiscountManager.php:207`): correlated subquery scans `31,443` `idx_dr_tenant_discount_status` index entries per discount (`295.8 ms`).

---

## 4. Pillar 3 — Livewire, Frontend Payload & Perceived Performance Audit

1. **Runtime `TailwindMerge` PHP CPU Penalty (`413–456 ms` / 150 calls):**
   - `gehrisandro/tailwind-merge-php 1.2.0` is called across 50+ `<x-ui.*>` components (`table-actions.blade.php:40`, `table-action-item.blade.php:18,25`, `data-table.blade.php:25`, `button`, `badge`, `select`, `input`, `modal`, etc.).
   - Even when `$attributes->get('class')` is empty or repetitive inside a `@foreach` table loop (`15 rows × 6–7 components` = `90+` calls + modals), PHP parses Tailwind class strings via regex on every call. Directly causes `php=306–570 ms` across `/customers`, `/products`, `/hr/schedules`, `/orders`, `/purchasing/*`, `/sales/*`.
2. **Inline Modal & `<select>` DOM Bloat (`320–484 KB` HTML despite `≤ 1.6 KB` Livewire Snapshots):**
   - Livewire snapshot payloads (`wire:snapshot`) are already very lean (`0.3 KB – 1.6 KB` across all routes), **but initial HTML is 2–3× oversized**:
     - `/customers`: **`420.3–434.3 KB`** (`4,988` lines, **`7` rendered `<x-ui.modal>` trees**, **`24` `x-teleport`**, **`20` SVGs**) always rendered in DOM even when closed!
     - `/customers/instruments`: **`381.6–414.9 KB`** HTML (embeds full tenant customer `<option>` lists into multiple modals).
     - `/hr/schedules`: **`456.7 KB`** HTML (`work_schedules` full matrix).
     - `/transaction`: **`466.1–483.7 KB`** HTML (eager SSR POS menu catalog DOM).
3. **Underuse of `#[Lazy]` (`2` components out of `55+` Livewire pages):**
   - Only `BankReconciliationWorkbench` (`118.3 ms`) and `CommissionManager` (`134.4 ms`) use `#[Lazy]`.
   - `AdvancedAnalyticsDashboard` (`routes/reports.php:40`) does NOT use `->lazy()` (causing `22.6s–31.3s` blocking load on `/analytics`).
4. **Polling & Navigation Mechanics:**
   - `wire:poll` is well-controlled (only `kds/board.blade.php:2` uses `wire:poll.30s.visible="$refresh"`).
   - `setInterval` timers are scoped cleanly (`app.blade.php:104` nav progress bar, `checkout-modal.blade.php:625`, `async-export-button.blade.php:22`).
   - Fonts (`resources/css/fonts.css:7-24`) are properly self-hosted WOFF2 (`/fonts/plus-jakarta-sans.woff2`, `/fonts/material-symbols-rounded.woff2`).
   - Vite bundle (`public/build/manifest.json`): `app-DZeOfTGq.js` is **`47,922` B** (within budget); however `app-B2FBo_Qw.css` is **`220,958` B** (`221 KB`), and dynamic chunk `vendor-echarts-Ck6jkss8.js` is **`1,084,250` B (`1.08 MB`)** because full `echarts` (not tree-shaken `echarts/core`) is bundled.

---

## 5. Pillar 4 — Top Ranked Bottlenecks & Tier-1 Functional / Spec Integrity Defects

### 5.1 Priority Bottlenecks (`P0` -> `P2`)

| Priority | Defect / Bottleneck | Verified Location (`file:line`) | Measured Impact |
|---|---|---|---|
| **P0-1** | **Cross-Tenant Sync `RestockPredictionService::recomputeAll()` Inside HTTP `GET /dashboard`** | `DashboardService.php:440-442`, `RestockPredictionService.php:25-58` | T4 (`0` ingredients) always has empty `ingredient_restock_forecasts` -> loops `Tenant::all()`, scans `3.89M` T3 rows (`6.46 s`), runs `23x UPDATE` on T3 from T4's GET! |
| **P0-2** | **`DashboardController` Runs All 4 Metric Services + Unbounded `getRecentTransactions(100)`** | `DashboardController.php:99,111-113`, `DashboardOperationsQueryService.php:484-497` | `/dashboard` takes **`58.2s` (T3) / `106.6s` (T4)**; `getRecentTransactions(100)` alone takes **`14.3 s`** filesorting `648k–894k` orders! |
| **P0-3** | **Missing Million-Row Composite Indexes (`orders`, `payments`, `ingredient_stock_movements`, `stock_movements`, `order_returns`)** | DB Schema (`SHOW INDEX` / `EXPLAIN`) | Full table scans (`1.49M–1.50M` rows `type=ALL` -> `2.3s–4.1s`) on Payments/Heatmap/Reports and `3.89M`-row filesort (`11.56s`) on `/inventory/ledger`. |
| **P0-4** | **`ShiftService::getCashSummary()` Cross-Table `OR` + `/shifts` `35x` `roles` N+1** | `ShiftService.php:560-567`, `ShiftManager.php:288`, `shift-manager.blade.php:406` | `payments LEFT JOIN orders` scans `1.49M` rows (`type=ALL`, `3.64–5.60s`) + missing `->with('role')` fires `35x` redundant `roles` queries. |
| **P0-5** | **Un-lazy `/analytics` + Self-Join `SalesAnalyticsService` Scans** | `routes/reports.php:40`, `SalesAnalyticsService.php` | `/analytics` blocks initial HTTP render for **`22.6s–31.3s`** instead of rendering shell in `< 150ms` with `#[Lazy]` + pre-aggregated/indexed queries. |
| **P0-6** | **Runtime `TailwindMerge` PHP CPU Overhead (`413–456 ms` / 150 calls)** | `resources/views/components/ui/*` + `tailwind-merge-php 1.2.0` | Slows EVERY ERP table & page above `200 ms` (`/customers` `569–615ms`, `/products` `326ms`, `/profile` `183ms`). |
| **P1-1** | **Unmemoized `NavigationVisibilityResolver::resolveActiveVertical()` + `Command Palette` Inline Bloat + `CACHE_STORE=database`** | `NavigationVisibilityResolver.php:90-127`, `command-palette.blade.php`, `module-sub-nav.blade.php:64` | Adds `15–25` DB queries + `59.7 KB` HTML JSON + `110+ ms` layout overhead to EVERY route in the app. |
| **P1-2** | **Unbounded Tables Without Date Defaults (`/inventory/ledger`, `/finance/journal-entries`) & Correlated `/discounts` `withCount`** | `IngredientLedger.php`, `JournalEntryManager.php:41-45`, `DiscountManager.php:207` | `/inventory/ledger` filesorts all history (`11.56s`); `/discounts` spends `295.8ms` counting `157k` redemptions row-by-row. |
| **P2-1** | **Full `ECharts` Chunk (`1.08 MB`), Large Inline Modals (`434 KB` HTML), Non-SPA Perspective Select (`window.location.href`)** | `vite.config.js`, `app.blade.php:197`, `outlet-comparison.blade.php:75`, `customer-manager.blade.php:181-675` | Heavy first-load CSS/JS transfer, huge HTML payloads for closed modals, full-page reload on dashboard perspective/branch clicks. |

### 5.2 Tier-1 Functional, Multi-Branch & Data Integrity Bugs Discovered

1. **Dashboard Cash / Receipt Queries Broken Against Live `captured` Payments (`P0` Data Accuracy):**
   - 100% of `payments` rows in `point_of_sales` (`1,603,327` rows) use `status = 'captured'`, **`0` rows use `'success'`**.
   - `CashierWorkspaceService.php:87` (`->where('p.status', 'success')`) returns **`Rp 0` for all Cash/QRIS/Card/E-Wallet shift breakdowns**.
   - `DashboardOperationsQueryService.php:549` (`getTransactionReceiptDetail()` `->where('status', 'success')`) returns **empty `$tenders = []`** in the Digital Receipt drawer!
2. **Broken Multi-Branch State Sync, Cache Keys & Authorization on Dashboard (`P1` Security + Multi-Branch):**
   - **StoreSwitch Cache Key Mismatch:** `StoreSwitchController.php:99-103` invalidates `pos:dashboard:{$tenantId}:{scope}:metrics`, whereas `DashboardService.php:56` reads/writes `:metrics_v3`.
   - **Executive Cache Key Missing-`$` Bug:** `ExecutiveDashboardService.php:86` writes literal `perm_{permHash}` instead of `perm_{$permHash}`, colliding across users with the same role ID who have different permission overrides.
   - **Chart APIs Ignore Header Branch Switcher & Trust Unvalidated `?store_id=`:** `bridge-and-demand.blade.php:39` and all 4 drilldowns in `executive-workspace.blade.php:207,225,244,263` only forward `request()->query('store_id')`, ignoring `session('active_store_id')` / `$activeStoreId` when switching stores via header dropdown. Meanwhile `DashboardChartApiController.php:31,53,65,85,96,110,126,141,155` casts `$request->input('store_id')` without checking `$user->canAccessStore($storeId)`.
   - **Dangerous `$user->store_id` Accessor + Cross-Tenant `?? 1` Fallback:** `users` has no `store_id` column; `User::getStoreIdAttribute()` (`User.php:163-168`) lazy-loads `$this->stores()->first()`, ignoring `TenantContext::getStoreId()` (`u19->getStoreId()` returned `4` even when switched to `store_id = 5`!) and causing `ExecutiveDashboardService.php:69`, `ManagerDashboardService.php:48`, `CashierWorkspaceService.php:40`, and `notification-dropdown.blade.php:21` to stay pinned to the first store or fall back to **`store_id = 1` (Tenant 1!)** when `stores()->first()` is null. (`WorkforceScheduler.php:42` & `AttendanceMonitor.php:45` similarly pick `Store::first()` instead of `TenantContext::getStoreId()`.)
3. **Hardcoded Synthetic Dashboard Values & Ignored Date Filters (`P1` Spec Integrity):**
   - `DashboardOverviewQueryService.php:544-545`: 7-day Margin% sparkline is **hardcoded to `42.5`** for every day with revenue, and Cash Collected sparkline **copies Accrual Net Sales (`$cash[] = $n`)** instead of querying `payments`!
   - `DashboardOperationsQueryService.php:340`: Product Unit Economics sparkline is **hardcoded to `[$rev * 0.1, $rev * 0.15, $rev * 0.12, $rev * 0.18, $rev * 0.2, $rev * 0.15, $rev * 0.1]`**.
   - `DashboardOperationsQueryService.php:34,305`: `getDemandHeatmap()` and `getProductUnitEconomics()` accept `$period` (`today`, `7d`, `14d`, `30d`) but **hardcode `subDays(29)`** (always 30 days).
4. **Orphaned Retail Product Stock Movement Ledger & Broken Alert Deep-Links (`P1` UX Completeness):**
   - Retail Tenant 4 has **`2,255,271` rows** in `stock_movements`, yet `routes/inventory.php:26` (`/inventory/ledger`) exclusively mounts `IngredientLedger` (`ingredient_stock_movements`, **`0` rows on Retail**). Retail has **no UI screen** for product stock movements (`stock_movements` is only reachable via async export!).
   - `DashboardOperationsQueryService.php:465,601,620,663` emits broken deep-links returning `404`: `/inventory/stock-opname` (actual: `/inventory/opnames`), `/pos` (actual: `/transaction`), `/pricing` (actual: `/discounts` or `/pricing/promotions`).
   - `notification-dropdown.blade.php:21,69` & `DashboardOperationsQueryService.php:590,624` count `void_pending` orders and out-of-stock SKUs **tenant-wide without `$storeId` scoping**, causing branch alert leaks.

---

## 6. Phased Wave 11 Execution Plan (`WS1` – `WS4`)

*(Adhering strictly to `AGENTS.md`: 13 Bounded Contexts `ADR-102`, no thin wrappers `ADR-114`, `App\Platform\Money\Money` `ADR-106`, `TenantContext` fail-closed scoping, `phpunit --testsuite=Arch,Unit` + `phpstan` + `pint` gates.)*

### Workstream 1 (`WS1`) — Million-Row Composite Indexes & Hot SQL Rewrites (**Target: SQL < 30 ms**)
1. **Additive Composite Index Migration (MariaDB online/composite):**
   - `orders`:
     - `idx_orders_tenant_created_id (tenant_id, created_at, id)` -> eliminates `14.3 s` filesort in `getRecentTransactions()`, `OrderHistory`, reports
     - `idx_orders_tenant_status_date (tenant_id, order_status, order_date, subtotal_amount, discount_amount, order_amount)` -> covering index for consolidated "All Branches" dashboard KPIs, `MetricRegistry`, and `getDemandHeatmap()` (`3.97 s` -> `< 30 ms`)
     - `idx_orders_tenant_status_created (tenant_id, order_status, created_at)` -> accelerates `SalesAnalyticsService`, notification badge (`void_pending`), EOD checks
     - `idx_orders_tenant_store_created_id (tenant_id, store_id, created_at, id)` -> accelerates branch `OrderHistory` and hourly traffic
   - `payments`:
     - `idx_payments_tenant_status_created (tenant_id, status, created_at, payment_method, amount)` -> eliminates `type=ALL` (`1.49M` rows, `2.33–2.53 s` -> `< 15 ms`) on `/reports/sales` & `/dashboard/api/waterfall-bridge`
     - `idx_payments_tenant_store_status_created (tenant_id, store_id, status, created_at, payment_method, amount)` -> covers branch-scoped `/reports/sales`
     - `idx_payments_tenant_shift_method_status (tenant_id, shift_id, payment_method, status, amount)` -> supports shift cash summary index range scan
   - `order_returns`:
     - `idx_order_returns_tenant_status_completed (tenant_id, status, completed_at, store_id, subtotal_returned)` -> eliminates `type=ALL` on `MetricRegistry` UNION
   - `ingredient_stock_movements` & `stock_movements`:
     - `idx_ism_tenant_created_id (tenant_id, created_at, id)` & `idx_ism_tenant_type_created_ing (tenant_id, type, created_at, ingredient_id)` -> eliminates `11.56 s` filesort on `/inventory/ledger` & accelerates RestockPrediction job
     - `idx_sm_tenant_created_id (tenant_id, created_at, id)` & `idx_sm_tenant_store_created_id (tenant_id, store_id, created_at, id)` -> prepares `stock_movements` (`2.26M` rows) for UI ledger & exports
   - `journal_entries` & `loyalty_ledger`:
     - `idx_je_tenant_posting_id (tenant_id, posting_date, id)`
     - `idx_loyalty_tenant_created_id (tenant_id, created_at, id)`
2. **Hot SQL & Service Rewrites:**
   - **Kill HTTP Sync `recomputeAll()`:** Remove `RestockPredictionService::recomputeAll()` call from `DashboardService.php:440-442`; dispatch/rely solely on scheduled command (`tenants` chunked) and guard empty forecasts gracefully (especially for Retail tenants with 0 ingredients).
   - **De-duplicate & Rewrite `DashboardController` + Services (`app/Modules/Reporting/`):**
     - Load **only the active archetype's data** (`executive` OR `manager` OR `cashier`) instead of executing all 4 services on every `/dashboard` hit (`DashboardController.php:99,111-113`).
     - In `DashboardOperationsQueryService::getRecentTransactions()`, remove the full-table `COUNT(*)` (`LIMIT + 1` or cached/date-bounded recent window of 7 days by default) and strip unused `LEFT JOIN`s from counting.
     - Eliminate `getRevenueWaterfallBridge()` -> `getKpis()` and `getSalesMix()` -> `getPaymentMethodBreakdown()` duplicate executions.
     - Rewrite `DashboardService::getDashboardMetrics()` all-time KPI query to avoid full-history `MONTH(created_at)` case-scans (pre-bound current vs previous month ranges + fast precomputed/cached lifetime summary).
     - Fix `MetricRegistry::computeAccrualDailySales()` (`SalesAndPosMetricProvider.php:334-349`) to avoid `COALESCE(completed_at, created_at)` wrapper so `(tenant_id, status, completed_at)` index hits cleanly.
   - **Rewrite `ShiftService::getCashSummary()` (`app/Modules/Sales/Services/ShiftService.php:560-567`):** Split `payments.shift_id = ? OR orders.shift_id = ?` into two index-backed queries (direct `payments.shift_id` + `WHERE payments.order_id IN (orders WHERE shift_id = ?)`), cutting `3.64–5.60 s` `type=ALL` down to `< 5 ms`.
   - **Optimize `ShiftManager` (`app/Livewire/ShiftManager.php:288`):** Add `->with('role')` on `$eligibleCashiers` to eliminate `35x` `roles` `N+1`.
   - **Optimize `DiscountManager` (`app/Livewire/DiscountManager.php:207`):** Replace `withCount('redemptions')` correlated subquery (`295.8 ms`) with a single grouped `DB::table('discount_redemptions')->where('tenant_id', ...)->whereIn('discount_id', $pageIds)->where('status', 'applied')->groupBy('discount_id')` query.
   - **Add Default Date Windows + Cursor/Simple Pagination Options:** Default `/inventory/ledger` & `/finance/journal-entries` to last 30 days (`dateFrom`), and evaluate `simplePaginate()` on million-row ledgers (`IngredientLedger`, `OrderHistory` / `getRecentTransactions`).

### Workstream 2 (`WS2`) — Request Pipeline, Cache Architecture & Memoization (**Target: Queries ≤ 15/page**)
1. **Per-Request Memoization (`app/Platform/Navigation/NavigationVisibilityResolver.php`, `SetTenantContext.php`, `CapabilityManager.php`):**
   - Memoize `resolveActiveVertical()`, `visiblePagesFor()`, `sidebar()`, and `commandPaletteItems()` per `(user_id, tenant_id, store_id)` in-request + short TTL cache.
   - Remove redundant DB calls in `branch-switcher.blade.php` (reuse `TenantContext::getAllowedStoreIds()` / cached stores from `SetTenantContext` and cache active shift summary per user for 30s or memoize).
   - Unify `EnsureVerticalCapability` & `CapabilityManager::resolve()` to reuse request-scoped/cached capabilities instead of re-querying `stores`/`tenants`/`capabilities`.
2. **Cache Driver & `Command Palette` Architecture:**
   - Support Redis/Memcached or optimized `file`/APCu store guidance in `.env.example` / deployment docs (`database` cache causes `25x` extra MySQL roundtrips on `/transaction`!). Keep `SetTenantContext` & `MenuCacheService` friendly to non-DB cache drivers cleanly.
   - Refactor `command-palette.blade.php` (`59.7 KB` HTML + `20` queries per page!) to load command items lazily on open (`GET /api/navigation/command-palette` or Alpine fetch cached per user/store/role) or render minimal static shortcuts server-side -> saves **~60 KB HTML** and **20 SQL queries** on EVERY page!
3. **Notification Dropdown Optimization (`notification-dropdown.blade.php`):**
   - Convert notification polling/badges to a lightweight deferred/cached JSON endpoint or `#[Lazy]` component, scope `void_pending` by `(tenant_id, store_id)` using the new `(tenant_id, order_status, created_at)` index, fix `$user->store_id` -> `app(TenantContext::class)->getStoreId()`, and scope out-of-stock badge via `product_stock_balances` for the active branch.

### Workstream 3 (`WS3`) — `twMerge` PHP CPU Elimination, `#[Lazy]` & Frontend Payload (**Target: TTFB < 200 ms**)
1. **Eliminate Runtime `twMerge()` Tax (`~414–456 ms` PHP Savings on Tables!):**
   - Audit and wrap/replace `$attributes->twMerge(...)` in high-frequency `<x-ui.*>` primitives (`table-actions.blade.php`, `table-action-item.blade.php`, `table/*`, `badge`, `button`, `select`, `input`, `nav-link`, `card`):
     - Fast-path skip `twMerge` entirely when `$attributes->get('class')` is empty/null (zero conflict possible!).
     - Memoize resolved `(baseClasses, overrideClass)` pairs in static/OPcache-friendly array cache or use plain `$attributes->class([$baseClasses])` where defaults don't collide. Target: cut PHP render time on `/customers` from **`560 ms` -> `< 80 ms`** and `/profile` from **`168 ms` -> `< 40 ms`**.
2. **Adopt `#[Lazy]` + Skeletons on Heavy Analytical/Matrix Livewire Components:**
   - Convert `AdvancedAnalyticsDashboard` (`routes/reports.php:40`, `placeholder()` already exists or polish skeleton!) so `/analytics` responds in **`< 150 ms`** (`22.6–31.3 s` -> deferred async Livewire load after fast SQL optimization).
   - Convert heavy Dashboard widgets (Unit Economics, Outlet Comparison, Recent Transactions) into async/lazy sections or on-demand API fetches paired with `<x-ui.skeleton>` states (`dashboardCharts` lazy).
3. **Eliminate Closed Modal & Select HTML Bloat (`420 KB` -> `< 150 KB`):**
   - Defer rendering closed modal bodies cleanly (`@if($showModal)` / `@if($showStatementModal)` / `@if($showAddressModal)` / `@if($showContactModal)` / `@if($showMergeModal)`) in `customer-manager.blade.php`, `LoyaltyAndValueInstrumentManager`, `WorkforceScheduler`, etc., cutting 7–10KB–200KB unused modal DOM per page load.
   - Replace unbounded Customer `<select>` dropdowns in `LoyaltyAndValueInstrumentManager` (`customers/instruments` `382–415 KB`) with async/searchable Livewire lookup (`limit(20)` search).
4. **SPA `wire:navigate` & Asset Bundle Trim:**
   - Replace `window.location.href = this.value` in `layouts/app.blade.php:197` and `outlet-comparison.blade.php:75` with `Livewire.navigate(...)` / `wire:navigate`.
   - Tree-shake `vendor-echarts` (`1,084,250` B) via explicit `echarts/core` + required renderers/charts (`BarChart`, `LineChart`, `PieChart`, `HeatmapChart`, `CanvasRenderer`), targeting `>= 50%` chunk size reduction (`< 500 KB`).

### Workstream 4 (`WS4`) — Tier-1 Multi-Branch, Data Integrity & Functional Remediation
1. **Fix `payments.status` Queries (`captured` vs `success`):**
   - Update `CashierWorkspaceService.php:87` and `DashboardOperationsQueryService.php:549` (plus audit any sibling occurrences) to use canonical `PaymentStatusEnum::Captured->value` (`['captured', 'settled', 'success']` where applicable) so Cashier Shift Breakdown and Dashboard Digital Receipt Drawers display accurate payment tenders on live `1.6M` `captured` rows!
2. **Fix Multi-Branch Resolution & Cache Key Security:**
   - Fix `StoreSwitchController.php:99-103` to invalidate `:metrics_v3` AND `ExecutiveDashboardService` tenant/store cache keys on switch.
   - Fix `ExecutiveDashboardService.php:86` literal `perm_{permHash}` -> `perm_{$permHash}` typo.
   - Stop accessing `$user->store_id` / `$user->getStoreId()` as an active store fallback in `ExecutiveDashboardService.php:69`, `ManagerDashboardService.php:48`, `CashierWorkspaceService.php:40`, `notification-dropdown.blade.php:21`, `WorkforceScheduler.php:42`, and `AttendanceMonitor.php:45` — strictly resolve via `TenantContext::getStoreId()` and fail closed (never `: 1` cross-tenant store ID!).
   - Make `ManagerDashboardService` explicitly handle `'all'` consolidated owner view cleanly or display a deliberate store selector without silently picking Tenant 1's store `1`.
   - Enforce `TenantContext::getAllowedStoreIds()` authorization inside `DashboardChartApiController` on every `?store_id=` input, and inject `$activeStoreId` (including `'all'` -> null) consistently into `bridge-and-demand.blade.php` and `executive-workspace.blade.php` drilldowns!
3. **Eliminate Synthetic/Hardcoded Metrics & Ignored `$period` Filters:**
   - Remove hardcoded `42.5` margin sparkline and accrual-copied `cash_collected` sparkline in `DashboardOverviewQueryService.php:544-545`, replacing with real 7-day daily COGS/margin and `payments` aggregates (or explicit null/empty if omitted).
   - Remove hardcoded `[$rev * 0.1, ...]` sparkline in `DashboardOperationsQueryService.php:340`.
   - Pass `$this->resolveDateRange($period)` consistently inside `DashboardOperationsQueryService::getDemandHeatmap()` (line 34) and `getProductUnitEconomics()` (line 305).
4. **Retail Product Stock Movement UI (`/inventory/ledger` & Sub-Nav) + Fix 404 Deep-Links:**
   - Extend `IngredientLedger` (or add a Retail-capable `ProductStockLedger` / unified Ledger tab on `/inventory/ledger`) so Retail Tenant 4 users can inspect their **`2,255,271` `stock_movements` rows** cleanly (date-bounded last 30 days + store/product filters), matching `InventoryLedgerExport`.
   - Fix broken deep-links in `DashboardOperationsQueryService.php:465,601,620,663` (`/inventory/opnames`, `/shifts` or `/transaction`, `/discounts`).

---

## 7. Measurable Definition of Done & Verification Plan

| Metric | Measured Baseline (Post-10C) | Wave 11 Target | Verification Method |
|---|---:|---:|---|
| `GET /profile` | `183–223 ms`, `30–44 q`, `185 KB` | `< 70 ms`, `≤ 10 q`, `≤ 120 KB` | CLI Kernel trace + `DB::enableQueryLog()` |
| `GET /dashboard` (cold cache) | `58.2 s` (T3) / `106.6 s` (T4) | **`< 350 ms`** (all charts async/lazy) | CLI Kernel trace + `EXPLAIN` (0 `type=ALL`) |
| `GET /dashboard/api/*` (all 5) | `1,126 – 5,579 ms` | **`< 200 ms`** (`p95 < 350 ms`) | CLI Kernel trace + `EXPLAIN` across T3 & T4 |
| `GET /analytics` | `22.6 – 31.3 s` | **`< 150 ms`** initial / async `< 500 ms` | HTTP TTFB + Livewire component benchmark |
| `GET /inventory/ledger` (T3 `3.89M` & T4 `2.26M`) | `13.55 s` (T3) / Missing UI (T4) | **`< 180 ms`**, `≤ 12 q` on both T3 & T4 | CLI trace + Retail `stock_movements` UI check |
| `GET /shifts` | `2.81 – 5.90 s`, `65–80 q` | **`< 150 ms`**, `≤ 12 q` (`0` `roles` N+1) | `EXPLAIN` + Kernel trace |
| `GET /reports/sales` | `2.62 – 2.85 s`, `29 q` | **`< 180 ms`**, `≤ 12 q` | `EXPLAIN` (`payments` index) + Kernel trace |
| Core ERP Tables (`/customers`, `/orders`, `/products`, `/discounts`, `/finance/journal-entries`, `/hr/schedules`) | `310 – 615 ms`, `21–58 q` | **`< 180 ms`**, `≤ 15 q`, `0` filesorts | Kernel trace across T3 & T4 |
| Mandatory CI Quality Gates (`yovel_pos_test`) | Baseline green | **100% green**, 0 ratchet increases | `./vendor/bin/phpunit`, `./vendor/bin/phpstan analyse --memory-limit=1G`, `./vendor/bin/pint --test` |

