<?php

declare(strict_types=1);

namespace App\Modules\Sales\DataTransferObjects;

use App\Modules\Sales\Contracts\InvoiceReaderInterface;

final readonly class InvoiceSnapshotDto implements InvoiceReaderInterface
{
    public function __construct(
        public int $id,
        public int $tenantId,
        public string $invoiceNumber,
        public ?string $taxInvoiceSerialNumber,
        public mixed $invoiceDate,
        public float|string $subtotal,
        public float|string $taxAmount,
        public float|string $totalAmount,
        public ?string $customerTaxId = null,
        public ?string $customerName = null,
        public ?string $customerAddress = null,
    ) {}

    public function getId(): int
    {
        return $this->id;
    }

    public function getTenantId(): int
    {
        return $this->tenantId;
    }

    public function getInvoiceNumber(): string
    {
        return $this->invoiceNumber;
    }

    public function getTaxInvoiceSerialNumber(): ?string
    {
        return $this->taxInvoiceSerialNumber;
    }

    public function setTaxInvoiceSerialNumber(?string $serialNumber): void
    {
        // Immutable DTO snapshot
    }

    public function getInvoiceDate(): mixed
    {
        return $this->invoiceDate;
    }

    public function getSubtotal(): float|string
    {
        return $this->subtotal;
    }

    public function getTaxAmount(): float|string
    {
        return $this->taxAmount;
    }

    public function getTotalAmount(): float|string
    {
        return $this->totalAmount;
    }

    public function getCustomerTaxId(): ?string
    {
        return $this->customerTaxId;
    }

    public function getCustomerName(): ?string
    {
        return $this->customerName;
    }

    public function getCustomerAddress(): ?string
    {
        return $this->customerAddress;
    }

    /**
     * @param  list<array{product_id: ?int, description: ?string, unit_price: string, quantity: string, discount_amount: string, tax_amount: string}>|null  $lines
     * @return array{id: int, tenant_id: int, invoice_number: string, invoice_date: mixed, tax_invoice_serial_number: ?string, subtotal: string, tax_amount: string, total_amount: string, status: ?string, customer_name: ?string, customer_tax_id: ?string, customer_address: ?string, lines: list<array{product_id: ?int, description: ?string, unit_price: string, quantity: string, discount_amount: string, tax_amount: string}>}
     */
    public function toExportArray(?array $lines = null): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenantId,
            'invoice_number' => $this->invoiceNumber,
            'invoice_date' => $this->invoiceDate,
            'tax_invoice_serial_number' => $this->taxInvoiceSerialNumber,
            'subtotal' => (string) $this->subtotal,
            'tax_amount' => (string) $this->taxAmount,
            'total_amount' => (string) $this->totalAmount,
            'status' => null,
            'customer_name' => $this->customerName,
            'customer_tax_id' => $this->customerTaxId,
            'customer_address' => $this->customerAddress,
            'lines' => $lines ?? [],
        ];
    }
}
