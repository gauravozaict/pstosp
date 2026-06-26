<?php

namespace App\Services\Migration;

use App\Models\Shop;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use Illuminate\Support\Facades\Cache;

class ShopifyPublicationService
{
    private ShopifyAdminGraphqlClient $client;

    public function __construct(ShopifyAdminGraphqlClient $client)
    {
        $this->client = $client;
    }

    /**
     * Publish a product or collection to the Online Store sales channel.
     *
     * @return array{ok?: bool, skipped?: bool, userErrors?: array<int, mixed>, errors?: mixed, reason?: string}
     */
    public function publishToOnlineStore(Shop $shop, string $resourceGid): array
    {
        $publicationId = $this->resolveOnlineStorePublicationId($shop);
        if ($publicationId === null) {
            return ['skipped' => true, 'reason' => 'online_store_publication_not_found'];
        }

        $mutation = <<<'GQL'
mutation PublishablePublish($id: ID!, $input: [PublicationInput!]!) {
  publishablePublish(id: $id, input: $input) {
    publishable {
      ... on Product { id }
      ... on Collection { id }
    }
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'id' => $resourceGid,
            'input' => [
                ['publicationId' => $publicationId],
            ],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.publishablePublish.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    private function resolveOnlineStorePublicationId(Shop $shop): ?string
    {
        $cacheKey = 'shopify:online_store_publication_id:'.$shop->id;
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $query = <<<'GQL'
query Publications {
  publications(first: 25) {
    nodes {
      id
      name
      catalog { title }
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, []);
        if (isset($res['errors'])) {
            return null;
        }

        $nodes = data_get($res, 'data.publications.nodes', []);
        $nodes = is_array($nodes) ? $nodes : [];

        $fallback = null;
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $id = trim((string) data_get($node, 'id', ''));
            if ($id === '') {
                continue;
            }
            $name = strtolower(trim((string) data_get($node, 'name', '')));
            $catalogTitle = strtolower(trim((string) data_get($node, 'catalog.title', '')));
            if (
                str_contains($name, 'online store')
                || str_contains($catalogTitle, 'online store')
                || $name === 'online_store'
            ) {
                Cache::put($cacheKey, $id, now()->addDays(7));

                return $id;
            }
            if ($fallback === null) {
                $fallback = $id;
            }
        }

        if ($fallback !== null) {
            Cache::put($cacheKey, $fallback, now()->addDays(7));

            return $fallback;
        }

        return null;
    }

    /**
     * Publish a product or collection to a specific Shopify Market's publication catalog.
     */
    public function publishToMarket(Shop $shop, string $resourceGid, string $marketGid): array
    {
        $publicationId = $this->resolveMarketPublicationId($shop, $marketGid);
        if ($publicationId === null) {
            return ['skipped' => true, 'reason' => 'market_publication_not_found'];
        }

        $mutation = <<<'GQL'
mutation PublishablePublish($id: ID!, $input: [PublicationInput!]!) {
  publishablePublish(id: $id, input: $input) {
    publishable {
      ... on Product { id }
      ... on Collection { id }
    }
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'id' => $resourceGid,
            'input' => [
                ['publicationId' => $publicationId],
            ],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.publishablePublish.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }
        return ['ok' => true];
    }

    /**
     * Unpublish a product or collection from a specific Shopify Market's publication catalog.
     */
    public function unpublishFromMarket(Shop $shop, string $resourceGid, string $marketGid): array
    {
        $publicationId = $this->resolveMarketPublicationId($shop, $marketGid);
        if ($publicationId === null) {
            return ['skipped' => true, 'reason' => 'market_publication_not_found'];
        }

        $mutation = <<<'GQL'
mutation PublishableUnpublish($id: ID!, $input: [PublicationInput!]!) {
  publishableUnpublish(id: $id, input: $input) {
    publishable {
      ... on Product { id }
      ... on Collection { id }
    }
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'id' => $resourceGid,
            'input' => [
                ['publicationId' => $publicationId],
            ],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.publishableUnpublish.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }


    private function resolveMarketPublicationId(Shop $shop, string $marketGid): ?string
    {
        $cacheKey = 'shopify:market_publication_id:'.$shop->id.':'.md5($marketGid);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $query = <<<'GQL'
query GetMarketCatalog($marketId: ID!) {
  market(id: $marketId) {
    name
    catalogs(first: 10) {
      nodes {
        id
        title
        publication {
          id
        }
      }
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['marketId' => $marketGid]);
        if (isset($res['errors'])) {
            return null;
        }

        $marketName = data_get($res, 'data.market.name');
        $catalogs = data_get($res, 'data.market.catalogs.nodes', []);
        $catalogs = is_array($catalogs) ? $catalogs : [];

        // 1. Look for custom catalog matching market name
        if (is_string($marketName) && $marketName !== '') {
            $expectedTitle = $marketName . ' Catalog';
            foreach ($catalogs as $catalog) {
                $title = $catalog['title'] ?? '';
                if (strtolower(trim($title)) === strtolower(trim($expectedTitle))) {
                    $pubId = data_get($catalog, 'publication.id');
                    if (is_string($pubId) && $pubId !== '') {
                        Cache::put($cacheKey, $pubId, now()->addDays(7));
                        return $pubId;
                    }
                }
            }
        }

        // 2. Fallback to any catalog with publication
        foreach ($catalogs as $catalog) {
            $pubId = data_get($catalog, 'publication.id');
            if (is_string($pubId) && $pubId !== '') {
                Cache::put($cacheKey, $pubId, now()->addDays(7));
                return $pubId;
            }
        }

        return null;
    }
}
