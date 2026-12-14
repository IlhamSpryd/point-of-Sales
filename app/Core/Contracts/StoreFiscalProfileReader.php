<?php

declare(strict_types=1);

namespace App\Core\Contracts;

interface StoreFiscalProfileReader
{
    /** @return array{company_id: ?int, fnb: bool, pkp: ?bool} */
    public function read(int $tenantId, ?int $storeId, ?int $fallbackCompanyId = null): array;
}
