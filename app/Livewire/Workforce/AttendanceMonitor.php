<?php

declare(strict_types=1);

namespace App\Livewire\Workforce;

use App\Core\Context\TenantContext;
use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Organization\Models\Store;
use App\Modules\Workforce\Enums\AttendanceStatusEnum;
use App\Modules\Workforce\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Component;
use Livewire\WithPagination;

class AttendanceMonitor extends Component
{
    use RequiresTenantContext;
    use WithPagination;

    public ?int $selectedStoreId = null;

    public string $dateFilter = '';

    public string $statusFilter = 'ALL';

    // Correction Modal
    public bool $isCorrectionModalOpen = false;

    public ?int $editingRecordId = null;

    public string $correctedClockIn = '';

    public string $correctedClockOut = '';

    public string $correctionReason = '';

    public function mount(): void
    {
        $this->dateFilter = now()->toDateString();
        $tenantContext = app(TenantContext::class);
        $tenantId = (int) $tenantContext->requireTenantId();
        $activeStoreId = $tenantContext->getStoreId();

        if ($activeStoreId !== null && Store::query()->where('tenant_id', $tenantId)->where('id', $activeStoreId)->exists()) {
            $this->selectedStoreId = $activeStoreId;

            return;
        }

        $defaultStore = Store::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        $this->selectedStoreId = $defaultStore?->id;
    }

    public function openCorrectionModal(int $recordId): void
    {
        $this->authorize('update', AttendanceRecord::class);

        $tenantId = (int) app(TenantContext::class)->requireTenantId();

        /** @var AttendanceRecord|null $record */
        $record = AttendanceRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $recordId)
            ->first();

        if (! $record) {
            return;
        }

        $this->editingRecordId = $record->id;
        $this->correctedClockIn = $record->clock_in_at->format('Y-m-d\TH:i');
        $this->correctedClockOut = $record->clock_out_at ? $record->clock_out_at->format('Y-m-d\TH:i') : '';
        $this->correctionReason = '';
        $this->isCorrectionModalOpen = true;
    }

    public function closeCorrectionModal(): void
    {
        $this->isCorrectionModalOpen = false;
    }

    public function saveCorrection(): void
    {
        $this->authorize('update', AttendanceRecord::class);

        if (! $this->editingRecordId || empty($this->correctionReason)) {
            session()->flash('error', 'Attendance correction reason is required.');

            return;
        }

        $tenantId = (int) app(TenantContext::class)->requireTenantId();

        /** @var AttendanceRecord|null $record */
        $record = AttendanceRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $this->editingRecordId)
            ->first();

        if ($record) {
            $this->authorize('update', $record);

            $record->clock_in_at = ! empty($this->correctedClockIn) ? Carbon::parse($this->correctedClockIn) : null;
            $record->clock_out_at = ! empty($this->correctedClockOut) ? Carbon::parse($this->correctedClockOut) : null;
            $prefix = (is_string($record->notes) && $record->notes !== '') ? $record->notes.' | ' : '';
            $record->notes = $prefix.'Correction: '.$this->correctionReason;
            $record->save();

            session()->flash('success', 'Attendance correction saved successfully.');
        }

        $this->isCorrectionModalOpen = false;
    }

    public function render(): View
    {
        $tenantId = (int) app(TenantContext::class)->requireTenantId();

        /** @var Collection<int, Store> $stores */
        $stores = Store::query()
            ->where('tenant_id', $tenantId)
            ->get();

        $query = AttendanceRecord::query()
            ->where('tenant_id', $tenantId)
            ->with(['employee'])
            ->orderBy('id', 'desc');

        if ($this->selectedStoreId) {
            $query->where('store_id', $this->selectedStoreId);
        }

        if (! empty($this->dateFilter)) {
            $date = Carbon::parse($this->dateFilter);
            $query->whereBetween('clock_in_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()]);
        }

        if ($this->statusFilter !== 'ALL') {
            $statusEnum = AttendanceStatusEnum::tryFrom($this->statusFilter);
            if ($statusEnum !== null) {
                $query->where('status', $statusEnum);
            }
        }

        $records = $query->paginate(15);

        $statsBase = AttendanceRecord::query()->where('tenant_id', $tenantId);
        if ($this->selectedStoreId) {
            $statsBase->where('store_id', $this->selectedStoreId);
        }
        if (! empty($this->dateFilter)) {
            $date = Carbon::parse($this->dateFilter);
            $statsBase->whereBetween('clock_in_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()]);
        }

        $totalAttendance = (clone $statsBase)->count();
        $presentCount = (clone $statsBase)->where('status', AttendanceStatusEnum::PRESENT)->count();
        $lateCount = (clone $statsBase)->where('status', AttendanceStatusEnum::LATE)->count();
        $correctedCount = (clone $statsBase)->where('status', AttendanceStatusEnum::CORRECTED)->count();

        return view('livewire.workforce.attendance-monitor', [
            'stores' => $stores,
            'records' => $records,
            'totalAttendance' => $totalAttendance,
            'presentCount' => $presentCount,
            'lateCount' => $lateCount,
            'correctedCount' => $correctedCount,
        ])->layout('layouts.app', ['title' => 'Attendance & Overtime Monitoring — Apeiron']);
    }
}
