<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Modules\Customers\Contracts\CustomerLookupInterface;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;

class CustomerLookupService implements CustomerLookupInterface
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
    public function findCustomerSummary(int $tenantId, int $customerId): ?array
    {
        $customer = Customer::query()
            ->with('creditAccount')
            ->where('tenant_id', $tenantId)
            ->where('id', $customerId)
            ->first();

        if ($customer === null) {
            return null;
        }

        return [
            'id' => (int) $customer->id,
            'customer_code' => $customer->customer_code !== null ? (string) $customer->customer_code : null,
            'name' => (string) $customer->name,
            'customer_type' => (string) $customer->customer_type,
            'company_name' => $customer->company_name !== null ? (string) $customer->company_name : null,
            'tax_id' => $customer->tax_id !== null ? (string) $customer->tax_id : null,
            'phone' => $customer->phone !== null ? (string) $customer->phone : null,
            'email' => $customer->email !== null ? (string) $customer->email : null,
            'default_store_id' => $customer->default_store_id !== null ? (int) $customer->default_store_id : null,
            'customer_group_id' => $customer->customer_group_id !== null ? (int) $customer->customer_group_id : null,
            'payment_terms_days' => $customer->creditAccount !== null ? (int) $customer->creditAccount->payment_terms_days : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findAddressSnapshot(int $addressId, ?int $tenantId = null): ?array
    {
        $query = CustomerAddress::query()->where('id', $addressId);
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $address = $query->first();

        return $address?->toArray();
    }
}
