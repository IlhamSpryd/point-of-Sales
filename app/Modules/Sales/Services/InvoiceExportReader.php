<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Core\Context\TenantContext;
use App\Modules\Sales\Contracts\InvoiceExportReaderInterface;
use App\Modules\Sales\DataTransferObjects\InvoiceSnapshotDto;
use App\Modules\Sales\Enums\CustomerInvoiceStatusEnum;
use App\Modules\Sales\Models\CustomerInvoice;
use App\Modules\Sales\Models\Order;

/**
 * Sales-owned implementation of the tax e-Faktur export read contract (ADR-111).
 */
class InvoiceExportReader implements InvoiceExportReaderInterface
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function readRetailVatReceipts(int $tenantId, int $taxPeriodMonth, int $taxPeriodYear): array
    {
        return $this->tenantContext->runAs($tenantId, null, fn (): array => Order::allStores()
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.tax_treatment', 'ppn')
            ->whereIn('orders.order_status', ['paid', 'completed'])
            ->whereYear('orders.order_date', $taxPeriodYear)
            ->whereMonth('orders.order_date', $taxPeriodMonth)
            ->whereNull('orders.sales_order_id')
            ->whereDoesntHave('customer', fn ($query) => $query->where('customer_type', 'COMPANY'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('customer_invoices')
                ->whereColumn('customer_invoices.tenant_id', 'orders.tenant_id')
                ->whereColumn('customer_invoices.order_id', 'orders.id')
                ->whereIn('customer_invoices.status', self::REPORTABLE_INVOICE_STATUSES))
            ->with('customer')
            ->get()
            ->map(fn (Order $order): array => [
                'reference' => $order->order_code,
                'tax_base' => (string) $order->dpp_amount,
                'vat' => (string) $order->tax_amount,
                'buyer_tax_id' => $order->customer?->tax_id,
            ])->all());
    }

    public function readInvoicesForTaxPeriod(int $tenantId, int $taxPeriodMonth, int $taxPeriodYear): array
    {
        $invoices = $this->tenantContext->runAs(
            $tenantId,
            $this->tenantContext->getStoreId(),
            fn () => CustomerInvoice::allStores()
                ->where('tenant_id', $tenantId)
                ->whereYear('invoice_date', $taxPeriodYear)
                ->whereMonth('invoice_date', $taxPeriodMonth)
                ->whereIn('status', self::REPORTABLE_INVOICE_STATUSES)
                ->with(['customer.addresses', 'lines', 'order'])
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
                customerTaxId: $invoice->getCustomerTaxId(),
                customerName: $customer?->name !== null ? (string) $customer->name : null,
                customerAddress: $addressText !== '' ? $addressText : null,
            ))->toExportArray($invoice->taxExportLines()) + [
                'buyer_type' => $invoice->sales_order_id !== null || $customer?->isCompany() ? 'b2b' : ($invoice->order_id !== null ? 'retail' : null),
                'buyer_nitku' => $invoice->customer_snapshot_json['nitku'] ?? null,
                'tax_treatment' => $invoice->order?->tax_treatment,
            ];
        }

        return $snapshots;
    }

    private const REPORTABLE_INVOICE_STATUSES = [
        CustomerInvoiceStatusEnum::POSTED,
        CustomerInvoiceStatusEnum::PARTIALLY_PAID,
        CustomerInvoiceStatusEnum::PAID,
    ];
}
