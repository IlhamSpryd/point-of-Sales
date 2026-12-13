<?php

namespace App\Modules\Organization\Controllers;

use App\Core\Context\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request, TenantContext $context): View
    {
        $returnReference = $request->validate(['return_reference' => 'nullable|string|max:255'])['return_reference'] ?? null;
        $companyId = $context->getCompanyId();
        $logs = ActivityLog::with('user')
            ->where('action', '!=', 'RETURN_EVIDENCE_REVIEW')
            ->where(function ($visible) use ($context, $companyId): void {
                $visible->where('action', '!=', 'RETURN_EVIDENCE_HOLD')
                    ->orWhere(fn ($holds) => $holds->where('action', 'RETURN_EVIDENCE_HOLD')
                        ->whereNotNull('store_id')->where('store_id', $context->getStoreId())
                        ->when($companyId === null,
                            fn ($query) => $query->whereNull('new_values->review_company_id'),
                            fn ($query) => $query->where('new_values->review_company_id', $companyId)));
            })
            ->when($returnReference !== null, fn ($query) => $query
                ->where('action', 'RETURN_EVIDENCE_HOLD')
                ->where('new_values->order_code', $returnReference))
            ->latest()
            ->paginate(15)->withQueryString();

        return view('activity-logs.index', compact('logs', 'returnReference'));
    }
}
