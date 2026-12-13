<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Enums\OrderFulfillmentStatus;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\StoreBusinessCalendar;
use App\Modules\Sales\Models\Order;
use App\Platform\Audit\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class OrderHandoverService
{
    public function __construct(
        private StoreBusinessCalendar $calendar,
        private AuditLoggerInterface $audit,
    ) {}

    public function confirm(int $tenantId, string $orderNumber, User $actor): Order
    {
        return DB::transaction(function () use ($tenantId, $orderNumber, $actor): Order {
            $order = Order::query()->where('tenant_id', $tenantId)->where('order_code', $orderNumber)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('confirmHandover', $order);
            if ($order->control_transferred_at !== null) {
                return $order;
            }

            $at = now()->utc();
            $calendar = $this->calendar->snapshot($tenantId, (int) $order->store_id, $at);
            $order->forceFill([
                'business_date' => $calendar['date'],
                'control_transferred_at' => $at,
                'business_timezone' => $calendar['timezone'],
                'business_cutoff' => $calendar['cutoff'],
                'fulfillment_status' => OrderFulfillmentStatus::Fulfilled,
            ])->save();

            $this->audit->log(
                tenantId: $tenantId, action: 'pos.order_handed_over', userId: $actor->id,
                storeId: $order->store_id, subjectType: Order::class, subjectId: $order->id,
                description: "Serah terima pesanan {$order->order_code} dicatat.",
                metadata: $calendar + ['transferred_at' => $at->toIso8601String()],
            );

            return $order;
        }, attempts: 3);
    }
}
