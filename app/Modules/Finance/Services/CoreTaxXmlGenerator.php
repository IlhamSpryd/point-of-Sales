<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Modules\Finance\DTOs\TaxInvoiceDocumentDto;
use App\Platform\Money\Money;
use DomainException;
use DOMDocument;

class CoreTaxXmlGenerator
{
    public function __construct(
        protected CoreTaxSchemaValidator $validator
    ) {}

    /**
     * Menghasilkan string XML Faktur Pajak Keluaran resmi siap impor atau transmisi ke DJP.
     *
     * @param array{
     *     npwp?: string,
     *     nitku?: string,
     *     buyer_nitku?: string,
     *     name?: string,
     *     address?: string,
     * }|null $sellerInfo
     */
    public function generateXml(TaxInvoiceDocumentDto $document, ?array $sellerInfo = null): string
    {
        if (in_array($document->taxTreatment, ['pbjt', 'non_pkp'], true)) {
            throw new DomainException('This tax treatment is not eligible for the CoreTax VAT XML queue.');
        }
        if ($document->transactionType === '04') {
            return $this->generateCoreTaxImport([$document], $sellerInfo ?? []);
        }
        $this->validator->assertValid($document);

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElementNS('http://djp.faktur.pajak.go.id/v1', 'resmi:fakturPajak');
        $dom->appendChild($root);

        // Header Dokumen
        $header = $dom->createElement('header');
        $root->appendChild($header);

        $header->appendChild($dom->createElement('kdJenisTransaksi', $document->transactionType));
        $header->appendChild($dom->createElement('fgPengganti', $document->isReplacement ? '1' : '0'));
        if ($document->taxInvoiceSerialNumber !== null) {
            $header->appendChild($dom->createElement('nomorFaktur', $document->taxInvoiceSerialNumber));
        }
        $header->appendChild($dom->createElement('tanggalFaktur', $document->invoiceDate));
        $header->appendChild($dom->createElement('masaPajak', str_pad((string) $document->taxPeriodMonth, 2, '0', STR_PAD_LEFT)));
        $header->appendChild($dom->createElement('tahunPajak', (string) $document->taxPeriodYear));
        $header->appendChild($dom->createElement('referensi', htmlspecialchars($document->reference, ENT_XML1, 'UTF-8')));

        // Penjual (Seller)
        $penjual = $dom->createElement('penjual');
        $root->appendChild($penjual);

        $sellerNpwp = $sellerInfo['npwp'] ?? '010000000000000';
        $sellerName = $sellerInfo['name'] ?? 'PT Apeiron Global Nusantara';
        $sellerAddress = $sellerInfo['address'] ?? 'Jakarta, Indonesia';

        $penjual->appendChild($dom->createElement('npwpPenjual', preg_replace('/\D/', '', $sellerNpwp)));
        $penjual->appendChild($dom->createElement('namaPenjual', htmlspecialchars($sellerName, ENT_XML1, 'UTF-8')));
        $penjual->appendChild($dom->createElement('alamatPenjual', htmlspecialchars($sellerAddress, ENT_XML1, 'UTF-8')));

        // Pembeli / Lawan Transaksi (Buyer)
        $pembeli = $dom->createElement('pembeli');
        $root->appendChild($pembeli);

        $buyerTaxId = $document->counterpartyTaxId ? preg_replace('/\D/', '', $document->counterpartyTaxId) : '0000000000000000';
        $pembeli->appendChild($dom->createElement('npwpPembeli', $buyerTaxId));
        $pembeli->appendChild($dom->createElement('namaPembeli', htmlspecialchars($document->counterpartyName, ENT_XML1, 'UTF-8')));
        $pembeli->appendChild($dom->createElement('alamatPembeli', htmlspecialchars($document->counterpartyAddress ?: 'Indonesia', ENT_XML1, 'UTF-8')));

        // Detail Transaksi (Items)
        $detailNode = $dom->createElement('detailTransaksi');
        $root->appendChild($detailNode);

        foreach ($document->items as $item) {
            $transaksi = $dom->createElement('transaksi');
            $detailNode->appendChild($transaksi);

            $transaksi->appendChild($dom->createElement('kodeObjek', htmlspecialchars($item->code, ENT_XML1, 'UTF-8')));
            $transaksi->appendChild($dom->createElement('nama', htmlspecialchars($item->name, ENT_XML1, 'UTF-8')));
            $transaksi->appendChild($dom->createElement('hargaSatuan', number_format((float) $item->unitPrice, 2, '.', '')));
            $transaksi->appendChild($dom->createElement('jumlahBarang', number_format((float) $item->quantity, 4, '.', '')));
            $transaksi->appendChild($dom->createElement('hargaTotal', number_format((float) $item->totalPrice, 2, '.', '')));
            $transaksi->appendChild($dom->createElement('diskon', number_format((float) $item->discountAmount, 2, '.', '')));
            $transaksi->appendChild($dom->createElement('dpp', number_format((float) $item->dpp, 2, '.', '')));
            $transaksi->appendChild($dom->createElement('ppn', number_format((float) $item->ppn, 2, '.', '')));
            $transaksi->appendChild($dom->createElement('tarifPpnbm', number_format((float) $item->ppnbmTariff, 2, '.', '')));
            $transaksi->appendChild($dom->createElement('ppnbm', number_format((float) $item->ppnbm, 2, '.', '')));
        }

        // Ringkasan Pajak (Tax Summary)
        $pajak = $dom->createElement('pajak');
        $root->appendChild($pajak);

        $pajak->appendChild($dom->createElement('jumlahDpp', number_format((float) $document->dppAmount, 2, '.', '')));
        $pajak->appendChild($dom->createElement('jumlahPpn', number_format((float) $document->ppnAmount, 2, '.', '')));
        $pajak->appendChild($dom->createElement('jumlahPpnbm', number_format((float) $document->ppnbmAmount, 2, '.', '')));

        return (string) $dom->saveXML();
    }

