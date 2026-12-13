<?php

declare(strict_types=1);

namespace App\Modules\Sales\Contracts;

/**
 * Read-only contract for Customer Invoice access across module boundaries.
 * Decouples Finance, Reporting, and other domains from Sales internal models (ADR-111).
 */
interface InvoiceReaderInterface
{
    public function getId(): int;

    public function getTenantId(): int;

    public function getInvoiceNumber(): string;

    public function getTaxInvoiceSerialNumber(): ?string;

    public function setTaxInvoiceSerialNumber(?string $serialNumber): void;

    public function getInvoiceDate(): mixed;

    public function getSubtotal(): float|string;

    public function getTaxAmount(): float|string;

    public function getTotalAmount(): float|string;

    public function getCustomerTaxId(): ?string;

    public function getCustomerName(): ?string;

    public function getCustomerAddress(): ?string;

    /**
     * Flatten the invoice snapshot (header + lines) into the tax export payload shape consumed by
     * `Sales\Contracts\InvoiceExportReaderInterface::readInvoicesForTaxPeriod()`.
     *
     * @param  list<array{
     *     product_id: ?int,
     *     description: ?string,
     *     unit_price: string,
     *     quantity: string,
     *     discount_amount: string,
     *     tax_amount: string
     * }>|null  $lines
     * @return array{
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
     * }
     */
    public function toExportArray(?array $lines = null): array;
}
