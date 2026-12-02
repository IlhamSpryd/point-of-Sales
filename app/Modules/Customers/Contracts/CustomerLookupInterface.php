<?php

declare(strict_types=1);

namespace App\Modules\Customers\Contracts;

interface CustomerLookupInterface
{
    /**
     * @return array{
     *     id: int,
     *     customer_code: ?string,
     *     name: string,
     *     customer_type: string,
     *     company_name: ?string,
     *     tax_id: ?string,
     *     phone: ?string,
     *     email: ?string,
     *     default_store_id: ?int,
     *     customer_group_id: ?int,
     *     payment_terms_days: ?int
     * }|null
     */
    public function findCustomerSummary(int $tenantId, int $customerId): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findAddressSnapshot(int $addressId, ?int $tenantId = null): ?array;
}
