<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Contracts;

/**
 * Pricing-owned port for supervisor discount approval verification (ADR-111).
 *
 * Sales must not import `Pricing\Models\Approval`; it verifies approvals through this contract and
 * receives an immutable snapshot DTO.
 */
interface DiscountApprovalPortInterface
{
    /**
     * Assert a valid, unconsumed approval exists for the requested monetary operation.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function assertValidApproval(
        int $approvalId,
        int $tenantId,
        ?int $storeId,
        int $actorUserId,
        string $requestedAmount,
        string $expectedAction = 'MANUAL_DISCOUNT'
    ): \App\Modules\Pricing\DataTransferObjects\DiscountApprovalSnapshot;

    /**
     * Validate order-level manual discount ceilings and supervisor approval records.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validateOrderDiscountsAndApprovals(
        string $subtotalAmount,
        int $manualDiscount,
        string $approvalRequiredItemDiscountSum,
        ?int $approvalId,
        int $tenantId,
        ?int $storeId,
        int $actorUserId
    ): void;

    /**
     * Mark an approval as consumed by the resulting order.
     */
    public function consumeApproval(int $approvalId, int $orderId): void;
}
