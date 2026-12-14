<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Core\Contracts\TenantActorInterface;
use App\Enums\OrderStatus;
use App\Modules\Customers\Services\CustomerCreditService;
use App\Modules\Sales\Models\CustomerInvoice;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\SalesOrder;
use Illuminate\Support\Facades\DB;

final class SalesOrderCreditExposure
{
    public function __construct(private readonly CustomerCreditService $customers, private readonly TenantContext $tenantContext) {}

    public function reserve(SalesOrder $order, TenantActorInterface $actor, bool $allowOverride, ?string $overrideReason): void
    {
        $account = $this->customers->getOrCreateCreditAccount($order->customer_id, $order->tenant_id);
        if ($order->payment_terms_days <= 0 && bccomp((string) $account->credit_limit, '0.00', 2) <= 0) {
            return;
        }

        $exposure = $this->customers->reserveOrderExposure($this->snapshot($order), $actor, $allowOverride, $overrideReason);
        if ($exposure->reservedCreditAmount !== (string) $order->reserved_credit_amount
            || $exposure->creditOverrideApprovedBy !== $order->credit_override_approved_by) {
            $order->reserved_credit_amount = $exposure->reservedCreditAmount;
            $order->credit_override_approved_by = $exposure->creditOverrideApprovedBy;
            $order->credit_override_reason = $exposure->creditOverrideReason;
        }
    }

    public function releaseRemaining(SalesOrder $order, TenantActorInterface $actor, string $reason): void
    {
        if (bccomp((string) $order->reserved_credit_amount, '0.00', 2) > 0) {
            $this->customers->releaseOrderExposure($this->snapshot($order), $actor, $reason);
            $order->reserved_credit_amount = '0.00';
        }
    }

    public function releaseBeforeGatewayExpiry(Order $order): void
    {
        $tenantId = $order->getTenantId();
        $this->tenantContext->runAs($tenantId, $order->store_id, fn () => DB::transaction(function () use ($order, $tenantId): void {
            $order = Order::allStores()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($order->id);
            if ($order->sales_order_id === null || $order->customer_id === null || $order->order_status !== OrderStatus::Pending
                || $order->expired_credit_released_at !== null) {
                return;
            }

            $salesOrder = SalesOrder::allBranchesInTenant()->where('tenant_id', $tenantId)
                ->where('customer_id', $order->customer_id)->lockForUpdate()->findOrFail($order->sales_order_id);
            if (CustomerInvoice::allStores()->where('tenant_id', $tenantId)->where('order_id', $order->id)
                ->whereNotIn('status', ['voided', 'void', 'cancelled'])->exists()) {
                return;
            }

            $reserved = (string) $salesOrder->reserved_credit_amount;
            $slice = (string) $order->order_amount;
            $release = bccomp($slice, $reserved, 2) <= 0 ? $slice : $reserved;
            if (bccomp($release, '0', 2) <= 0) {
                return;
            }

            $actor = app(\App\Modules\Organization\Contracts\OrganizationLookupInterface::class)->findOrFailActorById($order->user_id);
            $this->customers->releaseOrderExposure(
                $this->snapshot($salesOrder)->withReservedCredit($release),
                $actor,
                "Expired gateway payment for order {$order->order_code}",
            );
            $salesOrder->reserved_credit_amount = bcsub($reserved, $release, 2);
            $salesOrder->save();
            $order->forceFill(['expired_credit_released_at' => now()])->save();
        }));
    }

    private function snapshot(SalesOrder $order): \App\Modules\Customers\DataTransferObjects\CreditOrderExposureDto
    {
        return new \App\Modules\Customers\DataTransferObjects\CreditOrderExposureDto(
            orderId: (int) $order->id,
            tenantId: (int) $order->tenant_id,
            customerId: (int) $order->customer_id,
            storeId: $order->store_id,
            orderNumber: (string) $order->so_number,
            orderTotalAmount: (string) $order->total_amount,
            reservedCreditAmount: (string) ($order->reserved_credit_amount ?? '0.00'),
            creditOverrideApprovedBy: $order->credit_override_approved_by !== null ? (int) $order->credit_override_approved_by : null,
            creditOverrideReason: $order->credit_override_reason !== null ? (string) $order->credit_override_reason : null,
        );
    }
}
