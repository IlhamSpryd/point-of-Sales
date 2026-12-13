<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Services;

use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Enums\OutboxStatusEnum;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Reporting\Services\Providers\SalesAndPosMetricProvider;
use Carbon\Carbon;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class PosGlPostingCoverage
{
    public function isComplete(int $tenantId, int $companyId, int $storeId, Carbon $start, Carbon $end): bool
    {
        $dates = [$start->toDateString(), $end->toDateString()];
        $orders = DB::table('orders as o')
            ->where('o.tenant_id', $tenantId)->where('o.store_id', $storeId)->where('o.company_id', $companyId);
        $saleDate = SalesAndPosMetricProvider::saleBusinessDateSql('o.');
        $sales = (clone $orders)->whereBetween(DB::raw($saleDate), $dates)
            ->selectRaw("'ORDER' AS source_type, o.id AS source_id, {$saleDate} AS event_date, o.currency_code,
                CONCAT('pos:order:paid:', o.id) AS event_key, 'POS' AS source_module,
                o.subtotal_amount AS gross, o.discount_amount AS discounts, 0 AS returns,
                o.business_date IS NOT NULL AS date_evidenced");
        $returnDate = SalesAndPosMetricProvider::returnBusinessDateSql('r.');
        $returns = $orders->join('order_returns as r', fn (JoinClause $join) => $join
            ->on('r.tenant_id', '=', 'o.tenant_id')->on('r.store_id', '=', 'o.store_id')->on('r.order_id', '=', 'o.id'))
            ->where('r.status', 'completed')->whereBetween(DB::raw($returnDate), $dates)
            ->selectRaw("'ORDER_RETURN' AS source_type, r.id AS source_id, {$returnDate} AS event_date, o.currency_code,
                CONCAT('sales:return:refunded:', r.id) AS event_key, 'SALES' AS source_module,
                0 AS gross, 0 AS discounts, r.subtotal_returned - COALESCE(r.discount_reversed, 0) AS returns,
                r.received_business_date IS NOT NULL AS date_evidenced");
        $events = DB::query()->fromSub($sales->unionAll($returns), 'event');
        $eventCount = (clone $events)->count();
        if ($eventCount === 0) {
            return false;
        }

        $journals = JournalEntry::query()
            ->where('tenant_id', $tenantId)->where('company_id', $companyId)->where('store_id', $storeId)
            ->whereBetween('posting_date', $dates);
        if ((clone $journals)->count() !== $eventCount) {
            return false;
        }

        $conflictingJournal = JournalEntry::query()->where('tenant_id', $tenantId)->where('company_id', $companyId)
            ->whereBetween('posting_date', $dates)
            ->where(fn ($q) => $q->whereNull('store_id')->orWhere('store_id', '!=', $storeId))
            ->whereHas('lines', fn ($line) => $line->where('store_id', $storeId))->exists();
        if ($conflictingJournal) {
            return false;
        }

        // Only journal lines classified by the chart of accounts can substantiate the corresponding POS component.
        $amounts = DB::table('journal_lines as line')
            ->join('chart_of_accounts as account', fn (JoinClause $join) => $join
                ->on('account.tenant_id', '=', 'line.tenant_id')->on('account.id', '=', 'line.account_id'))
            ->where('line.tenant_id', $tenantId)
            ->whereIn('line.journal_entry_id', (clone $journals)->select('id'))
            ->selectRaw("line.journal_entry_id,
                SUM(line.debit_amount) AS debit,
                SUM(line.credit_amount) AS credit,
                SUM(CASE WHEN account.account_type = 'REVENUE' AND account.account_subtype = 'SALES_REVENUE' THEN line.credit_amount ELSE 0 END) AS gross,
                SUM(CASE WHEN account.account_type = 'REVENUE' AND account.account_subtype = 'DISCOUNT_CONTRA' THEN line.debit_amount ELSE 0 END) AS discounts,
                SUM(CASE WHEN account.account_type = 'REVENUE' AND account.account_subtype = 'RETURN_CONTRA' THEN line.debit_amount ELSE 0 END) AS returns,
                SUM(CASE
                    WHEN account.account_type != 'REVENUE' THEN 0
                    WHEN account.account_subtype = 'SALES_REVENUE' THEN ABS(line.debit_amount)
                    WHEN account.account_subtype IN ('DISCOUNT_CONTRA', 'RETURN_CONTRA') THEN ABS(line.credit_amount)
                    ELSE ABS(line.credit_amount) + ABS(line.debit_amount)
                END) AS unexplained_revenue")
            ->groupBy('line.journal_entry_id');

        $matchedCount = $events->join('financial_event_outboxes as outbox', 'outbox.idempotency_key', '=', 'event.event_key')
            ->where('event.date_evidenced', 1)
            ->where('outbox.tenant_id', $tenantId)->where('outbox.store_id', $storeId)
            ->whereColumn('outbox.source_module', 'event.source_module')
            ->whereColumn('outbox.source_type', 'event.source_type')->whereColumn('outbox.source_id', 'event.source_id')
            ->whereRaw("outbox.event_type = CASE WHEN event.source_type = 'ORDER' THEN 'pos.order.paid' ELSE 'sales.return.refunded' END")
            ->where('outbox.status', OutboxStatusEnum::PROCESSED->value)
            ->joinSub($journals
                ->where('status', JournalStatusEnum::POSTED->value)->whereNotNull('posted_at')
                ->whereNull('reversal_of_journal_id')->whereNull('reversed_by_journal_id')
                ->where('currency_code', 'IDR')
                ->whereExists(fn ($period) => $period->selectRaw('1')->from('accounting_periods as period')
                    ->whereColumn('period.tenant_id', 'journal_entries.tenant_id')
                    ->whereColumn('period.id', 'journal_entries.accounting_period_id')
                    ->whereRaw('journal_entries.posting_date BETWEEN period.start_date AND period.end_date'))
                ->whereDoesntHave('lines', fn ($line) => $line->whereNotNull('store_id')->where('store_id', '!=', $storeId))
                ->select('id', 'source_module', 'source_type', 'source_id', 'posting_date', 'currency_code', 'idempotency_key', 'total_debit', 'total_credit'), 'posted', fn (JoinClause $join) => $join
                ->on('posted.id', '=', 'outbox.journal_entry_id')
                ->on('posted.idempotency_key', '=', 'event.event_key')
                ->on('posted.source_module', '=', 'event.source_module')
                ->on('posted.source_type', '=', 'event.source_type')
                ->on('posted.source_id', '=', 'event.source_id')
                ->on('posted.posting_date', '=', 'event.event_date')
                ->on('posted.currency_code', '=', 'event.currency_code'))
            ->joinSub($amounts, 'amounts', 'amounts.journal_entry_id', '=', 'posted.id')
            ->whereColumn('amounts.gross', 'event.gross')
            ->whereColumn('amounts.discounts', 'event.discounts')
            ->whereColumn('amounts.returns', 'event.returns')
            ->whereColumn('amounts.debit', 'amounts.credit')
            ->whereColumn('amounts.debit', 'posted.total_debit')
            ->whereColumn('amounts.credit', 'posted.total_credit')
            ->where('amounts.debit', '>', 0)
            ->where('amounts.unexplained_revenue', 0)
            ->count();

        return $matchedCount === $eventCount;
    }
}
