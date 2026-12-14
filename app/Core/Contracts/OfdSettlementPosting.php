<?php

declare(strict_types=1);

namespace App\Core\Contracts;

interface OfdSettlementPosting
{
    /** @param array{merchant_id: string, payout_reference: string, bank_reference: string, currency: string, amount: string, legs: list<array{order_reference: string, capture: string, fee: string, promotion: string, refund: string, chargeback: string, payout: string}>} $data */
    public function settleVerified(int $tenantId, int $storeId, int $companyId, string $provider, array $data): bool;
}
