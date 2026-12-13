<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Enums\JournalStatusEnum;
use App\Modules\Finance\Models\JournalEntry;

final class BranchJournalSummary
{
    /** @return array{posted: int, awaiting: int, recent: \Illuminate\Database\Eloquent\Collection<int, JournalEntry>} */
    public function get(int $tenantId, int $storeId, int $companyId): array
    {
        $journals = JournalEntry::query()->where('tenant_id', $tenantId)->where('store_id', $storeId)
            ->where('company_id', $companyId);
        $counts = (clone $journals)->toBase()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'posted' => (int) $counts->get(JournalStatusEnum::POSTED->value, 0),
            'awaiting' => (int) $counts->get(JournalStatusEnum::DRAFT->value, 0)
                + (int) $counts->get(JournalStatusEnum::PENDING_APPROVAL->value, 0),
            'recent' => $journals->latest('posting_date')->orderByDesc('id')->limit(5)
                ->get(['id', 'journal_number', 'posting_date', 'status']),
        ];
    }
}