    /**
     * Menghasilkan batch XML memuat kumpulan faktur pajak keluaran.
     *
     * @param  list<TaxInvoiceDocumentDto>  $documents
     * @param array{
     *     npwp?: string,
     *     nitku?: string,
     *     buyer_nitku?: string,
     *     name?: string,
     *     address?: string,
     * }|null $sellerInfo
     */
    public function generateBatchXml(array $documents, ?array $sellerInfo = null): string
    {
        if (isset($sellerInfo['nitku']) || collect($documents)->contains(fn (TaxInvoiceDocumentDto $document): bool => $document->transactionType === '04')) {
            return $this->generateCoreTaxImport($documents, $sellerInfo ?? []);
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElementNS('http://djp.faktur.pajak.go.id/v1', 'resmi:batchFakturPajak');
        $dom->appendChild($root);

        foreach ($documents as $doc) {
            $singleXml = $this->generateXml($doc, $sellerInfo);
            $singleDoc = new DOMDocument;
            $singleDoc->loadXML($singleXml);
            if ($singleDoc->documentElement) {
                $imported = $dom->importNode($singleDoc->documentElement, true);
                $root->appendChild($imported);
            }
        }

        return (string) $dom->saveXML();
    }

    /**
     * DJP Faktur Keluaran XML template v1.4 (TaxInvoiceBulk).
     *
     * @param  list<TaxInvoiceDocumentDto>  $documents
     * @param  array<string, string>  $sellerInfo
     */
    private function generateCoreTaxImport(array $documents, array $sellerInfo): string
    {
        $sellerTin = $this->tin($sellerInfo['npwp'] ?? null);
        $sellerNitku = $sellerInfo['nitku'] ?? '';
        if (preg_match('/^'.preg_quote($sellerTin, '/').'\d{6}$/D', $sellerNitku) !== 1) {
            throw new DomainException('CoreTax requires the seller NITKU associated with the seller NPWP.');
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $bulk = $dom->appendChild($dom->createElement('TaxInvoiceBulk'));
        $this->appendFields($bulk, ['TIN' => $sellerTin]);
        $list = $bulk->appendChild($dom->createElement('ListOfTaxInvoice'));

        foreach ($documents as $document) {
            if ($document->transactionType !== '04' || $document->isReplacement
                || in_array($document->taxTreatment, ['pbjt', 'non_pkp'], true)) {
                throw new DomainException('Only eligible new code-04 VAT documents can be included in this CoreTax import.');
            }
            $this->validator->assertValid($document);
            if ($document->buyerType === 'retail' && $document->counterpartyTaxId === null) {
                throw new DomainException('Unidentified retail sales must be reported as Faktur Pajak Digunggung.');
            }
            $buyerTin = $this->tin($document->counterpartyTaxId);
            $buyerNitku = $document->buyerNitku ?? ($sellerInfo['buyer_nitku'] ?? '');
            if (preg_match('/^'.preg_quote($buyerTin, '/').'\d{6}$/D', $buyerNitku) !== 1) {
                throw new DomainException('CoreTax requires the buyer NITKU associated with the buyer NPWP/NIK.');
            }

            $invoice = $list->appendChild($dom->createElement('TaxInvoice'));
            $date = \DateTimeImmutable::createFromFormat('!d/m/Y', $document->invoiceDate);
            if ($date === false || $date->format('d/m/Y') !== $document->invoiceDate) {
                throw new DomainException('The CoreTax invoice date is invalid.');
            }
            $this->appendFields($invoice, [
                'TaxInvoiceDate' => $date->format('Y-m-d'), 'TaxInvoiceOpt' => 'Normal', 'TrxCode' => '04',
                'AddInfo' => '', 'CustomDoc' => '', 'CustomDocMonthYear' => '',
                'RefDesc' => $document->reference, 'FacilityStamp' => '', 'SellerIDTKU' => $sellerNitku,
                'BuyerTin' => $buyerTin, 'BuyerDocument' => 'TIN', 'BuyerCountry' => 'IND',
                'BuyerDocumentNumber' => '', 'BuyerName' => $document->counterpartyName,
                'BuyerAdress' => (string) $document->counterpartyAddress, 'BuyerEmail' => '', 'BuyerIDTKU' => $buyerNitku,
            ]);
            $items = $invoice->appendChild($dom->createElement('ListOfGoodService'));
            foreach ($document->items as $item) {
                $detail = $items->appendChild($dom->createElement('GoodService'));
                $this->appendFields($detail, [
                    'Opt' => str_starts_with($item->code, 'PRD-') ? 'A' : 'B',
                    'Code' => '000000', 'Name' => $item->name, 'Unit' => 'UM.0001',
                    'Price' => bcadd($item->unitPrice, '0', 2), 'Qty' => bcadd($item->quantity, '0', 4),
                    'TotalDiscount' => bcadd($item->discountAmount, '0', 2), 'TaxBase' => bcadd($item->dpp, '0', 2),
                    'OtherTaxBase' => Money::fromDecimal(bcdiv(bcmul($item->dpp, '11', 6), '12', 6))->toDecimal(),
                    'VATRate' => '12', 'VAT' => bcadd($item->ppn, '0', 2), 'STLGRate' => '0', 'STLG' => '0.00',
                ]);
            }
        }

        return (string) $dom->saveXML();
    }

    private function tin(?string $value): string
    {
        if (! $this->validator->isIdentifiedCoreTaxBuyer($value)) {
            throw new DomainException('CoreTax requires a valid NPWP/NIK.');
        }

        return str_pad((string) preg_replace('/\D/', '', (string) $value), 16, '0', STR_PAD_LEFT);
    }

    /** @param array<string, string> $fields */
    private function appendFields(\DOMElement $parent, array $fields): void
    {
        $dom = $parent->ownerDocument;
        foreach ($fields as $name => $value) {
            $field = $parent->appendChild($dom->createElement($name));
            $field->appendChild($dom->createTextNode($value));
        }
    }
}
