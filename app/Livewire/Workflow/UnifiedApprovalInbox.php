<?php

declare(strict_types=1);

namespace App\Livewire\Workflow;

use App\Core\Context\TenantContext;
use App\Enums\ApprovalStatusEnum;
use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Organization\Models\User;
use App\Modules\Purchasing\Models\PurchaseApprovalRequest;
use App\Platform\Audit\ImmutableAuditWriter;
use App\Platform\Workflow\Exceptions\SegregationOfDutiesViolationException;
use App\Platform\Workflow\MakerCheckerGuard;
use App\Platform\Workflow\Services\ApprovalEngineService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Enterprise Unified Approval Inbox Component (EXT-04, ADR-110).
 * Enforces Segregation of Duties (SoD) and append-only audit trail.
 */
class UnifiedApprovalInbox extends Component
{
    use RequiresTenantContext;
    use WithPagination;

    public string $statusFilter = 'PENDING';

    public string $search = '';

    public ?int $activeRejectingId = null;

    public string $rejectionReason = '';

    public bool $isDetailModalOpen = false;

    public ?int $selectedRequestId = null;

    public function setStatusFilter(string $status): void
    {
        $this->statusFilter = strtoupper($status);
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function approve(
        int $requestId,
        MakerCheckerGuard $guard,
        ApprovalEngineService $approvalEngine,
        ImmutableAuditWriter $auditWriter
    ): void {
        $tenantId = (int) app(TenantContext::class)->getTenantId();
        $user = auth()->user();

        if (! $user) {
            session()->flash('error', 'Sesi autentikasi tidak valid.');

            return;
        }

        /** @var PurchaseApprovalRequest|null $request */
        $request = PurchaseApprovalRequest::where('tenant_id', $tenantId)->find($requestId);

        if (! $request) {
            session()->flash('error', "Permintaan persetujuan #{$requestId} tidak ditemukan.");

            return;
        }

        // Supervisor SoD Guard (OQ-10): Operational approvals only (Void, Discount, Stock Opname/Adjustment)
        // and strictly branch-scoped (Scope::BRANCH)
        if ($user->role?->name === 'Supervisor') {
            $blockedTypes = ['PurchaseOrder', 'PurchaseRequest', 'Expense', 'purchase_order', 'purchase_request', 'expense'];
            if (in_array($request->approvable_type, $blockedTypes, true)) {
                session()->flash('error', 'Supervisor dibatasi hanya untuk persetujuan operasional cabang (Order Void, Diskon, Opname/Penyesuaian Stok). Persetujuan PO/Pengeluaran memerlukan Manager atau Owner.');

                return;
            }

            $userStoreIds = $this->resolveUserStoreIds($user);
            $reqStoreId = $request->rule?->store_id;
            if ($reqStoreId === null && $request->submittedByUser instanceof User) {
                $submitterStoreIds = $this->resolveUserStoreIds($request->submittedByUser);
                $hasCommonStore = array_intersect($userStoreIds, $submitterStoreIds) !== [];
                if (! empty($userStoreIds) && ! $hasCommonStore) {
                    session()->flash('error', 'Supervisor hanya dapat menyetujui permohonan pada cabang yang ditugaskan.');

                    return;
                }
            } elseif ($reqStoreId !== null && ! empty($userStoreIds) && ! in_array((int) $reqStoreId, $userStoreIds, true)) {
                session()->flash('error', 'Supervisor hanya dapat menyetujui permohonan pada cabang yang ditugaskan.');

                return;
            }
        }

        try {
            // 1. Maker-Checker SoD Invariant Enforcement
            $guard->assertCanApprove((int) $request->submitted_by_user_id, (int) $user->id);

            // 2. Delegate Approval Execution to Domain Service
            $approvalEngine->approve($request, $user);

            // 3. Immutable Append-Only Audit Logging
            $auditWriter->write(
                tenantId: $tenantId,
                action: 'workflow.approval.approved',
                userId: (int) $user->id,
                storeId: null,
                subjectType: $request->approvable_type,
                subjectId: (int) $request->approvable_id,
                description: "Permintaan persetujuan #{$requestId} ({$request->approvable_type} #{$request->approvable_id}) berhasil disetujui.",
                payload: [
                    'approval_request_id' => $requestId,
                    'step_order' => $request->step_order,
                ]
            );

            session()->flash('message', "Permintaan persetujuan #{$requestId} berhasil disetujui.");
        } catch (SegregationOfDutiesViolationException $e) {
            session()->flash('error', $e->getMessage());
        } catch (DomainException $e) {
            session()->flash('error', 'Gagal memproses persetujuan: '.$e->getMessage());
        } catch (\Throwable $e) {
            session()->flash('error', 'Terjadi kesalahan sistem saat menyetujui dokumen.');
        }
    }

    public function openRejectModal(int $requestId): void
    {
        $this->activeRejectingId = $requestId;
        $this->rejectionReason = '';
    }

    public function closeRejectModal(): void
    {
        $this->activeRejectingId = null;
        $this->rejectionReason = '';
    }

    public function confirmReject(
        MakerCheckerGuard $guard,
        ApprovalEngineService $approvalEngine,
        ImmutableAuditWriter $auditWriter
    ): void {
        $this->validate([
            'rejectionReason' => 'required|string|min:3|max:500',
        ]);

        if (! $this->activeRejectingId) {
            return;
        }

        $tenantId = (int) app(TenantContext::class)->getTenantId();
        $user = auth()->user();

        if (! $user) {
            session()->flash('error', 'Sesi autentikasi tidak valid.');

            return;
        }

        /** @var PurchaseApprovalRequest|null $request */
        $request = PurchaseApprovalRequest::where('tenant_id', $tenantId)->find($this->activeRejectingId);

        if (! $request) {
            session()->flash('error', 'Permintaan persetujuan tidak ditemukan.');
            $this->closeRejectModal();

            return;
        }

        // Supervisor SoD Guard (OQ-10): Operational approvals only and branch-scoped
        if ($user->role?->name === 'Supervisor') {
            $blockedTypes = ['PurchaseOrder', 'PurchaseRequest', 'Expense', 'purchase_order', 'purchase_request', 'expense'];
            if (in_array($request->approvable_type, $blockedTypes, true)) {
                session()->flash('error', 'Supervisor dibatasi hanya untuk persetujuan operasional cabang.');
                $this->closeRejectModal();

                return;
            }

            $userStoreIds = $this->resolveUserStoreIds($user);
            $reqStoreId = $request->rule?->store_id;
            if ($reqStoreId === null && $request->submittedByUser instanceof User) {
                $submitterStoreIds = $this->resolveUserStoreIds($request->submittedByUser);
                $hasCommonStore = array_intersect($userStoreIds, $submitterStoreIds) !== [];
                if (! empty($userStoreIds) && ! $hasCommonStore) {
                    session()->flash('error', 'Supervisor hanya dapat memproses permohonan pada cabang yang ditugaskan.');
                    $this->closeRejectModal();

                    return;
                }
            } elseif ($reqStoreId !== null && ! empty($userStoreIds) && ! in_array((int) $reqStoreId, $userStoreIds, true)) {
                session()->flash('error', 'Supervisor hanya dapat memproses permohonan pada cabang yang ditugaskan.');
                $this->closeRejectModal();

                return;
            }
        }

        try {
            // 1. Maker-Checker SoD Invariant Enforcement
            $guard->assertCanApprove((int) $request->submitted_by_user_id, (int) $user->id);

            // 2. Delegate Rejection Execution to Domain Service
            $approvalEngine->reject($request, $user, $this->rejectionReason);

            // 3. Immutable Append-Only Audit Logging
            $auditWriter->write(
                tenantId: $tenantId,
                action: 'workflow.approval.rejected',
                userId: (int) $user->id,
                storeId: null,
                subjectType: $request->approvable_type,
                subjectId: (int) $request->approvable_id,
                description: "Permintaan persetujuan #{$this->activeRejectingId} ditolak. Alasan: {$this->rejectionReason}",
                payload: [
                    'approval_request_id' => $this->activeRejectingId,
                    'reason' => $this->rejectionReason,
                ]
            );

            session()->flash('message', "Permintaan persetujuan #{$this->activeRejectingId} berhasil ditolak.");
            $this->closeRejectModal();
        } catch (SegregationOfDutiesViolationException $e) {
            session()->flash('error', $e->getMessage());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        } catch (DomainException $e) {
            session()->flash('error', 'Gagal memproses penolakan: '.$e->getMessage());
        } catch (\Throwable $e) {
            session()->flash('error', 'Terjadi kesalahan sistem saat menolak dokumen.');
        }
    }

    public function openDetail(int $requestId): void
    {
        $this->selectedRequestId = $requestId;
        $this->isDetailModalOpen = true;
    }

    public function closeDetailModal(): void
    {
        $this->selectedRequestId = null;
        $this->isDetailModalOpen = false;
    }

    public function render(): View
    {
        $tenantId = (int) app(TenantContext::class)->getTenantId();

        $query = PurchaseApprovalRequest::with(['rule', 'submittedByUser', 'approvedByUser'])
            ->where('tenant_id', $tenantId);

        $user = auth()->user();
        if ($user?->role?->name === 'Supervisor') {
            $query->whereNotIn('approvable_type', ['PurchaseOrder', 'PurchaseRequest', 'Expense', 'purchase_order', 'purchase_request', 'expense']);

            $userStoreIds = $this->resolveUserStoreIds($user);
            if (! empty($userStoreIds)) {
                $query->where(function ($q) use ($userStoreIds) {
                    $q->whereHas('rule', fn ($rq) => $rq->whereIn('store_id', $userStoreIds))
                        ->orWhereHas('submittedByUser', fn ($uq) => $uq->whereHas('stores', fn ($sq) => $sq->whereIn('stores.id', $userStoreIds)));
                });
            }
        }

        if ($this->statusFilter !== 'ALL') {
            $enumVal = match ($this->statusFilter) {
                'PENDING' => ApprovalStatusEnum::Pending,
                'APPROVED' => ApprovalStatusEnum::Approved,
                'REJECTED' => ApprovalStatusEnum::Rejected,
                default => null,
            };

            if ($enumVal !== null) {
                $query->where('status', $enumVal);
            }
        }

        if ($this->search !== '') {
            $s = $this->search;
            $query->where(function ($q) use ($s) {
                $q->where('id', 'like', "%{$s}%")
                    ->orWhere('approvable_type', 'like', "%{$s}%")
                    ->orWhereHas('submittedByUser', fn ($sub) => $sub->where('name', 'like', "%{$s}%"));
            });
        }

        $requests = $query->orderByDesc('id')->paginate(15);

        $selectedRequest = null;
        if ($this->isDetailModalOpen && $this->selectedRequestId) {
            $selectedRequest = PurchaseApprovalRequest::with(['logs.actor', 'submittedByUser', 'approvedByUser', 'rule'])
                ->where('tenant_id', $tenantId)
                ->find($this->selectedRequestId);
        }

        return view('livewire.workflow.unified-approval-inbox', [
            'requests' => $requests,
            'selectedRequest' => $selectedRequest,
        ]);
    }

    /**
     * @return list<int>
     */
    private function resolveUserStoreIds(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $ids = [];
        if ($user->relationLoaded('stores')) {
            $ids = $user->stores->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        } else {
            $ids = $user->stores()->pluck('stores.id')->map(static fn ($id): int => (int) $id)->all();
        }

        return array_values(array_unique($ids));
    }
}
