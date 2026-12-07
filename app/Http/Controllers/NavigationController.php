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

        $user->loadMissing('role');

        $tenantId = (int) ($tenantContext->getTenantId() ?? $user->tenant_id ?? 0);
        $storeId = $tenantContext->getStoreId();
        $role = $user->role;
        $roleId = (int) ($user->role_id ?? 0);
        $roleName = $role !== null ? (string) $role->name : '';
        $permissions = $role !== null ? (array) $role->permissions : [];
        sort($permissions);

        $storeRoleSig = $user->rolesForStore($storeId)
            ->map(static function ($role): string {
                $perms = (array) ($role->permissions ?? []);
                sort($perms);

                return $role->id.':'.$role->name.':'.implode(',', $perms);
            })
            ->implode('|');

        $activeVertical = $resolver->activeVertical();
        $tenantNavVer = (int) Cache::get("apeiron:nav_tenant_ver:t{$tenantId}", 1);
        $userNavVer = (int) Cache::get("apeiron:nav_user_ver:t{$tenantId}:u{$user->id}", 1);

        $authHash = substr(hash('sha256', implode('|', [
            (string) $roleId,
            $roleName,
            ($role !== null && $role->is_admin) ? '1' : '0',
            implode(',', $permissions),
            $storeRoleSig,
            $activeVertical,
            (string) $tenantNavVer,
            (string) $userNavVer,
        ])), 0, 16);

        $cacheKey = "apeiron:cmd_palette:t{$tenantId}:s".($storeId ?? 'all').":u{$user->id}:r{$roleId}:{$authHash}";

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

        $items = Cache::remember($cacheKey, 120, $buildItems);

        return response()->json(['items' => $items]);
    }
}
