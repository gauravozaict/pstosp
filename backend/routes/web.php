<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\ShopifyAuthController;
use App\Http\Controllers\Webhooks\ComplianceWebhookController;
use App\Http\Controllers\Webhooks\AppUninstalledWebhookController;

Route::get('/', function () {
    return redirect()->to('/app'.(request()->getQueryString() ? ('?'.request()->getQueryString()) : ''));
});

Route::get('/auth/shopify', [ShopifyAuthController::class, 'redirectToShopify']);
Route::get('/auth/shopify/callback', [ShopifyAuthController::class, 'handleCallback']);

Route::get('/app', [ShopifyAuthController::class, 'app']);

Route::view('/privacy', 'pages.privacy');
Route::view('/terms', 'pages.terms');

Route::post('/webhooks/compliance', [ComplianceWebhookController::class, 'handle']);
Route::post('/webhooks/uninstalled', [AppUninstalledWebhookController::class, 'handle']);









