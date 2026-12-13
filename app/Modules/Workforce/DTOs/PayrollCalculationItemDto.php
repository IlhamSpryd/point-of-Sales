<?php

declare(strict_types=1);

namespace App\Modules\Workforce\DTOs;

use App\Modules\Workforce\Enums\SalaryComponentTypeEnum;

readonly class PayrollCalculationItemDto
{
    public function __construct(
        public string $componentCode,
        public string $componentName,
        public SalaryComponentTypeEnum $type,
        public string $amount,
        public bool $isTaxable = true,
        public ?int $statutoryRuleVersionId = null,
        public ?string $notes = null
    ) {}
}
