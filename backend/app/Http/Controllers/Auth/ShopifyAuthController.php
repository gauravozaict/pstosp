<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\Shopify\ShopifyOAuthStateStore;
use App\Services\Shopify\ShopifyScopeChecker;
use App\Services\Shopify\ShopifyWebhookRegistrar;
use App\Support\ShopifyHmac;
use App\Support\ViteManifest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use GuzzleHttp\Client;

class ShopifyAuthController extends Controller
{
    private ShopifyWebhookRegistrar $webhookRegistrar;

    public function __construct(ShopifyWebhookRegistrar $webhookRegistrar)
    {
        $this->webhookRegistrar = $webhookRegistrar;
    }

    public function redirectToShopify(Request $request)
    {
        $shop = (string) $request->query('shop', '');
        if (!$this->isValidShopDomain($shop)) {
            return response()->json(['message' => 'Invalid shop.'], 422);
        }

        $host = (string) $request->query('host', '');

        $state = Str::random(32);
        app(ShopifyOAuthStateStore::class)->put($state, $shop, $host);

        $params = http_build_query([
            'client_id' => config('shopify.api_key'),
            'scope' => implode(',', config('shopify.scopes')),
            'redirect_uri' => config('shopify.app_url').'/auth/shopify/callback',
            'state' => $state,
        ]);

        return redirect()->away('https://'.$shop.'/admin/oauth/authorize?'.$params);
    }

