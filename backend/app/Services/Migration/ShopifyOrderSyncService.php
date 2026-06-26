<?php

namespace App\Services\Migration;

use App\Models\Shop;
use App\Services\Shopify\ShopifyAdminGraphqlClient;

class ShopifyOrderSyncService
{
    private ShopifyAdminGraphqlClient $client;

    public function __construct(ShopifyAdminGraphqlClient $client)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $orderPayload
     * @param array<int, array<string, mixed>> $metafields
     * @return array{orderGid?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function createOrder(Shop $shop, array $orderPayload, array $metafields = []): array
    {
        $tags = [];
        if (isset($orderPayload['tags']) && is_array($orderPayload['tags'])) {
            $tags = array_values(array_filter($orderPayload['tags'], fn ($t) => is_string($t) && trim($t) !== ''));
        }

        if (isset($orderPayload['tags'])) {
            unset($orderPayload['tags']);
        }

        $core = $this->createOrderCore($shop, $orderPayload);
        if (!empty($core['errors']) || !empty($core['userErrors'])) {
            return $core;
        }

        $gid = (string) ($core['orderGid'] ?? '');
        if ($gid === '') {
            return ['userErrors' => [['message' => 'orderCreate did not return an order id']]];
        }

        if (count($tags) > 0) {
            $addTags = $this->addOrderTags($shop, $gid, $tags);
            if (!empty($addTags['errors']) || !empty($addTags['userErrors'])) {
                // don't fail the order creation if tags fail to apply
            }
        }

        if (count($metafields) > 0) {
            $set = $this->setOrderMetafields($shop, $gid, $metafields);
            if (!empty($set['errors']) || !empty($set['userErrors'])) {
                return $set + ['orderGid' => $gid];
            }
        }

        return ['orderGid' => $gid];
    }

    /**
     * @param array<string, mixed> $orderPayload
     * @return array{orderGid?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function createOrderCore(Shop $shop, array $orderPayload): array
    {
        $mutation = <<<'GQL'
mutation CreateOrder($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
  orderCreate(order: $order, options: $options) {
    userErrors { field message }
    order { id name }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'order' => $orderPayload,
            'options' => [
                'inventoryBehaviour' => 'BYPASS',
                'sendReceipt' => false,
                'sendFulfillmentReceipt' => false,
            ],
        ]);

        if (isset($res['errors'])) {
            $out = ['errors' => $res['errors']];
            if (isset($res['extensions'])) {
                $out['extensions'] = $res['extensions'];
            }
            return $out;
        }

        $userErrors = data_get($res, 'data.orderCreate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            $out = ['userErrors' => $userErrors];
            if (isset($res['extensions'])) {
                $out['extensions'] = $res['extensions'];
            }
            return $out;
        }

        $gid = (string) data_get($res, 'data.orderCreate.order.id', '');
        if ($gid === '') {
            return ['userErrors' => [['message' => 'orderCreate did not return an order id']]];
        }

        return ['orderGid' => $gid];
    }

    /**
     * Record a manual payment on an imported order (Shopify payment timeline).
     *
     * @param array{amount?: string, currencyCode?: string, paymentMethodName?: string, processedAt?: string} $capture
     * @return array{ok?: bool, skipped?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function createManualPayment(Shop $shop, string $orderGid, array $capture): array
    {
        $orderGid = trim($orderGid);
        $amount = trim((string) ($capture['amount'] ?? ''));
        $currencyCode = strtoupper(trim((string) ($capture['currencyCode'] ?? '')));

        if ($orderGid === '' || $amount === '' || $currencyCode === '') {
            return ['ok' => true, 'skipped' => true];
        }

        $variables = [
            'id' => $orderGid,
            'amount' => [
                'amount' => $amount,
                'currencyCode' => $currencyCode,
            ],
        ];

        $paymentMethodName = trim((string) ($capture['paymentMethodName'] ?? ''));
        if ($paymentMethodName !== '') {
            $variables['paymentMethodName'] = $paymentMethodName;
        }

        $processedAt = trim((string) ($capture['processedAt'] ?? ''));
        if ($processedAt !== '') {
            $variables['processedAt'] = $processedAt;
        }

        $mutation = <<<'GQL'
mutation OrderCreateManualPayment($id: ID!, $amount: MoneyInput!, $paymentMethodName: String, $processedAt: DateTime) {
  orderCreateManualPayment(id: $id, amount: $amount, paymentMethodName: $paymentMethodName, processedAt: $processedAt) {
    userErrors { field message }
    order { id displayFinancialStatus }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, $variables);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.orderCreateManualPayment.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    /**
     * Mark an imported order fulfilled when orderCreate did not apply fulfillmentStatus.
     *
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function fulfillImportedOrder(Shop $shop, string $orderGid, string $locationGid): array
    {
        $orderGid = trim($orderGid);
        $locationGid = trim($locationGid);
        if ($orderGid === '' || $locationGid === '') {
            return ['ok' => true];
        }

        $query = <<<'GQL'
query OrderFulfillmentOrders($id: ID!) {
  order(id: $id) {
    fulfillmentOrders(first: 20) {
      nodes {
        id
        status
      }
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['id' => $orderGid]);
        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $nodes = data_get($res, 'data.order.fulfillmentOrders.nodes', []);
        if (!is_array($nodes) || count($nodes) === 0) {
            return ['ok' => true];
        }

        $lineItemsByFulfillmentOrder = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $status = strtoupper((string) ($node['status'] ?? ''));
            if ($status !== '' && !in_array($status, ['OPEN', 'IN_PROGRESS', 'SCHEDULED'], true)) {
                continue;
            }

            $fulfillmentOrderId = trim((string) ($node['id'] ?? ''));
            if ($fulfillmentOrderId === '') {
                continue;
            }

            $lineItemsByFulfillmentOrder[] = [
                'fulfillmentOrderId' => $fulfillmentOrderId,
            ];
        }

        if (count($lineItemsByFulfillmentOrder) === 0) {
            return ['ok' => true];
        }

        $mutation = <<<'GQL'
mutation FulfillImportedOrder($fulfillment: FulfillmentInput!) {
  fulfillmentCreate(fulfillment: $fulfillment) {
    userErrors { field message }
    fulfillment { id status }
  }
}
GQL;

        $create = $this->client->query($shop, $mutation, [
            'fulfillment' => [
                'notifyCustomer' => false,
                'lineItemsByFulfillmentOrder' => $lineItemsByFulfillmentOrder,
            ],
        ]);

        if (isset($create['errors'])) {
            return ['errors' => $create['errors']];
        }

        $userErrors = data_get($create, 'data.fulfillmentCreate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    /**
     * @param array<int, array<string, mixed>>|null $customAttributes
     */
    public function updateOrderMetadata(Shop $shop, string $orderGid, array $tags = [], array $metafields = [], ?array $customAttributes = null): array
    {
        $tags = is_array($tags) ? array_values(array_filter($tags, fn ($t) => is_string($t) && trim($t) !== '')) : [];

        if (count($tags) > 0) {
            $addTags = $this->addOrderTags($shop, $orderGid, $tags);
            if (!empty($addTags['errors']) || !empty($addTags['userErrors'])) {
                // ignore
            }
        }

        if (is_array($customAttributes)) {
            $setAttributes = $this->setOrderCustomAttributes($shop, $orderGid, $customAttributes);
            if (!empty($setAttributes['errors']) || !empty($setAttributes['userErrors'])) {
                return $setAttributes;
            }
        }

        if (count($metafields) > 0) {
            $set = $this->setOrderMetafields($shop, $orderGid, $metafields);
            if (!empty($set['errors']) || !empty($set['userErrors'])) {
                return $set;
            }
        }

        return ['ok' => true];
    }

    /**
     * @param array<int, array<string, mixed>> $customAttributes
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function setOrderCustomAttributes(Shop $shop, string $orderGid, array $customAttributes): array
    {
        $attributes = $this->mergeOrderCustomAttributes($shop, $orderGid, $customAttributes);

        $mutation = <<<'GQL'
mutation UpdateOrderCustomAttributes($input: OrderInput!) {
  orderUpdate(input: $input) {
    userErrors { field message }
    order { id }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'input' => [
                'id' => $orderGid,
                'customAttributes' => $attributes,
            ],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.orderUpdate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    /**
     * Merge new attributes over existing order custom attributes (orderUpdate replaces the full set).
     *
     * @param array<int, array<string, mixed>> $customAttributes
     * @return array<int, array{key: string, value: string}>
     */
    private function mergeOrderCustomAttributes(Shop $shop, string $orderGid, array $customAttributes): array
    {
        $merged = [];

        foreach ($this->fetchOrderCustomAttributes($shop, $orderGid) as $attr) {
            $key = trim((string) ($attr['key'] ?? ''));
            $value = trim((string) ($attr['value'] ?? ''));
            if ($key === '' || $value === '') {
                continue;
            }
            $merged[$key] = $value;
        }

        foreach ($customAttributes as $attr) {
            if (!is_array($attr)) {
                continue;
            }

            $key = trim((string) ($attr['key'] ?? ''));
            $value = trim((string) ($attr['value'] ?? ''));
            if ($key === '' || $value === '') {
                continue;
            }
            $merged[$key] = $value;
        }

        $out = [];
        foreach ($merged as $key => $value) {
            $out[] = ['key' => $key, 'value' => $value];
        }

        return $out;
    }

    /**
     * @return array<int, array{key?: string, value?: string}>
     */
    private function fetchOrderCustomAttributes(Shop $shop, string $orderGid): array
    {
        $query = <<<'GQL'
query OrderCustomAttributes($id: ID!) {
  order(id: $id) {
    customAttributes {
      key
      value
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['id' => $orderGid]);
        if (isset($res['errors'])) {
            return [];
        }

        $attrs = data_get($res, 'data.order.customAttributes', []);

        return is_array($attrs) ? $attrs : [];
    }

    public function shopifyOrderExists(Shop $shop, string $orderGid): bool
    {
        $orderGid = trim($orderGid);
        if ($orderGid === '') {
            return false;
        }

        $query = <<<'GQL'
query OrderExists($id: ID!) {
  node(id: $id) {
    __typename
    ... on Order { id }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['id' => $orderGid]);
        if (isset($res['errors'])) {
            return true;
        }

        $type = (string) data_get($res, 'data.node.__typename', '');
        $id = (string) data_get($res, 'data.node.id', '');

        return $type === 'Order' && $id !== '';
    }

    /**
     * @param array<int, string> $tags
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function addOrderTags(Shop $shop, string $orderGid, array $tags): array
    {
        $mutation = <<<'GQL'
mutation AddTags($id: ID!, $tags: [String!]!) {
  tagsAdd(id: $id, tags: $tags) {
    userErrors { field message }
    node { id }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'id' => $orderGid,
            'tags' => array_values($tags),
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.tagsAdd.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }


    /**
     * Ensure pinned metafield definitions exist for order fields.
     */
    public function ensureOrderMetafieldDefinitions(Shop $shop): array
    {
        $definitions = [
            [
                'name'      => 'PrestaShop Order ID',
                'key'       => 'order_id',
                'type'      => 'single_line_text_field',
                'namespace' => 'prestashop',
            ],
            [
                'name'      => 'PrestaShop Order Reference',
                'key'       => 'order_number',
                'type'      => 'single_line_text_field',
                'namespace' => 'prestashop',
            ],
            [
                'name'      => 'PrestaShop Payment Method',
                'key'       => 'payment_method_name',
                'type'      => 'single_line_text_field',
                'namespace' => 'prestashop',
            ],
            [
                'name'      => 'Mapped Payment Method',
                'key'       => 'payment_method_mapped',
                'type'      => 'single_line_text_field',
                'namespace' => 'prestashop',
            ],
            [
                'name'      => 'PrestaShop Invoice PDF',
                'key'       => 'invoice_pdf',
                'type'      => 'url',
                'namespace' => 'prestashop',
            ],
            [
                'name'      => 'PrestaShop Delivery Slip PDF',
                'key'       => 'delivery_pdf',
                'type'      => 'url',
                'namespace' => 'prestashop',
            ],
        ];

        $mutation = <<<'GQL'
mutation CreateDef($definition: MetafieldDefinitionInput!) {
  metafieldDefinitionCreate(definition: $definition) {
    createdDefinition { id }
    userErrors { field message }
  }
}
GQL;

        foreach ($definitions as $def) {
            $defCacheKey = 'shopify:metafield_def_created:order:'.$shop->id.':'.$def['namespace'].':'.$def['key'];
            if (\Cache::get($defCacheKey)) {
                continue;
            }

            $res = $this->client->query($shop, $mutation, [
                'definition' => [
                    'name'      => $def['name'],
                    'namespace' => $def['namespace'],
                    'key'       => $def['key'],
                    'ownerType' => 'ORDER',
                    'type'      => $def['type'],
                    'pin'       => true,
                ],
            ]);

            if (isset($res['errors'])) {
                \Log::warning('Failed to create order metafield definition', [
                    'key'    => $def['key'],
                    'errors' => $res['errors'],
                ]);
                continue;
            }

            $userErrors = data_get($res, 'data.metafieldDefinitionCreate.userErrors', []);
            if (is_array($userErrors) && count($userErrors) > 0) {
                $allNonFatal = array_filter($userErrors, function ($e) {
                    $msg = strtolower((string) data_get($e, 'message', ''));
                    return str_contains($msg, 'key is in use') || str_contains($msg, 'already exists');
                });
                if (count($allNonFatal) !== count($userErrors)) {
                    \Log::warning('Order metafield definition userErrors', [
                        'key'        => $def['key'],
                        'userErrors' => $userErrors,
                    ]);
                    continue;
                }
            }

            \Cache::put($defCacheKey, 1, now()->addDays(7));
        }

        return ['ok' => true];
    }

    /**
     * @param array<int, array<string, mixed>> $metafields
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function setOrderMetafields(Shop $shop, string $orderGid, array $metafields): array
    {
        $this->ensureOrderMetafieldDefinitions($shop);

        $mutation = <<<'GQL'
mutation SetMetafields($metafields: [MetafieldsSetInput!]!) {
  metafieldsSet(metafields: $metafields) {
    userErrors { field message }
    metafields { id namespace key }
  }
}
GQL;

        $inputs = [];
        foreach ($metafields as $m) {
            if (!is_array($m)) {
                continue;
            }

            $ns = (string) ($m['namespace'] ?? '');
            $key = (string) ($m['key'] ?? '');
            $type = (string) ($m['type'] ?? '');
            $value = $m['value'] ?? null;

            if ($ns === '' || $key === '' || $type === '' || $value === null) {
                continue;
            }

            $inputs[] = [
                'ownerId' => $orderGid,
                'namespace' => $ns,
                'key' => $key,
                'type' => $type,
                'value' => is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
        }

        if (count($inputs) === 0) {
            return ['ok' => true];
        }

        $res = $this->client->query($shop, $mutation, [
            'metafields' => $inputs,
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.metafieldsSet.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    /**
     * Fetch the Shopify order's status.
     * Returns array of order status details or null if order not found.
     *
     * @return array{id: string, displayFinancialStatus: string, displayFulfillmentStatus: string, cancelledAt: ?string}|null
     */
    public function getShopifyOrderStatus(Shop $shop, string $orderGid): ?array
    {
        $orderGid = trim($orderGid);
        if ($orderGid === '') {
            return null;
        }

        $query = <<<'GQL'
query GetOrderDetails($id: ID!) {
  order(id: $id) {
    id
    displayFinancialStatus
    displayFulfillmentStatus
    cancelledAt
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['id' => $orderGid]);
        if (isset($res['errors'])) {
            return null;
        }

        $order = data_get($res, 'data.order');
        return is_array($order) ? $order : null;
    }

    public function closeOrder(Shop $shop, string $orderGid): array
    {
        $mutation = <<<'GRAPHQL'
mutation orderClose($id: ID!) {
  orderClose(input: {id: $id}) {
    order { id }
    userErrors { field message }
  }
}
GRAPHQL;

        $res = $this->client->query($shop, $mutation, ['id' => $orderGid]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.orderClose.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        return count($userErrors) > 0 ? ['userErrors' => $userErrors] : ['ok' => true];
    }

    public function archiveOrder(Shop $shop, string $orderGid): array
    {
        return $this->closeOrder($shop, $orderGid);
    }

    public function cancelOrder(Shop $shop, string $orderGid): array
    {
        $mutation = <<<'GRAPHQL'
mutation orderCancel($id: ID!) {
  orderCancel(orderId: $id, reason: OTHER, refund: false, restock: true, notifyCustomer: false) {
    orderCancelUserErrors { field message }
  }
}
GRAPHQL;

        $res = $this->client->query($shop, $mutation, ['id' => $orderGid]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.orderCancel.orderCancelUserErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        return count($userErrors) > 0 ? ['userErrors' => $userErrors] : ['ok' => true];
    }
}
