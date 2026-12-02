<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Platform\Navigation\NavigationVisibilityResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-Side Vertical Middleware Guard (ADR-118).
 * Enforces fail-closed access control on vertical-exclusive routes.
 * A tenant or store marked as 'retail' cannot access 'fnb' routes (/kds, /tables),
 * and an 'fnb' outlet cannot access 'retail' routes (/retail/shelf-labels, /retail/exchanges).
 * 'hybrid' stores/tenants have access to both verticals.
 */
class EnsureVerticalCapability
{
    public function handle(Request $request, Closure $next, string $requiredVertical): Response
    {
        $activeVertical = app(NavigationVisibilityResolver::class)->activeVertical();

        // Hybrid has access to both verticals
        if ($activeVertical === 'hybrid') {
            return $next($request);
        }

        if ($activeVertical !== $requiredVertical) {
            abort(403, "Access denied: This module requires {$requiredVertical} vertical capability.");
        }

        return $next($request);
    }
}
