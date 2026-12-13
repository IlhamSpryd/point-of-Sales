<?php

namespace App\Modules\Reporting\Controllers;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\BranchJournalSummary;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\CashierPinService;
use App\Modules\Reporting\Models\StoreTarget;
use App\Modules\Reporting\Services\CashierWorkspaceService;
use App\Modules\Reporting\Services\DashboardOperationsQueryService;
use App\Modules\Reporting\Services\DashboardService;
use App\Modules\Reporting\Services\ExecutiveDashboardService;
use App\Modules\Reporting\Services\ManagerDashboardService;
use App\Modules\Reporting\Services\ReportingAccess;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Services\TransactionService;
use App\Platform\Audit\AuditLoggerInterface;
use App\Platform\Authorization\AbilityEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * DashboardController: Mengumpulkan ringkasan data statistik sistem
 * untuk dirender pada Beranda Admin & Workspace Operasional (SAP Fiori / Odoo style).
 */
class DashboardController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService,
        protected ExecutiveDashboardService $executiveDashboardService,
        protected ManagerDashboardService $managerDashboardService,
        protected CashierWorkspaceService $cashierWorkspaceService,
        protected TransactionService $transactionService,
        protected CashierPinService $cashierPinService,
        protected AuditLoggerInterface $auditTrailService,
        protected TenantContext $tenantContext,
        protected ReportingAccess $reportingAccess,
        protected ?AbilityEvaluator $abilityEvaluator = null,
        protected ?DashboardOperationsQueryService $operationsQueryService = null,
    ) {
        $this->abilityEvaluator = $abilityEvaluator ?? app(AbilityEvaluator::class);
        $this->operationsQueryService = $operationsQueryService ?? app(DashboardOperationsQueryService::class);
    }

    /**
     * Mengkalkulasi pendapatan dan statistik sadar-peran, lalu merendernya dalam View.
     */
    public function index(Request $request, BranchJournalSummary $journals): View|Response
    {
        /** @var User|null $user */
        $user = auth()->user();
        abort_unless($user instanceof User, 401);

        $tenantId = $this->tenantContext->requireTenantId();

        $filters = $request->validate([
            'view' => ['nullable', 'string'],
            'store_id' => ['nullable', 'integer', 'min:1'],
            'company_id' => ['nullable', 'integer', 'min:1'],
            'scope' => ['nullable', 'in:all'],
            'period' => ['nullable', 'in:today,7d,14d,30d,this_month,last_month,this_year'],
        ]);
        $views = $this->reportingAccess->dashboardViews($user);
        $defaultView = $user->getDashboardArchetype();
        $defaultView = $defaultView === 'cashier' ? 'cashier_workspace' : $defaultView;
        $requestedView = $filters['view'] ?? $defaultView;
        $requestedView = $requestedView === 'cashier' ? 'cashier_workspace' : $requestedView;
        $activeArchetype = isset($views[$requestedView]) ? $requestedView : (isset($views[$defaultView]) ? $defaultView : array_key_first($views));
        abort_if($activeArchetype === null, 403);

        $shift = $user->getActiveShift($tenantId);
        $workStoreId = $shift ? (int) $shift->store_id : $this->tenantContext->getStoreId();
        $requestedStoreId = isset($filters['store_id']) ? (int) $filters['store_id'] : null;
        $storeId = $this->reportingAccess->storeId(
            $user,
            $tenantId,
            $requestedStoreId,
            $workStoreId,
            $activeArchetype === 'executive' && (isset($filters['scope']) || $request->session()->get('active_store_id') === 'all'),
        );
        if ($activeArchetype !== 'executive' && $requestedStoreId !== null) {
            $storeId = $this->reportingAccess->storeId($user, $tenantId, null, $workStoreId, consolidated: false);
        }
        $companyId = isset($filters['company_id']) ? (int) $filters['company_id'] : null;
        $period = $filters['period'] ?? '30d';
        $executiveData = [];
        $managerData = [];
        $cashierData = [];
        $financeData = null;
        $activeCompanyId = $this->tenantContext->getCompanyId();

        match ($activeArchetype) {
            'executive' => $executiveData = $this->executiveDashboardService->getMetrics($user, $period, $storeId, $companyId),
            'branch_ops' => $managerData = $this->managerDashboardService->getMetrics($user, $storeId),
            'cashier_workspace' => $cashierData = $this->cashierWorkspaceService->getWorkspaceData($user, $storeId),
            'inventory' => $executiveData['inventory_intelligence'] = $this->operationsQueryService->getInventoryIntelligence($tenantId, $storeId),
            'finance' => $financeData = $storeId !== null && $activeCompanyId !== null
                ? $journals->get($tenantId, $storeId, $activeCompanyId) : null,
            default => abort(403),
        };

        // 4. Daftar cabang aktif untuk modal target cabang
        $availableStores = Store::where('tenant_id', $tenantId)
            ->whereIn('id', $this->reportingAccess->storeIds($user, $tenantId))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $resolvedStoreId = $executiveData['store_id'] ?? $managerData['store_id'] ?? $cashierData['store_id'] ?? $storeId;
        $activeStore = $resolvedStoreId !== null ? $availableStores->firstWhere('id', (int) $resolvedStoreId) : null;
        $activeStoreName = $activeStore !== null ? (string) $activeStore->name
            : ($resolvedStoreId !== null ? 'Cabang' : ($companyId === null ? 'Semua cabang berizin' : 'Cabang dalam perusahaan'));

        $data = [
            'activeArchetype' => $activeArchetype,
            'canSwitchArchetype' => count($views) > 1,
            'dashboardViews' => $views,
            'activeStoreId' => $resolvedStoreId,
            'activeStoreName' => $activeStoreName,
            'dashboardPeriod' => $period,
            'canConsolidateDashboard' => $user->canViewConsolidatedStores(),
            'executiveData' => $executiveData,
            'managerData' => $managerData,
            'cashierData' => $cashierData,
            'financeData' => $financeData,
            'dashboardShiftOpen' => $shift !== null,
            'availableStores' => $availableStores,
            'reportStores' => $activeArchetype === 'executive' && $companyId !== null
                ? $availableStores->whereIn('id', $this->reportingAccess->companyStoreIds($tenantId, $companyId, $this->reportingAccess->storeIds($user, $tenantId)))
                : $availableStores,
        ];
        if ($request->header('X-Dashboard-Fragment') === '1') {
            return response()->view('dashboard.partials.workspace', $data, headers: [
                'X-Dashboard-Fragment' => '1', 'Cache-Control' => 'private, no-store', 'Vary' => 'X-Dashboard-Fragment',
            ]);
        }

        return view('dashboard', $data);
    }

    /**
     * Memproses persetujuan/penolakan tiket operasional (Void Order, Selisih Kas Shift, Diskon Manual)
     * melalui verifikasi otorisasi PIN Supervisor.
     */
    public function approveTicket(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User|null $user */
        $user = auth()->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'ticket_id' => 'required|integer',
            'ticket_type' => 'required|string|in:VOID,CASH_VARIANCE,DISCOUNT_OVERRIDE',
            'decision' => 'required|string|in:approve,reject',
            'supervisor_pin' => 'required|string|min:4|max:6',
            'reason' => 'nullable|string|max:255',
        ]);

        $tenantId = $this->tenantContext->requireTenantId();
        $pin = (string) $validated['supervisor_pin'];
        $decision = (string) $validated['decision'];
        $ticketId = (int) $validated['ticket_id'];
        $ticketType = (string) $validated['ticket_type'];
        $reason = trim((string) ($validated['reason'] ?? ''));

        // 1. Validasi Otoritas & Verifikasi PIN Supervisor
        $authorizerUser = null;

        $hasApprovalAuthority = $user->hasPermission('dashboard.action.approve_void_discount')
            || $user->hasPermission('*')
            || in_array($user->role?->name, ['Owner', 'Admin', 'Manager', 'Supervisor'], true);

        if ($hasApprovalAuthority && $this->cashierPinService->hasPin($user) && $this->cashierPinService->verifyPin($user, $pin)) {
            $authorizerUser = $user;
        }

        if (! $authorizerUser) {
            // Evaluasi apakah PIN cocok dengan supervisor berwenang lain di tenant yang sama
            // Gunakan Hash::check langsung untuk menghindari false-positive lockout pada supervisor lain
            $supervisors = User::with('role')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereNotNull('pin_hash')
                ->get();

            foreach ($supervisors as $supervisor) {
                $isSuperAuthorized = $supervisor->hasPermission('dashboard.action.approve_void_discount')
                    || $supervisor->hasPermission('*')
                    || in_array($supervisor->role?->name, ['Owner', 'Admin', 'Manager', 'Supervisor'], true);

                if ($isSuperAuthorized && Hash::check($pin, (string) $supervisor->pin_hash)) {
                    if ($this->cashierPinService->isLockedOut($supervisor)) {
                        break;
                    }
                    $this->cashierPinService->resetPinLockout($supervisor);
                    $authorizerUser = $supervisor;
                    break;
                }
            }

            if (! $authorizerUser) {
                // Throttle caller untuk mencegah brute-force
                RateLimiter::hit("dashboard:supervisor_pin_attempt:{$tenantId}:{$user->id}", 900);
            }
        }

        if (! $authorizerUser) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'PIN otorisasi supervisor tidak valid atau Anda tidak memiliki izin otorisasi operasional.',
                ], 422);
            }

            return redirect()->back()->with('error', 'PIN otorisasi supervisor tidak valid atau Anda tidak memiliki izin otorisasi operasional.');
        }

        // 2. Eksekusi Atomik Perubahan Transaksi & Pencatatan Audit Log
        $affectedStoreId = null;

        DB::transaction(function () use ($tenantId, $authorizerUser, $decision, $ticketId, $ticketType, $reason, &$affectedStoreId): void {
            if ($ticketType === 'CASH_VARIANCE') {
                $shift = Shift::allStores()
                    ->where('tenant_id', $tenantId)
                    ->findOrFail($ticketId);

                $affectedStoreId = (int) $shift->store_id;

                if ($decision === 'approve') {
                    $shift->update([
                        'variance_approved_by' => $authorizerUser->id,
                        'variance_reason' => $reason !== '' ? $reason : ($shift->variance_reason ?: 'Otorisasi selisih kas disetujui supervisor.'),
                    ]);

                    $this->auditTrailService->log(
                        tenantId: $tenantId,
                        action: 'shift.variance_approved',
                        userId: $authorizerUser->id,
                        storeId: $shift->store_id,
                        subjectType: Shift::class,
                        subjectId: $shift->id,
                        description: 'Shift #'.$shift->id.' cash variance of Rp '.number_format(abs((float) $shift->cash_difference), 0, ',', '.')." approved by {$authorizerUser->name}.",
                        metadata: [
                            'shift_id' => $shift->id,
                            'cash_difference' => $shift->cash_difference,
                            'variance_approved_by' => $authorizerUser->id,
                            'reason' => $reason,
                        ]
                    );
                } else {
                    $shift->update([
                        'variance_reason' => 'Ditolak: '.($reason !== '' ? $reason : 'Selisih kas ditolak supervisor.'),
                    ]);

                    $this->auditTrailService->log(
                        tenantId: $tenantId,
                        action: 'shift.variance_rejected',
                        userId: $authorizerUser->id,
                        storeId: $shift->store_id,
                        subjectType: Shift::class,
                        subjectId: $shift->id,
                        description: "Shift #{$shift->id} cash variance rejected by {$authorizerUser->name}.",
                        metadata: [
                            'shift_id' => $shift->id,
                            'reason' => $reason,
                        ]
                    );
                }
            } elseif ($ticketType === 'VOID') {
                $order = Order::allStores()
                    ->where('tenant_id', $tenantId)
                    ->findOrFail($ticketId);

                $affectedStoreId = (int) $order->store_id;

                if ($decision === 'approve') {
                    if ($order->order_status === OrderStatus::Paid) {
                        $this->transactionService->voidOrder($order, $reason !== '' ? $reason : 'Void approved by supervisor via Dashboard', $authorizerUser->id);
                    } else {
                        $order->forceFill([
                            'order_status' => OrderStatus::Void->value,
                            'voided_by' => $authorizerUser->id,
                            'voided_at' => now(),
                            'void_reason' => $reason !== '' ? $reason : 'Void approved by supervisor via Dashboard',
                        ])->save();
                    }

                    $this->auditTrailService->log(
                        tenantId: $tenantId,
                        action: 'order.void_approved',
                        userId: $authorizerUser->id,
                        storeId: $order->store_id,
                        subjectType: Order::class,
                        subjectId: $order->id,
                        description: "Order #{$order->order_code} void approved by {$authorizerUser->name}.",
                        metadata: [
                            'order_id' => $order->id,
                            'order_code' => $order->order_code,
                            'amount' => $order->order_amount,
                            'voided_by' => $authorizerUser->id,
                            'reason' => $reason,
                        ]
                    );
                } else {
                    $order->forceFill([
                        'void_reason' => 'Ditolak: '.($reason !== '' ? $reason : 'Void request rejected by supervisor via Dashboard'),
                    ])->save();

                    $this->auditTrailService->log(
                        tenantId: $tenantId,
                        action: 'order.void_rejected',
                        userId: $authorizerUser->id,
                        storeId: $order->store_id,
                        subjectType: Order::class,
                        subjectId: $order->id,
                        description: "Order #{$order->order_code} void request rejected by {$authorizerUser->name}.",
                        metadata: [
                            'order_id' => $order->id,
                            'order_code' => $order->order_code,
                            'amount' => $order->order_amount,
                            'rejected_by' => $authorizerUser->id,
                            'reason' => $reason,
                        ]
                    );
                }
            } elseif ($ticketType === 'DISCOUNT_OVERRIDE') {
                $this->auditTrailService->log(
                    tenantId: $tenantId,
                    action: $decision === 'approve' ? 'pos.discount_override_approved' : 'pos.discount_override_rejected',
                    userId: $authorizerUser->id,
                    description: "Manual discount override {$decision}d by {$authorizerUser->name}.",
                    metadata: [
                        'ticket_id' => $ticketId,
                        'reason' => $reason,
                    ]
                );
            }

            // 3. Invalidation cache Redis dasbor
            $this->dashboardService->invalidateCache($tenantId, $affectedStoreId);
        });

        $message = $decision === 'approve'
            ? 'Otorisasi berhasil diverifikasi dan disetujui.'
            : 'Permintaan otorisasi telah ditolak.';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Menyimpan atau memperbarui target cabang (StoreTarget) untuk Plan vs Actual.
     */
    public function saveStoreTarget(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User|null $user */
        $user = auth()->user();
        abort_unless($user instanceof User, 401);

        $canManageTargets = $user->hasPermission('*')
            || (bool) ($user->role->is_admin ?? false)
            || in_array($user->role?->name, ['Owner', 'Admin'], true)
            || $user->hasPermission('stores.manage');

        abort_unless($canManageTargets, 403, 'Anda tidak memiliki hak akses untuk mengatur target cabang.');

        $validated = $request->validate([
            'store_id' => 'required|integer',
            'target_period' => ['nullable', 'date_format:Y-m'],
            'target_net_sales' => 'required|numeric|min:0',
            'target_gross_margin_pct' => 'nullable|numeric|between:0,100',
            'max_shrinkage_pct' => 'nullable|numeric|between:0,100',
            'max_labor_cost_pct' => 'nullable|numeric|between:0,100',
        ]);

        $tenantId = $this->tenantContext->requireTenantId();

        $store = Store::where('tenant_id', $tenantId)
            ->findOrFail((int) $validated['store_id']);
        abort_unless($user->canAccessStore($store->id), 403);

        $targetPeriod = ! empty($validated['target_period'])
            ? (string) $validated['target_period']
            : now()->setTimezone('Asia/Jakarta')->format('Y-m');

        StoreTarget::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'store_id' => $store->id,
                'target_period' => $targetPeriod,
            ],
            [
                'company_id' => $store->company_id,
                'target_net_sales' => (string) $validated['target_net_sales'],
                'target_gross_margin_pct' => (string) ($validated['target_gross_margin_pct'] ?? 0),
                'max_shrinkage_pct' => (string) ($validated['max_shrinkage_pct'] ?? 0),
                'max_labor_cost_pct' => (string) ($validated['max_labor_cost_pct'] ?? 0),
            ]
        );

        $this->executiveDashboardService->invalidateCache($tenantId, (int) $store->id);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Target bulanan untuk cabang {$store->name} ({$targetPeriod}) berhasil disimpan.",
            ]);
        }

        return redirect()->back()->with('success', "Target bulanan untuk cabang {$store->name} ({$targetPeriod}) berhasil disimpan.");
    }

    /**
     * Section F Drawer: Digital Receipt & Double-Entry GL Ledger Postings JSON.
     */
    public function orderReceipt(Request $request, int $orderId): JsonResponse
    {
        $tenantId = $this->tenantContext->requireTenantId();
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $allowedStores = $this->authorizedDetailStoreIds($request, $user, $tenantId);
        $detail = $this->operationsQueryService->getTransactionReceiptDetail(
            $tenantId,
            $orderId,
            $allowedStores,
            $this->abilityEvaluator->can($user, 'dashboard.metric.finance_gl', ['tenant_id' => $tenantId]),
            $request->filled('company_id') ? $request->integer('company_id') : null,
            includeCustomer: $this->abilityEvaluator->can($user, 'customers.view', ['tenant_id' => $tenantId]),
        );
        abort_if($detail['order'] === null, 404);

        return response()->json($detail);
    }

    /**
     * Section D Drawer: Product Unit Economics & Recipe BOM JSON.
     */
    public function productRecipeBom(Request $request, int $productId): JsonResponse
    {
        $tenantId = $this->tenantContext->requireTenantId();
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $allowedStoreIds = $this->authorizedDetailStoreIds($request, $user, $tenantId, includeHistory: false);
        abort_if($allowedStoreIds === [], 403);
        $detail = $this->operationsQueryService->getProductRecipeBom(
            $tenantId,
            $productId,
            $allowedStoreIds,
            $this->abilityEvaluator->can($user, 'dashboard.metric.profit_margin', ['tenant_id' => $tenantId]),
        );
        abort_if($detail['product'] === null, 404);

        return response()->json($detail);
    }

    /** @return list<int> */
    private function authorizedDetailStoreIds(Request $request, User $user, int $tenantId, bool $includeHistory = true): array
    {
        $filters = $request->validate([
            'store_id' => ['nullable', 'integer', 'min:1'],
            'company_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $allowedStoreIds = $this->reportingAccess->storeIds($user, $tenantId);
        if (isset($filters['company_id'])) {
            $allowedStoreIds = $this->reportingAccess->companyStoreIds($tenantId, (int) $filters['company_id'], $allowedStoreIds, $includeHistory);
        }
        if (isset($filters['store_id'])) {
            $storeId = (int) $filters['store_id'];
            abort_unless(in_array($storeId, $allowedStoreIds, true), 403);

            return [$storeId];
        }

        return $allowedStoreIds;
    }
}
