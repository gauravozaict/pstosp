<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAppUninstalledJob;
use App\Support\ShopifyHmac;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AppUninstalledWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $secret = (string) config('shopify.api_secret');
        if ($secret === '') {
            return response()->json(['message' => 'App not configured.'], 500);
        }

        $raw = (string) $request->getContent();
        $hmac = $request->header('X-Shopify-Hmac-Sha256');
        $shopDomain = (string) $request->header('X-Shopify-Shop-Domain', '');

        if (!ShopifyHmac::verifyWebhook($raw, $secret, is_string($hmac) ? $hmac : null)) {
            Log::warning('App uninstalled webhook HMAC verification failed', [
                'shop' => $shopDomain,
            ]);
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        if ($shopDomain === '') {
            return response()->json(['message' => 'Missing shop domain.'], 400);
        }

        ProcessAppUninstalledJob::dispatch($shopDomain);

        return response()->json(['ok' => true], 200);
    }
}
