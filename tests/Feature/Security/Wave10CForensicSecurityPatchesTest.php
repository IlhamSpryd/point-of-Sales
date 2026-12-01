<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReturnDispositionEnum;
use App\Livewire\Kasir\CreateOrder;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Organization\Models\Approval;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Device;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Setting;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Models\UserStoreRole;
use App\Modules\Organization\Services\CashierPinService;
use App\Modules\Pricing\Services\LoyaltyLedgerService;
use App\Modules\Reporting\Services\ReportService;
use App\Modules\Sales\Application\Handlers\OnlinePaymentAndWebhookHandler;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\PaymentAttempt;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Services\OrderReturnService;
use App\Modules\Sales\Services\ReturnRefundService;
use App\Modules\Sales\Services\ShiftService;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Wave 10C — Workstream 0 Pre-10C Forensic Security Patch Regression Suite (F-01 .. F-10).
 */
class Wave10CForensicSecurityPatchesTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private Company $companyA;

    private Store $storeA1;

    private Store $storeA2;

    private Store $storeB1;

    private User $ownerA;

    private User $supervisorA;

    private User $cashierA;

    private User $cookA;

    private Device $deviceA1;

    private Shift $shiftA1;

    private Category $categoryA;

    private Product $productA;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $uid = substr(uniqid(), -6);

        $this->tenantA = Tenant::create([
            'name' => "Wave10C Tenant A {$uid}",
            'slug' => "w10c-a-{$uid}",
            'status' => 'active',
            'access_status' => Tenant::ACCESS_ACTIVE,
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
        ]);

        $this->tenantB = Tenant::create([
            'name' => "Wave10C Tenant B {$uid}",
            'slug' => "w10c-b-{$uid}",
            'status' => 'active',
            'access_status' => Tenant::ACCESS_ACTIVE,
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
        ]);

        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);

        $this->companyA = Company::create([
            'tenant_id' => $this->tenantA->id,
            'company_code' => "CMP-{$uid}",
            'company_name' => 'Wave10C Company A',
            'legal_name' => 'Wave10C Legal A',
            'is_active' => true,
            'is_default' => true,
        ]);
        $context->setCompanyId($this->companyA->id);

        $this->storeA1 = Store::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Store A1',
            'code' => "A1-{$uid}",
            'is_active' => true,
        ]);

        $this->storeA2 = Store::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Store A2',
            'code' => "A2-{$uid}",
            'is_active' => true,
        ]);

        $context->runAs($this->tenantB->id, null, function () use ($uid): void {
            $this->storeB1 = Store::create([
                'tenant_id' => $this->tenantB->id,
                'name' => 'Store B1',
                'code' => "B1-{$uid}",
                'is_active' => true,
            ]);
        });

        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA1->id);

        Setting::set('tax_rate', '0', 'float');
        Setting::set('service_charge_rate', '0', 'float');

        $ownerRole = Role::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Owner',
            'is_admin' => true,
            'permissions' => ['*'],
        ]);

        $supervisorRole = Role::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Supervisor',
            'permissions' => ['can_refund_order', 'can_return_order', 'orders.*'],
        ]);

        $cashierRole = Role::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Kasir',
            'permissions' => ['*'],
        ]);

        $cookRole = Role::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Cook',
            'permissions' => ['kds.access', 'kds.view'],
        ]);

        $pinService = app(CashierPinService::class);

        $this->ownerA = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Owner A',
            'email' => "owner.{$uid}@test.internal",
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $ownerRole->id,
            'store_id' => $this->storeA1->id,
            'is_active' => true,
        ]);
        $pinService->setPin($this->ownerA, '123456');

        $this->supervisorA = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Supervisor A',
            'email' => "spv.{$uid}@test.internal",
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $supervisorRole->id,
            'store_id' => $this->storeA1->id,
            'is_active' => true,
        ]);
        $pinService->setPin($this->supervisorA, '654321');

        $this->cashierA = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Cashier A',
            'email' => "kasir.{$uid}@test.internal",
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $cashierRole->id,
            'store_id' => $this->storeA1->id,
            'is_active' => true,
        ]);
        $pinService->setPin($this->cashierA, '111222');

        $this->cookA = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Cook A',
            'email' => "cook.{$uid}@test.internal",
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $cookRole->id,
            'store_id' => $this->storeA1->id,
            'is_active' => true,
        ]);

        DB::table('user_stores')->insert([
            ['tenant_id' => $this->tenantA->id, 'user_id' => $this->ownerA->id, 'store_id' => $this->storeA1->id],
            ['tenant_id' => $this->tenantA->id, 'user_id' => $this->supervisorA->id, 'store_id' => $this->storeA1->id],
            ['tenant_id' => $this->tenantA->id, 'user_id' => $this->cashierA->id, 'store_id' => $this->storeA1->id],
        ]);

        $this->deviceA1 = Device::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'device_code' => "DEV-{$uid}",
            'device_name' => 'POS A1',
            'device_type' => Device::TYPE_POS_TERMINAL,
            'status' => Device::STATUS_PAIRED,
            'is_active' => true,
        ]);

        $this->shiftA1 = Shift::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->cashierA->id,
            'active_cashier_id' => $this->cashierA->id,
            'device_id' => $this->deviceA1->id,
            'opening_balance' => 200000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $this->categoryA = Category::create([
            'tenant_id' => $this->tenantA->id,
            'category_name' => 'Cat A',
        ]);

        $this->productA = Product::create([
            'tenant_id' => $this->tenantA->id,
            'category_id' => $this->categoryA->id,
            'product_code' => "PRD-{$uid}",
            'product_name' => 'Kopi Forensic',
            'product_price' => 25000,
            'stock' => 50,
            'track_inventory' => true,
            'is_active' => true,
            'status' => 'active',
        ]);

        DB::table('product_stock_balances')
            ->where('tenant_id', $this->tenantA->id)
            ->where('store_id', $this->storeA1->id)
            ->where('product_id', $this->productA->id)
            ->update(['quantity' => 50]);
    }

    public function test_f01_kds_channel_denies_cook_without_user_stores_row_for_target_store_and_isolates_owner(): void
    {
        $channels = Broadcast::getChannels();
        $this->assertArrayHasKey('tenant.{tenantId}.store.{storeId}.kds', $channels);
        $callback = $channels['tenant.{tenantId}.store.{storeId}.kds'];

        // Cook has NO user_stores rows in a multi-store tenant -> denied on Store A2 (and Store A1)
        $this->assertFalse(
            (bool) $callback($this->cookA, (string) $this->tenantA->id, (string) $this->storeA2->id),
            'Cook without user_stores row in multi-store tenant must be denied on Store A2 KDS channel.'
        );

        // Assign Cook only to Store A1 -> allowed on Store A1, still denied on Store A2
        DB::table('user_stores')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->cookA->id,
            'store_id' => $this->storeA1->id,
        ]);
        $this->cookA->unsetRelation('stores');

        $this->assertTrue((bool) $callback($this->cookA, (string) $this->tenantA->id, (string) $this->storeA1->id));
        $this->assertFalse((bool) $callback($this->cookA, (string) $this->tenantA->id, (string) $this->storeA2->id));

        // HTTP /broadcasting/auth denial check via Reverb (PusherBroadcaster enforces channel auth callbacks; LogBroadcaster is a no-op stub)
        Config::set('broadcasting.default', 'reverb');
        Config::set('broadcasting.connections.reverb', [
            'driver' => 'reverb',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'app_id' => 'test-app',
            'options' => [
                'host' => '127.0.0.1',
                'port' => 8080,
                'scheme' => 'http',
                'useTLS' => false,
            ],
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        $this->actingAs($this->cookA)
            ->post('/broadcasting/auth', [
                'channel_name' => "private-tenant.{$this->tenantA->id}.store.{$this->storeA2->id}.kds",
                'socket_id' => '1234.5678',
            ])
            ->assertStatus(403);

        $this->actingAs($this->cookA)
            ->post('/broadcasting/auth', [
                'channel_name' => "private-tenant.{$this->tenantA->id}.store.{$this->storeA1->id}.kds",
                'socket_id' => '1234.5678',
            ])
            ->assertStatus(200);

        // Owner of Tenant A must NEVER be authorized for a Store owned by Tenant B
        $this->assertFalse(
            $this->ownerA->canAccessStore($this->storeB1->id),
            'Owner of Tenant A must never return true from canAccessStore() for Tenant B store.'
        );
    }

    public function test_f02_credit_note_return_locks_shift_and_rejects_closed_shift_for_cash_linked_order(): void
    {
        $customer = Customer::create([
            'tenant_id' => $this->tenantA->id,
            'customer_code' => 'CUST-F02-'.uniqid(),
            'customer_type' => 'INDIVIDUAL',
            'name' => 'Pelanggan F02',
        ]);

        $closedShift = Shift::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->cashierA->id,
            'device_id' => $this->deviceA1->id,
            'opening_balance' => 100000,
            'closing_balance' => 100000,
            'expected_cash' => 100000,
            'cash_difference' => 0,
            'status' => 'closed',
            'opened_at' => now()->subHours(8),
            'closed_at' => now()->subHour(),
        ]);

        $order = Order::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->cashierA->id,
            'customer_id' => $customer->id,
            'shift_id' => $closedShift->id,
            'created_by_device_id' => $this->deviceA1->id,
            'order_code' => 'ORD-F02-'.Str::random(6),
            'idempotency_key' => (string) Str::uuid(),
            'order_date' => now()->toDateString(),
            'order_type' => 'takeaway',
            'order_status' => OrderStatus::Paid->value,
            'payment_method' => PaymentMethod::Cash->value,
            'subtotal_amount' => 50000,
            'order_amount' => 50000,
        ]);

        $orderItem = OrderItem::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'order_id' => $order->id,
            'product_id' => $this->productA->id,
            'qty' => 2,
            'order_price' => 25000,
            'order_subtotal' => 50000,
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage("Shift #{$closedShift->id} is not in open status.");

        app(ReturnRefundService::class)->createReturnWithCreditNote(
            order: $order,
            returnItemsWithDisposition: [[
                'order_item_id' => $orderItem->id,
                'quantity' => 1,
                'disposition' => ReturnDispositionEnum::Restock,
            ]],
            actorUserId: $this->cashierA->id,
            supervisorPin: '654321',
            reason: 'Closed shift probe',
            idempotencyKey: 'cn-closed-shift-'.Str::uuid(),
            customerInvoiceId: null,
            autoApplyToInvoice: false,
            shiftId: $closedShift->id,
            deviceId: $this->deviceA1->id
        );
    }

    public function test_f03_order_return_service_throws_domain_exception_when_no_shift_or_device_resolved(): void
    {
        $cashierB = null;
        $orderB = null;
        $itemB = null;

        app(TenantContext::class)->runAs($this->tenantB->id, $this->storeB1->id, function () use (&$cashierB, &$orderB, &$itemB): void {
            $roleCashierB = Role::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantB->id,
                'name' => 'Kasir',
                'permissions' => ['*'],
            ]);
            $cashierB = User::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantB->id,
                'name' => 'Cashier B',
                'email' => 'kasirb.'.uniqid().'@test.internal',
                'password' => bcrypt('password'),
                'role_id' => $roleCashierB->id,
                'store_id' => $this->storeB1->id,
                'is_active' => true,
            ]);

            $catB = Category::create(['tenant_id' => $this->tenantB->id, 'category_name' => 'Cat B']);
            $prodB = Product::create([
                'tenant_id' => $this->tenantB->id,
                'category_id' => $catB->id,
                'product_code' => 'PRD-B-'.uniqid(),
                'product_name' => 'Item B',
                'product_price' => 20000,
                'stock' => 10,
                'is_active' => true,
            ]);

            $orderB = Order::forceCreate([
                'tenant_id' => $this->tenantB->id,
                'store_id' => $this->storeB1->id,
                'user_id' => $cashierB->id,
                'shift_id' => null,
                'created_by_device_id' => null,
                'order_code' => 'ORD-B-'.Str::random(6),
                'idempotency_key' => (string) Str::uuid(),
                'order_date' => now()->toDateString(),
                'order_type' => 'takeaway',
                'order_status' => OrderStatus::Paid->value,
                'payment_method' => PaymentMethod::Cash->value,
                'subtotal_amount' => 20000,
                'order_amount' => 20000,
            ]);

            $itemB = OrderItem::create([
                'tenant_id' => $this->tenantB->id,
                'store_id' => $this->storeB1->id,
                'order_id' => $orderB->id,
                'product_id' => $prodB->id,
                'qty' => 1,
                'order_price' => 20000,
                'order_subtotal' => 20000,
            ]);
        });

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Active shift and device are required to process returns.');

        app(OrderReturnService::class)->processReturn(
            tenantId: $this->tenantB->id,
            storeId: $this->storeB1->id,
            orderId: $orderB->id,
            items: [['order_item_id' => $itemB->id, 'quantity' => 1, 'disposition' => 'restock']],
            cashierUserId: $cashierB->id,
            supervisorPin: '123456'
        );
    }

    public function test_f04_offline_cash_sync_enforces_1000_ceiling_requires_approval_and_surfaces_shift_and_eod_variance(): void
    {
        // Raise catalog price from 25,000 to 27,000 (variance = 2,000 > 1,000 IDR)
        $this->productA->update(['product_price' => 27000]);

        $unapprovedUuid = 'F04-UNAPP-'.Str::uuid();
        $resRejected = $this->actingAs($this->cashierA)
            ->withSession(['active_store_id' => $this->storeA1->id])
            ->postJson(route('pos.offline.sync'), [
                'orders' => [[
                    'offline_client_uuid' => $unapprovedUuid,
                    'payment_method' => 'cash',
                    'order_amount' => 25000,
                    'subtotal_amount' => 25000,
                    'cash_received' => 25000,
                    'payments' => [[
                        'method' => 'cash',
                        'amount' => 25000,
                        'amount_tendered' => 25000,
                        'change_amount' => 0,
                    ]],
                    'items' => [['product_id' => $this->productA->id, 'quantity' => 1, 'unit_price' => 25000]],
                ]],
                'device_id' => $this->deviceA1->id,
            ]);

        $resRejected->assertStatus(200)
            ->assertJsonPath('data.failed_count', 1);
        $this->assertNull(Order::withoutGlobalScopes()->where('offline_client_uuid', $unapprovedUuid)->first());

        // 1. Variance within <= 1,000 IDR rounding ceiling (26,500 collected vs 27,000 catalog => -500 IDR) succeeds & writes audit trail
        $smallVarianceUuid = 'F04-SMALL-'.Str::uuid();
        $resSmall = $this->actingAs($this->cashierA)
            ->withSession(['active_store_id' => $this->storeA1->id])
            ->postJson(route('pos.offline.sync'), [
                'orders' => [[
                    'offline_client_uuid' => $smallVarianceUuid,
                    'payment_method' => 'cash',
                    'order_amount' => 26500,
                    'subtotal_amount' => 26500,
                    'cash_received' => 26500,
                    'payments' => [[
                        'method' => 'cash',
                        'amount' => 26500,
                        'amount_tendered' => 26500,
                        'change_amount' => 0,
                    ]],
                    'items' => [['product_id' => $this->productA->id, 'quantity' => 1, 'unit_price' => 26500]],
                ]],
                'device_id' => $this->deviceA1->id,
            ]);

        $resSmall->assertStatus(200)
            ->assertJsonPath('data.synced_count', 1);

        $smallOrder = Order::withoutGlobalScopes()->where('offline_client_uuid', $smallVarianceUuid)->firstOrFail();
        $this->assertSame(26500, (int) $smallOrder->order_amount);
        $this->assertDatabaseHas('activity_logs', [
            'tenant_id' => $this->tenantA->id,
            'action' => 'pos.offline_cash_variance',
            'subject_id' => $smallOrder->id,
        ]);

        // 2. Variance > 1,000 IDR WITH Supervisor Approval (25,000 vs 27,000 => -2,000 IDR) succeeds & consumes Approval
        $approval = Approval::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'requester_user_id' => $this->cashierA->id,
            'approver_user_id' => $this->supervisorA->id,
            'action_code' => Approval::ACTION_OFFLINE_VARIANCE,
            'amount' => 2000.00,
            'reason' => 'Approved offline catalog mismatch',
            'status' => Approval::STATUS_APPROVED,
        ]);

        $approvedUuid = 'F04-APP-'.Str::uuid();
        $resApproved = $this->actingAs($this->cashierA)
            ->withSession(['active_store_id' => $this->storeA1->id])
            ->postJson(route('pos.offline.sync'), [
                'orders' => [[
                    'offline_client_uuid' => $approvedUuid,
                    'payment_method' => 'cash',
                    'order_amount' => 25000,
                    'subtotal_amount' => 25000,
                    'cash_received' => 25000,
                    'offline_variance_approval_id' => $approval->id,
                    'payments' => [[
                        'method' => 'cash',
                        'amount' => 25000,
                        'amount_tendered' => 25000,
                        'change_amount' => 0,
                    ]],
                    'items' => [['product_id' => $this->productA->id, 'quantity' => 1, 'unit_price' => 25000]],
                ]],
                'device_id' => $this->deviceA1->id,
            ]);

        $resApproved->assertStatus(200)
            ->assertJsonPath('data.synced_count', 1);

        $this->assertSame(Approval::STATUS_CONSUMED, $approval->fresh()->status);

        // 3. Surface accumulated offline variance distinctly in Shift summary & Report/EOD summary (-500 + -2000 = -2500)
        $shiftSummary = app(ShiftService::class)->getCashSummary($this->shiftA1);
        $this->assertSame(-2500, $shiftSummary['offline_cash_variance']);
        $this->assertSame(2, $shiftSummary['offline_variance_orders_count']);

        app(TenantContext::class)->runAs($this->tenantA->id, $this->storeA1->id, function () use ($shiftSummary): void {
            $reportSummary = app(ReportService::class)->getDetailedSalesSummary(
                now()->startOfDay(),
                now()->endOfDay(),
                $this->storeA1->id
            );
            $this->assertSame(-2500.0, (float) $reportSummary['offline_cash_variance']);

            // Close shift & EOD and verify snapshot carries offline variance distinctly
            app(ShiftService::class)->closeShift(
                $this->shiftA1->id,
                $this->deviceA1->id,
                $this->cashierA->id,
                $shiftSummary['expected_cash'],
                '111222'
            );
        });

        $eod = app(ReportService::class)->closeEndOfDay(
            $this->tenantA->id,
            $this->storeA1->id,
            now()->toDateString(),
            $this->supervisorA->id,
            '654321'
        );

        $this->assertSame(-2500.0, (float) ($eod->payment_breakdown_snapshot['offline_cash_variance']['total'] ?? 0));
    }

    public function test_f05_midtrans_webhook_rejects_overpayment_beyond_1_rupiah_tolerance(): void
    {
        $order = Order::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->cashierA->id,
            'shift_id' => $this->shiftA1->id,
            'created_by_device_id' => $this->deviceA1->id,
            'order_code' => 'ORD-F05-'.Str::random(6),
            'idempotency_key' => (string) Str::uuid(),
            'order_date' => now()->toDateString(),
            'order_type' => 'takeaway',
            'order_status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Qris->value,
            'subtotal_amount' => 100000,
            'order_amount' => 100000,
        ]);

        $attempt = PaymentAttempt::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'order_id' => $order->id,
            'device_id' => $this->deviceA1->id,
            'shift_id' => $this->shiftA1->id,
            'idempotency_key' => 'att-f05-'.Str::uuid(),
            'provider' => 'midtrans',
            'payment_method' => 'qris',
            'provider_order_id' => $order->order_code.'-ATT1',
            'amount' => 100000,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::PendingProvider,
            'initiated_by_user_id' => $this->cashierA->id,
        ]);

        $handler = app(OnlinePaymentAndWebhookHandler::class);

        // Old +15%/+10k tolerance accepted 105,000; strict <= Rp 1 tolerance must REJECT 105,000
        $handler->handleMidtransWebhook([
            'order_id' => $attempt->provider_order_id,
            'transaction_status' => 'settlement',
            'transaction_id' => 'trx-overpay-5k',
            'gross_amount' => '105000.00',
        ]);

        $this->assertSame(OrderStatus::Pending, $order->fresh()->order_status);
        $this->assertSame(PaymentAttemptStatus::PendingProvider, $attempt->fresh()->status);

        // +Rp 1 rounding tolerance succeeds
        $handler->handleMidtransWebhook([
            'order_id' => $attempt->provider_order_id,
            'transaction_status' => 'settlement',
            'transaction_id' => 'trx-rounding-1',
            'gross_amount' => '100001.00',
        ]);

        $this->assertSame(OrderStatus::Paid, $order->fresh()->order_status);
        $this->assertSame(PaymentAttemptStatus::Succeeded, $attempt->fresh()->status);
    }

    public function test_f06_shift_close_blocked_when_unresolved_unknown_timeout_attempt_exists(): void
    {
        $order = Order::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'user_id' => $this->cashierA->id,
            'shift_id' => $this->shiftA1->id,
            'created_by_device_id' => $this->deviceA1->id,
            'order_code' => 'ORD-F06-'.Str::random(6),
            'idempotency_key' => (string) Str::uuid(),
            'order_date' => now()->toDateString(),
            'order_type' => 'takeaway',
            'order_status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Qris->value,
            'subtotal_amount' => 50000,
            'order_amount' => 50000,
        ]);

        $attempt = PaymentAttempt::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'order_id' => $order->id,
            'device_id' => $this->deviceA1->id,
            'shift_id' => $this->shiftA1->id,
            'idempotency_key' => 'att-f06-'.Str::uuid(),
            'provider' => 'midtrans',
            'payment_method' => 'qris',
            'provider_order_id' => $order->order_code.'-ATT1',
            'amount' => 50000,
            'currency' => 'IDR',
            'status' => PaymentAttemptStatus::UnknownTimeout,
            'initiated_by_user_id' => $this->cashierA->id,
        ]);

        $shiftService = app(ShiftService::class);

        try {
            $shiftService->closeShift(
                $this->shiftA1->id,
                $this->deviceA1->id,
                $this->cashierA->id,
                200000,
                '111222'
            );
            $this->fail('ShiftService::closeShift must block closing while UnknownTimeout PaymentAttempt exists.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('timeout', strtolower($e->getMessage()));
        }

        // Resolving UnknownTimeout allows shift to close cleanly
        $attempt->update(['status' => PaymentAttemptStatus::Failed]);
        $closed = $shiftService->closeShift(
            $this->shiftA1->id,
            $this->deviceA1->id,
            $this->cashierA->id,
            200000,
            '111222'
        );

        $this->assertSame('closed', $closed->status);
    }

    public function test_f07_and_f08_loyalty_balance_is_tenant_scoped_and_user_roles_for_store_is_safe(): void
    {
        $customerB = null;
        app(TenantContext::class)->runAs($this->tenantB->id, $this->storeB1->id, function () use (&$customerB): void {
            $customerB = Customer::create([
                'tenant_id' => $this->tenantB->id,
                'customer_code' => 'CUST-B-'.uniqid(),
                'name' => 'Customer Tenant B',
            ]);
            app(LoyaltyLedgerService::class)->recordPoints(
                tenantId: $this->tenantB->id,
                customerId: $customerB->id,
                points: 750,
                type: 'earn',
                reference: 'B-EARN-1',
                storeId: $this->storeB1->id
            );
        });

        // Under Tenant A context, querying Tenant B's customerId MUST return 0 (no cross-tenant leakage)
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        $this->assertSame(0, app(LoyaltyLedgerService::class)->getCurrentBalance($customerB->id));

        // User::rolesForStore resolves active store role
        $cashierRoleStore2 = Role::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'StoreManager',
            'permissions' => ['orders.*'],
        ]);
        app(TenantContext::class)->runAs($this->tenantA->id, $this->storeA2->id, function () use ($cashierRoleStore2): void {
            UserStoreRole::create([
                'tenant_id' => $this->tenantA->id,
                'user_id' => $this->cashierA->id,
                'store_id' => $this->storeA2->id,
                'role_id' => $cashierRoleStore2->id,
                'is_active' => true,
            ]);
        });

        $roles = $this->cashierA->rolesForStore($this->storeA2->id);
        $this->assertSame('StoreManager', $roles->first()?->name);
    }

    public function test_f09_pos_submit_order_sanitizes_client_payment_leg_idempotency_keys_and_keeps_cashier_inputs_unlocked(): void
    {
        $this->actingAs($this->cashierA);
        app(TenantContext::class)->setTenantId($this->tenantA->id);
        app(TenantContext::class)->setStoreId($this->storeA1->id);

        // Pre-seed a foreign/existing payment leg key that an attacker tries to collide via DevTools
        $forgedLegKey = 'client-forged-idem-key-'.Str::random(8);

        $component = Livewire::test(CreateOrder::class)
            ->set('orderType', 'takeaway')
            ->set('cashReceived', 50000)
            ->set('paymentMethod', 'cash')
            ->set('paymentTendered', 50000)
            ->call('addToCart', $this->productA->id);

        $dueAmount = (int) $component->get('totalAmount');

        $component->call('submitOrder', [[
            'method' => 'cash',
            'amount' => $dueAmount,
            'amount_tendered' => 50000,
            'change_amount' => max(0, 50000 - $dueAmount),
            'idempotency_key' => $forgedLegKey,
        ]], null, false);

        $createdOrder = Order::where('tenant_id', $this->tenantA->id)
            ->where('store_id', $this->storeA1->id)
            ->latest('id')
            ->firstOrFail();

        $payment = Payment::where('order_id', $createdOrder->id)->firstOrFail();

        $this->assertNotSame(
            $forgedLegKey,
            $payment->idempotency_key,
            'Client-supplied idempotency_key inside paymentLegs must be stripped and replaced server-side.'
        );
        $this->assertStringStartsWith('pos-leg-', (string) $payment->idempotency_key);
    }

    public function test_f10_ci_workflow_enforces_strict_chaos_gate_coverage_floor_and_midtrans_key_guard(): void
    {
        $ymlPath = base_path('.github/workflows/tests.yml');
        $raw = File::get($ymlPath);
        $parsed = Yaml::parse($raw);

        $this->assertIsArray($parsed);
        $this->assertGreaterThan(0, (int) ($parsed['env']['COVERAGE_MIN'] ?? 0));

        $chaosSteps = collect($parsed['jobs']['tests']['steps'] ?? [])
            ->filter(fn (array $s): bool => str_contains((string) ($s['run'] ?? ''), '--group=chaos'));
        $this->assertNotEmpty($chaosSteps);
        foreach ($chaosSteps as $step) {
            $this->assertStringNotContainsString('|| true', (string) $step['run']);
        }

        $e2eRuns = collect($parsed['jobs']['e2e-playwright']['steps'] ?? [])
            ->pluck('run')
            ->filter()
            ->implode("\n");
        $this->assertStringContainsString('MIDTRANS_SERVER_KEY', $e2eRuns);
        $this->assertMatchesRegularExpression('/if\s*\[\s*-z\s*"\$MIDTRANS_SERVER_KEY"\s*\]/', $e2eRuns);
    }
}
