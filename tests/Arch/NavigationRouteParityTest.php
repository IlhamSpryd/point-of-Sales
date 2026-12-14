<?php

declare(strict_types=1);

namespace Tests\Arch;

use App\Platform\Authorization\AbilityRegistry;
use App\Platform\Navigation\NavigationNode;
use App\Platform\Navigation\NavigationRegistry;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Architecture Guardrail (Wave 12 / TEST-ARCH-01 & TEST-ARCH-02):
 * Enforces 100% bidirectional parity between NavigationRegistry declarations
 * (route, roles, verticals, entitlement) and Laravel route middleware across all modules.
 */
class NavigationRouteParityTest extends TestCase
{
    protected bool $optOutFromDefaultTenant = true;

    /**
     * Exact allowlist of non-navigable named GET routes that legitimately omit a primary sidebar/nav node:
     * auth/guest, onboarding, public QR self-ordering, health/metrics, JSON API endpoints, prints/exports,
     * and child create/show/edit detail screens under an already-registered parent index route.
     *
     * @var list<string>
     */
    private const NON_NAVIGABLE_GET_ROUTES = [
        // Framework / storage
        'sanctum.csrf-cookie',
        'livewire.preview-file',
        'storage.local',

        // Health & observability
        'health.live',
        'health.ready',
        'observability.metrics',
        'api.health.live',
        'api.health.ready',
        'api.observability.metrics',

        // Authenticated utility & shell helpers
        'home',
        'navigation.command-palette',
        'profile.edit',
        'password.confirm',
        'verification.notice',
        'verification.verify',
        'finance.return-evidence.index', // Linked from the Finance overview for authorized reviewers.

        // Guest auth & invitations
        'login',
        'register',
        'password.request',
        'password.reset',
        'two-factor.challenge',
        'oauth.redirect',
        'oauth.callback.google',
        'invitations.accept',

        // Onboarding
        'onboarding.set-password',
        'onboarding.business-profile',
        'onboarding.initial-branch',

        // Customer public self-ordering portal (anonymous QR flow)
        'customer.menu.index',
        'customer.menu.modifiers',
        'customer.cart.index',
        'customer.checkout.create',
        'customer.checkout.success',
        'customer.checkout.status',

        // Staff print/payload/export/AJAX endpoints
        'transaction.receipt',
        'api.order.print-payload',
        'api.order.print-kitchen-payload',
        'qz.certificate',
        'products.export',
        'categories.export',
        'analytics.restock-forecasts',
        'exports.status',
        'exports.download',
        'dashboard.orders.receipt',
        'dashboard.products.recipe-bom',
        'dashboard.api.revenue-series',
        'dashboard.api.payment-volume',
        'dashboard.api.profitability-combo',
        'dashboard.api.waterfall-bridge',
        'dashboard.api.demand-heatmap',
        'dashboard.api.drilldown.date',
        'dashboard.api.drilldown.hourly',
        'dashboard.api.drilldown.payment-method',
        'dashboard.api.drilldown.waterfall-step',

        // Versioned JSON API endpoints
        'api.v1.orders.index',
        'api.v1.orders.show',
        'api.v1.products.index',
        'api.v1.inventory.balances',
        'api.v1.webhooks.subscriptions.index',
        'api.v1.ai.sales-trends',
        'api.v1.ai.inventory-anomalies',
        'api.v1.ai.recommendations',

        // Child create/show/edit/print-batch/tab screens under registered parent index nodes
        'shifts.show',
        'orders.show',
        'tables.create',
        'tables.show',
        'tables.edit',
        'products.create',
        'products.edit',
        'categories.create',
        'categories.edit',
        'price-lists.create',
        'price-lists.edit',
        'stores.create',
        'stores.edit',
        'users.create',
        'users.edit',
        'users.invitations.index',
        'roles.create',
        'roles.edit',
        'devices.create',
        'devices.show',
        'devices.edit',
        'retail.shelf-labels.print-batch',
        'workforce.index',
        'hr.index', // Compatibility route names render the corresponding Workforce endpoints.
        'hr.employees.index',
        'hr.schedules.index',
        'hr.attendance.index',
        'hr.leaves.index',
        'hr.commissions.index',
        'hr.payroll.index',
    ];

    public function test_every_named_get_route_is_either_registered_in_navigation_or_allowlisted(): void
    {
        $registry = app(NavigationRegistry::class);
        $registeredRoutes = collect($registry->all())
            ->map(fn (NavigationNode $node): ?string => $node->route)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $namedGetRoutes = [];
        /** @var IlluminateRoute $route */
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $name = $route->getName();
            if ($name === null || $name === '') {
                continue;
            }

            $namedGetRoutes[$name] = $route;

            if (! in_array($name, $registeredRoutes, true) && ! in_array($name, self::NON_NAVIGABLE_GET_ROUTES, true)) {
                $this->fail(
                    "Orphaned named GET route [{$name}] (URI: {$route->uri()}) is neither registered in config/navigation/domains/*.php nor documented in NON_NAVIGABLE_GET_ROUTES."
                );
            }
        }

