<?php

declare(strict_types=1);

namespace App\Modules\Organization\Controllers;

use App\Core\Context\StoreResolver;
use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class StoreSwitchController extends Controller
{
    /**
     * Mengalihkan cabang aktif (store) dalam sesi pengguna.
     * Owner diizinkan memilih 'all' untuk melihat konsolidasi seluruh cabang.
     */
    public function __invoke(Request $request, StoreResolver $storeResolver): RedirectResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        $tenantId = $user->tenant_id;
        if (! $tenantId) {
            abort(403, 'User does not belong to any tenant.');
        }

        $request->validate([
            'store_id' => ['required', 'string'],
            'dashboard_view' => ['nullable', 'in:executive,branch_ops,cashier_workspace,inventory,finance'],
            'dashboard_period' => ['nullable', 'in:today,7d,14d,30d,this_month,last_month,this_year'],
        ]);

        $target = $request->input('store_id');
        $allowed = $storeResolver->allowedStoreIdsFor($user, $tenantId);
        $isOwner = $user->role !== null && ($user->role->name === 'Owner' || $user->role->is_admin);
        $canSwitch = $isOwner || $user->role?->name === 'Manager' || $user->canSwitchStores();

        // 1. Cegah beralih cabang jika masih memiliki shift aktif di cabang lain
        $openShift = DB::table('shifts')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->where('status', 'open')
            ->first();

        if ($openShift) {
            $targetStoreId = $target === 'all' ? null : (int) $target;
            if ($target === 'all' || $targetStoreId !== (int) $openShift->store_id) {
                throw ValidationException::withMessages([
                    'store_id' => 'Tidak dapat beralih cabang saat masih memiliki shift aktif. Silakan tutup shift terlebih dahulu.',
                ]);
            }
        }

        // 2. Enforce RBAC: Frontline personnel (Cashier, Waiter, Barista, Cook) cannot switch branches
        if (! $canSwitch) {
            abort(403, 'Anda tidak memiliki wewenang untuk berpindah cabang.');
        }

        if ($target === 'all') {
            if (! $user->canViewConsolidatedStores()) {
                abort(403, 'Hanya Owner yang dapat mengakses data konsolidasi seluruh cabang.');
            }
            $request->session()->put('active_store_id', 'all');
        } else {
            $storeId = (int) $target;
            if (! in_array($storeId, $allowed, true)) {
                abort(403, 'Anda tidak memiliki hak akses ke cabang ini.');
            }

            // @tenant-bypass: superadmin
            $targetStore = Store::withoutTenantScope()->where('tenant_id', $tenantId)->find($storeId);
            if (! $targetStore) {
                abort(404, 'Cabang tidak ditemukan.');
            }

            Gate::authorize('switch', $targetStore);
            $request->session()->put('active_store_id', $storeId);
        }

        // Reset pilihan meja dan draft keranjang saat berpindah cabang
        $request->session()->forget([
            'current_table_id',
            'current_table_name',
            'current_qr_token_version',
            'cashier_table_id',
            'pos_cart',
            'customer_cart',
        ]);

        // Invalidate cache dashboard agar data ter-refresh seketika.
        // D1-DB-008: kunci mengikuti format DashboardService & ExecutiveDashboardService,
        // tidak ada kunci global lintas-tenant.
        Cache::forget("pos:dashboard:{$tenantId}:all:metrics_v3");
        foreach ($allowed as $sId) {
            Cache::forget("pos:dashboard:{$tenantId}:{$sId}:metrics_v3");
        }
        Cache::forget("pos:dashboard:{$tenantId}:default:metrics_v3");
        app(\App\Modules\Reporting\Services\ExecutiveDashboardService::class)->invalidateCache($tenantId);

        if ($request->filled('dashboard_view')) {
            return redirect()->route('dashboard', array_filter([
                'view' => $request->input('dashboard_view'),
                'period' => $request->input('dashboard_period'),
            ]));
        }

        return back();
    }
}
