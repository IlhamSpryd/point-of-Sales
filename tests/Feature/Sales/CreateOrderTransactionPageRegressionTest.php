<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Core\Context\TenantContext;
use App\Livewire\Kasir\CreateOrder;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Device;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Setting;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\CashierPinService;
use App\Modules\Sales\Models\Shift;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

final class CreateOrderTransactionPageRegressionTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

    private Company $company;

    private Store $store;

    private User $cashier;

    private Device $device;

    private Shift $shift;

    private Product $product;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $context = app(TenantContext::class);

        $this->tenant = Tenant::create([
            'name' => 'Regression Transaction Tenant',
            'slug' => 'regression-transaction-'.uniqid(),
            'status' => 'active',
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
            'access_status' => Tenant::ACCESS_ACTIVE,
        ]);
        $context->setTenantId($this->tenant->id);

        $this->company = Company::create([
            'tenant_id' => $this->tenant->id,
            'company_code' => 'REG-PKP',
            'company_name' => 'Regression PKP Company',
            'legal_name' => 'PT Regression PKP',
            'npwp' => '012345678901234',
            'is_pkp' => true,
            'is_active' => true,
            'is_default' => true,
        ]);
        $context->setCompanyId($this->company->id);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Regression Retail Store',
            'code' => 'REG-01',
            'store_vertical' => 'retail',
            'is_active' => true,
        ]);
        $context->setStoreId($this->store->id);

        Setting::updateOrCreate(
            ['tenant_id' => $this->tenant->id, 'key' => 'rounding_value'],
            ['value' => '0']
        );
        Setting::updateOrCreate(
            ['tenant_id' => $this->tenant->id, 'key' => 'rounding_behavior'],
            ['value' => 'NONE']
        );

        $cashierRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kasir',
            'permissions' => ['orders.create', 'orders.view', 'payments.create', 'shifts.own'],
            'is_active' => true,
        ]);

        $this->cashier = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'role_id' => $cashierRole->id,
            'name' => 'Regression Cashier',
            'password' => Hash::make('password123'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        DB::table('user_stores')->insert([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->cashier->id,
            'store_id' => $this->store->id,
        ]);
        app(CashierPinService::class)->setPin($this->cashier, '123456');

        $this->device = Device::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'device_name' => 'Regression Terminal',
            'device_code' => 'REG-TERM-01',
            'device_type' => 'pos_terminal',
            'is_active' => true,
        ]);

        $this->shift = Shift::forceCreate([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'active_cashier_id' => $this->cashier->id,
            'opening_balance' => 500000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'category_name' => 'Regression Products',
        ]);

        $this->product = Product::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'product_name' => 'Regression Coffee',
            'product_price' => 40000,
            'stock' => 10,
            'track_inventory' => true,
            'status' => 'active',
            'is_active' => true,
        ]);

        DB::table('product_stock_balances')->insertOrIgnore([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'product_id' => $this->product->id,
            'quantity' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_transaction_page_renders_for_real_pkp_company_and_open_shift(): void
    {
        $this->actingAs($this->cashier)
            ->get(route('transaction.create'))
            ->assertOk()
            ->assertDontSee('SQLSTATE');
    }

    public function test_transaction_livewire_calculates_pkp_tax_for_cart_items(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(CreateOrder::class)
            ->call('setOrderType', 'takeaway')
            ->call('addToCart', $this->product->id)
            ->assertHasNoErrors()
            ->assertSet('subtotal', 40000)
            ->assertSet('taxAmount', 4400)
            ->assertSet('totalAmount', 44400);
    }
}
