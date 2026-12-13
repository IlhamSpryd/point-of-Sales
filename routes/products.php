<?php

declare(strict_types=1);

use App\Modules\Catalog\Controllers\BrandController;
use App\Modules\Catalog\Controllers\CategoryController;
use App\Modules\Catalog\Controllers\ProductController;
use App\Modules\Catalog\Controllers\StoreProductAssortmentController;
use App\Modules\Catalog\Controllers\TaxClassController;
use App\Modules\Catalog\Controllers\UnitOfMeasureController;
use App\Modules\Pricing\Controllers\PriceListController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Products & Catalog Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant.context', 'enforce.email.verification', 'ensure.onboarding.completed'])->group(function () {
    Route::middleware('ability:catalog.workspace.enter')->group(function () {
        Route::post('products/import', [ProductController::class, 'import'])->name('products.import');
        Route::post('products/bulk-update', [ProductController::class, 'bulkUpdate'])->name('products.bulk-update');
        Route::get('products/export', [ProductController::class, 'export'])->name('products.export');
        Route::delete('products/{product}/media/{media}', [ProductController::class, 'destroyMedia'])->name('products.media.destroy');
        Route::post('products/{product}/media/{media}/set-primary', [ProductController::class, 'setPrimaryMedia'])->name('products.media.set-primary');
        Route::resource('products', ProductController::class)->except(['show']);

        Route::get('categories/export', [CategoryController::class, 'export'])->name('categories.export');
        Route::resource('categories', CategoryController::class)->except(['show']);

        Route::resource('brands', BrandController::class)->except(['create', 'edit', 'show']);
        Route::resource('units-of-measure', UnitOfMeasureController::class)->except(['create', 'edit', 'show']);
        Route::resource('tax-classes', TaxClassController::class)->except(['create', 'edit', 'show']);
        Route::resource('price-lists', PriceListController::class)->except(['show']);

        Route::middleware('enforce.entitlement:multi_branch_assortment')->group(function () {
            Route::get('assortments', [StoreProductAssortmentController::class, 'index'])->name('assortments.index');
            Route::post('assortments', [StoreProductAssortmentController::class, 'update'])->name('assortments.update');
        });
    });
});
