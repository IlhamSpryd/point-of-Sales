# Apeiron Systems — Wave 12 Closure Report (Navigation Governance, Entitlement Defense-in-Depth & Tier-1 F&B Table Management)

**Date:** 2026-12-07
**Branch:** `main`
**Baseline:** `3345ad5c` (`docs(audit): publish Wave 11B frontend closure report`)
**Source Audit:** `docs/audit/INDEPENDENT_FORENSIC_NAVIGATION_TABLE_AUDIT.md` (`VERT-001`, `TABLE-001`, `CACHE-001`, `AUTH-001`, `BRANCH-001`, `TEST-001`, `TEST-002` + Guardrail Blueprint §12)

---

## 1. Executive Summary & Atomic Commits

Wave 12 closed every navigation governance, entitlement/vertical route enforcement, RBAC/policy parity, command-palette authorization caching, multi-branch store-switching, and F&B Table Management UX gap identified in `INDEPENDENT_FORENSIC_NAVIGATION_TABLE_AUDIT.md` — plus four additional runtime defects uncovered by the expanded guardrail suites and Playwright verification.

| Atomic Commit | Scope | Summary |
|---|---|---|
| `7403861e` | `fix(entitlement)` | Enforced `enforce.entitlement:table_management` on `/tables`, `vertical:fnb` on `inventory.modifiers` & `manufacturing.orders.index`, `enforce.entitlement:multi_branch_assortment` on `assortments.*`; hardened `TablePolicy::viewAny()`/`create()`/`move()`/`merge()`/`rotateQr()`/`release()`; fixed `SalesOrderPolicy`, `QuotationPolicy`, and `CustomerInvoicePolicy` role parity; converted `CapabilityManager::findActiveDefinition()` cache to `v2` scalar attributes to eliminate `__PHP_Incomplete_Class` 500s. |
| `4a7e0578` | `feat(tables)` | Hardened `TableManagementService::mergeTables()` against cross-branch secondary tables, guarded `TableService::store()` & `TableController` against null/`all` branch writes, mounted `<x-erp.module-sub-nav module="pos-ops" />` cleanly across Frontline Desk views, and shipped semantic Light/Dark All-Branches guidance banner with 1-click branch switching. |
| `973f2624` | `fix(navigation)` | Scoped `NavigationController::commandPalette()` cache key to role/permissions/store-roles/vertical/version hash and removed unit-test cache bypass; added request-scoped memoization + `flushInMemoryCaches()` + hub fallback URL alignment (`landingUrlForHub()`) and `viewAny:App\Modules\Sales\Models\Shift` gate syntax fix in `NavigationVisibilityResolver`; wired `UserService`/`RoleService`/`StoreService`/`EntitlementService`/`CapabilityManager` invalidations; aligned `RoleMiddleware`, `SetTenantContext`, and `TablePolicy` on per-branch `user_store_roles` and delegated `Admin` restrictions. |
| `3875bf16` | `test(guardrails)` | Added `NavigationRouteParityTest` (`TEST-ARCH-01`, `TEST-ARCH-02`), dynamic `Route::getRoutes()` scanning in `NavigationGovernanceTest` (`TEST-002`), `VerticalAndEntitlementRouteIsolationTest` (`TEST-ARCH-03`, `TEST-ARCH-04`), expanded `BranchTableIsolationTest` (`TEST-ARCH-05`, `TEST-ARCH-06`, `TEST-ARCH-10`), `StoreSwitchStateTest` (`TEST-ARCH-07`, `BRANCH-001`), `CommandPaletteAuthorizationTest` (`TEST-ARCH-08`, `TEST-ARCH-12`), and Playwright runtime verification `08-wave12-navigation-table-governance.spec.ts` (`TEST-ARCH-09` + All-Branches/branch-switch UX). |

---

## 2. Forensic Closure Matrix

