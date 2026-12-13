<?php

declare(strict_types=1);

namespace App\Modules\Finance\Controllers;

use App\Core\Context\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Enums\AccountingPeriodStatusEnum;
use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Enums\OutboxStatusEnum;
use App\Modules\Finance\Models\AccountingPeriod;
use App\Modules\Finance\Models\CashBankAccount;
use App\Modules\Finance\Models\ChartOfAccount;
use App\Modules\Finance\Models\FinancialEventOutbox;
use App\Modules\Finance\Models\JournalEntry;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class FinanceDashboardController extends Controller
{
    /**
     * Menampilkan dashboard dan ringkasan eksekutif Keuangan & Akuntansi (Modul 7).
     */
    public function index(TenantContext $context): View
    {
        $tenantId = $context->requireTenantId();
        $canReviewReturnEvidence = $context->getStoreId() !== null && Gate::allows('finance.return_evidence.review', [[
            'tenant_id' => $tenantId, 'company_id' => $context->getCompanyId(), 'store_id' => $context->getStoreId(),
        ]]);

        $activePeriod = AccountingPeriod::where('tenant_id', $tenantId)
            ->where('status', AccountingPeriodStatusEnum::OPEN->value)
            ->latest('start_date')
            ->first();

        $unpostedJournalsCount = JournalEntry::where('tenant_id', $tenantId)
            ->whereIn('status', [JournalStatusEnum::DRAFT->value, JournalStatusEnum::PENDING_APPROVAL->value])
            ->count();

        $postedJournalsCount = JournalEntry::where('tenant_id', $tenantId)
            ->where('status', JournalStatusEnum::POSTED->value)
            ->count();

        $activeCoaCount = ChartOfAccount::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->count();

        $outboxCounts = FinancialEventOutbox::where('tenant_id', $tenantId)->toBase()
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $hasOutboxEvents = $outboxCounts->isNotEmpty();
        $outboxStatus = [
            'pending' => (int) $outboxCounts->get(OutboxStatusEnum::PENDING->value, 0),
            'processing' => (int) $outboxCounts->get(OutboxStatusEnum::PROCESSING->value, 0),
            'failed' => (int) $outboxCounts->get(OutboxStatusEnum::FAILED->value, 0),
            'dead_letter' => (int) $outboxCounts->get(OutboxStatusEnum::DEAD_LETTER->value, 0),
        ];

        $recentJournals = JournalEntry::where('tenant_id', $tenantId)
            ->with(['lines.account'])
            ->latest('posting_date')
            ->take(6)
            ->get();

        $cashBankAccounts = CashBankAccount::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->take(6)
            ->get();

        return view('finance.index', compact(
            'activePeriod',
            'unpostedJournalsCount',
            'postedJournalsCount',
            'activeCoaCount',
            'hasOutboxEvents',
            'outboxStatus',
            'recentJournals',
            'cashBankAccounts',
            'canReviewReturnEvidence',
        ));
    }
}
