<?php

declare(strict_types=1);

namespace Tests\Feature\Domain2;

use App\Core\Context\TenantContext;
use App\Enums\ExportTaskStatus;
use App\Jobs\ProcessSalesReportExportJob;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\User;
use App\Modules\Reporting\Models\ExportTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SalesReportExportRetryTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Store $store;

    protected User $user;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        app(TenantContext::class)->clear();

        $this->tenant = Tenant::create([
            'name' => 'Report Tenant',
            'readiness_status' => 'active',
        ]);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Report Store',
        ]);

        $context = app(TenantContext::class);
        $context->setTenantId($this->tenant->id);
        $context->setStoreId($this->store->id);
        $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Owner', 'is_active' => true]);
        $this->user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        DB::table('tenant_entitlement_overrides')->insert([
            'tenant_id' => $this->tenant->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true',
        ]);
    }

    public function test_sales_report_export_job_executes_when_task_status_is_processing(): void
    {
        Storage::fake('local');

        // Simulate that attempt 1 already transitioned status to Processing
        $task = ExportTask::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'requested_by' => $this->user->id,
            'type' => 'sales_report',
            'parameters' => [
                'start' => now()->startOfMonth()->toDateString(),
                'end' => now()->toDateString(),
            ],
            'status' => ExportTaskStatus::Processing,
        ]);

        $job = new ProcessSalesReportExportJob($task, $this->tenant->id, $this->store->id);
        $job->handle();

        $task->refresh();
        $this->assertEquals(ExportTaskStatus::Completed, $task->status, 'Export task must complete even if starting in Processing state on retry');
        $this->assertNotNull($task->file_path);
        $this->assertNull($task->error_message);
    }
}
