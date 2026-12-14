<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OfdPayoutSettlementController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/ofd/{provider}/payouts/settled', OfdPayoutSettlementController::class)
    ->whereIn('provider', ['grabfood', 'gofood'])
    ->middleware(['throttle:120,1', 'auth:sanctum', 'tenant.context'])
    ->name('api.v1.ofd.payouts.settled');
