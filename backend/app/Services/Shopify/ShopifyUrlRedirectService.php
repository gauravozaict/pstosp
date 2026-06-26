<?php

namespace App\Services\Shopify;

use App\Models\Shop;

class ShopifyUrlRedirectService
{
    private ShopifyAdminGraphqlClient $client;

    public function __construct(ShopifyAdminGraphqlClient $client)
    {
        $this->client = $client;
    }

    public function createRedirect(Shop $shop, string $oldPath, string $newPath): array
    {
        $mutation = <<<'GQL'
mutation UrlRedirectCreate($urlRedirect: UrlRedirectInput!) {
  urlRedirectCreate(urlRedirect: $urlRedirect) {
    urlRedirect {
      id
      path
      target
    }
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'urlRedirect' => [
                'path' => $oldPath,
                'target' => $newPath,
            ],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.urlRedirectCreate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        $redirectId = data_get($res, 'data.urlRedirectCreate.urlRedirect.id');
        if (is_string($redirectId) && $redirectId !== '') {
            return ['redirectId' => $redirectId, 'userErrors' => $userErrors];
        }

        return ['userErrors' => $userErrors];
    }

    public function deleteRedirect(Shop $shop, string $redirectId): array
    {
        $mutation = <<<'GQL'
mutation UrlRedirectDelete($id: ID!) {
  urlRedirectDelete(id: $id) {
    deletedUrlRedirectId
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, ['id' => $redirectId]);
        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.urlRedirectDelete.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }
}
