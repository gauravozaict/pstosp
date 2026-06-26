<?php

namespace Tests\Unit;

use App\Models\Shop;
use App\Services\Shopify\ShopifyScopeChecker;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class ShopifyScopeCheckerTest extends TestCase
{
    public function test_missing_scopes_detects_write_discounts(): void
    {
        Config::set('shopify.scopes', ['write_products', 'write_discounts']);

        $shop = new Shop([
            'scopes' => 'write_products,read_products',
        ]);

        $checker = new ShopifyScopeChecker();

        $this->assertSame(['write_discounts'], $checker->missingScopes($shop));
        $this->assertFalse($checker->hasScope($shop, 'write_discounts'));
    }

    public function test_has_all_required_scopes_when_granted(): void
    {
        Config::set('shopify.scopes', ['write_products', 'write_discounts']);

        $shop = new Shop([
            'scopes' => 'write_products,write_discounts',
        ]);

        $checker = new ShopifyScopeChecker();

        $this->assertTrue($checker->hasAllRequiredScopes($shop));
        $this->assertTrue($checker->hasScope($shop, 'write_discounts'));
    }

    public function test_merge_scopes_keeps_existing_when_token_returns_delta(): void
    {
        Config::set('shopify.scopes', ['write_products', 'write_discounts']);

        $shop = new Shop([
            'scopes' => 'write_products,read_products',
        ]);

        $checker = new ShopifyScopeChecker();

        $this->assertSame(
            'write_products,read_products,write_discounts',
            $checker->mergeScopes($shop, 'write_discounts')
        );
    }
}
