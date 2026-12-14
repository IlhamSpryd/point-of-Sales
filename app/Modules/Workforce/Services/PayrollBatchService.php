<?php

declare(strict_types=1);

namespace App\Modules\Workforce\Services;

use App\Modules\Organization\Models\Approval;
use App\Modules\Workforce\Domain\StateMachines\PayrollBatchStateMachine;
use App\Modules\Workforce\Enums\EmploymentStatusEnum;
use App\Modules\Workforce\Enums\PayrollBatchStatusEnum;
use App\Modules\Workforce\Models\Employee;
use App\Modules\Workforce\Models\PayrollBatch;
use App\Modules\Workforce\Models\PayrollItem;
use App\Modules\Workforce\Models\PayrollRecord;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayrollBatchService
{
    public function __construct(
        protected PayrollCalculationPipeline $pipeline
    ) {}

    /**
     * Buat Batch Penggajian Baru (DRAFT).
     */
    public function createBatch(
        int $tenantId,
        CarbonInterface $periodStart,
        CarbonInterface $periodEnd,
        CarbonInterface $cutoffDate,
        CarbonInterface $paymentDate,
        int $createdByUserId,
        ?int $payrollPeriodId = null
    ): PayrollBatch {
        return DB::transaction(function () use (
            $tenantId,
            $periodStart,
            $periodEnd,
            $cutoffDate,
            $paymentDate,
            $createdByUserId,
            $payrollPeriodId
        ) {
            $activePeriodKey = $periodStart->toDateString().'_'.$periodEnd->toDateString();

            // Cegah duplikasi konkurensi (Anti-Double Batch)
            $existing = PayrollBatch::where('tenant_id', $tenantId)
                ->where('active_period_key', $activePeriodKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                throw new DomainException("Batch penggajian untuk periode {$periodStart->toDateString()} s.d. {$periodEnd->toDateString()} sudah ada (#{$existing->batch_number}).");
            }

            $yearMonth = $periodEnd->format('Ym');
            $randomSuffix = strtoupper(Str::random(4));
            $batchNumber = "PAY-{$yearMonth}-{$randomSuffix}";

            return PayrollBatch::create([
                'tenant_id' => $tenantId,
                'batch_number' => $batchNumber,
                'active_period_key' => $activePeriodKey,
                'payroll_period_id' => $payrollPeriodId,
                'period_start_date' => $periodStart->toDateString(),
                'period_end_date' => $periodEnd->toDateString(),
                'cutoff_date' => $cutoffDate->toDateString(),
                'payment_scheduled_date' => $paymentDate->toDateString(),
                'status' => PayrollBatchStatusEnum::DRAFT,
                'created_by_user_id' => $createdByUserId,
            ]);
        });
    }

    /**
     * Eksekusi Perhitungan Gaji Seluruh Karyawan Aktif dalam Batch.
     *
     * @throws DomainException
     */
    public function executeCalculation(PayrollBatch $batch): PayrollBatch
    {
        return DB::transaction(function () use ($batch) {
            $locked = PayrollBatch::query()->where('tenant_id', $batch->tenant_id)->lockForUpdate()->findOrFail($batch->id);
            $batch->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
            PayrollBatchStateMachine::assertTransition($batch->status, PayrollBatchStatusEnum::CALCULATING);
            $batch->status = PayrollBatchStatusEnum::CALCULATING;
            $batch->save();

            // Bersihkan data kalkulasi sebelumnya jika ada
            $existingRecordIds = PayrollRecord::where('payroll_batch_id', $batch->id)->pluck('id');
            if ($existingRecordIds->isNotEmpty()) {
                PayrollItem::whereIn('payroll_record_id', $existingRecordIds)->delete();
                PayrollRecord::whereIn('id', $existingRecordIds)->delete();
            }

            $employees = Employee::where('tenant_id', $batch->tenant_id)
                ->whereIn('employment_status', [EmploymentStatusEnum::ACTIVE, EmploymentStatusEnum::ON_PROBATION])
                ->with(['department', 'jobTitle', 'taxProfile', 'bankAccount', 'bpjsProfile', 'branchAssignments.store'])
                ->get();

            $totalEmployees = 0;
            $totalGross = '0.00';
            $totalTax = '0.00';
            $totalBpjsEr = '0.00';
            $totalBpjsEe = '0.00';
            $totalOtherDeductions = '0.00';
            $totalNet = '0.00';

            foreach ($employees as $employee) {
                $calcResult = $this->pipeline->calculateEmployeePayroll(
                    $employee,
                    $batch->period_start_date,
                    $batch->period_end_date
                );

                if (! $calcResult) {
                    continue;
                }

                $primaryBranch = $employee->branchAssignments->firstWhere('is_primary', true);
                $storeId = $primaryBranch !== null ? (int) $primaryBranch->store_id : 1;
                $store = $primaryBranch !== null ? $primaryBranch->store : null;
                $storeName = $store !== null ? $store->name : 'Kantor Pusat';

                $deptName = $employee->department->name;
                $jobTitleName = $employee->jobTitle->name;

                $taxProfile = $employee->taxProfile;
                $ptkpSnapshot = $taxProfile !== null ? $taxProfile->ptkp_status->value : 'TK/0';
                $methodSnapshot = $taxProfile !== null ? $taxProfile->calculation_method->value : 'GROSS';

                $bankAccount = $employee->bankAccount;
                $bankName = $bankAccount !== null ? $bankAccount->bank_name : 'CASH';
                $bankAccNumber = $bankAccount !== null ? $bankAccount->account_number : '-';

                $record = PayrollRecord::create([
                    'tenant_id' => $batch->tenant_id,
                    'payroll_batch_id' => $batch->id,
                    'employee_id' => $employee->id,
                    'employee_number_snapshot' => $employee->employee_number,
                    'full_name_snapshot' => $employee->full_name,
                    'department_name_snapshot' => $deptName,
                    'job_title_snapshot' => $jobTitleName,
                    'primary_store_id' => $storeId,
                    'primary_store_name_snapshot' => $storeName,
                    'ptkp_status_snapshot' => $ptkpSnapshot,
                    'tax_calculation_method_snapshot' => $methodSnapshot,
                    'bank_name_snapshot' => $bankName,
                    'bank_account_number_snapshot' => $bankAccNumber,
                    'basic_salary_amount' => $calcResult->baseSalaryAmount,
                    'fixed_allowances_amount' => $calcResult->fixedAllowanceAmount,
                    'variable_allowances_amount' => $calcResult->variableAllowanceAmount,
                    'overtime_amount' => $calcResult->overtimeAmount,
                    'commissions_amount' => $calcResult->commissionAmount,
                    'gross_earnings_amount' => $calcResult->grossEarningsAmount,
                    'taxable_gross_amount' => $calcResult->taxGrossAmount,
                    'tax_pph21_amount' => $calcResult->taxPph21Deducted,
                    'tax_pph21_dtp_amount' => $calcResult->taxPph21DtpAmount,
                    'bpjs_ks_employer_amount' => $calcResult->bpjsKsEmployer,
                    'bpjs_ks_employee_amount' => $calcResult->bpjsKsEmployee,
                    'bpjs_tk_employer_amount' => bcadd(bcadd(bcadd($calcResult->bpjsTkJhtEmployer, $calcResult->bpjsTkJpEmployer, 2), $calcResult->bpjsTkJkkEmployer, 2), $calcResult->bpjsTkJkmEmployer, 2),
                    'bpjs_tk_employee_amount' => bcadd($calcResult->bpjsTkJhtEmployee, $calcResult->bpjsTkJpEmployee, 2),
                    'other_deductions_amount' => $calcResult->otherDeductionsAmount,
                    'net_pay_amount' => $calcResult->netPayAmount,
                    'payslip_token' => Str::random(64),
                ]);

                foreach ($calcResult->items as $item) {
                    PayrollItem::create([
                        'tenant_id' => $batch->tenant_id,
                        'payroll_record_id' => $record->id,
                        'component_code' => $item->componentCode,
                        'component_name' => $item->componentName,
                        'type' => $item->type,
                        'amount' => $item->amount,
                        'is_taxable' => $item->isTaxable,
                        'statutory_rule_version_id' => $item->statutoryRuleVersionId,
                        'notes' => $item->notes,
                    ]);
                }

                $totalEmployees++;
                $totalGross = bcadd($totalGross, $calcResult->grossEarningsAmount, 2);
                $totalTax = bcadd($totalTax, $calcResult->taxPph21Deducted, 2);
                $totalBpjsEr = bcadd($totalBpjsEr, $calcResult->bpjsEmployerTotal, 2);
                $totalBpjsEe = bcadd($totalBpjsEe, $calcResult->bpjsEmployeeTotal, 2);
                $totalOtherDeductions = bcadd($totalOtherDeductions, $calcResult->otherDeductionsAmount, 2);
                $totalNet = bcadd($totalNet, $calcResult->netPayAmount, 2);
            }

            $batch->total_employees = $totalEmployees;
            $batch->total_gross_amount = $totalGross;
            $batch->total_tax_amount = $totalTax;
            $batch->total_bpjs_employer = $totalBpjsEr;
            $batch->total_bpjs_employee = $totalBpjsEe;
            $batch->total_other_deductions = $totalOtherDeductions;
            $batch->total_net_amount = $totalNet;
            PayrollBatchStateMachine::assertTransition($batch->status, PayrollBatchStatusEnum::CALCULATED);
            $batch->status = PayrollBatchStatusEnum::CALCULATED;
            $batch->save();

            return $batch;
        });
    }

    /**
     * Finalisasi Batch Penggajian (FINALIZED) dan Kunci Imutabilitas.
     *
     * @throws ValidationException
     * @throws DomainException
     */
    public function finalizeBatch(int $batchId, int $approverUserId, int $approvalId): PayrollBatch
    {
        /** @var Approval|null $approval */
        $approval = Approval::find($approvalId);
        if (! $approval) {
            throw new DomainException("Dokumen Otorisasi [ID: {$approvalId}] tidak ditemukan.");
        }

        if ($approval->action_code !== 'PAYROLL_EXECUTION') {
            throw ValidationException::withMessages([
                'approval_id' => "Aksi persetujuan harus bertipe 'PAYROLL_EXECUTION', ditemukan: {$approval->action_code}.",
            ]);
        }

        if ($approval->status !== 'APPROVED') {
            throw ValidationException::withMessages([
                'approval_id' => 'Dokumen persetujuan payroll belum berstatus APPROVED.',
            ]);
        }

        return DB::transaction(function () use ($batchId, $approverUserId) {
            $batch = PayrollBatch::query()->lockForUpdate()->findOrFail($batchId);
            PayrollBatchStateMachine::assertTransition($batch->status, PayrollBatchStatusEnum::FINALIZED, allowReplay: false);
            $batch->status = PayrollBatchStatusEnum::FINALIZED;
            $batch->approved_by_user_id = $approverUserId;
            $batch->finalized_at = now();
            $batch->save();

            // Kunci komisi penjualan yang masuk dalam batch menjadi PAID
            \App\Modules\Workforce\Models\CommissionRecord::where('tenant_id', $batch->tenant_id)
                ->whereNull('payroll_batch_id')
                ->whereIn('status', [
                    \App\Modules\Workforce\Enums\CommissionRecordStatusEnum::APPROVED,
                    \App\Modules\Workforce\Enums\CommissionRecordStatusEnum::PENDING,
                    \App\Modules\Workforce\Enums\CommissionRecordStatusEnum::EARNED,
                    \App\Modules\Workforce\Enums\CommissionRecordStatusEnum::CLAWBACK,
                ])
                ->whereBetween('created_at', [
                    $batch->period_start_date->startOfDay()->toDateTimeString(),
                    $batch->period_end_date->endOfDay()->toDateTimeString(),
                ])
                ->update([
                    'payroll_batch_id' => $batch->id,
                    'status' => \App\Modules\Workforce\Enums\CommissionRecordStatusEnum::PAID,
                    'paid_at' => now(),
                ]);

            return $batch;
        });
    }

    /**
     * Batalkan batch penggajian (VOIDED) dan bebaskan active_period_key.
     */
    public function cancelBatch(PayrollBatch $batch): PayrollBatch
    {
        return DB::transaction(function () use ($batch) {
            $locked = PayrollBatch::where('id', $batch->id)->lockForUpdate()->firstOrFail();
            PayrollBatchStateMachine::assertTransition($locked->status, PayrollBatchStatusEnum::VOIDED);
            $locked->status = PayrollBatchStatusEnum::VOIDED;
            $locked->active_period_key = null;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Akses slip gaji aman melalui token rahasia.
     */
    public function getPayslipByToken(string $token): PayrollRecord
    {
        return PayrollRecord::where('payslip_token', $token)
            ->with(['items', 'batch', 'employee.department', 'employee.jobTitle'])
            ->firstOrFail();
    }
}
