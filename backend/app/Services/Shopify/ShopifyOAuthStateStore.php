<?php

namespace App\Services\Shopify;

use Illuminate\Support\Facades\Cache;

/**
 * Persists OAuth state outside the session cookie so callbacks work in embedded
 * Shopify admin (third-party cookie / cross-site redirect issues).
 */
class ShopifyOAuthStateStore
{
    private const PREFIX = 'shopify_oauth_state:';

    private const TTL_SECONDS = 600;

    public function put(string $state, string $shop, string $host = ''): void
    {
        Cache::put(self::PREFIX.$state, [
            'shop' => $shop,
            'host' => $host,
        ], self::TTL_SECONDS);
    }

    /**
     * @return array{shop: string, host: string}|null
     */
    public function pull(string $state): ?array
    {
        $state = trim($state);
        if ($state === '') {
            return null;
        }

        $payload = Cache::pull(self::PREFIX.$state);
        if (! is_array($payload)) {
            return null;
        }

        $shop = trim((string) ($payload['shop'] ?? ''));
        if ($shop === '') {
            return null;
        }

        return [
            'shop' => $shop,
            'host' => trim((string) ($payload['host'] ?? '')),
        ];
    }
}