    public function handleCallback(Request $request)
    {
        $secret = (string) config('shopify.api_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Shopify secret not configured.'], 500);
        }

        $shop = (string) $request->query('shop', '');
        $hmac = $request->query('hmac');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        if (!$this->isValidShopDomain($shop)) {
            return response()->json(['message' => 'Invalid shop.'], 422);
        }

        if (!ShopifyHmac::verifyQuery($request->query(), $secret, is_string($hmac) ? $hmac : null)) {
            return response()->json(['message' => 'Invalid HMAC.'], 401);
        }

        $oauthContext = app(ShopifyOAuthStateStore::class)->pull($state);

        if ($oauthContext === null || $oauthContext['shop'] !== $shop) {
            Log::warning('Shopify OAuth callback state mismatch', [
                'shop' => $shop,
                'state_present' => $state !== '',
            ]);

            return $this->oauthErrorResponse(
                $shop,
                'Authorization session expired or invalid. Please open the app again from Shopify Admin to retry.'
            );
        }

        $expectedHost = $oauthContext['host'];

        if ($code === '') {
            return response()->json(['message' => 'Missing OAuth code.'], 422);
        }

        $client = new Client(['timeout' => 60]);

        try {
            $res = $client->post('https://'.$shop.'/admin/oauth/access_token', [
                'json' => [
                    'client_id' => config('shopify.api_key'),
                    'client_secret' => $secret,
                    'code' => $code,
                ],
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Shopify token exchange failed', [
                'shop' => $shop,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['message' => 'Token exchange failed.'], 502);
        }

        $payload = json_decode((string) $res->getBody(), true);
        $token = is_array($payload) ? ($payload['access_token'] ?? null) : null;
        $scopes = is_array($payload) ? ($payload['scope'] ?? null) : null;

        if (!is_string($token) || $token === '') {
            return response()->json(['message' => 'Missing access token.'], 502);
        }

        $existingShop = Shop::query()->where('shop_domain', $shop)->first();
        $scopeChecker = app(ShopifyScopeChecker::class);
        $mergedScopes = $scopeChecker->mergeScopes($existingShop ?? new Shop(['scopes' => '']), $scopes);

        $shopModel = Shop::query()->updateOrCreate(
            ['shop_domain' => $shop],
            [
                'access_token' => $token,
                'scopes' => $mergedScopes,
                'installed_at' => now(),
                'uninstalled_at' => null,
            ]
        );

        Log::info('Shopify OAuth completed', [
            'shop' => $shop,
            'scopes_from_token' => is_string($scopes) ? $scopes : null,
            'scopes_merged' => $mergedScopes,
            'missing_after_merge' => $scopeChecker->missingScopes($shopModel),
        ]);

        $this->webhookRegistrar->registerComplianceWebhooks($shopModel);

        $appBase = rtrim((string) config('shopify.app_url'), '/');
        $redirect = $appBase.'/app?shop='.urlencode($shop);
        if ($expectedHost !== '') {
            $redirect .= '&host='.urlencode($expectedHost);
        }

        return redirect()->away($redirect);
    }

    public function app(Request $request)
    {
        $shop = (string) $request->query('shop', '');
        if (!$this->isValidShopDomain($shop)) {
            return response()->json(['message' => 'Invalid shop.'], 422);
        }

        $host = (string) $request->query('host', '');

        $apiKey = (string) config('shopify.api_key');
        if ($apiKey === '') {
            return response()->json(['message' => 'Shopify API key not configured.'], 500);
        }

        $appUrl = (string) config('shopify.app_url');
        $cssTags = '';

        $adminJs = '';
        $viteHead = '';
        $devUrl = env('ADMIN_DEV_URL');
        if (app()->environment('local') && is_string($devUrl) && $devUrl !== '') {
            $adminJs = rtrim($devUrl, '/').'/admin/src/main.jsx';
            $base = rtrim($devUrl, '/');
            $viteHead = '
    <script type="module" src="'.$base.'/admin/@vite/client"></script>
    <script type="module">
      import RefreshRuntime from "'.$base.'/admin/@react-refresh"
      RefreshRuntime.injectIntoGlobalHook(window)
      window.$RefreshReg$ = () => {}
      window.$RefreshSig$ = () => (type) => type
      window.__vite_plugin_react_preamble_installed__ = true
    </script>';
        }

        if ($adminJs === '') {
            $manifestPath = public_path('admin/.vite/manifest.json');
            $entry = ViteManifest::entry($manifestPath, 'index.html', '/admin');
            foreach ($entry['css'] as $href) {
                $cssTags .= '<link rel="stylesheet" href="'.e($href).'" />';
            }
            $adminJs = $entry['js'];
        }

        if ($adminJs === '') {
            return response()->json(['message' => 'Admin UI not configured. Set ADMIN_DEV_URL (dev) or build admin assets (prod).'], 500);
        }

        $html = <<<'HTML'
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="shopify-api-key" content="__API_KEY__" />
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>ICTECH P2S Migrator</title>
    __VITE_HEAD__
    __CSS_TAGS__
  </head>
  <body>
    <div id="root"></div>
    <script>
      window.__APP_CONFIG__ = {
        apiKey: '__API_KEY__',
        shop: '__SHOP__',
        host: '__HOST__',
        appUrl: '__APP_URL__'
      };
    </script>
    <script type="module" src="__ADMIN_ENTRY__"></script>
  </body>
</html>
HTML;

        $html = str_replace('__API_KEY__', e($apiKey), $html);
        $html = str_replace('__SHOP__', e($shop), $html);
        $html = str_replace('__HOST__', e($host), $html);
        $html = str_replace('__APP_URL__', e($appUrl), $html);
        $html = str_replace('__ADMIN_ENTRY__', e($adminJs), $html);
        $html = str_replace('__VITE_HEAD__', $viteHead, $html);
        $html = str_replace('__CSS_TAGS__', $cssTags, $html);

        return response($html, 200)->header('Content-Type', 'text/html');
    }

    private function isValidShopDomain(string $shop): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9\-]*\.myshopify\.com$/i', $shop);
    }

    private function oauthErrorResponse(string $shop, string $message)
    {
        $retry = rtrim((string) config('shopify.app_url'), '/').'/auth/shopify?shop='.urlencode($shop);
        $host  = (string) request()->query('host', '');
        if ($host !== '') {
            $retry .= '&host='.urlencode($host);
        }

        if (request()->expectsJson()) {
            return response()->json([
                'message' => $message,
                'retry_url' => $retry,
            ], 401);
        }

        $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $safeRetry   = htmlspecialchars($retry, ENT_QUOTES, 'UTF-8');

        return response(
            '<!doctype html><html><head><meta charset="utf-8"><title>Authorization</title></head><body>'
            .'<p>'.$safeMessage.'</p>'
            .'<p><a href="'.$safeRetry.'">Try again</a></p>'
            .'</body></html>',
            401
        )->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
