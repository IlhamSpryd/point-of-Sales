<?php

declare(strict_types=1);

namespace Tests\Feature\Configuration;

use App\Core\Context\TenantContext;
use App\Enums\IngredientStockMovementTypeEnum;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\StockMovementType;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerCreditAccount;
use App\Modules\Finance\Services\CoreTaxDjpGateway;
use App\Modules\Finance\Services\TaxReportService;
use App\Modules\Integration\Contracts\PaymentGatewayInterface;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Setting;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\CashierPinService;
use App\Modules\Organization\Services\TerminalIdleLock;
use App\Modules\Sales\Application\Handlers\OnlinePaymentAndWebhookHandler;
use App\Modules\Sales\Application\Services\PosTableAndCustomerSyncService;
use App\Modules\Sales\Domain\Services\OrderTotalsCalculatorService;
use App\Modules\Sales\Exceptions\ShiftClosedException;
use App\Modules\Sales\Models\CustomerInvoice;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\SalesOrder;
use App\Platform\Configuration\TypedConfigService;
use App\Platform\Workflow\Exceptions\SegregationOfDutiesViolationException;
use App\Platform\Workflow\MakerCheckerGuard;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class Tier1ConfigContractsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_tier_one_defaults_are_safe_for_existing_tenants(): void
    {
        $config = app(TypedConfigService::class);

        self::assertSame('weighted_average', $config->get('inventory.default_costing_method'));
        self::assertFalse($config->get('finance.enforce_maker_checker'));
        self::assertTrue($config->get('pos.require_shift_open'));
        self::assertSame('11.00', $config->get('tax.default_ppn_rate'));
        self::assertSame(5, $config->get('pos.auto_lock_minutes'));
        self::assertSame(15, $config->get('pricing.reservation_ttl_minutes'));
    }

    public function test_costing_method_cannot_change_after_the_first_posted_movement(): void
    {
        $ingredient = Ingredient::create([
            'name' => 'Tier-1 costing fixture', 'unit' => 'kg', 'current_stock' => '0.0000', 'cost_per_unit' => '0.00',
        ]);
        app(InventoryLedgerService::class)->recordMovement(
            tenantId: $this->defaultTenant->id,
            storeId: $this->defaultStore->id,
            itemType: 'ingredient',
            itemId: $ingredient->id,
            quantityDelta: '1',
            type: IngredientStockMovementTypeEnum::AdjustmentIn,
            unitCost: '100.00',
            idempotencyKey: 'tier1-costing-first-movement',
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('revaluation');
        app(TypedConfigService::class)->set('inventory.default_costing_method', 'fifo', $this->defaultTenant->id);
    }

    public function test_drawer_checkout_requires_an_open_shift_by_default(): void
    {
        $this->expectException(ShiftClosedException::class);

        app(PosTableAndCustomerSyncService::class)->resolveOpenShiftOrFail(PHP_INT_MAX);
    }

    public function test_drawer_shift_override_is_resolved_at_the_branch(): void
    {
        app(TypedConfigService::class)->set('pos.require_shift_open', false, $this->defaultStore->id);

        self::assertNull(app(PosTableAndCustomerSyncService::class)->resolveOpenShiftOrFail(PHP_INT_MAX));
    }

    public function test_snap_expiry_uses_the_same_tenant_reservation_ttl(): void
    {
        $tenantId = $this->defaultTenant->id;
        app(TypedConfigService::class)->set('pricing.reservation_ttl_minutes', 23, $tenantId);
        $order = (new Order)->forceFill(['tenant_id' => $tenantId, 'order_code' => 'TIER1-SNAP']);

        $params = app(OnlinePaymentAndWebhookHandler::class)->buildSnapParams($order, '10000', '0', 0, 10000, 'qris', serviceChargeAmount: '0');

        self::assertSame(['unit' => 'minutes', 'duration' => 23], $params['expiry']);
    }

    public function test_idle_lock_only_applies_to_an_active_cashier_with_a_pin(): void
    {
        $cashier = User::factory()->create(['tenant_id' => $this->defaultTenant->id, 'is_active' => true, 'pin_hash' => null]);
        $lock = app(TerminalIdleLock::class);
        self::assertSame(0, $lock->minutes($cashier));
        $lock->lock($cashier);
        self::assertFalse($lock->isLocked($cashier));

        app(CashierPinService::class)->setPin($cashier, '758291');
        self::assertSame(5, $lock->minutes($cashier));
        app(TypedConfigService::class)->set('pos.auto_lock_minutes', 9, $this->defaultStore->id);
        self::assertSame(9, $lock->minutes($cashier));
        $lock->lock($cashier);
        self::assertTrue($lock->isLocked($cashier));
        self::assertFalse($lock->unlock($cashier, '921857'));
        self::assertTrue($lock->unlock($cashier, '758291'));
        self::assertFalse($lock->isLocked($cashier));
    }

    public function test_self_approval_is_audited_only_for_the_sole_active_checker(): void
    {
        $tenantId = $this->defaultTenant->id;
        $storeId = $this->defaultStore->id;
        $role = Role::query()->firstOrCreate(['tenant_id' => $tenantId, 'name' => 'Owner'], ['is_admin' => true]);
        $maker = User::factory()->create(['tenant_id' => $tenantId, 'role_id' => $role->id, 'is_active' => true]);
        app(TypedConfigService::class)->set('finance.enforce_maker_checker', true, $tenantId);
        $guard = app(MakerCheckerGuard::class);

        $guard->assertFinancialApproval($tenantId, $storeId, $maker->id, $maker->id, 'finance.journal.post', 'manual_journal');
        $this->assertDatabaseHas('activity_logs', ['tenant_id' => $tenantId, 'user_id' => $maker->id, 'action' => 'SOLO_OWNER_OVERRIDE']);

        $checker = User::factory()->create(['tenant_id' => $tenantId, 'role_id' => $role->id, 'is_active' => true]);
        $guard->assertFinancialApproval($tenantId, $storeId, $maker->id, $checker->id, 'finance.journal.post', 'manual_journal');
        $this->expectException(SegregationOfDutiesViolationException::class);
        $guard->assertFinancialApproval($tenantId, $storeId, $maker->id, $maker->id, 'finance.journal.post', 'manual_journal');
    }

    public function test_tax_uses_pkp_status_and_includes_table_service_charge_in_pbjt(): void
    {
        $companyId = app(TenantContext::class)->requireCompanyId();
        $company = Company::query()->findOrFail($companyId);
        $company->update(['is_pkp' => true]);
        $this->defaultStore->update(['company_id' => $companyId, 'store_vertical' => 'fnb']);
        Setting::set('rounding_behavior', 'NONE');
        $totals = app(OrderTotalsCalculatorService::class);

        $ppn = $totals->calculateOrderTotals('100000', serviceChargeAmount: '10000', storeId: $this->defaultStore->id);
        self::assertSame('ppn', $ppn['tax_treatment']);
        self::assertSame(11000, $ppn['tax_amount']);

        $pbjt = $totals->calculateOrderTotals('100000', serviceChargeAmount: '10000', storeId: $this->defaultStore->id, tableService: true);
        self::assertSame('pbjt', $pbjt['tax_treatment']);
        self::assertSame(110000, $pbjt['dpp_amount']);
        self::assertSame(11000, $pbjt['tax_amount']);
        self::assertSame(121000, $pbjt['total_amount']);

        $company->update(['is_pkp' => false]);
        $nonPkp = $totals->calculateOrderTotals('100000', storeId: $this->defaultStore->id);
        self::assertSame('non_pkp', $nonPkp['tax_treatment']);
        self::assertSame(0, $nonPkp['tax_amount']);
    }

    public function test_coretax_uses_other_tax_base_and_reference_before_djp_assigns_nsfp(): void
    {
        $gateway = app(CoreTaxDjpGateway::class);
        $document = $gateway->buildDocumentFromCustomerInvoice([
            'id' => 1, 'tenant_id' => $this->defaultTenant->id, 'invoice_number' => 'Tier1-04',
            'invoice_date' => '2026-12-14', 'tax_invoice_serial_number' => null, 'subtotal' => '120000.00',
            'tax_amount' => '13200.00', 'total_amount' => '133200.00', 'customer_name' => 'Synthetic buyer',
            'customer_tax_id' => '0112345678901000', 'buyer_nitku' => '0112345678901000000000',
            'buyer_type' => 'b2b', 'tax_treatment' => 'ppn',
        ]);
        $xml = $gateway->generateXml($document, ['npwp' => '0212345678901000', 'nitku' => '0212345678901000000000']);

        self::assertStringContainsString('<TaxInvoiceBulk>', $xml);
        self::assertStringContainsString('<TrxCode>04</TrxCode>', $xml);
        self::assertStringContainsString('<OtherTaxBase>110000.00</OtherTaxBase>', $xml);
        self::assertStringContainsString('<VATRate>12</VATRate>', $xml);
        self::assertStringContainsString('<RefDesc>Tier1-04</RefDesc>', $xml);
        self::assertStringNotContainsString('<nomorFaktur>', $xml);
    }

    public function test_coretax_b2b_xml_rejects_missing_buyer_identity(): void
    {
        $gateway = app(CoreTaxDjpGateway::class);
        $snapshot = [
            'id' => 1, 'tenant_id' => $this->defaultTenant->id, 'invoice_number' => 'Tier1-B2B',
            'invoice_date' => '2026-12-14', 'tax_invoice_serial_number' => null, 'subtotal' => '120000.00',
            'tax_amount' => '13200.00', 'total_amount' => '133200.00', 'customer_name' => 'Synthetic buyer',
            'customer_tax_id' => null, 'buyer_type' => 'b2b', 'tax_treatment' => 'ppn',
        ];

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('NPWP/NIK');
        $gateway->generateXml($gateway->buildDocumentFromCustomerInvoice($snapshot));
    }

    public function test_unidentified_retail_receipts_are_digunggung_and_pbjt_is_not_vat(): void
    {
        $tenantId = $this->defaultTenant->id;
        $actor = User::factory()->create(['tenant_id' => $tenantId, 'is_active' => true]);
        $customer = Customer::create(['tenant_id' => $tenantId, 'name' => 'Synthetic retail customer']);
        foreach (['PPN-RECEIPT' => 'ppn', 'PPN-RETAIL' => 'ppn', 'PBJT-RETAIL' => 'pbjt', 'NON-PKP-RETAIL' => 'non_pkp'] as $reference => $regime) {
            $order = Order::forceCreate([
                'tenant_id' => $tenantId, 'store_id' => $this->defaultStore->id, 'user_id' => $actor->id,
                'order_code' => $reference, 'order_date' => '2026-12-14', 'order_type' => 'takeaway',
                'idempotency_key' => (string) Str::uuid(), 'order_status' => OrderStatus::Paid, 'payment_method' => 'cash',
                'tax_treatment' => $regime, 'dpp_amount' => 10000, 'subtotal_amount' => 10000,
                'tax_amount' => $regime === 'non_pkp' ? 0 : 1100, 'order_amount' => $regime === 'non_pkp' ? 10000 : 11100,
            ]);
            if ($reference !== 'PPN-RECEIPT') {
                CustomerInvoice::forceCreate([
                    'tenant_id' => $tenantId, 'store_id' => $this->defaultStore->id, 'order_id' => $order->id,
                    'customer_id' => $customer->id, 'invoice_number' => 'INV-'.$reference,
                    'invoice_date' => '2026-12-14', 'due_date' => '2026-12-14',
                    'status' => 'POSTED', 'subtotal' => '10000.00',
                    'tax_amount' => (string) $order->tax_amount, 'total_amount' => (string) $order->order_amount,
                ]);
            }
        }

        $gateway = app(CoreTaxDjpGateway::class);
        self::assertSame([], $gateway->exportJson($tenantId, 12, 2026));
        $xml = $gateway->exportXml($tenantId, 12, 2026, ['npwp' => '0212345678901000', 'nitku' => '0212345678901000000000']);
        self::assertStringNotContainsString('<TaxInvoice>', $xml);

        $rows = app(TaxReportService::class)->generateMonthlyDigunggungRows($tenantId, 12, 2026);
        self::assertSame(['INV-PPN-RETAIL', 'PPN-RECEIPT'], array_column($rows, 'reference'));
        self::assertSame(0, bccomp($rows[0]['tax_base'], '10000.00', 2));
        self::assertSame(0, bccomp($rows[0]['vat'], '1100.00', 2));
    }

    public static function expirySources(): array
    {
        return ['verified webhook' => [false], 'scheduled reconciliation' => [true]];
    }

    #[DataProvider('expirySources')]
    public function test_verified_expiry_releases_stock_and_attributed_credit_exposure_once(bool $reconcile): void
    {
        $tenantId = $this->defaultTenant->id;
        $storeId = $this->defaultStore->id;
        $actor = User::factory()->create(['tenant_id' => $tenantId, 'is_active' => true]);
        $customer = Customer::create(['tenant_id' => $tenantId, 'name' => 'Synthetic credit customer']);
        $account = CustomerCreditAccount::create([
            'tenant_id' => $tenantId, 'customer_id' => $customer->id,
            'credit_limit' => '250000.00', 'reserved_exposure' => '150000.00',
        ]);
        $salesOrder = SalesOrder::create([
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'customer_id' => $customer->id,
            'so_number' => 'TIER1-CREDIT', 'created_by_user_id' => $actor->id, 'order_date' => now()->toDateString(),
            'status' => 'PARTIALLY_FULFILLED', 'subtotal' => '150000.00', 'total_amount' => '150000.00',
            'reserved_credit_amount' => '150000.00',
        ]);
        $order = Order::forceCreate([
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'user_id' => $actor->id,
            'customer_id' => $customer->id, 'sales_order_id' => $salesOrder->id,
            'order_code' => 'TIER1-CREDIT-EXPIRY', 'order_date' => now()->toDateString(), 'order_type' => 'delivery',
            'idempotency_key' => (string) Str::uuid(), 'payment_method' => 'qris',
            'order_status' => OrderStatus::Pending, 'subtotal_amount' => 100000, 'order_amount' => 100000,
            'created_at' => now()->subMinutes(35),
        ]);
        $product = Product::factory()->create(['tenant_id' => $tenantId, 'stock' => 0]);
        $item = $order->orderItems()->create([
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'product_id' => $product->id,
            'qty' => 2, 'order_price' => 50000, 'order_subtotal' => 100000,
        ]);
        $ledger = app(InventoryLedgerService::class);
        $ledger->recordMovement($tenantId, $storeId, 'product', $product->id, '10', StockMovementType::InitialSync);
        $ledger->recordMovement(
            $tenantId, $storeId, 'product', $product->id, '-2', StockMovementType::SaleDeduction,
            orderId: $order->id, orderItemId: $item->id,
        );
        self::assertSame('8.000000', (string) $ledger->getBalance($tenantId, $storeId, 'product', $product->id)->quantity);

        $handler = app(OnlinePaymentAndWebhookHandler::class);
        $firstAttempt = $handler->initiatePaymentAttempt($order, 'qris', 100000, (string) Str::uuid());
        $secondAttempt = $handler->initiatePaymentAttempt($order, 'qris', 75000, (string) Str::uuid());
        $callback = ['order_id' => $order->order_code, 'transaction_status' => 'expire', 'gross_amount' => '100000.00'];
        $handler->handleMidtransWebhook($callback);

        self::assertSame(PaymentAttemptStatus::Expired, $firstAttempt->fresh()->status);
        self::assertSame(OrderStatus::Pending, $order->fresh()->order_status);
        self::assertSame('8.000000', (string) $ledger->getBalance($tenantId, $storeId, 'product', $product->id)->quantity);
        self::assertSame('150000.00', (string) $account->fresh()->reserved_exposure);

        $callback['order_id'] = $secondAttempt->provider_order_id;
        $callback['gross_amount'] = '75000.00';
        if ($reconcile) {
            $this->mock(PaymentGatewayInterface::class, function (MockInterface $gateway) use ($callback): void {
                $gateway->shouldReceive('getTransactionStatus')->once()->with($callback['order_id'])->andReturn((object) $callback);
            });
            $this->artisan('orders:reconcile-midtrans')->assertSuccessful();
            $this->artisan('orders:reconcile-midtrans')->assertSuccessful();
        } else {
            $handler->handleMidtransWebhook($callback);
            $handler->handleMidtransWebhook($callback);
        }

        self::assertSame(PaymentAttemptStatus::Expired, $secondAttempt->fresh()->status);
        self::assertSame(OrderStatus::Expired, $order->fresh()->order_status);
        self::assertSame('10.000000', (string) $ledger->getBalance($tenantId, $storeId, 'product', $product->id)->quantity);
        self::assertSame('50000.00', (string) $salesOrder->fresh()->reserved_credit_amount);
        self::assertSame('50000.00', (string) $account->fresh()->reserved_exposure);
    }
}
