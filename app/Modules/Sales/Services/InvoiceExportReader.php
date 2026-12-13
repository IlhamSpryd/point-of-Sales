<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Modules\Sales\Contracts\InvoiceExportReaderInterface;
use App\Modules\Sales\DataTransferObjects\InvoiceSnapshotDto;
use App\Modules\Sales\Models\CustomerInvoice;

/**
 * Sales-owned implementation of the tax e-Faktur export read contract (ADR-111).
 */
class InvoiceExportReader implements InvoiceExportReaderInterface
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function readInvoicesForTaxPeriod(int $tenantId, int $taxPeriodMonth, int $taxPeriodYear): array
    {
        $invoices = $this->tenantContext->runAs(
            $tenantId,
            $this->tenantContext->getStoreId(),
            fn () => CustomerInvoice::allStores()
                ->where('tenant_id', $tenantId)
                ->whereYear('invoice_date', $taxPeriodYear)
                ->whereMonth('invoice_date', $taxPeriodMonth)
                ->whereNotIn('status', ['void', 'cancelled'])
                ->with(['customer.addresses', 'lines'])
                ->get()
        );

        $snapshots = [];

        foreach ($invoices as $invoice) {
            $customer = $invoice->customer;
            $defaultAddress = $customer?->addresses
                ?->firstWhere('is_default_billing', true)
                ?? $customer?->addresses?->first();

            $addressText = $defaultAddress !== null
                ? trim(implode(' ', array_filter([
                    (string) ($defaultAddress->address_line1 ?? ''),
                    (string) ($defaultAddress->address_line2 ?? ''),
                    (string) ($defaultAddress->city ?? ''),
                ])))
                : '';

            $snapshots[] = (new InvoiceSnapshotDto(
                id: (int) $invoice->id,
                tenantId: (int) $invoice->tenant_id,
                invoiceNumber: (string) $invoice->invoice_number,
                taxInvoiceSerialNumber: $invoice->tax_invoice_serial_number !== null ? (string) $invoice->tax_invoice_serial_number : null,
                invoiceDate: $invoice->invoice_date,
                subtotal: (string) $invoice->subtotal,
                taxAmount: (string) $invoice->tax_amount,
                totalAmount: (string) $invoice->total_amount,
                customerTaxId: $customer?->tax_id !== null ? (string) $customer->tax_id : null,
                customerName: $customer?->name !== null ? (string) $customer->name : null,
                customerAddress: $addressText !== '' ? $addressText : null,
            ))->toExportArray($invoice->taxExportLines());
        }

        return $snapshots;
    }
}
