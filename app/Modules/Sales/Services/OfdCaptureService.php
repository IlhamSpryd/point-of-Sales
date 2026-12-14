<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Contracts\OfdCaptureReader;
use App\Enums\PaymentStatusEnum;
use App\Modules\Sales\Models\Order;

final class OfdCaptureService implements OfdCaptureReader
{
    public function lockCapture(int $tenantId, int $storeId, string $provider, string $externalReference): ?array
    {
        $matches = Order::query()->where('tenant_id', $tenantId)->where('store_id', $storeId)
            ->where('order_channel', $provider)->where('external_order_id', $externalReference)
            ->whereIn('order_status', ['paid', 'completed'])->limit(2)->lockForUpdate()->get();
        $order = $matches->first();
        if ($order === null || $matches->count() !== 1) {
            return null;
        }

        return [
            'id' => $order->id,
            'company_id' => $order->getCompanyId(),
            'currency' => $order->getCurrencyCode(),
            'order_code' => $order->order_code,
            'captured_amount' => (string) $order->payments()->whereIn('status', [PaymentStatusEnum::Captured, 'settled'])->sum('amount'),
            'fee' => (string) ($order->platform_commission_amount ?? '0.00'),
            'promotion' => (string) ($order->merchant_promo_subsidy ?? '0.00'),
            'net' => (string) ($order->net_payout_amount ?? '0.00'),
            'has_refund' => $order->refunds()->exists(),
        ];
    }
}
