<?php

use App\Http\Controllers\ShopifyWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('webhooks/shopify')->group(function () {
    Route::post('bulk-finish', [ShopifyWebhookController::class, 'handleBulkOperationFinish'])
        ->middleware('shopify.webhook')
        ->name('webhooks.shopify.bulk-finish');
});