| Finding / ID | Severity | Resolution Implemented | Verification Evidence |
|---|---|---|---|
| `VERT-001` | P2 | Added `enforce.entitlement:table_management` middleware on `/tables` (`routes/sales.php`). Closed 3 sibling registry-vs-route drifts discovered during route audit: `inventory.modifiers` (`vertical:fnb`), `manufacturing.orders.index` (`vertical:fnb`), and `assortments.*` (`enforce.entitlement:multi_branch_assortment` + `EntitlementService::FEATURE_MULTI_BRANCH_ASSORTMENT`). | `NavigationRouteParityTest`, `VerticalAndEntitlementRouteIsolationTest` |
| `TABLE-001` | P3 | Replaced unconditional `return true;` in `TablePolicy::viewAny()` with role (`Owner`/`Manager` via `hasRoleInStore()`), tenant check, `EntitlementService::canAccessFeature` + `isTablesEnabled`, and `CapabilityManager::evaluateEligibility(..., 'fnb.table_management')`. Hardened `create()` and added explicit `move`/`merge`/`rotateQr`/`release` policy methods. | `VerticalAndEntitlementRouteIsolationTest`, `TableAuthorizationTest`, `BranchTableIsolationTest` |
| `CACHE-001` | P2 | Keyed `NavigationController::commandPalette()` cache on `tenantId`, `storeId`, `userId`, `roleId`, role name, `is_admin`, sorted permissions, `rolesForStore($storeId)`, `activeVertical()`, and `apeiron:nav_tenant_ver`/`nav_user_ver` SHA-256 digest (active in all environments including tests). Added `flushInMemoryCaches()` and request-object memo keys to `NavigationVisibilityResolver`, plus wired invalidations into `UserService`, `RoleService`, `StoreService`, `EntitlementService`, and `CapabilityManager`. | `CommandPaletteAuthorizationTest`, `Wave11NavigationCacheTest` |
| `AUTH-001` | P3 | Removed `is_admin` wildcard bypass for delegated IT `Admin` (`name === 'Admin'` or `role_code` in `['ROLE-ADM', 'ROL-ADMIN']`) in both `RoleMiddleware` and `NavigationVisibilityResolver`. Aligned branch-scoped `user_store_roles` evaluation across `NavigationVisibilityResolver`, `RoleMiddleware`, and `TablePolicy`. Fixed `NavigationVisibilityResolver::commandPaletteItems()` so users lacking hub landing route access (e.g. `Cook`/`Barista` -> `orders.index` 403) resolve to their first authorized child route (`kds.index`), and aligned `passesGate('viewAny:App\\Modules\\Sales\\Models\\Shift')`. | `CommandPaletteAuthorizationTest` (12-role x 13-route HTTP matrix), `CustomRoleAuthorizationEquivalenceTest` |
| `BRANCH-001` | P3 | Verified `Manager`/`Supervisor`/`Kasir`/custom switch roles receive `403` when posting `store_id=all` or unassigned branches via `store.switch`, while `Owner` transitions cleanly and clears `current_table_id`, `current_table_name`, `current_qr_token_version`, `cashier_table_id`, `pos_cart`, `customer_cart`. | `StoreSwitchStateTest`, `BranchSwitchingRbacTest` |
| `TEST-001` & `TEST-002` + §12 Guardrails | P2 | Replaced hardcoded `$staffPages` list in `NavigationGovernanceTest::test_g5` (`TEST-002`) with dynamic `Route::getRoutes()` scanning; added full bidirectional `NavigationRouteParityTest` (`TEST-ARCH-01`, `TEST-ARCH-02`), HTTP vertical/entitlement tests (`TEST-ARCH-03`, `TEST-ARCH-04`), cross-branch move/merge + null-store + POS `CreateOrder` table isolation (`TEST-ARCH-05`, `TEST-ARCH-06`, `TEST-ARCH-10`), `StoreSwitchStateTest` (`TEST-ARCH-07`), `CommandPaletteAuthorizationTest` (`TEST-ARCH-08`, `TEST-ARCH-12`), and Playwright Light/Dark E2E (`TEST-ARCH-09` + All-Branches UX). | All PHPUnit & Playwright runs below |

### Additional Runtime Defects Uncovered & Closed During Wave 12 Verification
1. **`CapabilityManager::findActiveDefinition()` Cache Serialization 500 (`CACHE_STORE=file`):** `apeiron:cap_defs:v1` cached serialized `CapabilityDefinition` models, yielding `__PHP_Incomplete_Class` `TypeError` when `TablePolicy::viewAny()` ran against live `file` cache. Replaced with `apeiron:cap_defs:v2` storing scalar attribute arrays and hydrating clean `CapabilityDefinition` instances (`CapabilityManager.php:346-380`).
2. **`NavigationVisibilityResolver::passesGate('viewAny')` & `commandPaletteItems()` Hub Leak:** Fixed bare `'viewAny'` gate without model class (`core.php` + `passesGate()`) that hid `Cashier Shifts` from entitled managers, and fixed `commandPaletteItems()` emitting `403` `orders.index` URLs for `Cook`/`Barista`.
3. **B2B Sales Policies vs Route Middleware (`Finance`/`Sales`):** Aligned `SalesOrderPolicy`, `QuotationPolicy`, and `CustomerInvoicePolicy` `viewAny()`/`view()` with `routes/sales.php` (`Owner,Manager,Sales,Admin,Finance`) and dotted permission keys.
4. **Pre-Context `User::$relations['role'] = null` Poisoning:** Guarded `SetTenantContext` against pre-context null `role` relation caching under `ScopedToTenant`, and unset stale `role` relations on `role_id` change in `UserService::update()`.
5. **`TableManagementService::mergeTables()` Cross-Branch Silent Continue:** Replaced silent `continue` when secondary table IDs fall outside active branch with `DomainException`.

