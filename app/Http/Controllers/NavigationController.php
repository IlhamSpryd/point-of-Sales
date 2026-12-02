<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Context\TenantContext;
use App\Platform\Navigation\NavigationVisibilityResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class NavigationController extends Controller
{
    public function commandPalette(
        Request $request,
        NavigationVisibilityResolver $resolver,
        TenantContext $tenantContext
    ): JsonResponse {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['items' => []]);
        }

        $tenantId = (int) ($tenantContext->getTenantId() ?? $user->tenant_id ?? 0);
        $storeId = $tenantContext->getStoreId();
        $cacheKey = "apeiron:cmd_palette:t{$tenantId}:s".($storeId ?? 'all').":u{$user->id}";

        $buildItems = static function () use ($resolver, $user): array {
            $items = [];

            foreach ($resolver->commandPaletteItems($user) as $item) {
                $items[] = [
                    'title' => $item['label'],
                    'value' => $item['id'],
                    'url' => $item['url'],
                    'group' => $item['group'],
                    'icon' => $item['icon'],
                    'haystack' => $item['haystack'],
                    'kind' => $item['kind'],
                ];
            }

            return $items;
        };

        $items = ! app()->runningUnitTests()
            ? Cache::remember($cacheKey, 120, $buildItems)
            : $buildItems();

        return response()->json(['items' => $items]);
    }
}
