<?php

declare(strict_types=1);

namespace Tests\Feature\Frontend;

use App\Core\Context\TenantContext;
use App\Livewire\Kasir\CreateOrder;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class Wave11BFrontendHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Store $store;

    private User $cashier;

    private Product $product;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->tenant = Tenant::create([
            'name' => 'Wave11B Tenant',
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Wave11B Branch',
            'code' => 'W11B-01',
            'is_active' => true,
        ]);

        app(TenantContext::class)->setStoreId($this->store->id);

        $cashierRole = Role::firstOrCreate(
            ['name' => 'Kasir', 'tenant_id' => $this->tenant->id],
            ['display_name' => 'Kasir', 'description' => 'Cashier', 'is_admin' => false, 'permissions' => ['*']]
        );

        $this->cashier = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $cashierRole->id,
            'name' => 'Kasir Wave11B',
            'email' => 'kasir.w11b@apeiron.test',
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $this->cashier->stores()->syncWithoutDetaching([
            $this->store->id => ['tenant_id' => $this->tenant->id],
        ]);

        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Beverages',
        ]);

        $this->product = Product::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'product_name' => 'Es Kopi W11B',
            'product_price' => 20000,
            'stock' => 50,
            'is_active' => true,
        ]);
    }

    public function test_f04_submit_order_rejection_dispatches_checkout_submit_failed_and_returns_structured_error(): void
    {
        // No open shift -> TransactionService::resolveOpenShiftOrFail throws DomainException
        $component = Livewire::actingAs($this->cashier)
            ->test(CreateOrder::class)
            ->set('orderType', 'takeaway')
            ->call('addToCartDirectly', $this->product->id);

        $total = (int) $component->get('totalAmount');

        $component->call('submitOrder', [
            ['method' => 'cash', 'amount' => $total, 'amount_tendered' => $total, 'change_amount' => 0],
        ], 'w11b-idemp-key-1', false)
            ->assertHasErrors(['cart'])
            ->assertDispatched('checkout-submit-failed')
            ->assertReturned(['ok' => false, 'message' => 'You have not opened a register shift. Please open a shift before processing transactions.'])
            ->assertCount('cart', 1);
    }

    public function test_f04_validation_rejection_dispatches_checkout_submit_failed_and_preserves_field_errors(): void
    {
        $component = Livewire::actingAs($this->cashier)
            ->test(CreateOrder::class)
            ->set('orderType', 'dine_in')
            ->set('tableId', null)
            ->call('addToCartDirectly', $this->product->id);

        $component->call('submitOrder', [
            ['method' => 'cash', 'amount' => 22200],
        ], 'w11b-idemp-key-2', false)
            ->assertHasErrors(['tableId'])
            ->assertDispatched('checkout-submit-failed')
            ->assertCount('cart', 1);
    }

    public function test_f01_and_f02_offline_queue_uses_tx_oncomplete_chunked_sync_quarantine_and_readback(): void
    {
        $queueJs = File::get(public_path('js/pos-offline-queue.js'));
        $checkoutModal = File::get(resource_path('views/livewire/pos/partials/checkout-modal.blade.php'));
        $header = File::get(resource_path('views/livewire/pos/partials/header.blade.php'));

        $this->assertStringContainsString('tx.oncomplete', $queueJs);
        $this->assertStringContainsString('tx.onabort', $queueJs);
        $this->assertStringContainsString('const SYNC_CHUNK_SIZE = 5;', $queueJs);
        $this->assertStringContainsString('markOrderFailed', $queueJs);
        $this->assertStringContainsString('sleepWithJitter', $queueJs);
        $this->assertStringContainsString('purgeDatabase', $queueJs);
        $this->assertStringContainsString('APEIRON_PURGE_AUTH_CACHES', $queueJs);

        $this->assertStringContainsString('getPendingOrders()', $checkoutModal);
        $this->assertStringContainsString('data-testid="checkout-error-msg"', $checkoutModal);
        $this->assertStringContainsString('checkout-submit-failed', $checkoutModal);
        $this->assertStringContainsString('data-testid="offline-failed-badge"', $header);
        $this->assertStringContainsString('data-testid="offline-failed-panel"', $header);
    }

    public function test_f03_f17_f18_layout_navigation_recovery_and_sw_isolation(): void
    {
        $appLayout = File::get(resource_path('views/layouts/app.blade.php'));
        $swJs = File::get(public_path('sw.js'));

        $this->assertStringContainsString('livewire:navigate-failed.window="endNav(true)"', $appLayout);
        $this->assertStringContainsString('pagehide.window="endNav(true)"', $appLayout);
        $this->assertStringContainsString('visibilitychange.window', $appLayout);
        $this->assertStringContainsString('10000', $appLayout);
        $this->assertStringContainsString(':aria-busy="navigating ? \'true\' : \'false\'"', $appLayout);
        $this->assertStringContainsString("sw.js') }}?v=", $appLayout);

        $this->assertStringNotContainsString("startsWith('/transaction')", $swJs);
        $this->assertStringContainsString('APEIRON_PURGE_AUTH_CACHES', $swJs);
        $this->assertStringContainsString("caches.match('/offline.html')", $swJs);
    }

    public function test_f11_pos_shortcuts_disable_f5_instant_pay_and_share_single_legend_source(): void
    {
        $createOrder = File::get(resource_path('views/livewire/kasir/create-order.blade.php'));
        $shortcutsPartial = File::get(resource_path('views/livewire/pos/partials/keyboard-shortcuts.blade.php'));
        $productGrid = File::get(resource_path('views/livewire/pos/partials/product-grid.blade.php'));
        $cartSummary = File::get(resource_path('views/livewire/pos/partials/cart-summary.blade.php'));

        $this->assertStringNotContainsString('@keydown.window.f5', $createOrder);
        $this->assertStringContainsString('hasBlockingModalOpen()', $createOrder);
        $this->assertStringContainsString("e.altKey && e.key === 'Enter'", $createOrder);
        $this->assertStringContainsString('livewire.pos.partials.shortcut-legend', $shortcutsPartial);
        $this->assertStringContainsString('livewire.pos.partials.shortcut-legend', $productGrid);
        $this->assertStringNotContainsString('F5 Exact', $cartSummary);
        $this->assertStringContainsString('Alt+Enter Exact', $cartSummary);
    }

    public function test_f12_f19_f20_f25_modal_scroll_lock_kds_and_echarts_aria_hardening(): void
    {
        $modalBlade = File::get(resource_path('views/components/ui/modal/index.blade.php'));
        $kdsTicket = File::get(resource_path('views/livewire/kds/partials/ticket.blade.php'));
        $kdsIndex = File::get(resource_path('views/kds/index.blade.php'));
        $erpChartJs = File::get(resource_path('js/components/erpChart.js'));
        $dashChartsJs = File::get(resource_path('js/components/dashboardCharts.js'));

        $this->assertStringContainsString('__apeironScrollLockCount', $modalBlade);
        $this->assertStringContainsString('_hasScrollLock', $modalBlade);
        $this->assertStringContainsString('submitting = true', $kdsTicket);
        $this->assertStringContainsString('data-testid="kds-connection-badge"', $kdsIndex);
        $this->assertStringContainsString('kds-echo-status', $kdsIndex);
        $this->assertStringContainsString('merged.aria = {', $erpChartJs);
        $this->assertStringContainsString('enabled: true', $erpChartJs);
        $this->assertStringNotContainsString('this.tipEl.innerHTML', $dashChartsJs);
        $this->assertStringContainsString('createElementNS', $dashChartsJs);
    }
}
