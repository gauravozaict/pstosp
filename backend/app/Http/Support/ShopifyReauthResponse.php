<?php

namespace App\Http\Support;

use App\Models\Shop;
use App\Services\Shopify\ShopifyScopeChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopifyReauthResponse
{
    public static function build(
        Request $request,
        Shop $shop,
        string $message,
        ?array $errors = null,
        ?array $missingScopes = null
    ): JsonResponse {
        $missingScopes ??= app(ShopifyScopeChecker::class)->missingScopes($shop);

        return response()->json([
            'message' => $message,
            'reauth_url' => self::reauthUrl($request, $shop),
            'missing_scopes' => $missingScopes,
            'errors' => $errors,
        ], 403);
    }

    public static function reauthUrl(Request $request, Shop $shop): string
    {
        $baseUrl = rtrim((string) config('shopify.app_url'), '/');
        $host    = (string) $request->query('host', '');
        $url     = $baseUrl.'/auth/shopify?shop='.urlencode($shop->shop_domain);
        if ($host !== '') {
            $url .= '&host='.urlencode($host);
        }

        return $url;
    }

    /**
     * @param  array{data?: mixed, errors?: mixed}  $res
     */
    public static function fromGraphqlResponse(Request $request, Shop $shop, array $res): ?JsonResponse
    {
        $errors = $res['errors'] ?? null;
        if (! is_array($errors) || count($errors) === 0) {
            return null;
        }

        $firstCode = (string) data_get($errors, '0.extensions.code', '');
        $firstMsg  = strtolower((string) data_get($errors, '0.message', ''));
        $firstStatus = (int) data_get($errors, '0.status', 0);

        if ($firstCode === 'ACCESS_DENIED' || str_contains($firstMsg, 'access denied')) {
            return self::build(
                $request,
                $shop,
                'Missing required Shopify access scopes. Please re-authorize the app.',
                $errors
            );
        }

        if ($firstStatus === 401) {
            return self::build(
                $request,
                $shop,
                'Shopify access token is invalid or expired. Please re-authorize the app.',
                $errors
            );
        }

        return null;
    }
}
