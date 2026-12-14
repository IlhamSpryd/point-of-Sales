<?php

declare(strict_types=1);

use App\Livewire\Workforce\AttendanceMonitor;
use App\Livewire\Workforce\CommissionManager;
use App\Livewire\Workforce\EmployeeManager;
use App\Livewire\Workforce\LeaveManager;
use App\Livewire\Workforce\PayrollBatchManager;
use App\Livewire\Workforce\WorkforceScheduler;
use Illuminate\Support\Facades\Route;

/*
| The legacy route names render the same components under identical middleware.
*/

foreach (['workforce', 'hr'] as $prefix) {
    Route::middleware(['auth', 'tenant.context', 'enforce.email.verification', 'ensure.onboarding.completed', 'ability:workforce.workspace.enter'])
        ->prefix($prefix)->name("{$prefix}.")->group(function (): void {
            Route::get('/', fn () => redirect()->route('workforce.employees.index'))->name('index');
            Route::get('/employees', EmployeeManager::class)->name('employees.index');
            Route::get('/schedules', WorkforceScheduler::class)->name('schedules.index');
            Route::get('/attendance', AttendanceMonitor::class)->name('attendance.index');
            Route::get('/leaves', LeaveManager::class)->name('leaves.index');
            Route::get('/commissions', CommissionManager::class)->name('commissions.index');
            Route::get('/payroll', PayrollBatchManager::class)->name('payroll.index');
        });
}
