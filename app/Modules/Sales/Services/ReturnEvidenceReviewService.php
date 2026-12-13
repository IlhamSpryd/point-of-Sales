<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Core\Contracts\TenantActorInterface;
use App\Modules\Sales\Models\Order;
use App\Platform\Audit\ImmutableAuditWriter;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ReturnEvidenceReviewService
{
    public const ACTION = 'RETURN_EVIDENCE_REVIEW';

    public const FINDINGS = [
        'source_located' => 'Sumber ditemukan; keputusan Finance masih diperlukan',
        'insufficient' => 'Bukti belum cukup',
        'conflicting' => 'Bukti bertentangan',
    ];

    public function __construct(
        private TenantContext $context,
        private ImmutableAuditWriter $audit,
    ) {}

    public function canReview(TenantActorInterface $actor): bool
    {
        $tenantId = $this->context->getTenantId();
        $storeId = $this->context->getStoreId();

        return $tenantId !== null && $storeId !== null && $actor->getTenantId() === $tenantId
            && $actor->can('finance.return_evidence.review', [[
                'tenant_id' => $tenantId, 'company_id' => $this->context->getCompanyId(), 'store_id' => $storeId,
            ]])
            && $actor->canAccessStore($storeId);
    }

    /** @return Paginator<int, stdClass> */
    public function cases(TenantActorInterface $actor, ?string $reference): Paginator
    {
        abort_unless($this->canReview($actor), 403);

        $cases = $this->events()
            ->when($reference !== null, fn (Builder $query) => $query->where('orders.order_code', $reference))
            ->selectRaw(
                'MIN(CASE WHEN activity_logs.action = ? THEN activity_logs.id END) AS hold_id,
                 MAX(CASE WHEN activity_logs.action = ? THEN activity_logs.id END) AS review_id',
                [ReturnEvidenceHoldService::ACTION, self::ACTION],
            )
            ->groupBy('activity_logs.subject_id', 'activity_logs.new_values->reason_code')
            ->havingNotNull('hold_id');

        return DB::query()->fromSub($cases, 'cases')
            ->join('activity_logs as hold', 'hold.id', '=', 'cases.hold_id')
            ->leftJoin('activity_logs as review', 'review.id', '=', 'cases.review_id')
            ->leftJoin('users as reviewer', fn ($join) => $join->on('reviewer.id', '=', 'review.user_id')
                ->on('reviewer.tenant_id', '=', 'review.tenant_id'))
            ->select(['hold.description', 'hold.created_at as held_at', 'review.created_at as reviewed_at', 'reviewer.name as reviewer_name'])
            ->addSelect([
                'hold.new_values->order_code as order_reference',
                'hold.new_values->reason_code as reason_code',
                'hold.new_values->company_id as legal_company',
                'review.new_values->finding as finding',
                'review.new_values->evidence_reference as evidence_reference',
            ])
            ->orderByRaw('CASE WHEN cases.review_id IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('cases.hold_id')
            ->simplePaginate(15)->withQueryString();
    }

    public function review(TenantActorInterface $actor, string $reference, string $reason, string $finding, string $evidenceReference): void
    {
        abort_unless($this->canReview($actor), 403);

        DB::transaction(function () use ($actor, $reference, $reason, $finding, $evidenceReference): void {
            $companyId = $this->context->getCompanyId();
            $order = Order::query()->where('tenant_id', $this->context->requireTenantId())
                ->where('store_id', $this->context->requireStoreId())
                ->where('order_code', $reference)
                ->where(fn ($scope) => $scope->whereNull('company_id')->orWhere('company_id', $companyId))
                ->lockForUpdate()->firstOrFail();
            $events = $this->events()->where('activity_logs.subject_id', $order->id)
                ->where('activity_logs.new_values->reason_code', $reason);
            $hold = (clone $events)->where('activity_logs.action', ReturnEvidenceHoldService::ACTION)
                ->orderBy('activity_logs.id')->lockForUpdate()->first(['activity_logs.id']);
            abort_if($hold === null, 404);

            $duplicate = $events->where('activity_logs.action', self::ACTION)
                ->where('activity_logs.user_id', $actor->getId())
                ->where('activity_logs.new_values->finding', $finding)
                ->where('activity_logs.new_values->evidence_reference', $evidenceReference)
                ->lockForUpdate()->first(['activity_logs.id']);
            if ($duplicate !== null) {
                return;
            }

            $written = $this->audit->write(
                tenantId: $order->tenant_id,
                action: self::ACTION,
                userId: $actor->getId(),
                storeId: $order->store_id,
                subjectType: Order::class,
                subjectId: $order->id,
                description: "Peninjauan bukti retur {$order->order_code} dicatat.",
                payload: [
                    'hold_id' => $hold->id, 'reason_code' => $reason, 'company_id' => $order->company_id,
                    'review_company_id' => $companyId,
                    'finding' => $finding, 'evidence_reference' => $evidenceReference,
                ],
            );
            abort_if($written === null, 503, 'Catatan audit belum tersimpan. Coba lagi.');
        }, attempts: 3);
    }

    private function events(): Builder
    {
        $companyId = $this->context->getCompanyId();

        return DB::table('activity_logs')
            ->join('orders', fn ($join) => $join->on('orders.id', '=', 'activity_logs.subject_id')
                ->on('orders.tenant_id', '=', 'activity_logs.tenant_id')->on('orders.store_id', '=', 'activity_logs.store_id'))
            ->where('activity_logs.tenant_id', $this->context->requireTenantId())
            ->where('activity_logs.store_id', $this->context->requireStoreId())
            ->where('activity_logs.subject_type', Order::class)
            ->whereIn('activity_logs.action', [ReturnEvidenceHoldService::ACTION, self::ACTION])
            ->where(fn (Builder $scope) => $scope->where('orders.company_id', $companyId)
                ->when($companyId === null,
                    fn (Builder $legacy) => $legacy->whereNull('activity_logs.new_values->review_company_id'),
                    fn (Builder $known) => $known->orWhere(fn (Builder $legacy) => $legacy
                        ->whereNull('orders.company_id')->where('activity_logs.new_values->review_company_id', $companyId))));
    }
}
