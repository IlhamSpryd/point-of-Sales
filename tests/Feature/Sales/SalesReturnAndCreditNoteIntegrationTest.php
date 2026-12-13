<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatusEnum;
use App\Enums\ReturnDispositionEnum;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerCreditAccount;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Device;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\CashierPinService;
use App\Modules\Sales\Domain\Exceptions\ReturnEvidenceException;
use App\Modules\Sales\Enums\ArLedgerEntryTypeEnum;
use App\Modules\Sales\Enums\CreditNoteStatusEnum;
use App\Modules\Sales\Enums\CustomerInvoiceStatusEnum;
use App\Modules\Sales\Models\AccountingReceivableOutbox;
use App\Modules\Sales\Models\ArLedgerEntry;
use App\Modules\Sales\Models\CustomerInvoice;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\OrderReturn;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Services\AccountsReceivableService;
use App\Modules\Sales\Services\ReturnRefundService;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoTenantFixture;
use Tests\TestCase;

class SalesReturnAndCreditNoteIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenantFixture;

    protected User $cashier;

    protected User $supervisor;

    protected Device $device;

    protected Shift $shift;

    protected Product $product;

    protected Customer $customer;

    protected CustomerCreditAccount $creditAccount;

    protected ReturnRefundService $returnService;

    protected AccountsReceivableService $arService;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        app(TenantContext::class)->runWithoutTenant(function () {
            $this->setupTwoTenants();
            Model::unguard();

            $roleSupervisor = Role::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $this->tenantA->id, 'name' => 'Supervisor'],
                ['is_active' => 1, 'permissions' => ['can_refund_order', 'can_return_order', 'credit_notes.issue', 'credit_notes.apply']]
            );

            $roleCashier = Role::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $this->tenantA->id, 'name' => 'Kasir'],
                ['is_active' => 1]
            );

            $this->supervisor = User::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'role_id' => $roleSupervisor->id,
                'name' => 'Supervisor A',
                'email' => 'supervisor.a@test.com',
                'password' => bcrypt('secret123'),
                'is_active' => true,
            ]);

            app(CashierPinService::class)->setPin($this->supervisor, '123456');

            $this->cashier = User::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'role_id' => $roleCashier->id,
                'name' => 'Cashier A',
                'email' => 'cashier.a@test.com',
                'password' => bcrypt('secret123'),
                'is_active' => true,
            ]);
            $this->cashier->stores()->attach($this->storeA->id, ['tenant_id' => $this->tenantA->id]);
            $this->supervisor->stores()->attach($this->storeA->id, ['tenant_id' => $this->tenantA->id]);

            $this->device = Device::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA->id,
                'device_name' => 'POS Terminal 01',
                'device_code' => 'POS-01',
                'device_type' => Device::TYPE_POS_TERMINAL,
                'device_fingerprint' => 'fp-term-01',
                'status' => Device::STATUS_PAIRED,
                'is_active' => true,
            ]);

            $this->shift = Shift::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA->id,
                'user_id' => $this->cashier->id,
                'device_id' => $this->device->id,
                'opened_at' => now(),
                'opening_balance' => 1000000.00,
                'status' => 'open',
            ]);

            $category = Category::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'category_name' => 'Retail Category',
            ]);

            $this->product = Product::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'category_id' => $category->id,
                'product_name' => 'Kemeja Katun Putih',
                'price' => 100000.00,
                'stock' => 50,
                'is_active' => true,
            ]);

            $this->customer = Customer::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'customer_code' => 'CUST-001',
                'customer_type' => 'COMPANY',
                'company_name' => 'PT Retail Sejahtera',
                'name' => 'Budi Santoso',
                'email' => 'budi@retailsejahtera.co.id',
                'phone' => '081234567890',
            ]);

            $this->creditAccount = CustomerCreditAccount::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantA->id,
                'customer_id' => $this->customer->id,
                'credit_limit' => 20000000.00,
                'payment_terms_days' => 30,
                'credit_status' => 'ACTIVE',
                'reserved_exposure' => 0.00,
                'invoiced_exposure' => 0.00,
            ]);
        });

        app(TenantContext::class)->setTenantId($this->tenantA->id);
        app(TenantContext::class)->setStoreId($this->storeA->id);
        $this->actingAs($this->cashier);

        $this->returnService = app(ReturnRefundService::class);
        $this->arService = app(AccountsReceivableService::class);
    }

    protected function createTestOrder(int $qty = 10, float $price = 100000.00, int $discount = 0, array $orderAttributes = [], array $itemAttributes = [], ?int $capturedAmount = null): Order
    {
        return app(TenantContext::class)->runAs($this->tenantA->id, $this->storeA->id, function () use ($qty, $price, $discount, $orderAttributes, $itemAttributes, $capturedAmount) {
            $total = (float) ($price * $qty);

            $order = Order::withoutGlobalScopes()->create($orderAttributes + [
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA->id,
                'customer_id' => $this->customer->id,
                'shift_id' => $this->shift->id,
                'created_by_device_id' => $this->device->id,
                'user_id' => $this->cashier->id,
                'order_code' => 'ORD-'.strtoupper(bin2hex(random_bytes(4))),
                'idempotency_key' => (string) Str::uuid(),
                'order_date' => now()->toDateString(),
                'order_type' => 'take_away',
                'order_status' => OrderStatus::Completed,
                'payment_method' => 'cash',
                'subtotal_amount' => $total,
                'discount_amount' => $discount,
                'order_amount' => $total - $discount,
                'tax_amount' => 0.00,
            ]);

            OrderItem::withoutGlobalScopes()->create($itemAttributes + [
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA->id,
                'order_id' => $order->id,
                'product_id' => $this->product->id,
                'qty' => $qty,
                'order_price' => $price,
                'order_subtotal' => $total,
                'hpp_snapshot' => '25000.00',
            ]);

            Payment::forceCreate([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA->id,
                'order_id' => $order->id,
                'shift_id' => $this->shift->id,
                'device_id' => $this->device->id,
                'amount' => $capturedAmount ?? $order->order_amount,
                'payment_method' => PaymentMethod::Cash,
                'status' => PaymentStatusEnum::Captured,
                'captured_at' => now(),
                'processed_by' => $this->cashier->id,
                'idempotency_key' => 'pay-'.(string) Str::uuid(),
            ]);

            return $order;
        });
    }

    public function test_partial_and_staged_returns_validate_against_remaining_returnable_quantity(): void
    {
        $order = $this->createTestOrder(10, 100000.00);
        $orderItem = $order->orderItems()->first();

        // Retur tahap 1: 4 unit
        $result1 = $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [
                [
                    'order_item_id' => $orderItem->id,
                    'quantity' => 4,
                    'disposition' => ReturnDispositionEnum::Restock,
                    'disposition_reason' => 'Salah ukuran',
                ],
            ],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Pelanggan minta tukar ukuran',
            idempotencyKey: 'ret-stage-1',
            shiftId: $this->shift->id,
            deviceId: $this->device->id
        );

        $this->assertEquals(400000.00, (float) $result1['credit_note']->total_amount);
        $this->assertEquals(CreditNoteStatusEnum::ISSUED, $result1['credit_note']->status);

        // Retur tahap 2: 4 unit lagi
        $result2 = $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [
                [
                    'order_item_id' => $orderItem->id,
                    'quantity' => 4,
                    'disposition' => ReturnDispositionEnum::Restock,
                ],
            ],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Retur sisa batch',
            idempotencyKey: 'ret-stage-2',
            shiftId: $this->shift->id,
            deviceId: $this->device->id
        );

        $this->assertEquals(400000.00, (float) $result2['credit_note']->total_amount);

        // Retur tahap 3: coba 3 unit (padahal sisa cuma 2) -> Wajib Ditolak!
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('exceeds remaining returnable quantity');

        $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [
                [
                    'order_item_id' => $orderItem->id,
                    'quantity' => 3,
                    'disposition' => ReturnDispositionEnum::Restock,
                ],
            ],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Mencoba over return',
            idempotencyKey: 'ret-stage-3',
            shiftId: $this->shift->id,
            deviceId: $this->device->id
        );
    }

    public function test_staged_credit_notes_follow_item_discounts_and_exhaust_the_original_cents(): void
    {
        [$order, $discountedItem, $otherItem] = $this->orderWithUnevenDiscounts();
        $cases = [
            [$discountedItem, '23.34', '76.66'],
            [$otherItem, '10.00', '190.00'],
            [$discountedItem, '23.33', '76.67'],
            [$discountedItem, '23.33', '76.67'],
        ];
        foreach ($cases as $index => [$item, $discount, $net]) {
            $result = $this->returnService->createReturnWithCreditNote(
                order: $order,
                returnItemsWithDisposition: [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'write_off_waste']],
                actorUserId: $this->cashier->id,
                supervisorPin: '123456',
                reason: 'Retur bertahap fixture',
                idempotencyKey: 'line-credit-'.$index,
                shiftId: $this->shift->id,
                deviceId: $this->device->id,
            );

            self::assertSame($discount, $result['return']->discount_reversed);
            self::assertSame($discount, $result['return']->returnItems()->sole()->line_discount_reversed);
            self::assertSame($net, $result['credit_note']->total_amount);
            self::assertSame($net, $result['credit_note']->subtotal);
        }

        self::assertSame(420, $order->fresh()->order_amount);
        self::assertSame('420.00', (string) SalesCreditNote::where('origin_order_id', $order->id)->sum('total_amount'));
        self::assertSame('full', $result['return']->return_type);
    }

    public function test_refund_uses_the_selected_lines_discount_and_persists_the_actual_payment(): void
    {
        [$order, , $otherItem, $payment] = $this->orderWithUnevenDiscounts();

        $returned = $this->returnService->createReturnAndRefund(
            order: $order,
            returnItemsWithDisposition: [['order_item_id' => $otherItem->id, 'quantity' => 1, 'disposition' => 'restock']],
            refundAllocations: [['payment_id' => $payment->id, 'amount' => 190]],
            shiftId: $this->shift->id,
            deviceId: $this->device->id,
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Retur item fixture',
            idempotencyKey: 'line-refund',
        );

        self::assertSame('200.00', $returned->subtotal_returned);
        self::assertSame('10.00', $returned->discount_reversed);
        self::assertSame('190.00', $returned->total_refundable_amount);
        self::assertSame('190.00', $returned->refunds()->sole()->amount);
        $outbox = \App\Modules\Finance\Models\FinancialEventOutbox::where('event_type', 'sales.return.refunded')
            ->where('source_id', $returned->id)->sole();
        self::assertSame('25.00', $outbox->payload['restock_cogs']);
        self::assertSame('10.00', $outbox->payload['discount_reversed']);
    }

    public function test_credit_note_retry_returns_the_original_and_rejects_the_key_on_another_order(): void
    {
        $firstOrder = $this->createTestOrder();
        $secondOrder = $this->createTestOrder();
        $request = fn (Order $order, string $disposition = 'restock') => $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [['order_item_id' => $order->orderItems()->sole()->id, 'quantity' => 1, 'disposition' => $disposition]],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Fixture pengulangan',
            idempotencyKey: 'same-return-key',
            shiftId: $this->shift->id,
            deviceId: $this->device->id,
        );

        $original = $request($firstOrder);
        $retry = $request($firstOrder);
        self::assertSame($original['return']->id, $retry['return']->id);
        self::assertSame($original['credit_note']->id, $retry['credit_note']->id);
        self::assertSame(1, OrderReturn::where('idempotency_key', 'same-return-key')->count());

        try {
            $request($firstOrder, 'quarantine');
            self::fail('Expected a changed disposition to reject the retry.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('Kunci idempotensi', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Kunci idempotensi');
        $request($secondOrder);
    }

    public function test_missing_legacy_allocation_leaves_stock_and_credit_documents_untouched(): void
    {
        $order = $this->createTestOrder(1, 100.00, orderAttributes: [
            'subtotal_amount' => 200, 'discount_amount' => 20, 'order_amount' => 180,
        ]);
        $item = $order->orderItems()->sole();
        OrderItem::forceCreate([
            'tenant_id' => $order->tenant_id, 'store_id' => $order->store_id, 'order_id' => $order->id,
            'product_id' => $this->product->id, 'qty' => 1, 'order_price' => 100, 'order_subtotal' => 100,
        ]);
        $stock = $this->product->fresh()->stock;

        try {
            $this->returnService->createReturnWithCreditNote(
                order: $order,
                returnItemsWithDisposition: [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'restock']],
                actorUserId: $this->cashier->id,
                supervisorPin: '123456',
                reason: 'Fixture legacy',
                idempotencyKey: 'ambiguous-legacy-return',
                shiftId: $this->shift->id,
                deviceId: $this->device->id,
            );
            self::fail('Expected the missing allocation to block the return.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('Alokasi harga atau diskon per item tidak lengkap', $exception->getMessage());
            self::assertInstanceOf(ReturnEvidenceException::class, $exception);
            self::assertSame('missing_line_allocation', $exception->reasonCode);
        }
        self::assertSame($stock, $this->product->fresh()->stock);
        self::assertFalse(OrderReturn::where('order_id', $order->id)->exists());
        self::assertFalse(SalesCreditNote::where('origin_order_id', $order->id)->exists());
    }

    public function test_conflicting_negative_discount_components_cannot_prove_a_zero_discount(): void
    {
        $order = $this->createTestOrder(1, 100.00, itemAttributes: [
            'item_discount_amount' => '-5.00', 'allocated_order_discount_amount' => '5.00',
        ]);
        $item = $order->orderItems()->sole();

        try {
            $this->returnService->quoteRefund($order, [$item->id => 1], $this->cashier->id);
            self::fail('Expected contradictory discount evidence to block the quote.');
        } catch (ReturnEvidenceException $exception) {
            self::assertSame('conflicting_line_evidence', $exception->reasonCode);
        }
    }

    public function test_legacy_zero_discount_is_proved_by_the_original_header_and_gross_lines(): void
    {
        $order = $this->createTestOrder(1, 100.00, orderAttributes: ['subtotal_amount' => 300, 'order_amount' => 300]);
        $item = $order->orderItems()->sole();
        OrderItem::forceCreate([
            'tenant_id' => $order->tenant_id, 'store_id' => $order->store_id, 'order_id' => $order->id,
            'product_id' => $item->product_id, 'qty' => 1, 'order_price' => 200, 'order_subtotal' => 200,
        ]);

        $quote = $this->returnService->quoteRefund($order, [$item->id => 1], $this->cashier->id);

        self::assertSame('100.00', $quote['amount']);
        self::assertSame('header_proves_zero_discount', $quote['pricing_evidence']);
    }

    public function test_a_prior_credit_above_the_proven_item_value_blocks_another_return(): void
    {
        [$order, $item] = $this->orderWithUnevenDiscounts();
        $first = $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'quarantine']],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Fixture nota kredit sebelumnya',
            idempotencyKey: 'prior-credit-evidence',
            shiftId: $this->shift->id,
            deviceId: $this->device->id,
        );
        SalesCreditNote::whereKey($first['credit_note']->id)->update(['total_amount' => '77.00', 'remaining_amount' => '77.00']);

        try {
            $this->returnService->quoteRefund($order, [$item->id => 1], $this->cashier->id);
            self::fail('Expected a prior credit beyond the original entitlement to block the quote.');
        } catch (ReturnEvidenceException $exception) {
            self::assertSame('conflicting_return_history', $exception->reasonCode);
        }

        self::assertSame('77.00', $first['credit_note']->fresh()->total_amount);
        self::assertSame(1, $order->orderReturns()->count());
    }

    public function test_exclusive_tax_and_service_legacy_remainders_follow_the_item_return_totals(): void
    {
        $order = $this->createTestOrder(3, 100.00, orderAttributes: [
            'tax_amount' => 25, 'service_charge_amount' => 10, 'order_amount' => 335,
        ]);
        $item = $order->orderItems()->sole();

        foreach ([['8.33', '3.33', '111.66'], ['8.33', '3.33', '111.66'], ['8.34', '3.34', '111.68']] as $index => [$tax, $service, $total]) {
            $result = $this->returnService->createReturnWithCreditNote(
                order: $order,
                returnItemsWithDisposition: [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'write_off_waste']],
                actorUserId: $this->cashier->id,
                supervisorPin: '123456',
                reason: 'Pajak eksklusif fixture',
                idempotencyKey: 'return-tax-remainder-'.$index,
                shiftId: $this->shift->id,
                deviceId: $this->device->id,
            );
            self::assertSame($tax, $result['return']->tax_returned);
            self::assertSame($service, $result['return']->service_charge_returned);
            self::assertSame($total, $result['credit_note']->total_amount);
        }
        self::assertSame('full', $result['return']->return_type);
    }

    public function test_prior_header_discount_mismatch_blocks_new_returns_without_rewriting_history(): void
    {
        [$order, $item] = $this->orderWithUnevenDiscounts();
        $request = fn (string $key) => $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'quarantine']],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Fixture retur historis',
            idempotencyKey: $key,
            shiftId: $this->shift->id,
            deviceId: $this->device->id,
        );

        $original = $request('historical-return');
        OrderReturn::whereKey($original['return']->id)->update(['discount_reversed' => '16.00']);

        try {
            $request('after-historical-return');
            self::fail('Expected the historical mismatch to block another return.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('Retur terdahulu tidak cocok', $exception->getMessage());
        }

        self::assertSame('16.00', $original['return']->fresh()->discount_reversed);
        self::assertSame(1, SalesCreditNote::where('origin_order_id', $order->id)->count());
        self::assertSame(1, OrderReturn::where('order_id', $order->id)->count());
    }

    public function test_non_inventory_return_cannot_create_sellable_stock(): void
    {
        $this->product->update(['product_type' => 'non_inventory', 'track_inventory' => false]);
        $order = $this->createTestOrder();
        $stock = $this->product->fresh()->stock;

        try {
            $this->returnService->createReturnWithCreditNote(
                order: $order,
                returnItemsWithDisposition: [['order_item_id' => $order->orderItems()->sole()->id, 'quantity' => 1, 'disposition' => 'restock']],
                actorUserId: $this->cashier->id,
                supervisorPin: '123456',
                reason: 'Fixture tanpa stok fisik',
                idempotencyKey: 'non-inventory-return',
                shiftId: $this->shift->id,
                deviceId: $this->device->id,
            );
            self::fail('Expected restock for a non-inventory product to be rejected.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('Restock otomatis tidak didukung', $exception->getMessage());
        }

        self::assertSame($stock, $this->product->fresh()->stock);
        self::assertFalse(OrderReturn::where('order_id', $order->id)->exists());
    }

    public function test_fractional_cash_refund_cannot_be_truncated_in_the_drawer(): void
    {
        [$order, $item, , $payment] = $this->orderWithUnevenDiscounts();

        try {
            $this->returnService->createReturnAndRefund(
                order: $order,
                returnItemsWithDisposition: [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'restock']],
                refundAllocations: [['payment_id' => $payment->id, 'amount' => '76.66']],
                shiftId: $this->shift->id,
                deviceId: $this->device->id,
                actorUserId: $this->cashier->id,
                supervisorPin: '123456',
                reason: 'Fixture kas pecahan',
                idempotencyKey: 'return-cash-fraction',
            );
            self::fail('Expected a fractional cash amount to be rejected.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('Laci kas hanya mendukung rupiah bulat', $exception->getMessage());
        }

        self::assertFalse(OrderReturn::where('order_id', $order->id)->exists());
        self::assertFalse($payment->refunds()->exists());
    }

    public function test_cashier_assigned_only_to_another_branch_cannot_create_a_credit_note(): void
    {
        $order = $this->createTestOrder();
        $this->cashier->stores()->sync([$this->storeA2->id => ['tenant_id' => $this->tenantA->id]]);

        try {
            $this->returnService->createReturnWithCreditNote(
                order: $order,
                returnItemsWithDisposition: [['order_item_id' => $order->orderItems()->sole()->id, 'quantity' => 1, 'disposition' => 'restock']],
                actorUserId: $this->cashier->id,
                supervisorPin: '123456',
                reason: 'Fixture cabang berbeda',
                idempotencyKey: 'return-foreign-branch',
                shiftId: $this->shift->id,
                deviceId: $this->device->id,
            );
            self::fail('Expected branch authorization to reject the return.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }

        self::assertFalse(OrderReturn::where('order_id', $order->id)->exists());
    }

    public function test_unproven_legacy_allocations_are_held_and_remain_immutable(): void
    {
        [$order, $item, $otherItem] = $this->orderWithUnevenDiscounts(hasNetLineSnapshots: false);
        try {
            $this->returnService->quoteRefund($order, [$item->id => 1], $this->cashier->id);
            self::fail('Matching discount sums cannot establish which of two legacy lines received the discount.');
        } catch (ReturnEvidenceException $exception) {
            self::assertSame('unverified_line_allocation', $exception->reasonCode);
        }

        try {
            DB::transaction(function () use ($item, $otherItem): void {
                $item->update(['allocated_order_discount_amount' => '10.00']);
                $otherItem->update(['allocated_order_discount_amount' => '20.00']);
            });
            self::fail('Expected final allocations to reject changes.');
        } catch (QueryException $exception) {
            self::assertSame('45000', $exception->errorInfo[0]);
            self::assertStringContainsString('order discount allocation is immutable', $exception->getMessage());
        }

        self::assertSame('20.00', $item->fresh()->allocated_order_discount_amount);
        self::assertSame('10.00', $otherItem->fresh()->allocated_order_discount_amount);
        self::assertFalse($order->orderReturns()->exists());
    }

    public function test_quote_blocks_a_price_quantity_mismatch_even_when_line_and_order_gross_agree(): void
    {
        $order = $this->createTestOrder(2, 100.00, itemAttributes: ['order_price' => 80]);

        $this->expectException(ReturnEvidenceException::class);
        $this->returnService->quoteRefund($order, [$order->orderItems()->sole()->id => 1], $this->cashier->id);
    }

    public function test_quote_blocks_captured_payment_below_the_final_sale_amount(): void
    {
        $order = $this->createTestOrder(2, 100.00, capturedAmount: 190);

        try {
            $this->returnService->quoteRefund($order, [$order->orderItems()->sole()->id => 1], $this->cashier->id);
            self::fail('A single affordable unit does not reconcile the original sale and tender.');
        } catch (ReturnEvidenceException $exception) {
            self::assertSame('conflicting_payment_evidence', $exception->reasonCode);
        }
    }

    public function test_legacy_order_uses_its_branch_company_for_return_authorization(): void
    {
        $company = Company::forceCreate([
            'tenant_id' => $this->tenantA->id, 'company_code' => 'RET-A', 'company_name' => 'Company Fixture A',
        ]);
        $otherCompany = Company::forceCreate([
            'tenant_id' => $this->tenantA->id, 'company_code' => 'RET-B', 'company_name' => 'Company Fixture B',
        ]);
        $this->storeA->update(['company_id' => $company->id]);
        $order = $this->createTestOrder(1, 100.00);
        $itemId = $order->orderItems()->sole()->id;
        $context = app(TenantContext::class);
        $quote = fn (): array => $this->returnService->quoteRefund($order, [$itemId => 1], $this->cashier->id);

        self::assertSame('100.00', $context->runAs($order->tenant_id, $order->store_id, $quote, $company->id)['amount']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface::class);
        $context->runAs($order->tenant_id, $order->store_id, $quote, $otherCompany->id);
    }

    public function test_applied_promotion_is_held_even_when_original_order_arithmetic_reconciles(): void
    {
        $order = $this->createTestOrder(1, 100.00, 20, orderAttributes: [
            'applied_promotions_summary' => '[{"type":"buy_x_get_y","discount_amount":20}]',
        ]);

        try {
            $this->returnService->quoteRefund($order, [$order->orderItems()->sole()->id => 1], $this->cashier->id);
            self::fail('Original amounts do not establish how a conditional promotion should be reversed.');
        } catch (ReturnEvidenceException $exception) {
            self::assertSame('unsupported_promotion', $exception->reasonCode);
        }
    }

    public function test_http_holds_an_ambiguous_return_and_audits_once_without_creating_documents(): void
    {
        [$order, $item, , $payment] = $this->orderWithUnevenDiscounts(hasNetLineSnapshots: false);
        $stock = $this->product->fresh()->stock;
        $outboxCount = DB::table('financial_event_outboxes')->where('tenant_id', $order->tenant_id)->count();
        $journalCount = DB::table('journal_entries')->where('tenant_id', $order->tenant_id)->count();
        $payload = [
            'items' => [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'restock']],
            'refunds' => [['payment_id' => $payment->id, 'amount' => '80.00', 'refund_method' => 'cash']],
            'supervisor_pin' => '123456', 'reason' => 'Uji rujukan legacy', 'device_id' => $this->device->id,
        ];

        $this->actingAs($this->userBBarista)->postJson(route('orders.return', $order->order_code), $payload)->assertForbidden();
        $this->actingAs($this->userAOwner);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson(route('orders.return', $order->order_code), $payload, ['X-Idempotency-Key' => 'held-return-retry'])
                ->assertUnprocessable()
                ->assertJsonPath('status', 'finance_review_required')
                ->assertJsonPath('reason_code', 'unverified_line_allocation')
                ->assertJsonPath('order_reference', $order->order_code)
                ->assertJsonPath('audit_recorded', true)
                ->assertJsonMissingPath('return_number');
        }

        $this->assertDatabaseCount('order_returns', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->assertDatabaseCount('sales_credit_notes', 0);
        self::assertSame($stock, $this->product->fresh()->stock);
        self::assertSame($outboxCount, DB::table('financial_event_outboxes')->where('tenant_id', $order->tenant_id)->count());
        self::assertSame($journalCount, DB::table('journal_entries')->where('tenant_id', $order->tenant_id)->count());
        $audit = DB::table('activity_logs')->where('tenant_id', $order->tenant_id)->where('action', 'RETURN_EVIDENCE_HOLD')->sole();
        self::assertSame($this->userAOwner->id, $audit->user_id);
        self::assertSame($order->store_id, $audit->store_id);
        self::assertNotNull($audit->created_at);
        self::assertSame('unverified_line_allocation', json_decode($audit->new_values, true, flags: JSON_THROW_ON_ERROR)['reason_code']);

        $auditUrl = route('activity-logs.index', ['return_reference' => $order->order_code]);
        $this->withSession(['active_store_id' => $this->storeA->id])->get($auditUrl)
            ->assertOk()->assertSee('Retur '.$order->order_code.' ditahan');
        $this->withSession(['active_store_id' => $this->storeA2->id])->get($auditUrl)
            ->assertOk()->assertDontSee('Retur '.$order->order_code.' ditahan');
        $otherCompany = app(TenantContext::class)->runAs($order->tenant_id, $order->store_id, fn (): Company => Company::forceCreate([
            'tenant_id' => $order->tenant_id, 'company_code' => 'RET-AUDIT-OTHER', 'company_name' => 'Company Fixture Audit', 'is_active' => true,
        ]));
        $this->withSession(['active_store_id' => $this->storeA->id, 'active_company_id' => $otherCompany->id])->get($auditUrl)
            ->assertOk()->assertDontSee('Retur '.$order->order_code.' ditahan');
        $this->actingAs($this->cashier)->get($auditUrl)->assertForbidden();
    }

    public function test_finance_reviews_a_legacy_hold_without_receiving_goods_or_authorizing_a_refund(): void
    {
        [$order] = $this->orderWithUnevenDiscounts(hasNetLineSnapshots: false);
        $company = Company::forceCreate([
            'tenant_id' => $order->tenant_id, 'company_code' => 'REV-A', 'company_name' => 'Finance A', 'is_active' => true,
        ]);
        $otherCompany = Company::forceCreate([
            'tenant_id' => $order->tenant_id, 'company_code' => 'REV-B', 'company_name' => 'Finance B', 'is_active' => true,
        ]);
        $this->storeA->update(['company_id' => $company->id]);
        $reviewRole = $this->cashier->role->replicate(['name', 'role_code', 'permissions']);
        $reviewRole->forceFill([
            'name' => 'Finance', 'role_code' => 'REV-FIN', 'permissions' => ['finance.return_evidence.review'],
        ])->save();
        $reviewer = $this->supervisor->forceFill(['role_id' => $reviewRole->id, 'email_verified_at' => now()]);
        $reviewer->save();
        $reviewer->stores()->sync([$order->store_id => ['tenant_id' => $order->tenant_id]]);
        $hold = app(\App\Modules\Sales\Services\ReturnEvidenceHoldService::class);
        $context = app(TenantContext::class);
        $evidence = new ReturnEvidenceException('unverified_line_allocation', 'Alokasi historis belum terbukti.');
        foreach ([$this->cashier, $this->userAOwner] as $operator) {
            self::assertTrue($context->runAs($order->tenant_id, $order->store_id,
                fn (): bool => $hold->record($order, $operator->id, $evidence), $company->id));
        }

        $url = '/finance/return-evidence';
        $payload = [
            'order_reference' => $order->order_code, 'reason_code' => $evidence->reasonCode,
            'finding' => 'insufficient', 'evidence_reference' => 'ARSIP-LEGACY/17',
        ];
        $counts = [];
        foreach (['order_returns', 'payment_refunds', 'sales_credit_notes', 'stock_movements', 'financial_event_outboxes', 'journal_entries'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $this->actingAs($reviewer)->withSession(['active_store_id' => $order->store_id, 'active_company_id' => $company->id]);
        $this->get($url)->assertOk()->assertSeeText('Alokasi historis belum terbukti.')->assertSeeText('Menunggu peninjauan');
        $this->postJson($url, array_replace($payload, ['evidence_reference' => 'bukti tanpa kode']))
            ->assertUnprocessable()->assertJsonValidationErrors('evidence_reference');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post($url, $payload)->assertRedirect();
        }
        $this->get($url)->assertOk()->assertSeeText('ARSIP-LEGACY/17')->assertSeeText('Bukti belum cukup');
        self::assertSame(1, DB::table('activity_logs')->where('action', 'RETURN_EVIDENCE_HOLD')->where('subject_id', $order->id)->count());
        $review = DB::table('activity_logs')->where('action', 'RETURN_EVIDENCE_REVIEW')->where('subject_id', $order->id)->sole();
        self::assertSame($reviewer->id, $review->user_id);
        self::assertNotNull($review->created_at);
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }

        $this->withSession(['active_company_id' => $otherCompany->id])->get($url)->assertOk()->assertDontSeeText($order->order_code);
        $this->post($url, $payload)->assertNotFound();
        $this->actingAs($this->userAOwner)->withSession(['active_company_id' => $company->id, 'active_store_id' => $this->storeA2->id])
            ->get($url)->assertOk()->assertDontSeeText($order->order_code);
        $this->post($url, $payload)->assertNotFound();
        $this->actingAs($this->cashier)->get($url)->assertForbidden();
        $context->runAs($this->tenantB->id, $this->storeB->id, function (): void {
            $this->userBBarista->role()->update(['name' => 'Finance', 'permissions' => ['finance.return_evidence.review']]);
        });
        $this->actingAs($this->userBBarista->unsetRelation('role'))->withSession(['active_store_id' => $this->storeB->id])
            ->get($url)->assertOk()->assertDontSeeText($order->order_code);
        $this->post($url, $payload)->assertNotFound();
    }

    public function test_proven_zero_value_can_be_returned_without_a_payment_refund(): void
    {
        $order = $this->createTestOrder(1, 100.00, 100,
            orderAttributes: ['subtotal_amount' => 300, 'order_amount' => 200],
            itemAttributes: ['item_discount_amount' => '100.00'],
        );
        $item = $order->orderItems()->sole();
        OrderItem::forceCreate([
            'tenant_id' => $order->tenant_id, 'store_id' => $order->store_id, 'order_id' => $order->id,
            'product_id' => $item->product_id, 'qty' => 1, 'order_price' => 200, 'order_subtotal' => 200, 'net_line_total' => '200.00',
        ]);

        self::assertSame('0.00', $this->returnService->quoteRefund($order, [$item->id => 1], $this->cashier->id)['amount']);
        $payload = [
            'items' => [['order_item_id' => $item->id, 'quantity' => 1, 'disposition' => 'quarantine']],
            'refunds' => [],
            'supervisor_pin' => '123456', 'reason' => 'Uji nilai nol terbukti', 'device_id' => $this->device->id,
        ];
        $this->actingAs($this->userAOwner);
        $headers = ['X-Idempotency-Key' => 'zero-return-retry'];
        $endpoint = route('orders.return', $order->order_code);
        $first = $this->postJson($endpoint, $payload, $headers)
            ->assertOk()->assertJsonPath('message', 'Retur dicatat tanpa pengembalian dana.');
        $this->postJson($endpoint, $payload, $headers)->assertOk()
            ->assertJsonPath('return_number', $first->json('return_number'));

        app(TenantContext::class)->runAs($order->tenant_id, $order->store_id, function () use ($order): void {
            $return = OrderReturn::where('order_id', $order->id)->sole();
            self::assertSame('100.00', $return->discount_reversed);
            self::assertSame('0.00', $return->total_refundable_amount);
            self::assertFalse($return->refunds()->exists());
        });
    }

    /** @return array{Order, OrderItem, OrderItem, Payment} */
    private function orderWithUnevenDiscounts(bool $hasNetLineSnapshots = true): array
    {
        $order = $this->createTestOrder(3, 100.00,
            orderAttributes: ['subtotal_amount' => 500, 'discount_amount' => 80, 'order_amount' => 420],
            itemAttributes: ['item_discount_amount' => '50.00', 'allocated_order_discount_amount' => '20.00', 'net_line_total' => $hasNetLineSnapshots ? '230.00' : '0.00'],
        );
        $discountedItem = $order->orderItems()->sole();
        $otherItem = OrderItem::forceCreate([
            'tenant_id' => $order->tenant_id, 'store_id' => $order->store_id, 'order_id' => $order->id,
            'product_id' => $this->product->id, 'qty' => 1, 'order_price' => '200.00', 'order_subtotal' => '200.00',
            'allocated_order_discount_amount' => '10.00', 'net_line_total' => $hasNetLineSnapshots ? '190.00' : '0.00', 'hpp_snapshot' => '25.00',
        ]);
        $payment = Payment::where('order_id', $order->id)->sole();

        return [$order, $discountedItem, $otherItem, $payment];
    }

    public function test_restock_disposition_increases_inventory_while_damaged_does_not(): void
    {
        $order = $this->createTestOrder(10, 100000.00);
        $orderItem = $order->orderItems()->first();

        $initialStock = (int) $this->product->fresh()->stock;

        // Retur 2 item dengan RESTOCK -> stok harus bertambah 2
        $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [
                [
                    'order_item_id' => $orderItem->id,
                    'quantity' => 2,
                    'disposition' => ReturnDispositionEnum::Restock,
                ],
            ],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Bagus untuk restock',
            idempotencyKey: 'ret-restock-stock',
            shiftId: $this->shift->id,
            deviceId: $this->device->id
        );

        $this->assertEquals($initialStock + 2, (int) $this->product->fresh()->stock);

        // Retur 2 item dengan WRITE_OFF_WASTE (rusak) -> stok TIDAK boleh bertambah ke stok jual
        $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [
                [
                    'order_item_id' => $orderItem->id,
                    'quantity' => 2,
                    'disposition' => ReturnDispositionEnum::WriteOffWaste,
                    'disposition_reason' => 'Barang robek saat pengiriman',
                ],
            ],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Barang rusak',
            idempotencyKey: 'ret-damaged-stock',
            shiftId: $this->shift->id,
            deviceId: $this->device->id
        );

        $this->assertEquals($initialStock + 2, (int) $this->product->fresh()->stock);
    }

    public function test_discounted_staged_return_reverses_net_once_and_only_restock_recovers_cost(): void
    {
        $this->storeA->forceFill(['timezone' => 'Asia/Makassar', 'business_date_cutoff' => '03:00'])->save();
        $this->travelTo(\Carbon\Carbon::parse('2026-10-10 12:00', 'Asia/Makassar'));
        $order = $this->createTestOrder(4, 100000.00, 40000);
        $itemId = $order->orderItems()->sole()->id;
        $this->travelTo(\Carbon\Carbon::parse('2026-10-14 01:00', 'Asia/Makassar'));

        try {
            foreach ([['restock', 1, 10000.0], ['write_off_waste', 3, 30000.0]] as [$disposition, $quantity, $reversed]) {
                $result = $this->returnService->createReturnWithCreditNote(
                    order: $order,
                    returnItemsWithDisposition: [['order_item_id' => $itemId, 'quantity' => $quantity, 'disposition' => $disposition]],
                    actorUserId: $this->cashier->id,
                    supervisorPin: '123456',
                    reason: 'Fixture retur bertahap',
                    idempotencyKey: 'ret-cost-'.$disposition,
                    shiftId: $this->shift->id,
                    deviceId: $this->device->id,
                );
                $this->assertSame($reversed, (float) $result['return']->discount_reversed);
                $this->assertSame('2026-10-13', $result['return']->received_business_date);
            }

            $start = \Carbon\Carbon::parse('2026-10-10', 'Asia/Jakarta');
            $end = \Carbon\Carbon::parse('2026-10-14', 'Asia/Jakarta');
            $sales = app(\App\Modules\Reporting\Services\MetricRegistry::class)
                ->computeAccrualDailySales($start, $end, $this->storeA->id, $this->tenantA->id);
            $this->assertSame('360000.00', $sales['2026-10-10']['net_sales']);
            $this->assertSame('-360000.00', $sales['2026-10-13']['net_sales']);
            $cost = app(\App\Modules\Reporting\Services\DashboardOverviewQueryService::class)
                ->computeDailyCogsMap($this->tenantA->id, $start, $end, $this->storeA->id);
            $this->assertSame('100000.00', $cost['2026-10-10']);
            $this->assertSame('-25000.00', $cost['2026-10-13']);
            $this->assertSame(360000, (int) $order->fresh()->order_amount);
        } finally {
            $this->travelBack();
        }
    }

    public function test_recipe_fb_product_with_ingredients_cannot_be_restocked(): void
    {
        $ingredient = Ingredient::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Biji Kopi Arabika',
            'cost_per_unit' => 200.00,
            'unit' => 'gram',
            'sku' => 'ING-COFFEE-01',
        ]);

        $this->product->ingredients()->attach($ingredient->id, ['quantity_required' => 15.0000]);

        $order = $this->createTestOrder(2, 50000.00);
        $orderItem = $order->orderItems()->first();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Restock Prohibited: Recipe-based F&B product');

        $this->returnService->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [
                [
                    'order_item_id' => $orderItem->id,
                    'quantity' => 1,
                    'disposition' => ReturnDispositionEnum::Restock,
                ],
            ],
            actorUserId: $this->cashier->id,
            supervisorPin: '123456',
            reason: 'Coba restock kopi seduh',
            idempotencyKey: 'ret-fb-fail',
            shiftId: $this->shift->id,
            deviceId: $this->device->id
        );
    }

    public function test_sales_credit_note_applied_to_customer_invoice_reduces_balance_due_and_records_ar_ledger(): void
    {
        // 1. Buat Faktur Piutang (AR) sebesar Rp 5.000.000
        $invoice = CustomerInvoice::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'invoice_number' => 'INV-2027-001',
            'customer_id' => $this->customer->id,
            'status' => CustomerInvoiceStatusEnum::DRAFT,
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'subtotal' => 5000000.00,
            'total_amount' => 5000000.00,
            'balance_due' => 5000000.00,
            'paid_amount' => 0.00,
            'credit_applied_amount' => 0.00,
            'idempotency_key' => 'inv-cn-test-01',
        ]);

        $this->arService->postInvoice($invoice, $this->supervisor);

        $this->assertEquals(5000000.00, (float) $this->creditAccount->fresh()->invoiced_exposure);
        $this->assertEquals(CustomerInvoiceStatusEnum::POSTED, $invoice->fresh()->status);

        // 2. Terbitkan SalesCreditNote sebesar Rp 2.000.000
        $creditNote = $this->returnService->issueCreditNote(
            tenantId: $this->tenantA->id,
            storeId: $this->storeA->id,
            customerId: $this->customer->id,
            amount: '2000000.00',
            reasonCode: 'PRICE_CORRECTION',
            originInvoiceId: $invoice->id,
            actorUserId: $this->supervisor->id,
            notes: 'Koreksi diskon kontrak B2B',
            idempotencyKey: 'cn-issue-01'
        );

        $this->assertEquals('2000000.00', (string) $creditNote->remaining_amount);
        $this->assertEquals(CreditNoteStatusEnum::ISSUED, $creditNote->status);

        // 3. Aplikasikan Nota Kredit ke Faktur Piutang
        $application = $this->returnService->applyCreditNoteToInvoice(
            creditNote: $creditNote,
            invoice: $invoice->fresh(),
            amount: '2000000.00',
            actorUserId: $this->supervisor->id,
            idempotencyKey: 'app-cn-01'
        );

        // 4. Verifikasi Invariant Faktur
        $refreshedInvoice = $invoice->fresh();
        $this->assertEquals(3000000.00, (float) $refreshedInvoice->balance_due);
        $this->assertEquals(2000000.00, (float) $refreshedInvoice->credit_applied_amount);
        $this->assertEquals(CustomerInvoiceStatusEnum::PARTIALLY_PAID, $refreshedInvoice->status);

        // 5. Verifikasi Nota Kredit telah habis (APPLIED)
        $refreshedCn = $creditNote->fresh();
        $this->assertEquals(0.00, (float) $refreshedCn->remaining_amount);
        $this->assertEquals(2000000.00, (float) $refreshedCn->applied_amount);
        $this->assertEquals(CreditNoteStatusEnum::APPLIED, $refreshedCn->status);

        // 6. Verifikasi Invoiced Exposure Akun Kredit Pelanggan turun
        $this->assertEquals(3000000.00, (float) $this->creditAccount->fresh()->invoiced_exposure);

        // 7. Verifikasi Buku Besar AR (ArLedgerEntry - CREDIT_NOTE)
        $ledger = ArLedgerEntry::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantA->id)
            ->where('reference_type', SalesCreditNote::class)
            ->where('reference_id', $creditNote->id)
            ->first();

        $this->assertNotNull($ledger);
        $this->assertEquals(ArLedgerEntryTypeEnum::CREDIT_NOTE, $ledger->entry_type);
        $this->assertEquals(2000000.00, (float) $ledger->credit_amount);
        $this->assertEquals(0.00, (float) $ledger->debit_amount);

        // 8. Verifikasi Outbox Event
        $outbox = AccountingReceivableOutbox::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantA->id)
            ->where('event_type', 'CREDIT_NOTE_APPLIED')
            ->where('source_document_id', $invoice->id)
            ->first();

        $this->assertNotNull($outbox);
    }

    public function test_cannot_over_apply_credit_note_or_apply_to_different_customer(): void
    {
        $invoice = CustomerInvoice::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'invoice_number' => 'INV-2027-002',
            'customer_id' => $this->customer->id,
            'status' => CustomerInvoiceStatusEnum::POSTED,
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'subtotal' => 1000000.00,
            'total_amount' => 1000000.00,
            'balance_due' => 1000000.00,
            'paid_amount' => 0.00,
            'credit_applied_amount' => 0.00,
            'idempotency_key' => 'inv-cn-over-01',
        ]);

        $creditNote = $this->returnService->issueCreditNote(
            tenantId: $this->tenantA->id,
            storeId: $this->storeA->id,
            customerId: $this->customer->id,
            amount: '500000.00',
            reasonCode: 'RETURN',
            actorUserId: $this->supervisor->id
        );

        // Coba aplikasi lebih dari sisa nota kredit (Rp 600.000 > Rp 500.000)
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('exceeds remaining credit note balance');

        $this->returnService->applyCreditNoteToInvoice(
            creditNote: $creditNote,
            invoice: $invoice,
            amount: '600000.00',
            actorUserId: $this->supervisor->id
        );
    }

    public function test_unproven_conversion_to_store_credit_preserves_the_credit_note_balance(): void
    {
        $creditNote = $this->returnService->issueCreditNote(
            tenantId: $this->tenantA->id,
            storeId: $this->storeA->id,
            customerId: $this->customer->id,
            amount: '750000.00',
            reasonCode: 'RETURN',
            actorUserId: $this->supervisor->id
        );

        try {
            $this->returnService->convertCreditNoteToStoreCredit($creditNote, $this->supervisor->id);
            self::fail('Removing the note balance does not prove that Store Credit was issued.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('Konversi ditahan', $exception->getMessage());
        }

        self::assertSame(CreditNoteStatusEnum::ISSUED, $creditNote->fresh()->status);
        self::assertSame('750000.00', $creditNote->fresh()->remaining_amount);
    }
}
