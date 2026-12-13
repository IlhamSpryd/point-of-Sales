<?php

declare(strict_types=1);

namespace App\Modules\Pricing\DataTransferObjects;

/**
 * Immutable snapshot of an approved supervisor action returned across the Pricing boundary.
 *
 * All monetary values are decimal strings (ADR-106) — never floats.
 */
final readonly class DiscountApprovalSnapshot
{
    public function __construct(
        public int $id,
        public int $tenantId,
        public ?int $storeId,
        public int $requesterUserId,
        public int $approverUserId,
        public string $actionCode,
        public string $approvedAmount,
        public string $status,
        public bool $isConsumed,
    ) {}
}
