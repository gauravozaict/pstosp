<?php

namespace Tests\Unit;

use App\Services\Shopify\ShopifyOAuthStateStore;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ShopifyOAuthStateStoreTest extends TestCase
{
    public function test_put_and_pull_round_trip(): void
    {
        Cache::flush();

        $store = new ShopifyOAuthStateStore();
        $store->put('state-abc', 'demo.myshopify.com', 'host-token');

        $ctx = $store->pull('state-abc');

        $this->assertSame([
            'shop' => 'demo.myshopify.com',
            'host' => 'host-token',
        ], $ctx);
        $this->assertNull($store->pull('state-abc'));
    }

    public function test_pull_returns_null_for_unknown_state(): void
    {
        Cache::flush();

        $this->assertNull((new ShopifyOAuthStateStore())->pull('missing'));
    }
}
