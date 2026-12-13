<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Modules\Reporting\Services\Providers\SalesAndPosMetricProvider;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DashboardTenderQuery
{
    private const CHANNELS = [
        'qris' => ['QRIS', ['qris']],
        'ewallet' => ['E-Wallet', ['ewallet']],
        'card' => ['Card / EDC', ['card', 'credit_card', 'debit_card']],
        'cash' => ['Cash', ['cash']],
        'invoice' => ['Bank Transfer / Invoice', ['bank_transfer', 'transfer', 'invoice']],
        'gift_card' => ['Gift Card', ['gift_card']],
        'store_credit' => ['Store Credit', ['store_credit']],
        'other' => ['Other', []],
    ];

    /** @return array<string, string> */
    public static function labels(): array
    {
        return array_map(static fn (array $channel): string => $channel[0], self::CHANNELS);
    }

    public static function channelFor(string $method): string
    {
        foreach (self::CHANNELS as $key => [, $methods]) {
            if (in_array($method, $methods, true)) {
                return $key;
            }
        }

        return 'other';
    }

    public static function query(int $tenantId, int|array|null $storeId, Carbon $start, Carbon $end, ?string $channel = null, ?int $companyId = null): Builder
    {
        $query = DB::table('payments as p')
            ->join('orders as o', fn ($join) => $join->on('p.order_id', '=', 'o.id')
                ->on('p.tenant_id', '=', 'o.tenant_id')->on('p.store_id', '=', 'o.store_id'))
            ->where('p.tenant_id', $tenantId)
            ->where('o.currency_code', 'IDR')
            ->where('p.is_offline_sync', false)
            ->whereIn('p.status', ['captured', 'success', 'refunded'])
            ->when($companyId !== null, fn ($query) => $query->where('o.company_id', $companyId))
            ->when($storeId !== null, fn ($query) => $query->whereIn('o.store_id', (array) $storeId));

        $startOfWindow = $start->copy()->startOfDay();
        $endOfWindow = $end->copy()->addDay()->startOfDay();
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereRaw('p.captured_at >= FROM_UNIXTIME(?) AND p.captured_at < FROM_UNIXTIME(?)', [
                $startOfWindow->getTimestamp(), $endOfWindow->getTimestamp(),
            ]);
        } else {
            $query->where('p.captured_at', '>=', $startOfWindow->utc()->toDateTimeString())
                ->where('p.captured_at', '<', $endOfWindow->utc()->toDateTimeString());
        }

        if ($channel !== null) {
            abort_unless(isset(self::CHANNELS[$channel]), 422, 'Unknown payment channel.');
            $method = DB::raw("LOWER(COALESCE(p.payment_method, ''))");
            if ($channel === 'other') {
                $query->whereNotIn($method, array_merge(...array_column(self::CHANNELS, 1)));
            } else {
                $query->whereIn($method, self::CHANNELS[$channel][1]);
            }
        }

        return $query;
    }

    public static function captureDaySql(): string
    {
        return 'DATE('.self::captureTimeWibSql().')';
    }

    public static function captureTimeWibSql(): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "DATETIME(p.captured_at, '+7 hours')",
            'pgsql' => "p.captured_at + INTERVAL '7 hours'",
            default => 'TIMESTAMPADD(HOUR, 7, '.SalesAndPosMetricProvider::timestampInUtcSql('p.captured_at').')',
        };
    }
}
