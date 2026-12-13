<?php

declare(strict_types=1);

namespace App\Modules\Sales\Controllers;

use App\Core\Contracts\TenantActorInterface;
use App\Http\Controllers\Controller;
use App\Modules\Sales\Services\ReturnEvidenceReviewService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class ReturnEvidenceReviewController extends Controller
{
    public function index(Request $request, ReturnEvidenceReviewService $reviews): View
    {
        $reference = $request->validate(['order_reference' => ['nullable', 'string', 'max:255']])['order_reference'] ?? null;
        $actor = $request->user();
        abort_unless($actor instanceof TenantActorInterface, 403);

        return view('finance.return-evidence', [
            'cases' => $reviews->cases($actor, $reference),
            'findings' => ReturnEvidenceReviewService::FINDINGS,
            'reference' => $reference,
        ]);
    }

    public function store(Request $request, ReturnEvidenceReviewService $reviews): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof TenantActorInterface && $reviews->canReview($actor), 403);
        $data = $request->validate([
            'order_reference' => ['required', 'string', 'max:255'],
            'reason_code' => ['required', 'string', 'max:64', 'alpha_dash:ascii'],
            'finding' => ['required', Rule::in(array_keys(ReturnEvidenceReviewService::FINDINGS))],
            'evidence_reference' => ['required', 'string', 'max:80', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/'],
        ]);
        $reviews->review($actor, $data['order_reference'], $data['reason_code'], $data['finding'], $data['evidence_reference']);

        return redirect()->route('finance.return-evidence.index', ['order_reference' => $data['order_reference']])
            ->with('review_status', 'Peninjauan disimpan. Retur masih ditahan.');
    }
}
