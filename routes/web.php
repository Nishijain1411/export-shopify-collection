<?php

use App\Http\Controllers\ShopifyDashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ShopifyDashboardController::class, 'index'])->name('shopify.dashboard');

Route::prefix('shopify')->group(function () {
    Route::get('/', [ShopifyDashboardController::class, 'index']);
    Route::post('/export', [ShopifyDashboardController::class, 'export'])->name('shopify.export');
    Route::post('/import', [ShopifyDashboardController::class, 'import'])->name('shopify.import');
    Route::get('/csv/{filename}', [ShopifyDashboardController::class, 'downloadCsv'])
        ->where('filename', '[A-Za-z0-9._-]+')
        ->name('shopify.csv.download');
});
