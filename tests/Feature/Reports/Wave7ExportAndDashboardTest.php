<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Core\Context\TenantContext;
use App\Enums\ExportTaskStatus;
use App\Enums\OrderStatus;
use App\Jobs\ProcessAnalyticsExportJob;
use App\Jobs\ProcessSalesReportExportJob;
use App\Livewire\AsyncExportButton;
use App\Livewire\Reports\AdvancedAnalyticsDashboard;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Models\ExportTask;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Subscription\Services\EntitlementService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\TwoTenantFixture;
use Tests\TestCase;

class Wave7ExportAndDashboardTest extends TestCase
{
    use DatabaseTransactions;
    use TwoTenantFixture;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        app(TenantContext::class)->runWithoutTenant(function () {
            $this->setupTwoTenants();
        });
        DB::table('tenant_entitlement_overrides')->insert([
            'tenant_id' => $this->tenantA->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true',
        ]);
    }

    public function test_sales_trend_csv_reuses_chart_snapshot_after_data_changes(): void
    {
        Queue::fake();
        Storage::fake('local');
        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);
        $this->actingAs($this->userAOwner);

        $date = Carbon::today('Asia/Jakarta')->toDateString();
        $company = \App\Modules\Organization\Models\Company::create([
            'tenant_id' => $this->tenantA->id, 'company_code' => 'BI-CSV', 'company_name' => 'Snapshot fixture',
        ]);
        foreach ([$company->id, null] as $companyId) {
            Order::forceCreate([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $this->storeA->id,
                'company_id' => $companyId,
                'user_id' => $this->userAOwner->id,
                'order_code' => 'ORD-CSV-'.($companyId ?? 'UNKNOWN'),
                'order_status' => OrderStatus::Paid,
                'order_date' => $date,
                'subtotal_amount' => '120000.00',
                'discount_amount' => '12500.00',
                'order_amount' => '107500.00',
                'idempotency_key' => (string) Str::uuid(),
            ]);
        }

        $component = Livewire::test(AdvancedAnalyticsDashboard::class, [
            'selectedStoreId' => $this->storeA->id,
            'trendCompanyId' => $company->id,
            'startDate' => $date,
            'endDate' => $date,
        ])->assertViewHas('salesTrendChartOptions', fn (array $options): bool => $options['series'][0]['data'] === [[$date.'T12:00:00Z', 107500.0]]);

        Order::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'company_id' => $company->id,
            'user_id' => $this->userAOwner->id,
            'order_code' => 'ORD-CSV-NEW',
            'order_status' => OrderStatus::Paid,
            'order_date' => $date,
            'subtotal_amount' => '35000.00',
            'order_amount' => '35000.00',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $component->call('dispatchExport', 'sales_trend_series');
        $task = ExportTask::where('tenant_id', $this->tenantA->id)->where('type', 'sales_trend_series')->firstOrFail();
        app()->call([new ProcessAnalyticsExportJob($task), 'handle']);

        $task->refresh();
        $this->assertSame(ExportTaskStatus::Completed, $task->status);
        $this->assertNotNull($task->file_path);
        foreach (['exports.status', 'exports.download'] as $endpoint) {
            $response = $this->get(route($endpoint, $task))->assertOk();
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        $snapshot = $task->parameters['sales_trend_snapshot'];
        $lines = explode("\n", trim((string) Storage::disk('local')->get($task->file_path)));
        $this->assertCount(2, $lines);
        $this->assertSame(
            ['pos_net_sales', 'day', 'IDR', $date, $date, 'selected_branch', $this->storeA->name, 'selected_company', 'Snapshot fixture', $snapshot['as_of'], $date, '107500.00', 'legacy_unverified'],
            str_getcsv($lines[1], escape: ''),
        );
    }

    public function test_bi_export_can_follow_report_branch_without_changing_working_branch(): void
    {
        Queue::fake();
        Storage::fake('local');
        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);
        $this->actingAs($this->userAOwner)->withSession(['active_store_id' => $this->storeA->id]);

        $component = Livewire::test(AdvancedAnalyticsDashboard::class)
            ->set('selectedStoreId', $this->storeA2->id)
            ->call('dispatchExport', 'sales_trend_series');

        $task = ExportTask::forBranch($this->storeA2->id)->where('requested_by', $this->userAOwner->id)->sole();
        $component->assertSet('activeExportTaskId', $task->id)->assertSee('CSV sedang diproses.');
        self::assertSame($this->storeA2->id, $task->parameters['sales_trend_snapshot']['scope']['store_id']);
        self::assertSame($this->storeA->id, $context->getStoreId());

        $component->set('selectedStoreId', null)->call('dispatchExport', 'sales_trend_series');
        $consolidated = ExportTask::forBranch($this->storeA->id)->where('requested_by', $this->userAOwner->id)->sole();
        $component->assertSet('activeExportTaskId', $consolidated->id);
        self::assertNull($consolidated->parameters['sales_trend_snapshot']['scope']['store_id']);
        self::assertSame([$this->storeA->id, $this->storeA2->id], $consolidated->parameters['sales_trend_snapshot']['scope']['store_scope']);

        foreach ([$task, $consolidated] as $export) {
            (new ProcessAnalyticsExportJob($export))->handle();
            $status = $this->getJson(route('exports.status', $export));
            $status->assertOk()->assertJsonPath('status', 'completed');
            $this->get(route('exports.download', $export))->assertDownload();
        }

        $otherOwner = User::factory()->create([
            'tenant_id' => $this->tenantA->id, 'role_id' => $this->userAOwner->role_id, 'email_verified_at' => now(), 'is_active' => true,
        ]);
        $this->actingAs($otherOwner)->getJson(route('exports.status', $task))->assertNotFound();
        $this->get(route('exports.download', $task))->assertNotFound();
    }

    public function test_revoked_export_entitlement_denies_new_jobs_and_stops_pending_csv_creation(): void
    {
        Queue::fake();
        Storage::fake('local');
        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);
        $this->actingAs($this->userAOwner)->withSession(['active_store_id' => $this->storeA->id]);

        $component = Livewire::test(AdvancedAnalyticsDashboard::class)->call('dispatchExport', 'sales_analytics');
        $task = ExportTask::query()->where('requested_by', $this->userAOwner->id)->sole();

        DB::table('tenant_entitlement_overrides')->where('tenant_id', $this->tenantA->id)
            ->where('feature_code', 'async_export')->update(['value' => 'false']);
        app(EntitlementService::class)->clearCache($this->tenantA->id);

        $component->call('dispatchExport', 'sales_analytics')->assertForbidden();
        Queue::assertPushed(ProcessAnalyticsExportJob::class, 1);
        (new ProcessAnalyticsExportJob($task))->handle();
        self::assertSame(ExportTaskStatus::Failed, $task->fresh()->status);
        Storage::disk('local')->assertDirectoryEmpty('/');
        $this->getJson(route('exports.status', $task))->assertForbidden();
        $this->get(route('exports.download', $task))->assertForbidden();
    }

    public function test_sales_report_worker_and_download_recheck_requester_and_consolidated_access(): void
    {
        Queue::fake();
        Storage::fake('local');
        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);
        $this->actingAs($this->userAOwner)->withSession(['active_store_id' => 'all']);

        $date = now()->toDateString();
        Livewire::test(AsyncExportButton::class, ['startDate' => $date, 'endDate' => $date])->call('requestExport');
        Livewire::test(AsyncExportButton::class, ['startDate' => $date, 'endDate' => $date])->call('requestExport');
        [$completed, $pending] = ExportTask::query()->where('type', 'sales_report')->orderBy('id')->get()->all();
        self::assertTrue($pending->parameters['all_stores']);
        (new ProcessSalesReportExportJob($completed))->handle();
        $this->get(route('exports.download', $completed))->assertDownload();

        $otherOwner = User::factory()->create([
            'tenant_id' => $this->tenantA->id, 'role_id' => $this->userAOwner->role_id, 'email_verified_at' => now(), 'is_active' => true,
        ]);
        $this->actingAs($otherOwner)->getJson(route('exports.status', $completed))->assertNotFound();
        $this->get(route('exports.download', $completed))->assertNotFound();

        $managerRole = $context->runAs($this->tenantA->id, $this->storeA->id, fn (): Role => Role::create([
            'tenant_id' => $this->tenantA->id, 'name' => 'Manager', 'is_active' => true,
        ]));
        $requester = $this->userAOwner->fresh();
        $requester->forceFill(['role_id' => $managerRole->id])->save();
        $this->actingAs($requester)->withSession(['active_store_id' => $this->storeA->id]);
        $this->getJson(route('exports.status', $completed))->assertForbidden();
        $this->get(route('exports.download', $completed))->assertForbidden();
        (new ProcessSalesReportExportJob($pending))->handle();
        self::assertSame(ExportTaskStatus::Failed, $pending->fresh()->status);
        self::assertNull($pending->fresh()->file_path);
    }

    /**
     * T-RBI-09: ProcessAnalyticsExportJob executes on queue 'exports', writes CSV, and completes ExportTask.
     */
    public function test_t_rbi_09_process_analytics_export_job_generates_csv_and_completes_task(): void
    {
        Storage::fake('local');

        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);

        $cat = Category::create([
            'tenant_id' => $this->tenantA->id,
            'category_name' => 'Export Category',
            'category_code' => 'EXP-CAT',
        ]);

        $prod = Product::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'category_id' => $cat->id,
            'product_name' => 'Export Item',
            'product_code' => 'EXP-ITEM',
            'product_price' => 50000.00,
            'standard_cost' => 25000.00,
            'stock' => 50,
            'status' => 'active',
            'is_active' => true,
        ]);

        $order = Order::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->userAOwner->id,
            'order_code' => 'ORD-EXP-1',
            'order_status' => OrderStatus::Paid->value,
            'order_amount' => 100000.00,
            'subtotal_amount' => 100000.00,
            'order_date' => Carbon::now()->toDateString(),
            'created_at' => Carbon::now()->toDateTimeString(),
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        OrderItem::forceCreate([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'order_id' => $order->id,
            'product_id' => $prod->id,
            'qty' => 2,
            'order_price' => 50000.00,
            'order_subtotal' => 100000.00,
        ]);

        // 1. Uji ekspor sales_analytics
        $exportTask = ExportTask::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'requested_by' => $this->userAOwner->id,
            'type' => 'sales_analytics',
            'parameters' => [
                'start_date' => Carbon::now()->subDays(7)->toDateString(),
                'end_date' => Carbon::now()->toDateString(),
                'store_id' => $this->storeA->id,
            ],
            'status' => ExportTaskStatus::Pending,
        ]);

        $job = new ProcessAnalyticsExportJob($exportTask, $this->tenantA->id, $this->storeA->id);
        $this->assertEquals('exports', $job->queue);

        app()->call([$job, 'handle']);

        $exportTask->refresh();
        $this->assertEquals(ExportTaskStatus::Completed, $exportTask->status);

        $filePath = $exportTask->file_path;
        $this->assertNotNull($filePath);
        $this->assertGreaterThan(0, $exportTask->file_size_bytes);
        $this->assertNotNull($exportTask->completed_at);
        Storage::disk('local')->assertExists($filePath);

        $csvContent = (string) Storage::disk('local')->get($filePath);
        $this->assertStringContainsString('METRIK PENJUALAN', $csvContent);
        $this->assertStringContainsString('Export Item', $csvContent);

        // 2. Uji ekspor financial_bi
        $finTask = ExportTask::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'requested_by' => $this->userAOwner->id,
            'type' => 'financial_bi',
            'parameters' => [
                'start_date' => Carbon::now()->subDays(30)->toDateString(),
                'end_date' => Carbon::now()->toDateString(),
                'store_id' => $this->storeA->id,
            ],
            'status' => ExportTaskStatus::Pending,
        ]);

        $finJob = new ProcessAnalyticsExportJob($finTask, $this->tenantA->id, $this->storeA->id);
        app()->call([$finJob, 'handle']);

        $finTask->refresh();
        $this->assertEquals(ExportTaskStatus::Completed, $finTask->status);

        $finPath = $finTask->file_path;
        $this->assertNotNull($finPath);
        Storage::disk('local')->assertExists($finPath);
        $finContent = (string) Storage::disk('local')->get($finPath);
        $this->assertStringContainsString('RINGKASAN LABA RUGI BUKU BESAR', $finContent);
    }

    /**
     * T-RBI-10: AdvancedAnalyticsDashboard Livewire UI mounts, checks authorization, tab switching, and dispatches export.
     */
    public function test_t_rbi_10_dashboard_livewire_wiring_and_dispatch(): void
    {
        Queue::fake();

        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA->id);

        $this->actingAs($this->userAOwner);

        // 1. Mount & Initial State (tab Penjualan)
        $component = Livewire::test(AdvancedAnalyticsDashboard::class);
        $component->assertSet('activeTab', 'sales')
            ->assertSee('Business Intelligence', false)
            ->assertSee('Advanced Analytics', false)
            ->assertSee('Top 10 Best Selling Products', false)
            // Switch ke tab Persediaan
            ->call('setTab', 'inventory')
            ->assertSet('activeTab', 'inventory')
            ->assertSee('Stock Aging Distribution', false)
            // Switch ke tab Keuangan
            ->call('setTab', 'finance')
            ->assertSet('activeTab', 'finance')
            ->assertSee('General Ledger Account Breakdown', false)
            // Switch ke tab Pelanggan
            ->call('setTab', 'customers')
            ->assertSet('activeTab', 'customers')
            ->assertSee('Customer RFM Segmentation', false)
            // Dispatch export task
            ->call('dispatchExport', 'sales_analytics')
            ->assertSee('Export task', false);

        // Pastikan task tersimpan di DB dan di-dispatch ke queue 'exports'
        $task = ExportTask::where('tenant_id', $this->tenantA->id)->latest('id')->first();
        $this->assertNotNull($task);
        $this->assertEquals('sales_analytics', $task->type);

        Queue::assertPushed(ProcessAnalyticsExportJob::class, function (ProcessAnalyticsExportJob $job) use ($task) {
            return $job->exportTask->id === $task->id && $job->queue === 'exports';
        });

        // 2. Role Guarding: Barista/Kasir harus ditolak (403)
        $this->actingAs($this->userBBarista);
        $context->setTenantId($this->tenantB->id);
        $context->setStoreId($this->storeB->id);

        Livewire::test(AdvancedAnalyticsDashboard::class)
            ->assertStatus(403);
    }
}
