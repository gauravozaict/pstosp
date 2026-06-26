<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\CategoryMigrationController;
use App\Http\Controllers\Api\ManufacturerMigrationController;
use App\Http\Controllers\Api\MigrationController;
use App\Http\Controllers\Api\MigrationRunReportController;
use App\Http\Controllers\Api\CustomerMigrationController;
use App\Http\Controllers\Api\NewsletterMigrationController;
use App\Http\Controllers\Api\OrderMigrationController;
use App\Http\Controllers\Api\UrlRedirectMigrationController;
use App\Http\Controllers\Api\QueueHealthController;
use App\Http\Controllers\Api\StateMappingController;
use App\Http\Controllers\Api\OrderStatusMappingController;
use App\Http\Controllers\Api\CustomerGroupMappingController;
use App\Http\Controllers\Api\AssignmentController;
use App\Http\Controllers\Api\ShopifyController;
use App\Http\Controllers\Api\DiscountMigrationController;
use App\Http\Controllers\Api\PrestashopConnectionController;
use App\Http\Controllers\Api\MarketMigrationController;

Route::middleware(['shopify.session_token'])->group(function () {
    Route::middleware(['throttle:api'])->group(function () {
        Route::get('/me', [ShopifyController::class, 'me']);
        Route::get('/shopify/locations', [ShopifyController::class, 'locations']);
        Route::post('/shopify/location', [ShopifyController::class, 'saveLocation']);

        Route::get('/queue/health', [QueueHealthController::class, 'show']);

        Route::get('/prestashop-connection', [PrestashopConnectionController::class, 'show']);
        Route::post('/prestashop-connection', [PrestashopConnectionController::class, 'store']);
        Route::get('/prestashop-languages', [PrestashopConnectionController::class, 'languages']);
        Route::get('/prestashop-shops', [PrestashopConnectionController::class, 'shops']);

        Route::get('/state-mappings', [StateMappingController::class, 'show']);
        Route::post('/state-mappings', [StateMappingController::class, 'store']);

        Route::get('/order-statuses', [OrderStatusMappingController::class, 'index']);
        Route::post('/order-statuses/mappings', [OrderStatusMappingController::class, 'store']);

        Route::get('/customer-groups', [CustomerGroupMappingController::class, 'index']);
        Route::post('/customer-groups/mappings', [CustomerGroupMappingController::class, 'store']);

        Route::get('/assignments/entities', [AssignmentController::class, 'entities']);
        Route::post('/assignments/mappings', [AssignmentController::class, 'saveMappings']);
    });

    Route::middleware(['throttle:migration'])->group(function () {
        Route::get('/migration/runs/{run}/report', [MigrationRunReportController::class, 'download']);
        Route::get('/migration/runs/{run}/report-pdf', [MigrationRunReportController::class, 'downloadPdf']);

        Route::prefix('migration/categories')->group(function () {
            Route::post('/preview', [CategoryMigrationController::class, 'preview']);
            Route::get('/status', [CategoryMigrationController::class, 'status']);
            Route::post('/start', [CategoryMigrationController::class, 'start']);
            Route::post('/cancel', [CategoryMigrationController::class, 'cancel']);
        });

        Route::prefix('migration/manufacturers')->group(function () {
            Route::post('/preview', [ManufacturerMigrationController::class, 'preview']);
            Route::get('/status', [ManufacturerMigrationController::class, 'status']);
            Route::post('/start', [ManufacturerMigrationController::class, 'start']);
            Route::post('/cancel', [ManufacturerMigrationController::class, 'cancel']);
        });

        Route::prefix('migration/products')->group(function () {
            Route::post('/preview', [MigrationController::class, 'preview']);
            Route::post('/preview-filtered', [MigrationController::class, 'previewFiltered']);
            Route::get('/status', [MigrationController::class, 'status']);
            Route::post('/start', [MigrationController::class, 'start']);
            Route::post('/start-filtered', [MigrationController::class, 'startFiltered']);
            Route::post('/cancel', [MigrationController::class, 'cancel']);
        });

        Route::prefix('migration/customers')->group(function () {
            Route::get('/preview', [CustomerMigrationController::class, 'preview']);
            Route::post('/preview', [CustomerMigrationController::class, 'preview']);
            Route::post('/preview-filtered', [CustomerMigrationController::class, 'previewFiltered']);
            Route::get('/status', [CustomerMigrationController::class, 'status']);
            Route::post('/start', [CustomerMigrationController::class, 'start']);
            Route::post('/start-filtered', [CustomerMigrationController::class, 'startFiltered']);
            Route::post('/cancel', [CustomerMigrationController::class, 'cancel']);
        });

        Route::prefix('migration/orders')->group(function () {
            Route::get('/preview', [OrderMigrationController::class, 'preview']);
            Route::post('/preview', [OrderMigrationController::class, 'preview']);
            Route::post('/preview-filtered', [OrderMigrationController::class, 'previewFiltered']);
            Route::get('/status', [OrderMigrationController::class, 'status']);
            Route::post('/start', [OrderMigrationController::class, 'start']);
            Route::post('/start-filtered', [OrderMigrationController::class, 'startFiltered']);
            Route::post('/cancel', [OrderMigrationController::class, 'cancel']);
        });

        Route::prefix('migration/newsletter')->group(function () {
            Route::get('/preview', [NewsletterMigrationController::class, 'preview']);
            Route::post('/preview', [NewsletterMigrationController::class, 'preview']);
            Route::get('/status', [NewsletterMigrationController::class, 'status']);
            Route::post('/start', [NewsletterMigrationController::class, 'start']);
            Route::post('/cancel', [NewsletterMigrationController::class, 'cancel']);
        });

        Route::prefix('migration/discounts')->group(function () {
            Route::post('/preview', [DiscountMigrationController::class, 'preview']);
            Route::get('/status', [DiscountMigrationController::class, 'status']);
            Route::post('/start', [DiscountMigrationController::class, 'start']);
            Route::post('/cancel', [DiscountMigrationController::class, 'cancel']);
        });

        Route::prefix('migration/url-redirects')->group(function () {
            Route::post('/preview', [UrlRedirectMigrationController::class, 'preview']);
            Route::get('/status', [UrlRedirectMigrationController::class, 'status']);
            Route::post('/start', [UrlRedirectMigrationController::class, 'start']);
            Route::post('/cancel', [UrlRedirectMigrationController::class, 'cancel']);
            Route::get('/download-csv', [UrlRedirectMigrationController::class, 'downloadMappingsCsv']);
            Route::get('/mappings', [UrlRedirectMigrationController::class, 'listMappings']);
            Route::get('/mappings/export', [UrlRedirectMigrationController::class, 'exportMappings']);
            Route::post('/mappings/import', [UrlRedirectMigrationController::class, 'importMappings']);
            Route::delete('/mappings/{id}', [UrlRedirectMigrationController::class, 'deleteMapping']);
        });

        Route::prefix('migration/markets')->group(function () {
            Route::get('/preview', [MarketMigrationController::class, 'preview']);
            Route::post('/preview', [MarketMigrationController::class, 'preview']);
            Route::get('/status', [MarketMigrationController::class, 'status']);
            Route::post('/start', [MarketMigrationController::class, 'start']);
            Route::post('/cancel', [MarketMigrationController::class, 'cancel']);
        });
    });
});