        // Guardrail hygiene: allowlist entries must exist and must not duplicate registered nav routes.
        foreach (self::NON_NAVIGABLE_GET_ROUTES as $allowlisted) {
            $this->assertArrayHasKey(
                $allowlisted,
                $namedGetRoutes,
                "Stale NON_NAVIGABLE_GET_ROUTES entry [{$allowlisted}] does not exist in router."
            );
            $this->assertNotContains(
                $allowlisted,
                $registeredRoutes,
                "Duplicate entry [{$allowlisted}] appears in both NavigationRegistry and NON_NAVIGABLE_GET_ROUTES."
            );
            if (str_starts_with($allowlisted, 'hr.')) {
                $canonical = $namedGetRoutes['workforce.'.substr($allowlisted, 3)];
                $this->assertSame($canonical->gatherMiddleware(), $namedGetRoutes[$allowlisted]->gatherMiddleware());
                $this->assertSame($canonical->getActionName(), $namedGetRoutes[$allowlisted]->getActionName());
            }
        }
    }

    public function test_navigation_registry_and_route_middleware_have_exact_bidirectional_parity(): void
    {
        $registry = app(NavigationRegistry::class);
        $routes = Route::getRoutes();
        $guardedIndexPrefixes = [];

        foreach ($registry->all() as $node) {
            if ($node->route === null) {
                continue;
            }

            $route = $routes->getByName($node->route);
            $this->assertNotNull(
                $route,
                "Navigation node [{$node->id}] points to non-existent Laravel route [{$node->route}]."
            );

            $parsed = $this->extractGovernanceMiddleware($route);

            // 1. Bidirectional entitlement parity
            if ($node->entitlement !== null) {
                $this->assertContains(
                    $node->entitlement,
                    $parsed['entitlements'],
                    "Navigation node [{$node->id}] declares entitlement [{$node->entitlement}], but route [{$node->route}] lacks enforce.entitlement:{$node->entitlement}."
                );
            }
            if ($parsed['entitlements'] !== []) {
                $this->assertContains(
                    $node->entitlement,
                    $parsed['entitlements'],
                    "Route [{$node->route}] enforces entitlement [".implode(',', $parsed['entitlements'])."], but navigation node [{$node->id}] declares [{$node->entitlement}]."
                );
            }

            // 2. Bidirectional vertical parity
            $expectedVerticals = $node->verticals;
            sort($expectedVerticals);
            $actualVerticals = $parsed['verticals'];
            sort($actualVerticals);

            $this->assertSame(
                $expectedVerticals,
                $actualVerticals,
                "Vertical parity mismatch between Navigation node [{$node->id}] and route [{$node->route}]."
            );

            // 3. Bidirectional role parity
            $expectedRoles = $node->roles;
            sort($expectedRoles);
            $actualRoles = $parsed['roles'];
            sort($actualRoles);

            if ($expectedRoles !== [] || $actualRoles !== []) {
                $this->assertSame(
                    $expectedRoles,
                    $actualRoles,
                    "Role parity mismatch between Navigation node [{$node->id}] and route [{$node->route}]."
                );
            }

            if (str_ends_with($node->route, '.index') && ($expectedVerticals !== [] || $node->entitlement !== null)) {
                $prefix = substr($node->route, 0, -strlen('.index'));
                $guardedIndexPrefixes[$prefix] = [
                    'verticals' => $expectedVerticals,
                    'entitlement' => $node->entitlement,
                    'node_id' => $node->id,
                ];
            }
        }

        // 4. Child CRUD / action routes under vertical- or entitlement-guarded parents must inherit the same guards.
        /** @var IlluminateRoute $route */
        foreach ($routes as $route) {
            $name = $route->getName();
            if ($name === null || $name === '') {
                continue;
            }

            foreach ($guardedIndexPrefixes as $prefix => $requirements) {
                if (! str_starts_with($name, $prefix.'.')) {
                    continue;
                }

                $parsed = $this->extractGovernanceMiddleware($route);

                foreach ($requirements['verticals'] as $vertical) {
                    $this->assertContains(
                        $vertical,
                        $parsed['verticals'],
                        "Child route [{$name}] under guarded resource [{$prefix}] ({$requirements['node_id']}) is missing middleware vertical:{$vertical}."
                    );
                }

                if ($requirements['entitlement'] !== null) {
                    $this->assertContains(
                        $requirements['entitlement'],
                        $parsed['entitlements'],
                        "Child route [{$name}] under guarded resource [{$prefix}] ({$requirements['node_id']}) is missing middleware enforce.entitlement:{$requirements['entitlement']}."
                    );
                }
            }
        }
    }

    /**
     * @return array{entitlements: list<string>, verticals: list<string>, roles: list<string>}
     */
    private function extractGovernanceMiddleware(IlluminateRoute $route): array
    {
        $entitlements = [];
        $verticals = [];
        $roles = [];

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if (str_starts_with($middleware, 'enforce.entitlement:')) {
                $entitlements[] = substr($middleware, strlen('enforce.entitlement:'));
            } elseif (str_starts_with($middleware, 'vertical:')) {
                $parts = explode(',', substr($middleware, strlen('vertical:')));
                foreach ($parts as $part) {
                    $trimmed = trim($part);
                    if ($trimmed !== '') {
                        $verticals[] = $trimmed;
                    }
                }
            } elseif (str_starts_with($middleware, 'ability:')) {
                $ability = substr($middleware, strlen('ability:'));
                $grants = app(AbilityRegistry::class)->routeRoles($ability);
                self::assertNotNull($grants, "Unregistered route ability [{$ability}].");
                array_push($roles, ...$grants);
            }
        }

        return [
            'entitlements' => array_values(array_unique($entitlements)),
            'verticals' => array_values(array_unique($verticals)),
            'roles' => array_values(array_unique($roles)),
        ];
    }
}
