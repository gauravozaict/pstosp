<?php

namespace App\Services\Migration;

use App\Models\Shop;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ShopifyMarketSyncService
{
    private ShopifyAdminGraphqlClient $client;

    public function __construct(ShopifyAdminGraphqlClient $client)
    {
        $this->client = $client;
    }

    /**
     * Fetch existing markets and domains from Shopify in a single GraphQL query.
     */
    public function getMarketsAndDomains(Shop $shop): array
    {
        $query = <<<'GQL'
query GetMarketsAndDomains {
  markets(first: 50) {
    edges {
      node {
        id
        name
        handle
        enabled
        regions(first: 50) {
          edges {
            node {
              ... on MarketRegionCountry {
                code
                name
              }
            }
          }
        }
        webPresences(first: 10) {
          edges {
            node {
              id
              subfolderSuffix
              defaultLocale {
                locale
              }
              domain {
                id
                host
                url
              }
            }
          }
        }
      }
    }
  }
  shop {
    domains {
      id
      host
      url
    }
    primaryDomain {
      id
      host
      url
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query);

        if (isset($res['errors'])) {
            Log::error('ShopifyMarketSyncService: Failed to fetch markets and domains', [
                'shop' => $shop->shop_domain,
                'errors' => $res['errors'],
            ]);
            return ['markets' => [], 'domains' => [], 'primaryDomain' => null];
        }

        $markets = [];
        $marketEdges = data_get($res, 'data.markets.edges', []);
        foreach ($marketEdges as $edge) {
            $node = $edge['node'] ?? null;
            if (!$node) {
                continue;
            }

            $regions = [];
            $regionEdges = data_get($node, 'regions.edges', []);
            foreach ($regionEdges as $rEdge) {
                $code = data_get($rEdge, 'node.code');
                if ($code) {
                    $regions[] = strtoupper($code);
                }
            }

            $webPresences = [];
            $wpEdges = data_get($node, 'webPresences.edges', []);
            foreach ($wpEdges as $wpEdge) {
                $wpNode = $wpEdge['node'] ?? null;
                if ($wpNode) {
                    $webPresences[] = [
                        'id' => $wpNode['id'],
                        'subfolderSuffix' => $wpNode['subfolderSuffix'],
                        'defaultLocale' => data_get($wpNode, 'defaultLocale.locale'),
                        'domainId' => data_get($wpNode, 'domain.id'),
                        'host' => data_get($wpNode, 'domain.host'),
                    ];
                }
            }

            $markets[] = [
                'id' => $node['id'],
                'name' => $node['name'],
                'handle' => $node['handle'],
                'enabled' => (bool) $node['enabled'],
                'regions' => $regions,
                'webPresences' => $webPresences,
            ];
        }

        $domains = [];
        $shopDomains = data_get($res, 'data.shop.domains', []);
        foreach ($shopDomains as $node) {
            if ($node) {
                $domains[] = [
                    'id' => $node['id'],
                    'host' => $node['host'],
                    'url' => $node['url'],
                ];
            }
        }

        $primaryDomain = data_get($res, 'data.shop.primaryDomain');

        return [
            'markets' => $markets,
            'domains' => $domains,
            'primaryDomain' => $primaryDomain,
        ];
    }

    /**
     * Sync a single PrestaShop Shop/Storefront to a Shopify Market (grouped by PrestaShop Shop Group) and Web Presence.
     */
    public function syncMarket(Shop $shop, array $prestashopShop): array
    {
        $groupName = trim($prestashopShop['group_name'] ?? '');
        $marketName = trim($prestashopShop['name'] ?? '');
        if ($marketName === '') {
            $marketName = 'Default';
        }

        $defaultCountry = isset($prestashopShop['default_country_iso']) ? strtoupper(trim($prestashopShop['default_country_iso'])) : null;
        $defaultLocale = $prestashopShop['default_locale'] ?? 'en';

        Log::info('ShopifyMarketSyncService: Syncing prestashop shop to market group', [
            'shop' => $shop->shop_domain,
            'name' => $prestashopShop['name'],
            'group_name' => $groupName,
            'default_country' => $defaultCountry,
        ]);

        // 1. Fetch current markets and domains
        $state = $this->getMarketsAndDomains($shop);
        $markets = $state['markets'];
        $domains = $state['domains'];

        // 2. Find if market already exists by group name
        $targetMarket = null;
        foreach ($markets as $m) {
            if (strtolower($m['name']) === strtolower($marketName)) {
                $targetMarket = $m;
                break;
            }
        }

        // 3. Resolve country collision if creating/updating and defaultCountry is provided
        if ($defaultCountry) {
            $collisionMarket = null;
            foreach ($markets as $m) {
                // If targetMarket already owns it, no collision
                if ($targetMarket && $targetMarket['id'] === $m['id']) {
                    continue;
                }
                if (in_array($defaultCountry, $m['regions'], true)) {
                    $collisionMarket = $m;
                    break;
                }
            }

            if ($collisionMarket) {
                Log::info('ShopifyMarketSyncService: Country collision detected. Attempting to force-reassign country code', [
                    'country' => $defaultCountry,
                    'colliding_market' => $collisionMarket['name'],
                ]);

                // Remove country from colliding market
                $remainingRegions = array_filter($collisionMarket['regions'], fn($r) => $r !== $defaultCountry);
                $remainingRegionsInput = array_map(fn($r) => ['countryCode' => $r], array_values($remainingRegions));

                $updateRes = $this->updateMarketRegions($shop, $collisionMarket['id'], $remainingRegionsInput);
                if (isset($updateRes['errors']) || !empty($updateRes['userErrors'])) {
                    Log::warning('ShopifyMarketSyncService: Failed to remove colliding country from source market', [
                        'market' => $collisionMarket['name'],
                        'result' => $updateRes,
                    ]);
                } else {
                    Log::info('ShopifyMarketSyncService: Successfully removed country from colliding market', [
                        'country' => $defaultCountry,
                        'market' => $collisionMarket['name'],
                    ]);
                }
            }
        }

        // 4. Create or update Market
        $marketId = null;
        if ($targetMarket) {
            $marketId = $targetMarket['id'];
            Log::info('ShopifyMarketSyncService: Market group already exists', ['market_id' => $marketId]);

            // Add defaultCountry to market's regions if not already present
            if ($defaultCountry && !in_array($defaultCountry, $targetMarket['regions'], true)) {
                $newRegions = array_unique(array_merge($targetMarket['regions'], [$defaultCountry]));
                $newRegionsInput = array_map(fn($r) => ['countryCode' => $r], $newRegions);
                $this->updateMarketRegions($shop, $marketId, $newRegionsInput);
            }
        } else {
            // Create new Market
            $regions = [];
            if ($defaultCountry) {
                $regions[] = ['countryCode' => $defaultCountry];
            }

            $createMutation = <<<'GQL'
mutation MarketCreate($input: MarketCreateInput!) {
  marketCreate(input: $input) {
    market {
      id
      name
    }
    userErrors {
      field
      message
      code
    }
  }
}
GQL;

            $input = [
                'name' => $marketName,
            ];

            if (!empty($regions)) {
                $input['conditions'] = [
                    'regionsCondition' => [
                        'regions' => $regions,
                    ],
                ];
            }

            $res = $this->client->query($shop, $createMutation, ['input' => $input]);

            if (isset($res['errors'])) {
                return [
                    'ok' => false,
                    'error' => 'GraphQL error creating market: ' . json_encode($res['errors']),
                ];
            }

            $userErrors = data_get($res, 'data.marketCreate.userErrors', []);
            if (!empty($userErrors)) {
                return [
                    'ok' => false,
                    'error' => 'Shopify error creating market: ' . $userErrors[0]['message'],
                    'userErrors' => $userErrors,
                ];
            }

            $marketId = data_get($res, 'data.marketCreate.market.id');
            Log::info('ShopifyMarketSyncService: Market group created successfully', ['market_id' => $marketId]);
        }

        // 5. Build and upsert Web Presence (URL configuration)
        if (!$marketId) {
            return [
                'ok' => false,
                'error' => 'Market ID could not be resolved.',
            ];
        }

        // Extract subfolder suffix or custom domain from PrestaShop domains
        $webPresenceInput = $this->buildWebPresenceInput($prestashopShop, $domains, $defaultLocale);
        $currentWebPresenceId = null;
        if (is_array($targetMarket) && isset($targetMarket['webPresences']) && is_array($targetMarket['webPresences'])) {
            $targetDomainId = $webPresenceInput['domainId'] ?? null;
            $targetSubfolder = $webPresenceInput['subfolderSuffix'] ?? null;

            foreach ($targetMarket['webPresences'] as $wp) {
                if (!is_array($wp)) {
                    continue;
                }
                
                if ($targetDomainId) {
                    $wpDomainId = $wp['domain']['id'] ?? null;
                    if ($wpDomainId && $wpDomainId === $targetDomainId) {
                        $currentWebPresenceId = $wp['id'];
                        break;
                    }
                } elseif ($targetSubfolder) {
                    $wpSubfolder = $wp['subfolderSuffix'] ?? null;
                    if ($wpSubfolder && strtolower(trim($wpSubfolder)) === strtolower(trim($targetSubfolder))) {
                        $currentWebPresenceId = $wp['id'];
                        break;
                    }
                }
            }
        }

        Log::info('ShopifyMarketSyncService: Upserting web presence', [
            'market_id' => $marketId,
            'web_presence_id' => $currentWebPresenceId,
            'input' => $webPresenceInput,
        ]);

        $wpError = $this->upsertWebPresence($shop, $marketId, $currentWebPresenceId, $webPresenceInput);

        if ($wpError) {
            Log::warning('ShopifyMarketSyncService: Web presence creation failed, continuing to activate market without custom URL configuration', [
                'error' => $wpError,
            ]);
        }

        // 6. Enable market if not already enabled
        $enableMutation = <<<'GQL'
mutation MarketUpdate($id: ID!, $input: MarketUpdateInput!) {
  marketUpdate(id: $id, input: $input) {
    market {
      id
      enabled
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $enableRes = $this->client->query($shop, $enableMutation, [
            'id' => $marketId,
            'input' => [
                'status' => 'ACTIVE',
            ],
        ]);

        if (isset($enableRes['errors']) || !empty(data_get($enableRes, 'data.marketUpdate.userErrors'))) {
            Log::warning('ShopifyMarketSyncService: Failed to activate market', [
                'market_id' => $marketId,
                'result' => $enableRes,
            ]);
        } else {
            Log::info('ShopifyMarketSyncService: Market activated successfully', [
                'market_id' => $marketId,
            ]);
        }

        // 7. Ensure custom catalog is created for the market
        $this->ensureMarketCatalog($shop, $marketId, $marketName);

        $resPayload = [
            'ok' => true,
            'market_id' => $marketId,
        ];
        if ($wpError !== null) {
            $resPayload['warning'] = $wpError;
        }
        return $resPayload;
    }

    private function upsertWebPresence(Shop $shop, string $marketId, ?string $webPresenceId, array $webPresenceInput): ?string
    {
        $webPresenceId = is_string($webPresenceId) ? trim($webPresenceId) : '';

        // Existing web presence: update directly
        if ($webPresenceId !== '') {
            $mutation = <<<'GQL'
mutation WebPresenceUpdate($id: ID!, $input: WebPresenceUpdateInput!) {
  webPresenceUpdate(id: $id, input: $input) {
    userErrors { field message }
    webPresence { id }
  }
}
GQL;

            $res = $this->client->query($shop, $mutation, [
                'id' => $webPresenceId,
                'input' => $webPresenceInput,
            ]);

            if (isset($res['errors'])) {
                return 'GraphQL error updating web presence: ' . json_encode($res['errors']);
            }

            $userErrors = data_get($res, 'data.webPresenceUpdate.userErrors', []);
            if (is_array($userErrors) && count($userErrors) > 0) {
                return 'Shopify error updating web presence: ' . (string) ($userErrors[0]['message'] ?? 'Unknown error');
            }

            return null;
        }

        // New web presence: create, then attach to market
        $createMutation = <<<'GQL'
mutation WebPresenceCreate($input: WebPresenceCreateInput!) {
  webPresenceCreate(input: $input) {
    userErrors { field message }
    webPresence { id }
  }
}
GQL;

        $createRes = $this->client->query($shop, $createMutation, [
            'input' => $webPresenceInput,
        ]);

        if (isset($createRes['errors'])) {
            return 'GraphQL error creating web presence: ' . json_encode($createRes['errors']);
        }

        $createUserErrors = data_get($createRes, 'data.webPresenceCreate.userErrors', []);
        if (is_array($createUserErrors) && count($createUserErrors) > 0) {
            return 'Shopify error creating web presence: ' . (string) ($createUserErrors[0]['message'] ?? 'Unknown error');
        }

        $newWebPresenceId = trim((string) data_get($createRes, 'data.webPresenceCreate.webPresence.id', ''));
        if ($newWebPresenceId === '') {
            return 'Shopify webPresenceCreate did not return a web presence id';
        }

        $attachMutation = <<<'GQL'
mutation MarketAttachWebPresence($id: ID!, $input: MarketUpdateInput!) {
  marketUpdate(id: $id, input: $input) {
    market { id }
    userErrors { field message }
  }
}
GQL;

        $attachRes = $this->client->query($shop, $attachMutation, [
            'id' => $marketId,
            'input' => [
                'webPresencesToAdd' => [$newWebPresenceId],
            ],
        ]);

        if (isset($attachRes['errors'])) {
            return 'GraphQL error attaching web presence to market: ' . json_encode($attachRes['errors']);
        }

        $attachUserErrors = data_get($attachRes, 'data.marketUpdate.userErrors', []);
        if (is_array($attachUserErrors) && count($attachUserErrors) > 0) {
            return 'Shopify error attaching web presence to market: ' . (string) ($attachUserErrors[0]['message'] ?? 'Unknown error');
        }

        return null;
    }

    /**
     * Update conditions/regions for a market.
     */
    private function updateMarketRegions(Shop $shop, string $marketId, array $regions): array
    {
        $mutation = <<<'GQL'
mutation MarketUpdate($id: ID!, $input: MarketUpdateInput!) {
  marketUpdate(id: $id, input: $input) {
    market {
      id
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $input = [
            'conditions' => [
                'conditionsToAdd' => [
                    'regionsCondition' => [
                        'regions' => $regions,
                    ],
                ],
            ],
        ];

        return $this->client->query($shop, $mutation, [
            'id' => $marketId,
            'input' => $input,
        ]);
    }

    /**
     * Build input payload for webPresenceCreate.
     */
    private function buildWebPresenceInput(array $prestashopShop, array $shopifyDomains, string $defaultLocale): array
    {
        $input = [
            'defaultLocale' => $this->normalizeLocale($defaultLocale),
        ];

        $matchedDomainId = null;
        $extractedSuffix = null;

        $psDomains = $prestashopShop['domains'] ?? [];
        foreach ($psDomains as $psd) {
            $parsed = parse_url($psd['url']);
            $host = $parsed['host'] ?? $psd['host'] ?? null;
            $path = trim($parsed['path'] ?? '', '/');

            if ($host) {
                // Look for matching Shopify domain
                foreach ($shopifyDomains as $sd) {
                    if (strtolower($sd['host']) === strtolower($host)) {
                        $matchedDomainId = $sd['id'];
                        break;
                    }
                }
            }

            if ($path !== '') {
                $segments = explode('/', $path);
                $extractedSuffix = Str::slug(end($segments));
            }
        }

        if (!$extractedSuffix) {
            $extractedSuffix = Str::slug($prestashopShop['name']);
        }

        $extractedSuffix = preg_replace('/[^a-z0-9-]/i', '', $extractedSuffix);
        if ($extractedSuffix === '') {
            $extractedSuffix = 'market-' . substr(md5($prestashopShop['name']), 0, 5);
        }

        if ($matchedDomainId) {
            $input['domainId'] = $matchedDomainId;
        } else {
            $input['subfolderSuffix'] = $extractedSuffix;
        }

        return $input;
    }

    private function normalizeLocale(string $locale): string
    {
        $locale = str_replace('_', '-', $locale);
        return strtolower($locale);
    }

    private function ensureMarketCatalog(Shop $shop, string $marketId, string $marketName): void
    {
        $query = <<<'GQL'
query GetMarketCatalogs($marketId: ID!) {
  market(id: $marketId) {
    catalogs(first: 10) {
      nodes {
        id
        title
      }
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['marketId' => $marketId]);
        if (isset($res['errors'])) {
            return;
        }

        $catalogs = data_get($res, 'data.market.catalogs.nodes', []);
        $catalogs = is_array($catalogs) ? $catalogs : [];

        $expectedTitle = $marketName . ' Catalog';
        foreach ($catalogs as $cat) {
            if (strtolower(trim($cat['title'] ?? '')) === strtolower(trim($expectedTitle))) {
                return;
            }
        }

        $createMutation = <<<'GQL'
mutation CatalogCreate($input: CatalogCreateInput!) {
  catalogCreate(input: $input) {
    catalog {
      id
      title
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $input = [
            'title' => $expectedTitle,
            'status' => 'ACTIVE',
            'context' => [
                'marketIds' => [$marketId],
            ],
        ];

        $createRes = $this->client->query($shop, $createMutation, ['input' => $input]);
        if (isset($createRes['errors']) || !empty(data_get($createRes, 'data.catalogCreate.userErrors'))) {
            Log::warning('ShopifyMarketSyncService: Failed to create custom catalog for market', [
                'market_id' => $marketId,
                'market_name' => $marketName,
                'response' => $createRes,
            ]);
        } else {
            Log::info('ShopifyMarketSyncService: Created custom catalog for market successfully', [
                'market_id' => $marketId,
                'catalog_id' => data_get($createRes, 'data.catalogCreate.catalog.id'),
            ]);
        }
    }
}
