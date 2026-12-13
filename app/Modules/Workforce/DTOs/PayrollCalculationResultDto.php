<?php

declare(strict_types=1);

namespace App\Modules\Workforce\DTOs;

/**
 * Immutable payroll calculation result.
 *
 * Every monetary field is an exact decimal STRING (BCMath, ADR-106) — never an IEEE-754 float.
 */
readonly class PayrollCalculationResultDto
{
    /**
     * @param  array<int, PayrollCalculationItemDto>  $items
     */
    public function __construct(
        public int $employeeId,
        public string $baseSalaryAmount,
        public string $fixedAllowanceAmount,
        public string $variableAllowanceAmount,
        public string $overtimeAmount,
        public string $commissionAmount,
        public string $grossEarningsAmount,
        public string $taxGrossAmount,
        public string $taxPph21Calculated,
        public string $taxPph21DtpAmount,
        public string $taxPph21Deducted,
        public string $bpjsEmployerTotal,
        public string $bpjsEmployeeTotal,
        public string $bpjsKsEmployer,
        public string $bpjsKsEmployee,
        public string $bpjsTkJhtEmployer,
        public string $bpjsTkJhtEmployee,
        public string $bpjsTkJpEmployer,
        public string $bpjsTkJpEmployee,
        public string $bpjsTkJkkEmployer,
        public string $bpjsTkJkmEmployer,
        public string $otherDeductionsAmount,
        public string $totalDeductionsAmount,
        public string $netPayAmount,
        public array $items = []
    ) {}
}