---

## 3. Verification Gate Results (Post-Final-Code-Edit)

All checks executed strictly against isolated `yovel_pos_test` (`point_of_sales` remained untouched at `1,542,868` orders), with `0` Python files created (`PY_FILES=0`).

### 3.1 Code Style & Static Analysis
```text
$ ./vendor/bin/pint --test <29 Wave 12 PHP files>
{"tool":"pint","result":"passed"}

$ ./vendor/bin/phpstan analyse --error-format=raw --memory-limit=1G
{"tool":"phpstan","result":"passed","errors":0}
```

### 3.2 Architecture, Hygiene & Unit Suites
```text
$ ./vendor/bin/phpunit tests/Arch/FrontendHygieneGuardrailTest.php --fail-on-risky
{"tool":"phpunit","result":"passed","tests":9,"passed":9,"assertions":12,"duration_ms":124}

$ ./vendor/bin/phpunit --testsuite=Arch,Unit --fail-on-risky
{"tool":"phpunit","result":"passed","tests":293,"passed":293,"assertions":4410,"duration_ms":9520}
```

### 3.3 Feature, Security, Capability, UI/UX & UAT Suites
```text
$ ./vendor/bin/phpunit \
  tests/Feature/Navigation/ \
  tests/Feature/Vertical/ \
  tests/Feature/TableManagement/ \
  tests/Feature/Restaurant/ \
  tests/Feature/Organization/StoreSwitchStateTest.php \
  tests/Feature/Security/BranchSwitchingRbacTest.php \
  tests/Feature/Security/TenantEntitlementAndQuotaTest.php \
  tests/Feature/Capability/CapabilityGovernanceTest.php \
  tests/Feature/Catalog/Module3MvcAndEndToEndIntegrationTest.php \
  tests/Feature/Manufacturing/ManufacturingOrderTest.php \
  tests/Feature/Sales/QuotationLifecycleTest.php \
  tests/Feature/Sales/AccountsReceivableIntegrationTest.php \
  tests/Feature/Auth/SessionRevocationAndBranchAccessTest.php \
  tests/Feature/UiUxZeroTableBadgePillAuditTest.php \
  tests/Feature/UiUxPhase4ModalAndTableAuditTest.php \
  tests/Feature/Uat/EnterpriseProductionUatTest.php \
  --fail-on-risky
{"tool":"phpunit","result":"passed","tests":209,"passed":209,"assertions":2523,"duration_ms":106774}

$ ./vendor/bin/phpunit tests/Feature/Subscription/ tests/Feature/Frontend/Wave11BFrontendHardeningTest.php --fail-on-risky
{"tool":"phpunit","result":"passed","tests":41,"passed":41,"assertions":210,"duration_ms":76572}
```

### 3.4 Production Frontend Bundle Gate
```text
$ npm run build && test $(stat -c%s public/build/assets/app-*.js) -le 135000 && stat -c "%n: %s bytes" public/build/assets/app-*.js
public/build/assets/app-GKzZaNHP.js: 48376 bytes
```

### 3.5 Playwright Runtime Verification (`127.0.0.1:8001` -> `yovel_pos_test`)
```text
$ APP_URL=http://127.0.0.1:8001 DB_DATABASE=yovel_pos_test ./node_modules/.bin/playwright test \
  tests/e2e/journeys/08-wave12-navigation-table-governance.spec.ts \
  tests/e2e/journeys/01-auth-tenancy-branch.spec.ts \
  --project="Desktop 14-inch Light" --project="Desktop 14-inch Dark" --workers=1 --reporter=line
  7 passed (49.5s)
```
Verified runtime behaviors in Light & Dark desktop themes with strict console/pageerror guard (`0` errors, `0` horizontal overflow):
- Command Palette purges legacy `apeiron.nav.recents`, renders authorized recents (`Order History`), and filters forged privileged IDs (`Subscription`, `Table & QR`, `Activity Logs`).
- Entitled F&B Owner sees active-branch pill + Frontline Desk sub-nav on `/tables`, switches cleanly to **All Branches**, renders `[data-testid="tables-all-branches-banner"]` with disabled Add Table button, and 1-click quick-switches back into an active F&B branch.

---

## 4. Pre-Existing Untouched Tree Items
Pre-existing unrelated changes (`KitchenStation`, `Board.php`, `Category.php`, `Product.php`, `KitchenPrinterService.php`, `bcmath_polyfill.php`, `KitchenStationCast.php`, `MetricRegistryTest.php`, `KitchenStationCompatibilityTest.php`, `ProductGridPartialRenderTest.php`, `generate_enterprise_sim_2026.php`, `product-grid.blade.php`, and pre-existing `docs/audit/*`) were preserved unstaged outside Wave 12 commits.
