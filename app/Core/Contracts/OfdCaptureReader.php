<?php

declare(strict_types=1);

namespace App\Core\Contracts;

interface OfdCaptureReader
{
    /** @return array{id: int, company_id: ?int, currency: string, order_code: string, captured_amount: string, fee: string, promotion: string, net: string, has_refund: bool}|null */
    public function lockCapture(int $tenantId, int $storeId, string $provider, string $externalReference): ?array;
}
