<?php

declare(strict_types=1);

namespace Tests\Feature\Domain2;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Modules\Catalog\Models\Category;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\Payment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Domain 2: Database Verification Command & SQL Integrity Check Tests.
 *
 * Menguji bahwa `pos:verify-database` berhasil mengeksekusi kesepuluh skrip
 * SQL detektor anomali dan secara akurat mendeteksi anomali pada:
 * - 03_order_totals.sql
 * - 04_payment_totals.sql
 * - 05_inventory_balances.sql
 */
class VerifyDatabaseCommandTest extends TestCase
{
    use RefreshDatabase;

    protected bool $optOutFromDefaultTenant = true;

    private int $tenantId;

    private int $storeId;

    private int $userId;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $context = app(TenantContext::class);
        $context->clear();

        $tenant = Tenant::create(['name' => 'Verify DB Tenant '.Str::random(6), 'readiness_status' => 'active']);
        $this->tenantId = (int) $tenant->id;

        $store = Store::withoutTenantScope()->create([
            'tenant_id' => $this->tenantId,
            'name' => 'Verify DB Store '.Str::random(6),
        ]);
        $this->storeId = (int) $store->id;

        $context->setTenantId($this->tenantId);
        $context->setStoreId($this->storeId);

        $user = User::create([
            'tenant_id' => $this->tenantId,
            'name' => 'Verify User '.Str::random(6),
            'email' => 'verify-'.uniqid().'@verify.test',
            'password_hash' => bcrypt('password123'),
        ]);
        $user->stores()->attach($this->storeId, ['tenant_id' => $this->tenantId]);
        $this->userId = (int) $user->id;
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    /**
     * Test 1: Verifikasi database bersih menghasilkan PASS pada semua skrip.
     */
    public function test_verify_database_passes_on_clean_state(): void
    {
        $exitCode = Artisan::call('pos:verify-database');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, "Output:\n".$output);
        $this->assertStringNotContainsString('FAILED', $output);
        $this->assertStringContainsString('Verification Suite completed SUCCESSFULLY', $output);
    }

    public function test_verify_database_accepts_recorded_order_rounding_and_rejects_an_unexplained_difference(): void
    {
        $orderId = $this->createPendingOrder(['order_amount' => 49950, 'rounding_adjustment' => -50]);

        $this->assertSame(0, Artisan::call('pos:verify-database'), Artisan::output());

        DB::table('orders')->where('tenant_id', $this->tenantId)->where('id', $orderId)->update(['order_amount' => 50000]);

        $this->assertSame(1, Artisan::call('pos:verify-database'));
        $output = Artisan::output();
        $this->assertStringContainsString('FAILED: Found', $output);
        $this->assertStringContainsString('03_order_totals.sql', $output);
    }

    public function test_order_guards_preserve_company_and_handover_evidence_while_allowing_normal_updates(): void
    {
        $company = Company::create([
            'tenant_id' => $this->tenantId,
            'company_code' => 'VERIFY-LEGAL',
            'company_name' => 'Verify Legal Entity',
        ]);
        $orderId = $this->createPendingOrder([
            'company_id' => $company->id,
            'recognition_requires_handover' => true,
        ]);
        $order = DB::table('orders')->where('id', $orderId);

        $this->assertTriggerRejects(fn () => $order->update(['company_id' => null]), 'legal company snapshot is immutable');
        $this->assertTriggerRejects(fn () => $order->update(['recognition_requires_handover' => false]), 'recorded handover evidence is immutable');

        $handover = [
            'control_transferred_at' => '2026-10-14 17:00:00',
            'business_date' => '2026-10-14',
            'business_timezone' => 'Asia/Makassar',
            'business_cutoff' => '03:00',
        ];
        $this->assertSame(1, $order->update($handover));
        foreach (['control_transferred_at' => null, 'business_date' => '2026-10-15', 'business_timezone' => 'Asia/Jakarta', 'business_cutoff' => '04:00'] as $column => $value) {
            $this->assertTriggerRejects(fn () => $order->update([$column => $value]), 'recorded handover evidence is immutable');
        }

        $this->assertSame(1, $order->update(['order_status' => 'paid']));
        $this->assertSame(1, $order->increment('print_count'));
        $this->assertTriggerRejects(fn () => $order->update(['order_amount' => 99999]), 'saat status paid');
        $this->assertDatabaseHas('orders', $handover + [
            'id' => $orderId,
            'company_id' => $company->id,
            'recognition_requires_handover' => true,
            'order_status' => 'paid',
            'print_count' => 1,
            'order_amount' => 50000,
        ]);
    }

    public function test_order_item_guards_preserve_cost_evidence_while_allowing_cart_and_preparation_updates(): void
    {
        $orderId = $this->createPendingOrder();
        $category = Category::create(['category_name' => 'Verify HPP']);
        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $this->tenantId,
            'category_id' => $category->id,
            'product_name' => 'Verify confirmed zero cost',
        ]);
        $itemId = DB::table('order_items')->insertGetId([
            'tenant_id' => $this->tenantId,
            'store_id' => $this->storeId,
            'order_id' => $orderId,
            'product_id' => $productId,
            'qty' => 1,
            'order_price' => 25000,
            'order_subtotal' => 25000,
            'hpp_snapshot' => '0.00',
            'hpp_snapshot_confirmed' => true,
        ]);
        $item = DB::table('order_items')->where('id', $itemId);

        $this->assertSame(1, $item->update(['qty' => 2, 'order_subtotal' => 50000]));
        $this->assertTriggerRejects(fn () => $item->update(['hpp_snapshot' => '10000.00']), 'historical cost snapshot is immutable');

        DB::table('orders')->where('id', $orderId)->update(['order_status' => 'paid']);
        $this->assertSame(1, $item->update(['preparation_status' => 'ready']));
        $this->assertTriggerRejects(fn () => $item->update(['hpp_snapshot_confirmed' => false]), 'historical cost snapshot is immutable');
        $this->assertTriggerRejects(fn () => $item->update(['qty' => 3]), 'pesanan non-pending bersifat imutabel');
        $this->assertDatabaseHas('order_items', [
            'id' => $itemId,
            'qty' => 2,
            'preparation_status' => 'ready',
            'hpp_snapshot' => '0.00',
            'hpp_snapshot_confirmed' => true,
        ]);
    }

    public static function finalizedDiscountOrders(): array
    {
        return [
            'paid' => [OrderStatus::Paid],
            'completed' => [OrderStatus::Completed],
            'cancelled' => [OrderStatus::Cancelled],
            'expired' => [OrderStatus::Expired],
            'failed' => [OrderStatus::Failed],
            'void' => [OrderStatus::Void],
            'pending with handover' => [OrderStatus::Pending, ['control_transferred_at' => '2026-10-14 17:00:00']],
            'pending with recognized date' => [OrderStatus::Pending, ['business_date' => '2026-10-14']],
            'pending with payment awaiting capture' => [OrderStatus::Pending, [], 'pending'],
            'pending with partial capture' => [OrderStatus::Pending, [], 'captured'],
        ];
    }

    #[DataProvider('finalizedDiscountOrders')]
    public function test_finalized_order_items_keep_their_exact_discount_allocation(OrderStatus $status, array $evidence = [], ?string $paymentStatus = null): void
    {
        $orderId = $this->createPendingOrder($evidence + [
            'order_status' => $status->value, 'discount_amount' => 20, 'order_amount' => 49980,
        ]);
        $itemId = $this->createDiscountedItems($orderId)[0];
        if ($paymentStatus !== null) {
            $this->recordPayment($orderId, $paymentStatus);
        }

        $item = DB::table('order_items')->where('id', $itemId);
        $item->update(['allocated_order_discount_amount' => '12.250', 'preparation_status' => 'ready']);
        $this->assertTriggerRejects(fn () => $item->update(['allocated_order_discount_amount' => '12.24']), 'order discount allocation is immutable');
        $this->assertTriggerRejects(fn () => $item->update(['allocated_order_discount_amount' => '0.00']), 'order discount allocation is immutable');
        $this->assertDatabaseHas('order_items', ['id' => $itemId, 'allocated_order_discount_amount' => '12.25', 'preparation_status' => 'ready']);
    }

    public function test_editable_pending_items_allow_exact_allocation_changes_and_zero(): void
    {
        $orderId = $this->createPendingOrder(['discount_amount' => 20, 'order_amount' => 49980]);
        [$firstId, $secondId] = $this->createDiscountedItems($orderId);
        $this->recordPayment($orderId, 'failed');

        DB::table('order_items')->where('id', $firstId)->update([
            'allocated_order_discount_amount' => '0.00', 'net_line_total' => '20000.00',
        ]);
        DB::table('order_items')->where('id', $secondId)->update([
            'allocated_order_discount_amount' => '20.00', 'net_line_total' => '29980.00',
        ]);

        $this->assertDatabaseHas('order_items', ['id' => $firstId, 'allocated_order_discount_amount' => '0.00', 'net_line_total' => '20000.00']);
        $this->assertDatabaseHas('order_items', ['id' => $secondId, 'allocated_order_discount_amount' => '20.00', 'net_line_total' => '29980.00']);
        $column = DB::selectOne("SELECT IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'allocated_order_discount_amount'");
        $this->assertSame('NO', $column->IS_NULLABLE);
        $this->assertSame('0.00', (string) $column->COLUMN_DEFAULT);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Column 'allocated_order_discount_amount' cannot be null");
        DB::table('order_items')->where('id', $firstId)->update(['allocated_order_discount_amount' => null]);
    }

    /**
     * Test 2: Verifikasi deteksi ketidaksesuaian saldo stok (05_inventory_balances.sql).
     */
    public function test_verify_database_detects_inventory_balance_discrepancy(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenantId,
            'category_name' => 'Cat '.Str::random(6),
        ]);

        // Masukkan produk dengan stok 50 dan product_stock_balances 100 tanpa movements untuk memicu drift
        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $this->tenantId,
            'category_id' => $category->id,
            'product_name' => 'Drift Stock Prod',
            'product_price' => 10000,
            'stock' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_stock_balances')->insert([
            'tenant_id' => $this->tenantId,
            'store_id' => $this->storeId,
            'product_id' => $productId,
            'quantity' => 100.0000,
            'baseline_quantity' => 0.0000,
            'baseline_movement_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('pos:verify-database');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('05_inventory_balances.sql', $output);
        $this->assertStringContainsString('FAILED: Found', $output);
    }

    /**
     * Test 3: Verifikasi deteksi ketidaksesuaian total order (03_order_totals.sql).
     */
    public function test_verify_database_detects_order_totals_discrepancy(): void
    {
        // Masukkan order dengan total tagihan yang tidak cocok dengan subtotal - diskon + pajak
        DB::table('orders')->insert([
            'tenant_id' => $this->tenantId,
            'store_id' => $this->storeId,
            'user_id' => $this->userId,
            'order_code' => 'ORD-DISC-'.uniqid(),
            'idempotency_key' => (string) Str::uuid(),
            'order_date' => now()->toDateString(),
            'order_type' => 'takeaway',
            'order_status' => 'pending',
            'payment_method' => 'cash',
            'subtotal_amount' => 50000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'service_charge_amount' => 0,
            'order_amount' => 99999, // Rusak: harusnya 50000
            'order_change' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('pos:verify-database');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('03_order_totals.sql', $output);
        $this->assertStringContainsString('FAILED: Found', $output);
    }

    /**
     * Test 4: Verifikasi deteksi ketidaksesuaian total payment pada order lunas (04_payment_totals.sql).
     */
    public function test_verify_database_detects_payment_totals_discrepancy(): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'tenant_id' => $this->tenantId,
            'store_id' => $this->storeId,
            'user_id' => $this->userId,
            'order_code' => 'ORD-PAY-'.uniqid(),
            'idempotency_key' => (string) Str::uuid(),
            'order_date' => now()->toDateString(),
            'order_type' => 'takeaway',
            'order_status' => 'paid', // Status paid
            'payment_method' => 'cash',
            'subtotal_amount' => 50000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'service_charge_amount' => 0,
            'order_amount' => 50000,
            'order_change' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Masukkan payment dengan nominal kurang dari tagihan (20000 < 50000)
        DB::table('payments')->insert([
            'tenant_id' => $this->tenantId,
            'store_id' => $this->storeId,
            'order_id' => $orderId,
            'payment_method' => 'cash',
            'amount' => 20000, // Discrepancy: paid order but payment < order_amount
            'status' => 'captured',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('pos:verify-database');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('04_payment_totals.sql', $output);
        $this->assertStringContainsString('FAILED: Found', $output);
    }

    /** @param array<string, bool|int|string> $attributes */
    private function createPendingOrder(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'tenant_id' => $this->tenantId,
            'store_id' => $this->storeId,
            'user_id' => $this->userId,
            'order_code' => 'ORD-TRG-'.Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'order_date' => '2026-10-14',
            'order_type' => 'takeaway',
            'order_status' => 'pending',
            'payment_method' => 'cash',
            'subtotal_amount' => 50000,
            'order_amount' => 50000,
        ]);
    }

    /** @return array{int, int} */
    private function createDiscountedItems(int $orderId): array
    {
        $category = Category::create(['category_name' => 'Verify allocated discount']);
        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $this->tenantId, 'category_id' => $category->id, 'product_name' => 'Verify discount product',
        ]);
        $common = ['tenant_id' => $this->tenantId, 'store_id' => $this->storeId, 'order_id' => $orderId, 'product_id' => $productId];

        return [
            DB::table('order_items')->insertGetId($common + [
                'order_price' => 20000, 'order_subtotal' => 20000, 'allocated_order_discount_amount' => '12.25', 'net_line_total' => '19987.75',
            ]),
            DB::table('order_items')->insertGetId($common + [
                'order_price' => 30000, 'order_subtotal' => 30000, 'allocated_order_discount_amount' => '7.75', 'net_line_total' => '29992.25',
            ]),
        ];
    }

    private function assertTriggerRejects(callable $update, string $message): void
    {
        try {
            $update();
            self::fail('The trigger should have rejected the update.');
        } catch (QueryException $exception) {
            $this->assertSame('45000', $exception->errorInfo[0]);
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function recordPayment(int $orderId, string $status): void
    {
        DB::table('payments')->insert([
            'tenant_id' => $this->tenantId, 'store_id' => $this->storeId, 'order_id' => $orderId,
            'amount' => 10000, 'payment_method' => 'cash', 'status' => $status,
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }
}
