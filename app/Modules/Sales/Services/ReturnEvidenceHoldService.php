<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Contracts\OrganizationLookupInterface;
use App\Modules\Sales\Domain\Exceptions\ReturnEvidenceException;
use App\Modules\Sales\Models\Order;
use App\Platform\Audit\ImmutableAuditWriter;
use Illuminate\Support\Facades\DB;

final class ReturnEvidenceHoldService
{
    public const ACTION = 'RETURN_EVIDENCE_HOLD';

    public function __construct(
        private OrganizationLookupInterface $organization,
        private ImmutableAuditWriter $audit,
        private TenantContext $context,
    ) {}

    public function record(Order $order, int $actorId, ReturnEvidenceException $evidence): bool
    {
        abort_unless($order->tenant_id === $this->context->requireTenantId(), 403);
        $actor = $this->organization->findOrFailActorById($actorId);

        return $this->context->runAs($order->tenant_id, $order->store_id, fn (): bool => DB::transaction(function () use ($order, $actor, $evidence): bool {
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->can('requestReturn', $lockedOrder), 403);

            $reviewCompanyId = $lockedOrder->company_id ?? $this->context->getCompanyId();
            $alreadyRecorded = DB::table('activity_logs')
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('store_id', $lockedOrder->store_id)
                ->where('subject_type', Order::class)
                ->where('subject_id', $lockedOrder->id)
                ->where('action', self::ACTION)
                ->when($lockedOrder->company_id === null, fn ($logs) => $logs->where('new_values->review_company_id', $reviewCompanyId))
                ->where('new_values->reason_code', $evidence->reasonCode)
                ->lockForUpdate()
                ->first(['id']);
            if ($alreadyRecorded !== null) {
                return true;
            }

            return $this->audit->write(
                tenantId: $lockedOrder->tenant_id,
                action: self::ACTION,
                userId: $actor->getId(),
                storeId: $lockedOrder->store_id,
                subjectType: Order::class,
                subjectId: $lockedOrder->id,
                description: "Retur {$lockedOrder->order_code} ditahan: {$evidence->getMessage()}",
                payload: ['order_code' => $lockedOrder->order_code, 'company_id' => $lockedOrder->company_id,
                    'review_company_id' => $reviewCompanyId,
                    'status' => 'finance_review_required', 'reason_code' => $evidence->reasonCode],
            ) !== null;
        }, attempts: 3), $this->context->getCompanyId());
    }
}
