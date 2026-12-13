<?php

declare(strict_types=1);

use App\Livewire\Subscription\SubscriptionPortal;
use App\Modules\Organization\Controllers\ActivityLogController;
use App\Modules\Organization\Controllers\DeviceController;
use App\Modules\Organization\Controllers\OnboardingWizardController;
use App\Modules\Organization\Controllers\RoleController;
use App\Modules\Organization\Controllers\SettingController;
use App\Modules\Organization\Controllers\StoreController;
use App\Modules\Organization\Controllers\StoreSwitchController;
use App\Modules\Organization\Controllers\UserController;
use App\Modules\Organization\Controllers\UserInvitationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Settings, Tenancy & Store Administration Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant.context', 'enforce.email.verification'])->group(function () {
    // Penggantian Cabang (Store Switcher)
    Route::post('/switch-store', StoreSwitchController::class)->name('store.switch');

    // Wizard Onboarding (Step 1 & Step 2) — Hanya Owner
    Route::middleware('ability:organization.onboarding.enter')->group(function () {
        Route::get('/onboarding/business-profile', [OnboardingWizardController::class, 'businessProfile'])
            ->name('onboarding.business-profile');
        Route::post('/onboarding/business-profile', [OnboardingWizardController::class, 'storeBusinessProfile'])
            ->name('onboarding.business-profile.store');
        Route::get('/onboarding/initial-branch', [OnboardingWizardController::class, 'initialBranch'])
            ->name('onboarding.initial-branch');
        Route::post('/onboarding/initial-branch', [OnboardingWizardController::class, 'storeInitialBranch'])
            ->name('onboarding.initial-branch.store');
    });

    Route::middleware('ensure.onboarding.completed')->group(function () {
        // Toko, Pengguna, Peran, Pengaturan — Owner & Admin (ADR-NAV-009)
        Route::middleware('ability:organization.admin.enter')->group(function () {
            Route::resource('stores', StoreController::class)->except(['show']);
            Route::resource('users', UserController::class)->except(['show']);
            Route::post('roles/{role}/duplicate', [RoleController::class, 'duplicate'])->name('roles.duplicate');
            Route::resource('roles', RoleController::class)->except(['show']);

            // Undangan Karyawan
            Route::get('/users-invitations', [UserInvitationController::class, 'index'])->name('users.invitations.index');
            Route::post('/users-invitations', [UserInvitationController::class, 'store'])->name('users.invitations.store');
            Route::post('/users-invitations/{id}/resend', [UserInvitationController::class, 'resend'])->name('users.invitations.resend');
            Route::delete('/users-invitations/{id}', [UserInvitationController::class, 'revoke'])->name('users.invitations.revoke');
            Route::delete('/users-invitations/{id}/destroy', [UserInvitationController::class, 'revoke'])->name('users.invitations.destroy');

            Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
            Route::post('/settings', [SettingController::class, 'update'])->name('settings.update');
        });

        // Subscription Portal — Khusus Owner (SoD: Admin & Manager blocked)
        Route::middleware('ability:subscription.portal.enter')->group(function () {
            Route::get('/subscription', SubscriptionPortal::class)->name('subscription.portal');
        });

        // Meja & Perangkat Kasir (Devices) & Audit Logs — Owner, Admin, Manager
        Route::middleware('ability:organization.devices.enter')->group(function () {
            Route::post('devices/{device}/revoke', [DeviceController::class, 'revoke'])->name('devices.revoke');
            Route::post('devices/{device}/regenerate-token', [DeviceController::class, 'regenerateToken'])->name('devices.regenerate-token');
            Route::resource('devices', DeviceController::class);

            Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
        });
    });
});
