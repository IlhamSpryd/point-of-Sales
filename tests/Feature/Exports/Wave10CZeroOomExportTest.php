<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Core\Context\TenantContext;
use App\Enums\ExportTaskStatus;
use App\Enums\StockMovementType;
use App\Exports\InventoryLedgerExport;
use App\Jobs\ProcessAnalyticsExportJob;
use App\Jobs\ProcessCustomerStatementExportJob;
use App\Jobs\ProcessInventoryLedgerExportJob;
use App\Jobs\ProcessMasterListExportJob;
use App\Jobs\ProcessMonthlyExportJob;
use App\Jobs\ProcessSalesReportExportJob;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\CategoryService;
use App\Modules\Catalog\Services\ProductService;
use App\Modules\Finance\Jobs\GenerateFinancialStatementExportJob;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Organization\Services\RoleService;
use App\Modules\Organization\Services\UserService;
use App\Modules\Reporting\Models\ExportTask;
use App\Modules\Reporting\Services\ReportService;
use App\Platform\Tenancy\TenantAwareJob;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Wave 10C — Workstream 1 Zero-OOM Streaming Export Engine Verification (`P0-06`, `P1-05`).
 */
class Wave10CZeroOomExportTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private Store $storeA1;

    private Store $storeA2;

    private User $ownerA;

    private User $ownerB;

    private Category $categoryA;

    private Product $productA;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        $uid = substr(uniqid(), -6);

        $this->tenantA = Tenant::create([
            'name' => "Export Tenant A {$uid}",
            'slug' => "exp-a-{$uid}",
            'status' => 'active',
            'access_status' => Tenant::ACCESS_ACTIVE,
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
        ]);

        $this->tenantB = Tenant::create([
            'name' => "Export Tenant B {$uid}",
            'slug' => "exp-b-{$uid}",
            'status' => 'active',
            'access_status' => Tenant::ACCESS_ACTIVE,
            'onboarding_status' => Tenant::ONBOARDING_COMPLETED,
        ]);

        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantA->id);

        $this->storeA1 = Store::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Store A1',
            'code' => "E1-{$uid}",
            'is_active' => true,
        ]);

        $this->storeA2 = Store::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Store A2',
            'code' => "E2-{$uid}",
            'is_active' => true,
        ]);

        $roleA = Role::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Owner',
            'is_admin' => true,
            'permissions' => ['*'],
        ]);

        $this->ownerA = User::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Owner A',
            'email' => "owner.a.{$uid}@test.internal",
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'role_id' => $roleA->id,
            'store_id' => $this->storeA1->id,
            'is_active' => true,
        ]);

        $context->runAs($this->tenantB->id, null, function () use ($uid): void {
            $roleB = Role::create([
                'tenant_id' => $this->tenantB->id,
                'name' => 'Owner',
                'is_admin' => true,
                'permissions' => ['*'],
            ]);
            $storeB = Store::create([
                'tenant_id' => $this->tenantB->id,
                'name' => 'Store B',
                'code' => "EB-{$uid}",
                'is_active' => true,
            ]);
            $this->ownerB = User::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenantB->id,
                'name' => 'Owner B',
                'email' => "owner.b.{$uid}@test.internal",
                'email_verified_at' => now(),
                'password' => bcrypt('password'),
                'role_id' => $roleB->id,
                'store_id' => $storeB->id,
                'is_active' => true,
            ]);
        });

        $context->setTenantId($this->tenantA->id);
        $context->setStoreId($this->storeA1->id);

        $this->categoryA = Category::create([
            'tenant_id' => $this->tenantA->id,
            'category_name' => 'Beverages',
        ]);

        $this->productA = Product::create([
            'tenant_id' => $this->tenantA->id,
            'category_id' => $this->categoryA->id,
            'product_code' => "PRD-{$uid}",
            'product_name' => 'Zero OOM Latte',
            'product_price' => 30000,
            'stock' => 1000,
            'track_inventory' => true,
            'is_active' => true,
            'status' => 'active',
        ]);
    }

    public function test_100k_row_streaming_csv_and_xlsx_completes_under_64mb_peak_memory(): void
    {
        $tmpDir = sys_get_temp_dir().'/wave10c_oom_'.uniqid();
        @mkdir($tmpDir, 0775, true);
        $csvPath = $tmpDir.'/sales_100k.csv';
        $xlsxPath = $tmpDir.'/sales_100k.xlsx';

        $workerScript = <<<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$dbName = (string) Illuminate\Support\Facades\DB::connection()->getDatabaseName();
if (! $app->environment('testing') || $dbName !== getenv('OOM_EXPECTED_DATABASE')
    || preg_match('/_test(?:_test_[1-9][0-9]*)?\z/', $dbName) !== 1) {
    fwrite(STDERR, "Refusing to run OOM benchmark against non-test database: {$dbName}\n");
    exit(2);
}

$csvPath = getenv('OOM_CSV_PATH');
$xlsxPath = getenv('OOM_XLSX_PATH');

Illuminate\Support\Facades\DB::connection()->disableQueryLog();
Illuminate\Support\Facades\DB::beginTransaction();

try {
    $uid = substr(uniqid(), -6);
    $tenant = App\Modules\Organization\Models\Tenant::create([
        'name' => "OOM Worker Tenant {$uid}",
        'slug' => "oom-w-{$uid}",
        'status' => 'active',
        'access_status' => App\Modules\Organization\Models\Tenant::ACCESS_ACTIVE,
        'onboarding_status' => App\Modules\Organization\Models\Tenant::ONBOARDING_COMPLETED,
    ]);
    $store = App\Modules\Organization\Models\Store::create([
        'tenant_id' => $tenant->id,
        'name' => 'OOM Store',
        'code' => "OM-{$uid}",
        'is_active' => true,
    ]);
    $role = App\Modules\Organization\Models\Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'Owner',
        'is_admin' => true,
        'permissions' => ['*'],
    ]);
    $user = App\Modules\Organization\Models\User::withoutGlobalScopes()->create([
        'tenant_id' => $tenant->id,
        'name' => 'OOM Owner',
        'email' => "oom.{$uid}@test.internal",
        'email_verified_at' => now(),
        'password' => 'hashed',
        'role_id' => $role->id,
        'store_id' => $store->id,
        'is_active' => true,
    ]);

    app(App\Core\Context\TenantContext::class)->setTenantId($tenant->id);
    app(App\Core\Context\TenantContext::class)->setStoreId($store->id);

    $totalRows = 100000;
    $batchSize = 200;
    $now = now()->toDateTimeString();
    $pdo = Illuminate\Support\Facades\DB::connection()->getPdo();
    $placeholders = implode(', ', array_fill(0, $batchSize, '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
    $stmt = $pdo->prepare(
        'INSERT INTO orders (tenant_id, store_id, user_id, order_code, order_date, order_status, payment_method, subtotal_amount, discount_amount, tax_amount, service_charge_amount, order_amount, idempotency_key, created_at, updated_at) VALUES '.$placeholders
    );

    for ($offset = 0; $offset < $totalRows; $offset += $batchSize) {
        $params = [];
        for ($j = 0; $j < $batchSize; $j++) {
            $seq = $offset + $j + 1;
            $params[] = $tenant->id;
            $params[] = $store->id;
            $params[] = $user->id;
            $params[] = 'OOM-'.$seq;
            $params[] = $now;
            $params[] = App\Enums\OrderStatus::Paid->value;
            $params[] = 'cash';
            $params[] = 30000;
            $params[] = 0;
            $params[] = 0;
            $params[] = 0;
            $params[] = 30000;
            $params[] = 'oom-'.$tenant->id.'-'.$seq;
            $params[] = $now;
            $params[] = $now;
        }
        $stmt->execute($params);
        unset($params);
    }
    unset($stmt, $placeholders);
    gc_collect_cycles();

    $export = new App\Exports\SalesExport(now()->subDay(), now()->addDay(), allStores: false);
    $csvRows = $export->streamCsv($csvPath);
    $peakAfterCsv = memory_get_peak_usage(true);
    $xlsxRows = $export->streamXlsx($xlsxPath);
    $peakAfterXlsx = memory_get_peak_usage(true);

    echo json_encode([
        'csv_rows' => $csvRows,
        'xlsx_rows' => $xlsxRows,
        'csv_bytes' => filesize($csvPath),
        'xlsx_bytes' => filesize($xlsxPath),
        'peak_csv_bytes' => $peakAfterCsv,
        'peak_xlsx_bytes' => $peakAfterXlsx,
    ]);
} finally {
    if (Illuminate\Support\Facades\DB::transactionLevel() > 0) {
        Illuminate\Support\Facades\DB::rollBack();
    }
}
PHP;

        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        try {
            $process = new Process(
                command: [PHP_BINARY, '-d', 'memory_limit=64M'],
                cwd: base_path(),
                env: [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => config('database.default'),
                    'DB_HOST' => (string) $connection->getConfig('host'),
                    'DB_PORT' => (string) $connection->getConfig('port'),
                    'DB_SOCKET' => (string) $connection->getConfig('unix_socket'),
                    'DB_URL' => 'null',
                    'DB_DATABASE' => $database,
                    'DB_USERNAME' => (string) $connection->getConfig('username'),
                    'DB_PASSWORD' => (string) $connection->getConfig('password'),
                    'OOM_EXPECTED_DATABASE' => $database,
                    'OOM_CSV_PATH' => $csvPath,
                    'OOM_XLSX_PATH' => $xlsxPath,
                ],
                input: $workerScript,
                timeout: 120
            );

            $process->run();
            $this->assertTrue(
                $process->isSuccessful(),
                '100k streaming export worker failed under 64M memory_limit: '.$process->getErrorOutput().' '.$process->getOutput()
            );

            $metrics = json_decode(trim($process->getOutput()), true);
            $this->assertIsArray($metrics);
            $this->assertSame(100000, $metrics['csv_rows']);
            $this->assertSame(100000, $metrics['xlsx_rows']);
            $this->assertGreaterThan(1000000, $metrics['csv_bytes']);
            $this->assertGreaterThan(1000000, $metrics['xlsx_bytes']);
            $this->assertLessThan(64 * 1024 * 1024, $metrics['peak_csv_bytes']);
            $this->assertLessThan(64 * 1024 * 1024, $metrics['peak_xlsx_bytes']);
        } finally {
            @unlink($csvPath);
            @unlink($xlsxPath);
            @rmdir($tmpDir);
        }
    }

    public function test_inventory_ledger_export_all_stores_streams_all_branches_and_ingredient_code(): void
    {
        $ingredient = Ingredient::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Arabica Beans',
            'ingredient_code' => 'ING-CODE-99',
            'unit' => 'g',
            'current_stock' => 5000,
        ]);

        $ledger = app(InventoryLedgerService::class);
        $ledger->recordMovement(
            tenantId: $this->tenantA->id,
            storeId: $this->storeA1->id,
            itemType: 'product',
            itemId: $this->productA->id,
            quantityDelta: 10,
            type: StockMovementType::Adjustment,
            unitCost: 10000,
            reason: 'Store A1 Movement'
        );

        app(TenantContext::class)->runAs($this->tenantA->id, $this->storeA2->id, function () use ($ledger, $ingredient): void {
            $ledger->recordMovement(
                tenantId: $this->tenantA->id,
                storeId: $this->storeA2->id,
                itemType: 'ingredient',
                itemId: $ingredient->id,
                quantityDelta: 500,
                type: \App\Enums\IngredientStockMovementTypeEnum::GoodsReceipt,
                unitCost: 150,
                reason: '=MALICIOUS_CMD'
            );
        });

        // Stay scoped to storeA1 while exporting storeId = null (Owner All Stores mode)
        app(TenantContext::class)->setStoreId($this->storeA1->id);

        $export = new InventoryLedgerExport(now()->subHour(), now()->addHour(), storeId: null, itemType: 'all');
        $tmpCsv = tempnam(sys_get_temp_dir(), 'inv_csv_');
        $tmpXlsx = tempnam(sys_get_temp_dir(), 'inv_xlsx_').'.xlsx';

        try {
            $count = $export->streamCsv($tmpCsv);
            $this->assertSame(2, $count);

            $csv = (string) file_get_contents($tmpCsv);
            $this->assertStringContainsString('Store A1 Movement', $csv);
            $this->assertStringContainsString('ING-CODE-99', $csv);
            $this->assertStringContainsString("'=MALICIOUS_CMD", $csv);

            $xlsxCount = $export->streamXlsx($tmpXlsx);
            $this->assertSame(2, $xlsxCount);

            $reader = new Reader;
            $reader->open($tmpXlsx);
            $xlsxRows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $xlsxRows[] = $row->toArray();
                }
            }
            $reader->close();
            $this->assertCount(3, $xlsxRows); // heading + 2 data rows
        } finally {
            @unlink($tmpCsv);
            @unlink($tmpXlsx);
        }
    }

    public function test_export_jobs_extend_tenant_aware_job_implement_unique_preserve_retry_and_isolate_paths(): void
    {
        foreach ([
            ProcessInventoryLedgerExportJob::class,
            ProcessSalesReportExportJob::class,
            ProcessCustomerStatementExportJob::class,
            GenerateFinancialStatementExportJob::class,
            ProcessAnalyticsExportJob::class,
            ProcessMonthlyExportJob::class,
            ProcessMasterListExportJob::class,
        ] as $jobClass) {
            $ref = new \ReflectionClass($jobClass);
            $this->assertTrue($ref->isSubclassOf(TenantAwareJob::class), "{$jobClass} must extend TenantAwareJob.");
            $this->assertTrue($ref->implementsInterface(ShouldBeUnique::class), "{$jobClass} must implement ShouldBeUnique.");
        }

        // Verify zero ShouldAutoSize or full-sheet allBorders remain in app/Exports/*
        foreach (File::glob(app_path('Exports/*.php')) as $exportFile) {
            $contents = File::get($exportFile);
            $this->assertStringNotContainsString('ShouldAutoSize', $contents, "{$exportFile} must not use ShouldAutoSize.");
            $this->assertStringNotContainsString('allBorders', $contents, "{$exportFile} must not apply full-sheet allBorders.");
        }

        Storage::fake('local');
        DB::table('tenant_entitlement_overrides')->insert([
            ['tenant_id' => $this->tenantA->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true'],
            ['tenant_id' => $this->tenantB->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true'],
        ]);

        // ProcessInventoryLedgerExportJob defaults to OpenSpout xlsx & preserves Processing on throw until failed() runs
        $task = ExportTask::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'requested_by' => $this->ownerA->id,
            'type' => 'inventory_ledger',
            'parameters' => [
                'start' => now()->toDateString(),
                'end' => now()->toDateString(),
            ],
            'status' => ExportTaskStatus::Pending,
        ]);

        $job = new ProcessInventoryLedgerExportJob($task, $this->tenantA->id, $this->storeA1->id);
        $job->handle();

        $task->refresh();
        $this->assertSame(ExportTaskStatus::Completed, $task->status);
        $this->assertStringEndsWith('.xlsx', (string) $task->file_path);

        // Retry preservation check: failure mid-execution MUST NOT mark task Failed prematurely
        $retryTask = ExportTask::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'requested_by' => $this->ownerA->id,
            'type' => 'sales_analytics',
            'parameters' => ['start_date' => 'not-a-valid-date-@@@'],
            'status' => ExportTaskStatus::Pending,
        ]);

        $retryJob = new ProcessAnalyticsExportJob($retryTask, $this->tenantA->id, $this->storeA1->id);
        try {
            $retryJob->handle();
            $this->fail('Expected date parse failure.');
        } catch (\Throwable $e) {
            $this->assertSame(ExportTaskStatus::Processing, $retryTask->fresh()->status);
            $retryJob->failed($e);
        }

        $this->assertSame(ExportTaskStatus::Failed, $retryTask->fresh()->status);

        // Analytics job path standardization + controller prefix isolation
        $analyticsTask = ExportTask::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'requested_by' => $this->ownerA->id,
            'type' => 'sales_analytics',
            'parameters' => [
                'start_date' => now()->subDay()->toDateString(),
                'end_date' => now()->toDateString(),
                'store_id' => $this->storeA1->id,
            ],
            'status' => ExportTaskStatus::Pending,
        ]);

        (new ProcessAnalyticsExportJob($analyticsTask, $this->tenantA->id, $this->storeA1->id))->handle();
        $analyticsTask->refresh();
        $this->assertStringStartsWith("exports/tenant_{$this->tenantA->id}/", (string) $analyticsTask->file_path);

        // Hyphen-prefixed paths must return 403 even if tenant_id matched; cross-tenant RMB fails closed with 404
        $hyphenTask = ExportTask::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'requested_by' => $this->ownerA->id,
            'type' => 'sales_analytics',
            'status' => ExportTaskStatus::Completed,
            'file_path' => "exports/tenant-{$this->tenantA->id}/legacy.csv",
        ]);

        $this->actingAs($this->ownerA)
            ->getJson(route('exports.status', $hyphenTask))
            ->assertStatus(403);

        $this->actingAs($this->ownerB)
            ->getJson(route('exports.status', $analyticsTask))
            ->assertStatus(404);
    }

    public function test_master_list_worker_and_download_recheck_the_requesters_current_ability(): void
    {
        Storage::fake('local');
        $this->actingAs($this->ownerA)->withSession(['active_store_id' => $this->storeA1->id]);
        $task = ExportTask::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA1->id,
            'requested_by' => $this->ownerA->id,
            'type' => 'users_export',
            'status' => ExportTaskStatus::Pending,
        ]);
        (new ProcessMasterListExportJob($task))->handle();
        self::assertSame(ExportTaskStatus::Completed, $task->fresh()->status);
        $this->getJson(route('exports.status', $task))->assertOk();

        $managerRole = Role::create(['tenant_id' => $this->tenantA->id, 'name' => 'Manager', 'is_active' => true]);
        $this->ownerA->update(['role_id' => $managerRole->id]);
        $this->ownerA->stores()->syncWithoutDetaching([$this->storeA1->id => ['tenant_id' => $this->tenantA->id]]);
        $this->actingAs($this->ownerA->fresh());
        $this->getJson(route('exports.status', $task))->assertForbidden();
        $this->get(route('exports.download', $task))->assertForbidden();

        $pending = $task->replicate(['status', 'completed_at', 'file_path', 'file_size_bytes']);
        $pending->status = ExportTaskStatus::Pending;
        $pending->save();
        (new ProcessMasterListExportJob($pending))->handle();
        self::assertSame(ExportTaskStatus::Failed, $pending->fresh()->status);
        self::assertNull($pending->fresh()->file_path);
    }

    public function test_catalog_worker_omits_cost_fields_for_a_catalog_reader(): void
    {
        Storage::fake('local');
        $this->productA->update(['standard_cost' => '49123.45']);
        $role = Role::create(['tenant_id' => $this->tenantA->id, 'name' => 'Catalog Reader', 'is_active' => true]);
        $reader = User::factory()->create(['tenant_id' => $this->tenantA->id, 'role_id' => $role->id, 'is_active' => true]);
        $reader->stores()->attach($this->storeA1->id, ['tenant_id' => $this->tenantA->id]);
        $task = ExportTask::create([
            'tenant_id' => $this->tenantA->id, 'store_id' => $this->storeA1->id, 'requested_by' => $reader->id,
            'type' => 'products_export', 'parameters' => ['include_product_cost' => false],
            'status' => ExportTaskStatus::Pending,
        ]);
        (new ProcessMasterListExportJob($task))->handle();
        $task->refresh();
        self::assertSame(ExportTaskStatus::Completed, $task->status);
        $csv = Storage::disk('local')->get($task->file_path);
        self::assertStringContainsString('Zero OOM Latte', $csv);
        self::assertStringNotContainsString('49123.45', $csv);
    }

    public function test_legacy_finance_archive_rechecks_finance_permission_and_report_branch(): void
    {
        Storage::fake('local');
        $this->actingAs($this->ownerA)->withSession(['active_store_id' => $this->storeA1->id]);
        $path = "exports/tenant_{$this->tenantA->id}/legacy-finance.csv";
        Storage::disk('local')->put($path, 'fixture');
        $task = ExportTask::create([
            'tenant_id' => $this->tenantA->id, 'store_id' => $this->storeA1->id, 'requested_by' => $this->ownerA->id,
            'type' => 'FINANCIAL_STATEMENT', 'status' => ExportTaskStatus::Completed, 'file_path' => $path,
        ]);
        $this->get(route('exports.download', $task))->assertDownload();
        $task->update(['parameters' => ['store_id' => $this->storeA2->id]]);
        $this->getJson(route('exports.status', $task))->assertForbidden();
        $task->update(['parameters' => []]);

        $manager = Role::create(['tenant_id' => $this->tenantA->id, 'name' => 'Manager', 'is_active' => true]);
        $this->ownerA->update(['role_id' => $manager->id]);
        $this->ownerA->stores()->syncWithoutDetaching([$this->storeA1->id => ['tenant_id' => $this->tenantA->id]]);
        $this->actingAs($this->ownerA->fresh())->get(route('exports.download', $task))->assertForbidden();

        $pending = $task->replicate(['completed_at', 'file_path', 'file_size_bytes']);
        $pending->status = ExportTaskStatus::Pending;
        $pending->save();
        (new GenerateFinancialStatementExportJob($pending))->handle();
        self::assertSame(ExportTaskStatus::Failed, $pending->fresh()->status);
        self::assertNull($pending->fresh()->file_path);
    }

    public function test_sync_exports_enforce_2000_row_threshold_and_range_days_guard(): void
    {
        $this->assertSame(2000, ReportService::MAX_SYNC_EXPORT_ROWS);
        $this->assertSame(2000, ProductService::MAX_SYNC_EXPORT_ROWS);
        $this->assertSame(2000, CategoryService::MAX_SYNC_EXPORT_ROWS);
        $this->assertSame(2000, UserService::MAX_SYNC_EXPORT_ROWS);
        $this->assertSame(2000, RoleService::MAX_SYNC_EXPORT_ROWS);

        // 1. ReportService rejects ranges > 366 days
        try {
            app(ReportService::class)->exportCsv(Carbon::parse('2024-01-01'), Carbon::parse('2026-01-01'));
            $this->fail('Expected ValidationException on date range > 366 days.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('range', $e->errors());
        }

        // 2. Exceeding MAX_SYNC_EXPORT_ROWS automatically queues async ExportTask with HTTP 202 JSON
        Queue::fake();
        $now = now()->toDateTimeString();
        $rows = [];
        for ($i = 1; $i <= 2005; $i++) {
            $rows[] = [
                'tenant_id' => $this->tenantA->id,
                'category_id' => $this->categoryA->id,
                'product_code' => 'CAT-'.Str::random(5).'-'.$i,
                'product_name' => 'Bulk Product '.$i,
                'product_price' => 10000,
                'stock' => 1,
                'is_active' => true,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('products')->insert($rows);
        unset($rows);

        $this->actingAs($this->ownerA)
            ->withSession(['active_store_id' => $this->storeA1->id])
            ->getJson(route('products.export'))
            ->assertStatus(202)
            ->assertJsonPath('status', 'queued');

        Queue::assertPushed(ProcessMasterListExportJob::class);
    }
}
