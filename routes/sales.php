<?php

declare(strict_types=1);

use App\Livewire\ChannelMappingManager;
use App\Livewire\Kasir\CreateOrder;
use App\Livewire\Kds\Board;
use App\Livewire\Sales\AccountsReceivableManager;
use App\Livewire\Sales\QuotationManager;
use App\Livewire\Sales\ReturnCreditNoteManager;
use App\Livewire\Sales\SalesOrderManager;
use App\Modules\Sales\Controllers\MidtransNotificationController;
use App\Modules\Sales\Controllers\OfflineOrderSyncController;
use App\Modules\Sales\Controllers\QzTraySigningController;
use App\Modules\Sales\Controllers\ShiftController;
use App\Modules\Sales\Controllers\TableController;
use App\Modules\Sales\Controllers\TransactionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sales & Cashier Routes
|--------------------------------------------------------------------------
*/

// Webhook Midtrans (server-to-server, TANPA CSRF & TANPA auth)
Route::post('/midtrans/notification', [MidtransNotificationController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('midtrans.notification');

Route::middleware(['auth', 'tenant.context', 'enforce.email.verification', 'ensure.onboarding.completed'])->group(function () {
    // Kasir POS & Waiter Order Terminal
    Route::middleware('ability:sales.pos.enter')->group(function () {
        Route::get('/transaction', CreateOrder::class)->name('transaction.create');
        Route::redirect('/kasir', '/transaction', 301);
        Route::post('/transaction', [TransactionController::class, 'store'])->name('transaction.store');
        Route::get('/transaction/receipt/{orderCode}', [TransactionController::class, 'receipt'])->name('transaction.receipt');
        Route::post('/api/orders/{order_number}/sync-status', [TransactionController::class, 'syncMidtrans'])->name('api.order.sync-status');
        Route::get('/api/orders/{order_number}/print-payload', [TransactionController::class, 'printPayload'])->name('api.order.print-payload');
        Route::get('/api/orders/{order_number}/print-kitchen-payload', [TransactionController::class, 'printKitchenPayload'])->name('api.order.print-kitchen-payload');
        Route::post('/api/v1/pos/sync-offline-orders', [OfflineOrderSyncController::class, 'sync'])->name('api.v1.pos.sync-offline-orders');
        Route::post('/pos/offline/sync', [OfflineOrderSyncController::class, 'sync'])->name('pos.offline.sync');

        Route::get('/qz/certificate', [QzTraySigningController::class, 'certificate'])->name('qz.certificate');
        Route::post('/qz/sign', [QzTraySigningController::class, 'sign'])->name('qz.sign');
    });

    // Dapur (KDS)
    Route::middleware(['ability:sales.kds.enter', 'vertical:fnb'])->group(function () {
        Route::get('/kds', Board::class)->name('kds.index');
    });

    // Shift Kasir
    Route::middleware('ability:sales.shifts.enter')->group(function () {
        Route::get('/shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::post('/shifts/open', [ShiftController::class, 'open'])->name('shifts.open');
        Route::post('/shifts/{shift}/close', [ShiftController::class, 'close'])->name('shifts.close');
        Route::post('/shifts/{shift}/movement', [ShiftController::class, 'recordCashMovement'])->name('shifts.movement');
        Route::post('/shifts/{shift}/handover', [ShiftController::class, 'initiateHandover'])->name('shifts.handover');
        Route::post('/shifts/handover/{handoverId}/accept', [ShiftController::class, 'acceptHandover'])->name('shifts.handover.accept');
        Route::post('/shifts/handover/{handoverId}/cancel', [ShiftController::class, 'cancelHandover'])->name('shifts.handover.cancel');
        Route::post('/shifts/{shift}/force-close', [ShiftController::class, 'forceClose'])->name('shifts.force-close');
        Route::get('/shifts/{shift}', [ShiftController::class, 'show'])->name('shifts.show');
    });

    // Riwayat Pesanan — Waiter (Order-Only mode, OQ-09) sees history but is
    // excluded from void/return: those are segregated duties handled by the
    // OrderPolicy and by the dedicated role groups below.
    Route::middleware('ability:sales.history.enter')->group(function () {
        Route::get('/orders', [TransactionController::class, 'index'])->name('orders.index');
        Route::get('/orders/{orderNumber}', [TransactionController::class, 'show'])->name('orders.show');
        Route::post('/orders/{orderNumber}/handover', [TransactionController::class, 'confirmHandover'])->name('orders.confirm-handover');
    });

    Route::middleware('ability:sales.order_corrections.enter')->group(function () {
        Route::post('/orders/{orderNumber}/void', [TransactionController::class, 'void'])->name('orders.void');
        Route::post('/orders/{orderNumber}/return', [TransactionController::class, 'returnAndRefund'])->name('orders.return');
    });

    // Meja Resto & QR Token (POS / Dine-In Tables)
    Route::middleware(['ability:sales.tables.enter', 'vertical:fnb', 'enforce.entitlement:table_management'])->group(function () {
        Route::post('tables/{table}/rotate-qr', [TableController::class, 'rotateQr'])->name('tables.rotate-qr');
        Route::post('tables/{table}/release', [TableController::class, 'release'])->name('tables.release');
        Route::post('tables/{table}/regenerate-token', [TableController::class, 'regenerateToken'])->name('tables.regenerate-token');
        Route::post('tables/{table}/move', [TableController::class, 'move'])->name('tables.move');
        Route::post('tables/{table}/merge', [TableController::class, 'merge'])->name('tables.merge');
        Route::resource('tables', TableController::class);
    });

    // Channel Mapping Manager (Omnichannel)
    Route::middleware(['ability:integration.channels.enter', 'enforce.entitlement:omnichannel'])->group(function () {
        Route::get('/integrations/channel-mapping', ChannelMappingManager::class)->name('integrations.channel-mapping');
        Route::get('/integrations/ofd-channels', \App\Livewire\Integration\OfdChannelConfigManager::class)
            ->middleware('vertical:fnb')
            ->name('integrations.ofd-channels');
    });

    // B2B Sales, Quotations, Sales Orders & Accounts Receivable (AR)
    Route::middleware('ability:sales.b2b.enter')->group(function () {
        Route::get('/sales/quotations', QuotationManager::class)->name('sales.quotations.index');
        Route::get('/sales/orders', SalesOrderManager::class)->name('sales.orders.index');
        Route::get('/sales/invoices', AccountsReceivableManager::class)->name('sales.invoices.index');
        Route::get('/sales/returns', ReturnCreditNoteManager::class)->name('sales.returns.index');
    });
});
