<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Enums\InvoiceMatchingStatusEnum;
use App\Enums\SupplierInvoiceStatusEnum;
use App\Enums\SupplierStatusEnum;
use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Setting;
use App\Modules\Organization\Models\User;
use App\Modules\Purchasing\Exceptions\SupplierInvoicePriceToleranceExceededException;
use App\Modules\Purchasing\Models\AccountingPayableOutbox;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Services\GoodsReceivedNoteService;
use App\Modules\Purchasing\Services\PurchaseOrderService;
use App\Modules\Purchasing\Services\SupplierInvoiceMatchingService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierInvoiceMatchingToleranceTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('pricesWithinTolerance')]
    public function test_matches_invoices_within_tenant_price_tolerance(
        string $orderPrice,
        string $invoicePrice,
        string $percentageTolerance,
        string $amountTolerance,
    ): void {
        Setting::set('purchasing.match.price_tolerance_pct', $percentageTolerance);
        Setting::set('purchasing.match.price_tolerance_amount', $amountTolerance);

        [$invoice] = $this->matchInvoiceAgainstPostedReceipt($orderPrice, $invoicePrice);

        $this->assertSame(InvoiceMatchingStatusEnum::Matched, $invoice->matching_status);
        $this->assertSame(SupplierInvoiceStatusEnum::Submitted, $invoice->status);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function pricesWithinTolerance(): array
    {
        return [
            '+0.01% exactly at percentage tolerance' => ['1000.0000', '1000.1000', '0.0100', '0.00'],
            '+10% allowed by tenant override' => ['100.0000', '110.0000', '12.0000', '0.00'],
            'exactly at one-cent amount tolerance' => ['100.0000', '100.0100', '0.0000', '0.01'],
        ];
    }

    #[DataProvider('pricesAboveTolerance')]
    public function test_approval_throws_for_a_matching_price_variance_above_tenant_tolerance(
        string $orderPrice,
        string $invoicePrice,
        ?string $percentageTolerance,
        string $amountTolerance,
    ): void {
        if ($percentageTolerance !== null) {
            Setting::set('purchasing.match.price_tolerance_pct', $percentageTolerance);
        }
        Setting::set('purchasing.match.price_tolerance_amount', $amountTolerance);
        [$invoice, $actor] = $this->matchInvoiceAgainstPostedReceipt($orderPrice, $invoicePrice);

        $this->assertThrows(
            fn () => app(SupplierInvoiceMatchingService::class)->approvePayable($invoice, $actor),
            DomainException::class,
            'Variance Hold',
        );

        $this->assertSame(SupplierInvoiceStatusEnum::VarianceHold, $invoice->refresh()->status);
        $this->assertSame(InvoiceMatchingStatusEnum::VarianceDetected, $invoice->matching_status);
        $this->assertSame('price_variance', $invoice->grnMatches()->sole()->variance_status);
        $this->assertDatabaseMissing(AccountingPayableOutbox::class, [
            'tenant_id' => $invoice->tenant_id,
            'source_document_id' => $invoice->id,
        ]);
    }

    /** @return array<string, array{string, string, ?string, string}> */
    public static function pricesAboveTolerance(): array
    {
        return [
            '+0.01% exceeds default percentage tolerance' => ['1000.0000', '1000.1000', null, '0.00'],
            '+10% exceeds default percentage tolerance' => ['100.0000', '110.0000', null, '0.00'],
            '0.0001 price variance exceeds zero amount tolerance' => ['1.0000', '1.0001', '0.0000', '0.00'],
            '0.0101 price variance exceeds one-cent amount tolerance' => ['100.0000', '100.0101', '0.0000', '0.01'],
            '+0.01001% exceeds a 0.0100% limit' => ['1000.0000', '1000.1001', '0.0100', '0.00'],
        ];
    }

    public function test_stale_invoice_cannot_bypass_a_price_variance_hold(): void
    {
        [$matchedInvoice, $actor, $unmatchedInvoice] = $this->matchInvoiceAgainstPostedReceipt('100.0000', '110.0000');
        $this->assertSame(SupplierInvoiceStatusEnum::VarianceHold, $matchedInvoice->status);

        $this->assertThrows(
            fn () => app(SupplierInvoiceMatchingService::class)->approvePayable($unmatchedInvoice, $actor),
            DomainException::class,
            'Variance Hold',
        );
        $this->assertSame(SupplierInvoiceStatusEnum::VarianceHold, $matchedInvoice->refresh()->status);
    }

    public function test_operator_matching_rejects_price_variance_but_records_the_hold_for_review(): void
    {
        $this->assertThrows(
            fn () => $this->matchInvoiceAgainstPostedReceipt('1000.0000', '1000.1000', rejectPriceVariance: true),
            SupplierInvoicePriceToleranceExceededException::class,
        );

        $this->assertDatabaseHas('supplier_invoices', [
            'tenant_id' => $this->defaultTenant->id,
            'supplier_invoice_number' => 'INV-MATCH-TOLERANCE',
            'status' => SupplierInvoiceStatusEnum::VarianceHold->value,
        ]);
    }

    /** @return array{SupplierInvoice, User, SupplierInvoice} */
    private function matchInvoiceAgainstPostedReceipt(string $orderPrice, string $invoicePrice, bool $rejectPriceVariance = false): array
    {
        $store = $this->defaultStore;
        $this->assertNotNull($store);

        $role = Role::create([
            'tenant_id' => $store->tenant_id,
            'name' => 'Owner',
            'is_admin' => true,
            'permissions' => ['purchasing.po.create_direct'],
        ]);
        $actor = User::factory()->create([
            'tenant_id' => $store->tenant_id,
            'store_id' => $store->id,
            'role_id' => $role->id,
        ]);
        $actor->stores()->attach($store->id, ['tenant_id' => $store->tenant_id]);

        $supplier = Supplier::create([
            'tenant_id' => $store->tenant_id,
            'code' => 'SUP-MATCH-TOLERANCE',
            'name' => 'Invoice Tolerance Supplier',
            'status' => SupplierStatusEnum::Active,
            'payment_terms_days' => 14,
            'currency_code' => 'IDR',
        ]);
        $product = Product::factory()->create(['tenant_id' => $store->tenant_id]);

        $purchaseOrderService = app(PurchaseOrderService::class);
        $purchaseOrder = $purchaseOrderService->createDirectPurchaseOrder(
            [
                'store_id' => $store->id,
                'supplier_id' => $supplier->id,
                'order_date' => now()->toDateString(),
            ],
            [[
                'purchasable_type' => 'product',
                'purchasable_id' => $product->id,
                'purchase_uom' => 'EA',
                'ordered_qty' => '1.0000',
                'unit_price' => $orderPrice,
            ]],
            $actor,
        );
        $purchaseOrder = $purchaseOrderService->submitPurchaseOrder($purchaseOrder, $actor);
        $purchaseOrder = $purchaseOrderService->releasePurchaseOrder($purchaseOrder, $actor);
        $purchaseOrderLine = $purchaseOrder->lines()->sole();

        $receiptService = app(GoodsReceivedNoteService::class);
        $receipt = $receiptService->createGoodsReceivedNote(
            $purchaseOrder,
            ['supplier_delivery_note_no' => 'DN-MATCH-TOLERANCE'],
            [[
                'purchase_order_line_id' => $purchaseOrderLine->id,
                'received_qty' => '1.0000',
                'accepted_qty' => '1.0000',
                'rejected_qty' => '0.0000',
            ]],
            $actor,
        );
        $postedReceipt = $receiptService->postGrn($receipt, $actor);

        $invoiceService = app(SupplierInvoiceMatchingService::class);
        $invoice = $invoiceService->createSupplierInvoice(
            [
                'store_id' => $store->id,
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $purchaseOrder->id,
                'supplier_invoice_number' => 'INV-MATCH-TOLERANCE',
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->addDays(14)->toDateString(),
            ],
            [[
                'purchasable_type' => 'product',
                'purchasable_id' => $product->id,
                'purchase_order_line_id' => $purchaseOrderLine->id,
                'invoiced_qty' => '1.0000',
                'unit_price' => $invoicePrice,
            ]],
            $actor,
        );

        $matchedInvoice = $invoiceService->performThreeWayMatching(
            $invoice,
            [[
                'supplier_invoice_line_id' => $invoice->lines()->sole()->id,
                'goods_received_note_line_id' => $postedReceipt->lines()->sole()->id,
                'matched_qty' => '1.0000',
            ]],
            $actor,
            rejectPriceVariance: $rejectPriceVariance,
        );

        return [$matchedInvoice, $actor, $invoice];
    }
}
