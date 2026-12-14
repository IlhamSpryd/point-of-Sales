<?php

declare(strict_types=1);

namespace App\Modules\Sales\Contracts;

/**
 * Read-only contract for tax e-Faktur invoice exports consumed by Finance (ADR-111).
 *
 * Finance (CoreTax DJP gateway) must never import `Sales\Models\CustomerInvoice`; it receives
 * `InvoiceReaderInterface` snapshots through this seam instead.
 */
interface InvoiceExportReaderInterface
{
    /** @return list<array{reference: string, tax_base: string, vat: string, buyer_tax_id: ?string}> */
    public function readRetailVatReceipts(int $tenantId, int $taxPeriodMonth, int $taxPeriodYear): array;

    /**
     * Read the exportable tax invoices of one tenant for the given monthly tax period.
     *
     * @return list<array{
     *     id: int,
     *     tenant_id: int,
     *     invoice_number: string,
     *     invoice_date: mixed,
     *     tax_invoice_serial_number: ?string,
     *     subtotal: string,
     *     tax_amount: string,
     *     total_amount: string,
     *     status: ?string,
     *     customer_name: ?string,
     *     customer_tax_id: ?string,
     *     customer_address: ?string,
     *     lines: list<array{
     *         product_id: ?int,
     *         description: ?string,
     *         unit_price: string,
     *         quantity: string,
     *         discount_amount: string,
     *         tax_amount: string
     *     }>
     * }>
     */
    public function readInvoicesForTaxPeriod(int $tenantId, int $taxPeriodMonth, int $taxPeriodYear): array;
}
