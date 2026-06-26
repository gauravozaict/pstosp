<?php

namespace Tests\Unit;

use App\Models\Shop;
use App\Services\Migration\ShopifyTranslationSyncService;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class ShopifyTranslationSyncServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_sync_translations_calls_shopify_api_and_sets_metafields(): void
    {
        $shop = new Shop([
            'id' => 1,
            'shop_domain' => 'test-shop.myshopify.com',
            'access_token' => 'token-123',
        ]);

        $resourceGid = 'gid://shopify/Product/123456';
        $translations = [
            'fr-FR' => [
                'name' => 'Nom du Produit',
                'description' => 'Description du Produit',
            ]
        ];

        // 1. Mock ShopifyAdminGraphqlClient
        $client = Mockery::mock(ShopifyAdminGraphqlClient::class);

        // Expect locales query
        $client->shouldReceive('query')
            ->once()
            ->with($shop, Mockery::on(function ($query) {
                return str_contains($query, 'shopLocales');
            }))
            ->andReturn([
                'data' => [
                    'shopLocales' => [
                        ['locale' => 'en', 'primary' => true, 'published' => true],
                        ['locale' => 'fr', 'primary' => false, 'published' => true],
                    ]
                ]
            ]);

        // Expect digests query
        $client->shouldReceive('query')
            ->once()
            ->with($shop, Mockery::on(function ($query) {
                return str_contains($query, 'translatableResource');
            }), ['id' => $resourceGid])
            ->andReturn([
                'data' => [
                    'translatableResource' => [
                        'translatableContent' => [
                            ['key' => 'title', 'digest' => 'digest-title-123'],
                            ['key' => 'body_html', 'digest' => 'digest-body-123'],
                        ]
                    ]
                ]
            ]);

        // Expect translationsRegister mutation
        $client->shouldReceive('query')
            ->once()
            ->with($shop, Mockery::on(function ($query) {
                return str_contains($query, 'translationsRegister');
            }), Mockery::on(function ($variables) use ($resourceGid) {
                return $variables['resourceId'] === $resourceGid &&
                    count($variables['translations']) === 2 &&
                    $variables['translations'][0]['locale'] === 'fr' &&
                    $variables['translations'][0]['key'] === 'title' &&
                    $variables['translations'][0]['value'] === 'Nom du Produit' &&
                    $variables['translations'][0]['translatableContentDigest'] === 'digest-title-123';
            }))
            ->andReturn([
                'data' => [
                    'translationsRegister' => [
                        'translations' => [
                            ['locale' => 'fr', 'key' => 'title', 'value' => 'Nom du Produit'],
                            ['locale' => 'fr', 'key' => 'body_html', 'value' => 'Description du Produit'],
                        ],
                        'userErrors' => []
                    ]
                ]
            ]);

        // Expect metafieldsSet mutation (all_translations snapshot)
        $client->shouldReceive('query')
            ->once()
            ->with($shop, Mockery::on(function ($query) {
                return str_contains($query, 'metafieldsSet');
            }), Mockery::on(function ($variables) use ($resourceGid, $translations) {
                $mf = $variables['metafields'][0];
                return $mf['ownerId'] === $resourceGid &&
                    $mf['namespace'] === 'prestashop_translations' &&
                    $mf['key'] === 'all_translations' &&
                    $mf['type'] === 'json' &&
                    $mf['value'] === json_encode($translations, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }))
            ->andReturn([
                'data' => [
                    'metafieldsSet' => [
                        'userErrors' => []
                    ]
                ]
            ]);

        // Clear any cached locales before running the test
        Cache::forget('shopify_shop_locales:1');

        $service = new ShopifyTranslationSyncService($client);
        $result = $service->syncTranslations($shop, $resourceGid, $translations);

        $this->assertTrue($result['ok'] ?? false);
    }

    public function test_match_locale_mapping_scenarios(): void
    {
        $client = Mockery::mock(ShopifyAdminGraphqlClient::class);
        $service = new ShopifyTranslationSyncService($client);

        // Reflection helper to access private matchLocale
        $ref = new \ReflectionMethod(ShopifyTranslationSyncService::class, 'matchLocale');
        $ref->setAccessible(true);

        // Scenario 1: Exact match is found
        $this->assertEquals('fr-FR', $ref->invoke($service, 'fr-FR', ['fr-FR', 'en']));
        $this->assertEquals('fr-FR', $ref->invoke($service, 'fr-fr', ['fr-FR', 'en'])); // case-insensitive

        // Scenario 2: Target is fr-FR, shop only has base 'fr'
        $this->assertEquals('fr', $ref->invoke($service, 'fr-FR', ['fr', 'en']));

        // Scenario 3: Target is base 'fr', shop has regional 'fr-CA'
        $this->assertEquals('fr-CA', $ref->invoke($service, 'fr', ['fr-CA', 'en']));

        // Scenario 4: Target is regional 'fr-FR', shop has regional 'fr-CA' (they share base 'fr')
        $this->assertEquals('fr-CA', $ref->invoke($service, 'fr-FR', ['fr-CA', 'en']));

        // Scenario 5: No match at all, returns target as-is
        $this->assertEquals('de-DE', $ref->invoke($service, 'de-DE', ['fr-CA', 'en']));
    }
}
