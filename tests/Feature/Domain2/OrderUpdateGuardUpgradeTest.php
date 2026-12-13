<?php

declare(strict_types=1);

namespace Tests\Feature\Domain2;

use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderUpdateGuardUpgradeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pending_order_allows_line_changes_and_void_while_paid_lines_remain_immutable(): void
    {
        $tenant = $this->defaultTenant->id;
        $store = $this->defaultStore->id;
        $user = User::factory()->create(['tenant_id' => $tenant]);
        $product = Product::factory()->create(['tenant_id' => $tenant]);
        $scope = ['tenant_id' => $tenant, 'store_id' => $store];
        $order = DB::table('orders')->insertGetId($scope + [
            'user_id' => $user->id, 'order_code' => 'TRIGGER-PROBE-'.uniqid(), 'idempotency_key' => fake()->uuid(), 'order_date' => '2026-12-13',
            'order_status' => 'pending', 'subtotal_amount' => 1000, 'order_amount' => 1000,
        ]);
        $item = DB::table('order_items')->insertGetId($scope + [
            'order_id' => $order, 'product_id' => $product->id, 'qty' => 1, 'order_price' => 1000,
            'order_subtotal' => 1000, 'net_line_total' => 1000,
        ]);
        $items = DB::table('order_items')->where($scope)->where('id', $item);
        $orders = DB::table('orders')->where($scope)->where('id', $order);
        self::assertSame(1, $items->update(['notes' => 'Editable before capture']));

        $pendingVoid = DB::table('orders')->insertGetId($scope + [
            'user_id' => $user->id, 'order_code' => 'TRIGGER-VOID-'.uniqid(), 'idempotency_key' => fake()->uuid(), 'order_date' => '2026-12-13',
            'order_status' => 'pending', 'subtotal_amount' => 1000, 'order_amount' => 1000,
        ]);
        self::assertSame(1, DB::table('orders')->where($scope)->where('id', $pendingVoid)->update(['order_status' => 'void']));

        $orders->update(['order_status' => 'paid']);
        try {
            $items->update(['notes' => 'Forbidden after capture']);
            self::fail('The paid order line must be immutable.');
        } catch (QueryException $exception) {
            self::assertSame('45000', $exception->errorInfo[0]);
        }
        self::assertSame('Editable before capture', $items->value('notes'));
    }
}
