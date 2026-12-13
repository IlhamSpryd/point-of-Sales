<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Modules\Reporting\Services\Providers\SalesAndPosMetricProvider;
use Carbon\Carbon;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class HistoricalCogsQuery
{
    /** Historical standard cost recorded on the order line; a legacy default zero is not evidence. */
    public const UNIT_COST_SQL = 'CASE WHEN oi.hpp_snapshot > 0 OR (oi.hpp_snapshot = 0 AND oi.hpp_snapshot_confirmed = 1) THEN oi.hpp_snapshot END';

    /** @return array<array-key, string|null> */
    public static function totals(int $tenantId, int|array|null $storeId, Carbon $start, Carbon $end, ?int $companyId, bool $byStore = false): array
    {
        $dates = [$start->toDateString(), $end->toDateString()];
        $orders = DB::table('orders as o')->where('o.tenant_id', $tenantId)
            ->when($storeId !== null, fn ($q) => $q->whereIn('o.store_id', (array) $storeId))
            ->when($companyId !== null, fn ($q) => $q->where('o.company_id', $companyId));

        $unitCost = self::UNIT_COST_SQL;
        $saleDate = SalesAndPosMetricProvider::saleBusinessDateSql('o.');
        $sold = (clone $orders)->leftJoin('order_items as oi', fn (JoinClause $join) => $join
            ->on('oi.tenant_id', '=', 'o.tenant_id')->on('oi.store_id', '=', 'o.store_id')->on('oi.order_id', '=', 'o.id'))
            ->whereBetween(DB::raw($saleDate), $dates)
            ->selectRaw("o.store_id, {$saleDate} AS event_date, oi.qty * ({$unitCost}) AS cost");

        $returnDate = SalesAndPosMetricProvider::returnBusinessDateSql('r.');
        $returned = $orders->join('order_returns as r', fn (JoinClause $join) => $join
            ->on('r.tenant_id', '=', 'o.tenant_id')->on('r.store_id', '=', 'o.store_id')->on('r.order_id', '=', 'o.id'))
            ->leftJoin('order_return_items as ri', fn (JoinClause $join) => $join
                ->on('ri.tenant_id', '=', 'r.tenant_id')->on('ri.store_id', '=', 'r.store_id')->on('ri.order_return_id', '=', 'r.id'))
            ->leftJoin('order_items as oi', fn (JoinClause $join) => $join
                ->on('oi.tenant_id', '=', 'o.tenant_id')->on('oi.store_id', '=', 'o.store_id')
                ->on('oi.order_id', '=', 'o.id')->on('oi.id', '=', 'ri.order_item_id'))
            ->leftJoin('stock_movements as sm', fn (JoinClause $join) => $join
                ->on('sm.id', '=', 'ri.stock_movement_id')->on('sm.tenant_id', '=', 'ri.tenant_id')
                ->on('sm.store_id', '=', 'ri.store_id')->on('sm.order_id', '=', 'o.id')
                ->on('sm.order_item_id', '=', 'ri.order_item_id')->on('sm.quantity', '=', 'ri.quantity_returned')
                ->where('sm.type', 'restore_compensation'))
            ->where('r.status', 'completed')->whereBetween(DB::raw($returnDate), $dates)
            ->selectRaw("o.store_id, {$returnDate} AS event_date,
                CASE WHEN LOWER(ri.disposition) IN ('quarantine', 'write_off_waste', 'scrap', 'repair') THEN 0
                    WHEN LOWER(ri.disposition) = 'restock' AND sm.id IS NOT NULL
                    THEN -ri.quantity_returned * ({$unitCost}) END AS cost");

        $grain = $byStore ? 'store_id' : 'event_date';

        return DB::query()->fromSub($sold->unionAll($returned), 'cost_event')
            ->selectRaw("{$grain}, CASE WHEN COUNT(*) = COUNT(cost) THEN SUM(cost) END AS cogs")
            ->groupBy($grain)->pluck('cogs', $grain)->all();
    }

    /** @param array<array-key, string|float|null> $costs */
    public static function sum(array $costs): ?string
    {
        $total = '0.00';
        foreach ($costs as $cost) {
            if ($cost === null) {
                return null;
            }
            $total = bcadd($total, (string) $cost, 4);
        }

        return bcadd($total, '0', 2);
    }
}
