<?php

declare(strict_types=1);

namespace App\Livewire\Workforce;

use App\Core\Context\TenantContext;
use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Organization\Models\Store;
use App\Modules\Workforce\Enums\EmploymentStatusEnum;
use App\Modules\Workforce\Models\Employee;
use App\Modules\Workforce\Models\ShiftTemplate;
use App\Modules\Workforce\Models\WorkSchedule;
use App\Modules\Workforce\Services\WorkforceSchedulingService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

class WorkforceScheduler extends Component
{
    use RequiresTenantContext;

    #[Locked]
    public ?int $selectedStoreId = null;

    public string $weekStartDate = '';

    // Modal state for assigning schedule
    public bool $isAssignModalOpen = false;

    #[Locked]
    public ?int $assignEmployeeId = null;

    #[Locked]
    public string $assignDate = '';

    #[Locked]
    public ?int $assignShiftTemplateId = null;

    public function mount(): void
    {
        $this->weekStartDate = now()->startOfWeek()->toDateString();
        $this->selectedStoreId = app(TenantContext::class)->getStoreId();
    }

    public function selectStore(int $storeId): void
    {
        abort_unless(in_array($storeId, app(TenantContext::class)->getAllowedStoreIds(), true), 403);
        $this->selectedStoreId = $storeId;
        $this->closeAssignModal();
    }

    public function previousWeek(): void
    {
        $this->weekStartDate = Carbon::parse($this->weekStartDate)->subWeek()->startOfWeek()->toDateString();
    }

    public function nextWeek(): void
    {
        $this->weekStartDate = Carbon::parse($this->weekStartDate)->addWeek()->startOfWeek()->toDateString();
    }

    public function openAssignModal(int $employeeId, string $date): void
    {
        $this->authorize('manage', [WorkSchedule::class, $this->selectedStoreId]);
        validator(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']])->validate();
        $tenantId = app(TenantContext::class)->requireTenantId();
        Employee::query()->where('tenant_id', $tenantId)
            ->whereIn('employment_status', [EmploymentStatusEnum::ACTIVE, EmploymentStatusEnum::ON_PROBATION])
            ->findOrFail($employeeId);

        $this->assignEmployeeId = $employeeId;
        $this->assignDate = $date;
        $this->assignShiftTemplateId = null;
        $this->isAssignModalOpen = true;
    }

    public function closeAssignModal(): void
    {
        $this->reset('isAssignModalOpen', 'assignEmployeeId', 'assignShiftTemplateId', 'assignDate');
    }

    public function selectShiftTemplate(?int $templateId): void
    {
        $this->authorize('manage', [WorkSchedule::class, $this->selectedStoreId]);
        if ($templateId !== null) {
            ShiftTemplate::query()->where('tenant_id', app(TenantContext::class)->requireTenantId())
                ->where('store_id', $this->selectedStoreId)->where('is_active', true)->findOrFail($templateId);
        }
        $this->assignShiftTemplateId = $templateId;
    }

    public function saveScheduleAssignment(WorkforceSchedulingService $service): void
    {
        $this->authorize('manage', [WorkSchedule::class, $this->selectedStoreId]);

        if (! $this->isAssignModalOpen || ! $this->assignEmployeeId || ! $this->assignShiftTemplateId || ! $this->selectedStoreId) {
            return;
        }

        $service->saveRosterAssignment(
            $this->assignEmployeeId,
            $this->selectedStoreId,
            $this->assignShiftTemplateId,
            $this->assignDate,
        );

        $this->closeAssignModal();
        session()->flash('success', 'Shift schedule updated successfully.');
    }

    public function render(): View
    {
        $context = app(TenantContext::class);
        $tenantId = $context->requireTenantId();

        /** @var Collection<int, Store> $stores */
        $stores = Store::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $context->getAllowedStoreIds())
            ->get();

        $start = Carbon::parse($this->weekStartDate)->startOfWeek();
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[] = $start->copy()->addDays($i);
        }

        /** @var Collection<int, Employee> $employees */
        $employees = Employee::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employment_status', [EmploymentStatusEnum::ACTIVE, EmploymentStatusEnum::ON_PROBATION])
            ->orderBy('full_name')
            ->get();

        $endDate = $days[6]->toDateString();

        /** @var Collection<int, WorkSchedule> $schedules */
        $schedules = WorkSchedule::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('store_id', $context->getAllowedStoreIds())
            ->where('store_id', $this->selectedStoreId)
            ->whereBetween('schedule_date', [$this->weekStartDate, $endDate])
            ->with(['shiftTemplate'])
            ->get();

        /** @var Collection<int, ShiftTemplate> $shiftTemplates */
        $shiftTemplates = ShiftTemplate::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('store_id', $context->getAllowedStoreIds())
            ->where('store_id', $this->selectedStoreId)
            ->where('is_active', true)
            ->get();

        return view('livewire.workforce.workforce-scheduler', [
            'stores' => $stores,
            'days' => $days,
            'employees' => $employees,
            'schedules' => $schedules,
            'shiftTemplates' => $shiftTemplates,
            'totalScheduledEmployees' => $employees->count(),
            'totalAssignedShifts' => $schedules->count(),
            'totalShiftTemplates' => $shiftTemplates->count(),
            'totalStores' => $stores->count(),
        ])->layout('layouts.app', ['title' => 'Workforce Rostering & Shift Scheduling — Apeiron']);
    }
}
