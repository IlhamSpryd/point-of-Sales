<?php

declare(strict_types=1);

namespace Tests\Feature\Workforce;

use App\Livewire\Workforce\EmployeeManager;
use App\Livewire\Workforce\WorkforceScheduler;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\User;
use App\Modules\Workforce\Models\Department;
use App\Modules\Workforce\Models\Employee;
use App\Modules\Workforce\Models\JobTitle;
use App\Modules\Workforce\Models\ShiftTemplate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkforceSchedulerAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_workforce_viewer_cannot_save_schedule_from_livewire(): void
    {
        $role = Role::create([
            'tenant_id' => $this->defaultTenant->id,
            'name' => 'Manager',
            'permissions' => ['hr.employees.view'],
        ]);
        $viewer = User::factory()->create(['tenant_id' => $this->defaultTenant->id, 'role_id' => $role->id]);

        Livewire::actingAs($viewer)->test(WorkforceScheduler::class)->assertOk()
            ->call('saveScheduleAssignment')->assertForbidden();
    }

    public function test_scheduler_actions_accept_allowed_branch_and_template_without_property_updates(): void
    {
        $tenantId = $this->defaultTenant->id;
        $role = Role::create(['tenant_id' => $tenantId, 'name' => 'Manager', 'permissions' => ['hr.schedules.manage']]);
        $manager = User::factory()->create(['tenant_id' => $tenantId, 'role_id' => $role->id]);
        $manager->stores()->attach($this->defaultStore->id, ['tenant_id' => $tenantId]);
        $otherStore = Store::create(['tenant_id' => $tenantId, 'name' => 'Restricted branch']);
        $department = Department::create(['tenant_id' => $tenantId, 'department_code' => 'OPS', 'name' => 'Operations']);
        $jobTitle = JobTitle::create(['tenant_id' => $tenantId, 'department_id' => $department->id, 'title_code' => 'STAFF', 'name' => 'Staff']);
        $employee = Employee::create([
            'tenant_id' => $tenantId,
            'department_id' => $department->id,
            'job_title_id' => $jobTitle->id,
            'employee_number' => 'ROSTER-01',
            'full_name' => 'Roster employee',
            'phone_number' => '081234567890',
            'hire_date' => now()->toDateString(),
            'employment_status' => 'ACTIVE',
            'employment_type' => 'PERMANENT',
            'gender' => 'MALE',
            'marital_status' => 'SINGLE',
            'religion' => 'ISLAM',
        ]);
        $template = ShiftTemplate::create([
            'tenant_id' => $tenantId,
            'store_id' => $this->defaultStore->id,
            'shift_code' => 'AM',
            'name' => 'Morning',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
        ]);
        $date = now()->startOfWeek()->toDateString();

        Livewire::actingAs($manager)->test(WorkforceScheduler::class)->assertOk()
            ->call('selectStore', $this->defaultStore->id)
            ->call('openAssignModal', $employee->id, $date)
            ->call('selectShiftTemplate', $template->id)
            ->call('saveScheduleAssignment')
            ->assertHasNoErrors()
            ->assertSet('isAssignModalOpen', false)
            ->call('selectStore', $otherStore->id)->assertForbidden();

        $this->assertDatabaseHas('work_schedules', [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'shift_template_id' => $template->id,
            'store_id' => $this->defaultStore->id,
            'schedule_date' => $date,
        ]);
    }

    #[DataProvider('lockedProperties')]
    public function test_workforce_targets_cannot_be_updated_as_properties(string $component, string $property): void
    {
        $owner = User::factory()->create([
            'tenant_id' => $this->defaultTenant->id,
            'role_id' => Role::create(['tenant_id' => $this->defaultTenant->id, 'name' => 'Owner'])->id,
        ]);

        $component = Livewire::actingAs($owner)->test($component)->assertOk();
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set($property, 123);
    }

    public static function lockedProperties(): array
    {
        return [
            [WorkforceScheduler::class, 'selectedStoreId'],
            [WorkforceScheduler::class, 'assignEmployeeId'],
            [WorkforceScheduler::class, 'assignShiftTemplateId'],
            [EmployeeManager::class, 'editingEmployeeId'],
        ];
    }
}
