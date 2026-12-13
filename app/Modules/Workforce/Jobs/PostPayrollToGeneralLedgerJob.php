<?php

declare(strict_types=1);

namespace App\Modules\Workforce\Jobs;

use App\Core\Context\TenantContext;
use App\Modules\Workforce\Models\PayrollBatch;
use App\Modules\Workforce\Services\PayrollPostingService;
use App\Platform\Tenancy\TenantAwareJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;

/**
 * Eventual GL posting for an approved payroll batch (ADR-107 / WF-009).
 *
 * Idempotency contract:
 *  - `ShouldBeUnique` collapses concurrent dispatches for the same batch + posting type.
 *  - `PayrollPostingService` short-circuits on `gl_accrual_journal_id` / journal idempotency key,
 *    so a duplicate execution is a no-op rather than a double-posting.
 */
class PostPayrollToGeneralLedgerJob extends TenantAwareJob implements ShouldBeUnique
{
    public int $uniqueFor = 3600;

    public function __construct(
        public int $payrollBatchId,
        public string $postingType = 'ACCRUAL',
        public ?int $cashBankAccountId = null,
        public ?int $userId = null,
        ?int $tenantId = null
    ) {
        $resolvedTenantId = $tenantId
            ?? app(TenantContext::class)->getTenantId()
            ?? (int) DB::table('payroll_batches')->where('id', $payrollBatchId)->value('tenant_id');

        parent::__construct(tenantId: (int) $resolvedTenantId, actorId: $userId);
    }

    /**
     * Unique lock key — one in-flight posting job per batch + posting type.
     */
    public function uniqueId(): string
    {
        return "payroll-gl:{$this->tenantId}:{$this->payrollBatchId}:{$this->postingType}";
    }

    /**
     * Eksekusi penerusan jurnal penggajian ke Modul 7 General Ledger di dalam TenantAwareJob context.
     */
    protected function execute(): void
    {
        /** @var PayrollBatch|null $batch */
        $batch = PayrollBatch::where('tenant_id', $this->tenantId)->find($this->payrollBatchId);

        if (! $batch) {
            return;
        }

        $postingService = app(PayrollPostingService::class);

        if ($this->postingType === 'PAYMENT' && $this->cashBankAccountId) {
            $postingService->postPaymentJournal($batch, $this->cashBankAccountId, $this->userId);

            return;
        }

        // Idempotent: the posting service returns the existing journal when already posted.
        $postingService->postAccrualJournal($batch, $this->userId);
    }
}
