<?php

declare(strict_types=1);

namespace Tests\Feature\Frontend;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Wave10CAssetAndQzIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Store $store;

    private User $ownerUser;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->tenant = Tenant::create([
            'name' => 'WS3 Asset Tenant',
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cabang Pusat WS3',
            'code' => 'WS3-01',
            'is_active' => true,
        ]);

        app(TenantContext::class)->setStoreId($this->store->id);

        $ownerRole = Role::firstOrCreate(
            ['name' => 'Owner', 'tenant_id' => $this->tenant->id],
            ['display_name' => 'Owner', 'description' => 'Owner Role', 'is_admin' => true]
        );

        $this->ownerUser = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $ownerRole->id,
            'name' => 'Owner WS3',
            'email' => 'owner.ws3@apeiron.test',
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $this->ownerUser->stores()->syncWithoutDetaching([
            $this->store->id => ['tenant_id' => $this->tenant->id],
        ]);
    }

    public function test_built_app_js_bundle_strictly_obeys_135kb_budget_and_splits_echo_and_charts(): void
    {
        $manifestPath = public_path('build/manifest.json');
        $this->assertFileExists($manifestPath, 'Vite build manifest must exist.');

        /** @var array<string, array<string, mixed>> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('resources/js/app.js', $manifest);
        $entryFile = $manifest['resources/js/app.js']['file'] ?? null;
        $this->assertIsString($entryFile);

        $fullEntryPath = public_path('build/'.$entryFile);
        $this->assertFileExists($fullEntryPath);

        $entrySize = filesize($fullEntryPath);
        $this->assertIsInt($entrySize);
        $this->assertLessThanOrEqual(
            135000,
            $entrySize,
            "Built app.js ({$entrySize} bytes) exceeded strict 135,000-byte Wave 10C budget."
        );

        $dynamicImports = $manifest['resources/js/app.js']['dynamicImports'] ?? [];
        $this->assertContains('resources/js/echo.js', $dynamicImports);
        $this->assertContains('resources/js/components/dashboardCharts.js', $dynamicImports);
    }

    public function test_app_js_source_lazy_loads_echo_and_dashboard_charts(): void
    {
        $appJs = (string) file_get_contents(resource_path('js/app.js'));

        $this->assertDoesNotMatchRegularExpression('/^import\s+.*echo/m', $appJs);
        $this->assertDoesNotMatchRegularExpression('/^import\s+.*dashboardCharts/m', $appJs);
        $this->assertStringContainsString("import('./echo')", $appJs);
        $this->assertStringContainsString("import('./components/dashboardCharts')", $appJs);
        $this->assertStringContainsString('window.loadEcho', $appJs);
    }

    public function test_global_layout_excludes_qz_tray_on_dashboard_and_non_print_pages(): void
    {
        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringNotContainsString('vendor/qz-tray.js', $layout);
        $this->assertStringNotContainsString('<x-qz-print', $layout);
        $this->assertStringContainsString("@stack('scripts')", $layout);

        $dashboard = $this->actingAs($this->ownerUser)->get(route('dashboard'));
        $dashboard->assertOk();
        $dashboard->assertDontSee('vendor/qz-tray.js', false);
        $dashboard->assertDontSee('window.ApeironPrint', false);
        $dashboard->assertSee('dashboardChart(', false);

        $orders = $this->actingAs($this->ownerUser)->get(route('orders.index'));
        $orders->assertOk();
        $orders->assertDontSee('vendor/qz-tray.js', false);
        $orders->assertDontSee('window.ApeironPrint', false);
    }

    public function test_pos_kds_and_receipt_pages_load_qz_tray_and_kds_enables_lazy_echo(): void
    {
        $pos = $this->actingAs($this->ownerUser)->get(route('transaction.create'));
        $pos->assertOk();
        $pos->assertSee('vendor/qz-tray.js', false);
        $pos->assertSee('window.ApeironPrint', false);

        $kds = $this->actingAs($this->ownerUser)->get(route('kds.index'));
        $kds->assertOk();
        $kds->assertSee('vendor/qz-tray.js', false);
        $kds->assertSee('window.ApeironPrint', false);
        $kds->assertSee('data-echo-required="true"', false);
        $kds->assertSee('window.loadEcho', false);

        app(TenantContext::class)->setTenantId($this->tenant->id);
        app(TenantContext::class)->setStoreId($this->store->id);

        $order = new Order([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->ownerUser->id,
            'order_code' => 'ORD-WS3-0001',
            'order_date' => now()->toDateString(),
            'idempotency_key' => 'ws3-receipt-0001',
            'subtotal_amount' => 50000,
            'discount_amount' => 0,
            'tax_amount' => 5000,
            'service_charge_amount' => 0,
            'order_amount' => 55000,
            'cash_received' => 60000,
            'order_change' => 5000,
            'order_type' => 'takeaway',
        ]);
        $order->forceFill([
            'order_status' => OrderStatus::Paid,
            'payment_method' => PaymentMethod::Cash,
        ]);
        $order->save();

        $receipt = $this->actingAs($this->ownerUser)->get(route('transaction.receipt', $order->order_code));
        $receipt->assertOk();
        $receipt->assertSee('vendor/qz-tray.js', false);
        $receipt->assertSee('window.ApeironPrint', false);
    }
}
