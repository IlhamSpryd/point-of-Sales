<?php

declare(strict_types=1);

namespace App\Modules\Customers\DataTransferObjects;

/**
 * Read/write contract for customer credit exposure tied to a Sales Order (ADR-111).
 *
 * `Customers` (Tier 2) must never import `Sales\Models\SalesOrder`; `Sales` passes this DTO
 * projection instead and receives the mutated credit-exposure values back.
 */
final readonly class CreditOrderExposureDto
{
    public function __construct(
        public int $orderId,
        public int $tenantId,
        public int $customerId,
        public ?int $storeId,
        public string $orderNumber,
        public string $orderTotalAmount,
        public string $reservedCreditAmount = '0.00',
        public ?int $creditOverrideApprovedBy = null,
        public ?string $creditOverrideReason = null,
    ) {}

    public function withReservedCredit(string $reservedCreditAmount): self
    {
        return new self(
            orderId: $this->orderId,
            tenantId: $this->tenantId,
            customerId: $this->customerId,
            storeId: $this->storeId,
            orderNumber: $this->orderNumber,
            orderTotalAmount: $this->orderTotalAmount,
            reservedCreditAmount: $reservedCreditAmount,
            creditOverrideApprovedBy: $this->creditOverrideApprovedBy,
            creditOverrideReason: $this->creditOverrideReason,
        );
    }

    public function withCreditOverride(?int $approvedBy, ?string $reason): self
    {
        return new self(
            orderId: $this->orderId,
            tenantId: $this->tenantId,
            customerId: $this->customerId,
            storeId: $this->storeId,
            orderNumber: $this->orderNumber,
            orderTotalAmount: $this->orderTotalAmount,
            reservedCreditAmount: $this->reservedCreditAmount,
            creditOverrideApprovedBy: $approvedBy,
            creditOverrideReason: $reason,
        );
    }
}
