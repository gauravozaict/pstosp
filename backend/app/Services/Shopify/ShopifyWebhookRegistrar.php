<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use Illuminate\Support\Facades\Log;

class ShopifyWebhookRegistrar
{
    private ShopifyAdminGraphqlClient $client;

    public function __construct(ShopifyAdminGraphqlClient $client)
    {
        $this->client = $client;
    }

    public function registerComplianceWebhooks(Shop $shop): void
    {
        return;
    }

    private function createComplianceWebhook(Shop $shop, string $topic, string $callbackPath): void
    {
        $callbackUrl = rtrim((string) config('shopify.app_url'), '/').$callbackPath;

        $query = <<<'GRAPHQL'
mutation webhookSubscriptionCreate($topic: WebhookSubscriptionTopic!, $webhookSubscription: WebhookSubscriptionInput!) {
  webhookSubscriptionCreate(topic: $topic, webhookSubscription: $webhookSubscription) {
    userErrors {
      field
      message
    }
    webhookSubscription {
      id
    }
  }
}
GRAPHQL;

        $graphqlTopic = strtoupper(str_replace('/', '_', $topic));

        $variables = [
            'topic' => $graphqlTopic,
            'webhookSubscription' => [
                'callbackUrl' => $callbackUrl,
                'format' => 'JSON'
            ]
        ];

        $res = $this->client->query($shop, $query, $variables);

        $userErrors = data_get($res, 'data.webhookSubscriptionCreate.userErrors', []);

        if (empty($userErrors)) {
            return;
        }

        Log::error('Failed to register compliance webhook (GraphQL)', [
            'shop' => $shop->shop_domain,
            'topic' => $topic,
            'graphqlTopic' => $graphqlTopic,
            'errors' => $userErrors,
        ]);
    }
}
