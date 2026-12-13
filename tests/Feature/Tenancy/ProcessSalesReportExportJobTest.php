<?php

namespace Tests\Feature\Tenancy;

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
use RuntimeException;
use Tests\TestCase;

class ProcessSalesReportExportJobTest extends TestCase
{
    use RefreshDatabase;

    private $tenantA;

    private $tenantB;

    private $userA;

    private $taskA;

    protected function afterSubclassSetUp(): void
    {
        parent::afterSubclassSetUp();

        app(TenantContext::class)->runWithoutTenant(function () {
            $this->tenantA = Tenant::forceCreate(['name' => 'Tenant A']);
            $this->tenantB = Tenant::forceCreate(['name' => 'Tenant B']);
            $storeA = Store::forceCreate(['tenant_id' => $this->tenantA->id, 'name' => 'Store A']);
            $role = Role::forceCreate(['tenant_id' => $this->tenantA->id, 'name' => 'Owner', 'is_active' => true]);
            DB::table('tenant_entitlement_overrides')->insert([
                'tenant_id' => $this->tenantA->id, 'feature_code' => 'async_export', 'feature_type' => 'feature', 'value' => 'true',
            ]);

            $this->userA = User::forceCreate([
                'tenant_id' => $this->tenantA->id,
                'role_id' => $role->id,
                'name' => 'User A',
                'email' => 'a@test.com',
                'password' => bcrypt('password'),
                'is_active' => true,
            ]);

            $this->taskA = ExportTask::forceCreate([
                'tenant_id' => $this->tenantA->id,
                'store_id' => $storeA->id,
                'requested_by' => $this->userA->id,
                'type' => 'sales_report',
                'parameters' => ['start' => '2023-01-01', 'end' => '2023-01-31'],
                'status' => ExportTaskStatus::Pending,
            ]);
        });
    }

    public function test_job_processes_successfully_with_valid_tenant_id()
    {
        Storage::fake('local');
        $job = new ProcessSalesReportExportJob($this->taskA, $this->tenantA->id);
        $job->handle();

        $this->taskA->refresh();
        $this->assertEquals(ExportTaskStatus::Completed, $this->taskA->status);
        Storage::disk('local')->assertExists($this->taskA->file_path);
    }

    public function test_job_fails_if_tenant_id_is_missing()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TenantAwareJob requires a positive tenant ID');

        // Pass 0 as tenantId -> TenantAwareJob rejects non-positive tenant IDs fail-closed at instantiation
        $job = new ProcessSalesReportExportJob($this->taskA, 0);
        $job->handle();
    }

    public function test_job_fails_if_tenant_id_mismatches_task_tenant_id()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tenant ID mismatch between job and task.');

        // Pass Tenant B's ID to process Tenant A's task
        $job = new ProcessSalesReportExportJob($this->taskA, $this->tenantB->id);
        $job->handle();
    }
}
