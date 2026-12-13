<?php

declare(strict_types=1);

namespace Tests\Feature\Reports\E2e\Tier1;

use App\Enums\StockMovementType;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Store;
use App\Modules\Reporting\Services\DashboardOperationsQueryService;
use App\Modules\Reporting\Services\ExecutiveDashboardService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Reports\E2e\BaseE2eReportTestCase;

/**
 * Feature 20: Section E: Inventory Intelligence & Stock Control
 *
 * Verifies:
 * - 6-metric operational summary strip (total SKUs, low stock, out of stock, valuation, fast moving, slow moving).
 * - Stock control table with status pills (out_of_stock, low_stock).
 * - Stock status filtering and categorization behavior.
 * - Direct deep links to replenishment / PO workflows.
 * - Distinct states for recorded zero balances and missing inventory data.
 */
class InventoryIntelligenceAndStockControlTest extends BaseE2eReportTestCase
{
    protected DashboardOperationsQueryService $operationsService;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $this->operationsService = app(DashboardOperationsQueryService::class);
    }

    public function test_missing_and_uncosted_branch_balances_do_not_inherit_catalog_values(): void
    {
        $order = $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser);
        $missing = $this->createProductWithItem($this->tenant, $this->store, $order, [
            'stock' => 90,
            'standard_cost' => 8000,
        ]);
        $this->balance($missing, $this->store)->delete();

        $uncosted = $this->createProductWithItem($this->tenant, $this->store, null, ['stock' => 60, 'standard_cost' => 9000]);
        $this->balance($uncosted, $this->store)->update(['quantity' => 5, 'average_unit_cost' => 0]);

        $dashboard = app(ExecutiveDashboardService::class)->getMetrics($this->ownerUser, 'today', $this->store->id);

        $this->assertSame(1, $dashboard['inventory_intelligence']['summary']['total_skus']);
        $this->assertNull($dashboard['inventory_intelligence']['summary']['valuation']);
        $this->assertSame([$uncosted->id], array_column($dashboard['inventory_intelligence']['stock_control_table'], 'product_id'));
        $this->assertNull(collect($dashboard['product_unit_economics']['items'])->firstWhere('product_id', $missing->id)['stock_balance']);
        $this->assertSame(100000.0, (float) $dashboard['kpi']['net_sales']);
        $this->assertNotContains('alert_stockout', array_column($dashboard['operational_alerts'], 'id'));
    }

    public function test_historical_company_keeps_sales_but_not_current_inventory_after_store_moves(): void
    {
        $newCompany = Company::create([
            'tenant_id' => $this->tenant->id,
            'company_code' => 'INV-DST',
            'company_name' => 'Inventory destination',
        ]);
        $this->store->update(['company_id' => $this->company->id]);
        $order = $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser, ['company_id' => $this->company->id]);
        $product = $this->createProductWithItem($this->tenant, $this->store, $order, ['stock' => 90]);
        $this->balance($product, $this->store)->update(['quantity' => 4, 'average_unit_cost' => 2000]);
        $service = app(ExecutiveDashboardService::class);

        $before = $service->getMetrics($this->ownerUser, 'today', $this->store->id, $this->company->id);
        $this->assertSame(8000.0, $before['inventory_intelligence']['summary']['valuation']);

        $this->store->update(['company_id' => $newCompany->id]);
        $this->travel(2)->seconds();
        $oldCompany = $service->getMetrics($this->ownerUser, 'today', $this->store->id, $this->company->id);
        $fresh = $service->getMetrics($this->ownerUser, 'today', $this->store->id, $this->company->id, bypassCache: true);
        $new = $service->getMetrics($this->ownerUser, 'today', $this->store->id, $newCompany->id);

        $this->assertSame($before['revenue_series'], $oldCompany['revenue_series']);
        $this->assertNotSame($before['generated_at'], $oldCompany['generated_at']);
        $this->assertSame($fresh['inventory_intelligence'], $oldCompany['inventory_intelligence']);
        $this->assertNull($oldCompany['inventory_intelligence']['summary']['total_skus']);
        $this->assertNull($oldCompany['inventory_intelligence']['summary']['valuation']);
        $this->assertEmpty($oldCompany['inventory_intelligence']['stock_control_table']);
        $this->assertNull(collect($oldCompany['product_unit_economics']['items'])->firstWhere('product_id', $product->id)['stock_balance']);
        $this->assertStringContainsString(
            'Saldo inventori belum tersedia untuk cakupan ini.',
            view('dashboard.partials.executive.inventory-intelligence', ['executiveData' => $oldCompany])->render(),
        );
        $this->assertSame(8000.0, $new['inventory_intelligence']['summary']['valuation']);
        $this->assertSame(0.0, (float) $new['kpi']['net_sales']);
    }

    public function test_selected_and_consolidated_inventory_are_limited_to_authorized_branches(): void
    {
        $otherStore = $this->createStore($this->tenant);
        $product = $this->createProductWithItem($this->tenant, $this->store);
        $this->balance($product, $this->store)->update(['quantity' => 2, 'average_unit_cost' => 1000]);
        $this->balance($product, $otherStore)->update(['quantity' => 5, 'average_unit_cost' => 3000]);
        $service = app(ExecutiveDashboardService::class);

        $first = $service->getMetrics($this->ownerUser, 'today', $this->store->id);
        $second = $service->getMetrics($this->ownerUser, 'today', $otherStore->id);
        $fresh = $service->getMetrics($this->ownerUser, 'today', $otherStore->id, bypassCache: true);
        $all = $service->getMetrics($this->ownerUser, 'today');

        $this->assertSame(2000.0, $first['inventory_intelligence']['summary']['valuation']);
        $this->assertSame(15000.0, $second['inventory_intelligence']['summary']['valuation']);
        $this->assertSame($fresh['inventory_intelligence'], $second['inventory_intelligence']);
        $this->assertSame(17000.0, $all['inventory_intelligence']['summary']['valuation']);

        $restricted = $this->createUserWithRole($this->tenant, 'Manager', ['dashboard.view'], $this->store, 'executive');
        $this->actingAs($restricted);
        $allowed = $service->getMetrics($restricted, 'today');
        $this->assertSame(2000.0, $allowed['inventory_intelligence']['summary']['valuation']);

        $this->get(route('dashboard', ['store_id' => $otherStore->id]))->assertForbidden();
        $restricted->stores()->detach($this->store->id);
        $this->get(route('dashboard'))->assertForbidden();
    }

    public function test_consolidation_does_not_turn_an_incomplete_sku_into_a_stockout(): void
    {
        $otherStore = $this->createStore($this->tenant);
        $missing = $this->createProductWithItem($this->tenant, $this->store, null, ['stock' => 0]);
        $this->balance($missing, $otherStore)->delete();
        $measured = $this->createProductWithItem($this->tenant, $this->store);
        $this->balance($measured, $this->store)->update(['quantity' => 0.5, 'average_unit_cost' => 4000]);

        $scope = [$this->store->id, $otherStore->id];
        $data = $this->operationsService->getInventoryIntelligence($this->tenant->id, $scope);

        $this->assertSame(1, $data['summary']['total_skus']);
        $this->assertSame(0, $data['summary']['out_of_stock_count']);
        $this->assertSame(2000.0, $data['summary']['valuation']);
        $this->assertSame(0.5, $data['stock_control_table'][0]['current_stock']);
        $this->assertSame('low_stock', $data['stock_control_table'][0]['status']);
        $this->assertNotContains('alert_stockout', array_column($this->operationsService->getOperationalAlerts($this->tenant->id, $scope), 'id'));
    }

    public function test_warm_dashboard_reads_new_balance_and_recomputes_stockout(): void
    {
        $order = $this->createOrderWithPayment($this->tenant, $this->store, $this->ownerUser);
        $product = $this->createProductWithItem($this->tenant, $this->store, $order, ['stock' => 0, 'standard_cost' => 9000]);
        $service = app(ExecutiveDashboardService::class);
        $before = $service->getMetrics($this->ownerUser, 'today', $this->store->id);
        $this->assertContains('alert_stockout', array_column($before['operational_alerts'], 'id'));
        $this->assertSame(0.0, $before['inventory_intelligence']['summary']['valuation']);
        $this->assertSame(0.0, $before['product_unit_economics']['items'][0]['stock_balance']);

        app(InventoryLedgerService::class)->recordMovement(
            $this->tenant->id, $this->store->id, 'product', $product->id, 3, StockMovementType::GoodsReceipt, 4000,
        );
        $this->travel(2)->seconds();
        $after = $service->getMetrics($this->ownerUser, 'today', $this->store->id);

        $this->assertSame($before['generated_at'], $after['generated_at']);
        $this->assertSame(12000.0, $after['inventory_intelligence']['summary']['valuation']);
        $this->assertSame(3.0, $after['product_unit_economics']['items'][0]['stock_balance']);
        $this->assertNotContains('alert_stockout', array_column($after['operational_alerts'], 'id'));
    }

    private function balance(Product $product, Store $store): Builder
    {
        return DB::table('product_stock_balances')
            ->where('tenant_id', $this->tenant->id)
            ->where('store_id', $store->id)
            ->where('product_id', $product->id);
    }

    /**
     * T1-FE20-01: Verifies 6-metric operational summary strip.
     */
    public function test_section_e_renders_6_metric_operational_summary_strip(): void
    {
        // 1. Healthy product (stock 50)
        $healthy = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Healthy SKU',
            'product_code' => 'SKU-HLT-01',
            'standard_cost' => 10000.00,
            'stock' => 50,
        ]);

        // 2. Low stock product (stock 4 <= 10)
        $low = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Low Stock SKU',
            'product_code' => 'SKU-LOW-01',
            'standard_cost' => 20000.00,
            'stock' => 4,
        ]);

        // 3. Out of stock product (stock 0)
        $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Depleted SKU',
            'product_code' => 'SKU-OUT-01',
            'standard_cost' => 15000.00,
            'stock' => 0,
        ]);
        $this->balance($healthy, $this->store)->update(['average_unit_cost' => 10000]);
        $this->balance($low, $this->store)->update(['average_unit_cost' => 20000]);

        $data = $this->operationsService->getInventoryIntelligence($this->tenant->id, $this->store->id);

        $this->assertArrayHasKey('summary', $data);
        $summary = $data['summary'];

        // Assert all 6 metrics
        $this->assertArrayHasKey('total_skus', $summary);
        $this->assertArrayHasKey('low_stock_count', $summary);
        $this->assertArrayHasKey('out_of_stock_count', $summary);
        $this->assertArrayHasKey('valuation', $summary);
        $this->assertArrayHasKey('fast_moving_count', $summary);
        $this->assertArrayHasKey('slow_moving_count', $summary);

        $this->assertGreaterThanOrEqual(3, $summary['total_skus']);
        $this->assertGreaterThanOrEqual(1, $summary['low_stock_count']);
        $this->assertGreaterThanOrEqual(1, $summary['out_of_stock_count']);

        // Valuation math: (50 * 10,000) + (4 * 20,000) + (0 * 15,000) = 580,000
        $this->assertGreaterThanOrEqual(580000.00, $summary['valuation']);
        $this->assertStringContainsString('Rp', $summary['valuation_formatted']);
    }

    /**
     * T1-FE20-02: Verifies stock control table with status pills.
     */
    public function test_section_e_renders_stock_control_table_with_status_pills(): void
    {
        $outProduct = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Critical Filter Coffee',
            'product_code' => 'SKU-CFC-01',
            'stock' => 0,
        ]);

        $lowProduct = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Low Whole Beans',
            'product_code' => 'SKU-LWB-01',
            'stock' => 3,
        ]);

        $data = $this->operationsService->getInventoryIntelligence($this->tenant->id, $this->store->id);

        $this->assertArrayHasKey('stock_control_table', $data);
        $table = $data['stock_control_table'];

        $outRow = collect($table)->firstWhere('product_id', $outProduct->id);
        $this->assertNotNull($outRow, 'Out of stock product must appear in stock control table');
        $this->assertEquals('out_of_stock', $outRow['status']);
        $this->assertEquals(0, $outRow['current_stock']);
        $this->assertEquals(10, $outRow['min_stock']);

        $lowRow = collect($table)->firstWhere('product_id', $lowProduct->id);
        $this->assertNotNull($lowRow, 'Low stock product must appear in stock control table');
        $this->assertEquals('low_stock', $lowRow['status']);
        $this->assertEquals(3, $lowRow['current_stock']);
    }

    /**
     * T1-FE20-03: Verifies stock status filtering separates safe vs at-risk items.
     */
    public function test_section_e_stock_status_filter_filters_table_rows(): void
    {
        $safeProduct = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Abundant Vanilla Syrup',
            'product_code' => 'SKU-AVS-01',
            'stock' => 100,
        ]);

        $lowProduct = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Scarce Caramel Syrup',
            'product_code' => 'SKU-SCS-01',
            'stock' => 2,
        ]);

        $data = $this->operationsService->getInventoryIntelligence($this->tenant->id, $this->store->id);
        $table = $data['stock_control_table'];

        // Safe product with stock 100 must NOT be in stock control table (only items stock <= 10)
        $safeRow = collect($table)->firstWhere('product_id', $safeProduct->id);
        $this->assertNull($safeRow, 'Product with healthy stock must be filtered out of stock control');

        $lowRow = collect($table)->firstWhere('product_id', $lowProduct->id);
        $this->assertNotNull($lowRow, 'Product with scarce stock must be present');
    }

    /**
     * T1-FE20-04: Verifies action links deep link to transfers and PO.
     */
    public function test_section_e_action_links_deep_link_to_transfers_and_po(): void
    {
        $outProduct = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Depleted Oat Milk',
            'product_code' => 'SKU-DOM-01',
            'stock' => 0,
        ]);

        $lowProduct = $this->createProductWithItem($this->tenant, $this->store, null, [
            'product_name' => 'Low Almond Milk',
            'product_code' => 'SKU-LAM-01',
            'stock' => 5,
        ]);

        $data = $this->operationsService->getInventoryIntelligence($this->tenant->id, $this->store->id);
        $table = $data['stock_control_table'];

        $outRow = collect($table)->firstWhere('product_id', $outProduct->id);
        $this->assertNotNull($outRow);
        $this->assertEquals('Buat PO Segera', $outRow['action']);
        $this->assertNotEmpty($outRow['deep_link']);

        $lowRow = collect($table)->firstWhere('product_id', $lowProduct->id);
        $this->assertNotNull($lowRow);
        $this->assertEquals('Restock Cabang', $lowRow['action']);
        $this->assertNotEmpty($lowRow['deep_link']);
    }

    /**
     * T1-FE20-05: Verifies empty or unverifiable scope does not report a known zero.
     */
    public function test_section_e_empty_inventory_renders_unknown_state(): void
    {
        $this->createProductWithItem($this->tenant, $this->store, null, ['stock' => 50]);

        foreach ([null, [], [PHP_INT_MAX]] as $scope) {
            $data = $this->operationsService->getInventoryIntelligence($this->tenant->id, $scope);

            $this->assertNull($data['summary']['total_skus']);
            $this->assertNull($data['summary']['low_stock_count']);
            $this->assertNull($data['summary']['out_of_stock_count']);
            $this->assertNull($data['summary']['valuation']);
            $this->assertSame('—', $data['summary']['valuation_formatted']);
            $this->assertNull($data['summary']['fast_moving_count']);
            $this->assertNull($data['summary']['slow_moving_count']);
            $this->assertEmpty($data['stock_control_table']);
        }
    }
}
