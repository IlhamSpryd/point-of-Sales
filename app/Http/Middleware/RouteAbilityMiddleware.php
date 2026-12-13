<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\User;
use App\Platform\Authorization\RouteAbilityEvaluator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RouteAbilityMiddleware
{
    public function __construct(private TenantContext $context, private RouteAbilityEvaluator $abilities) {}

    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->abilities->canEnter(
            $user, $ability, (string) ($request->route()?->getName() ?? ''), $this->context->getStoreId(),
        ), 403, 'Anda tidak memiliki hak akses untuk halaman ini.');

        return $next($request);
    }
}
