<?php

namespace App\Services\Migration;

use App\Models\Shop;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use Illuminate\Support\Facades\Cache;

class ShopifyProductSyncService
{
    private ShopifyAdminGraphqlClient $client;

    private const CUSTOM_ID_NAMESPACE = 'prestashop';

    private const CUSTOM_ID_KEY = 'custom_id';

    public function __construct(ShopifyAdminGraphqlClient $client)
    {
        $this->client = $client;
    }

    /**
     * @return array{productGid?: string, variantIdByPrestashopId?: array<string, string>, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function upsertByCustomId(Shop $shop, string $sourceId, array $productSetPayload): array
    {
        $ensure = $this->ensurePrestashopIdMetafieldDefinition($shop);
        if (! empty($ensure['errors']) || ! empty($ensure['userErrors'])) {
            return $ensure;
        }

        $mutation = <<<'GQL'
mutation UpsertProduct($input: ProductSetInput!, $identifier: ProductSetIdentifiers) {
  productSet(synchronous: true, input: $input, identifier: $identifier) {
    product {
      id
      title
      variants(first: 100) {
        nodes {
          id
          metafield(namespace: "prestashop", key: "variant_id") {
            value
          }
        }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $prestashopId = trim($sourceId);
        if ($prestashopId === '') {
            return ['userErrors' => [['message' => 'Missing Prestashop sourceId for identifier']]];
        }

        $res = $this->client->query($shop, $mutation, [
            'input' => $productSetPayload,
            'identifier' => [
                'customId' => [
                    'namespace' => self::CUSTOM_ID_NAMESPACE,
                    'key' => self::CUSTOM_ID_KEY,
                    'value' => $prestashopId,
                ],
            ],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.productSet.userErrors', []);
        if (is_array($userErrors) && count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        $productId = data_get($res, 'data.productSet.product.id');
        if (is_string($productId) && $productId !== '') {
            return [
                'productGid' => $productId,
                'variantIdByPrestashopId' => $this->variantMapFromProductSetResponse($res),
            ];
        }

        return ['userErrors' => [['message' => 'Shopify productSet did not return a product id']]];
    }

    /**
     * Ensure metafield definitions exist for each PrestaShop product feature.
     * Features are dynamic (user-defined), so definitions are created on-the-fly
     * as each product is processed, with 7-day caching per definition key.
     *
     * @param array<int, array{feature_name: string, feature_value: string}> $features
     */
    public function ensureFeatureMetafieldDefinitions(Shop $shop, array $features): void
    {
        $mutation = <<<'GQL'
mutation CreateDef($definition: MetafieldDefinitionInput!) {
  metafieldDefinitionCreate(definition: $definition) {
    createdDefinition { id }
    userErrors { field message }
  }
}
GQL;

        foreach ($features as $feature) {
            $fname = trim((string) ($feature['feature_name'] ?? ''));
            if ($fname === '') {
                continue;
            }
            $key = 'feature_' . strtolower(preg_replace('/[^a-z0-9_]/i', '_', $fname));
            $key = trim($key, '_');

            $defCacheKey = 'shopify:metafield_def_created:' . $shop->id . ':' . self::CUSTOM_ID_NAMESPACE . ':' . $key . ':feature';
            if (Cache::get($defCacheKey)) {
                continue;
            }

            $res = $this->client->query($shop, $mutation, [
                'definition' => [
                    'name'      => $fname,
                    'namespace' => self::CUSTOM_ID_NAMESPACE,
                    'key'       => $key,
                    'ownerType' => 'PRODUCT',
                    'type'      => 'single_line_text_field',
                    'pin'       => true,
                ],
            ]);

            if (isset($res['errors'])) {
                Log::warning('Failed to create feature metafield definition', [
                    'key'    => $key,
                    'name'   => $fname,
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
                    Log::warning('Feature metafield definition userErrors', [
                        'key'        => $key,
                        'name'       => $fname,
                        'userErrors' => $userErrors,
                    ]);
                    continue;
                }
            }

            Cache::put($defCacheKey, 1, now()->addDays(7));
        }
    }

    /**
     * Ensure pinned metafield definitions exist for virtual and pack product fields.
     * Called once per shop (cached for 7 days) before setting product metafields.
     *
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function ensureProductTypeMetafieldDefinitions(Shop $shop): array
    {
        $definitions = [
            [
                'name'      => 'Is Virtual Product',
                'key'       => 'is_virtual',
                'type'      => 'boolean',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Digital File URLs',
                'key'       => 'digital_file_url',
                'type'      => 'list.single_line_text_field',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Digital File Names',
                'key'       => 'digital_file_name',
                'type'      => 'list.single_line_text_field',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Digital File IDs',
                'key'       => 'digital_file_id',
                'type'      => 'list.single_line_text_field',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Is Pack Product',
                'key'       => 'is_pack',
                'type'      => 'boolean',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Pack Components',
                'key'       => 'pack_components',
                'type'      => 'json',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Pack Stock Type',
                'key'       => 'pack_stock_type',
                'type'      => 'number_integer',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Specific Prices',
                'key'       => 'specific_prices',
                'type'      => 'json',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Customer Group Prices',
                'key'       => 'customer_group_prices',
                'type'      => 'json',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Tier Prices',
                'key'       => 'tier_prices',
                'type'      => 'json',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
            ],
            [
                'name'      => 'Tax Info',
                'key'       => 'tax_info',
                'type'      => 'json',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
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
            $defCacheKey = 'shopify:metafield_def_created:'.$shop->id.':'.$def['namespace'].':'.$def['key'];
            if (Cache::get($defCacheKey)) {
                continue;
            }

            $res = $this->client->query($shop, $mutation, [
                'definition' => [
                    'name'      => $def['name'],
                    'namespace' => $def['namespace'],
                    'key'       => $def['key'],
                    'ownerType' => 'PRODUCT',
                    'type'      => $def['type'],
                    'pin'       => true,
                ],
            ]);

            if (isset($res['errors'])) {
                \Illuminate\Support\Facades\Log::warning('Failed to create metafield definition', [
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
                    \Illuminate\Support\Facades\Log::warning('Metafield definition userErrors', [
                        'key'        => $def['key'],
                        'userErrors' => $userErrors,
                    ]);
                    continue;
                }
            }

            Cache::put($defCacheKey, 1, now()->addDays(7));
        }

        return ['ok' => true];
    }

    /**
     * Shopify requires the metafield definition to exist when using ProductSetIdentifiers.customId.
     *
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function ensurePrestashopIdMetafieldDefinition(Shop $shop): array
    {
        $cacheKey = 'shopify:product_custom_id_definition_ensured:'.$shop->id;
        if (Cache::get($cacheKey)) {
            return ['ok' => true];
        }

        $query = <<<'GQL'
query FindDef {
  metafieldDefinitions(first: 1, ownerType: PRODUCT, namespace: "prestashop", key: "custom_id") {
    nodes { id name namespace key type { name } }
  }
}
GQL;

        $res = $this->client->query($shop, $query, []);
        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $existingId = (string) data_get($res, 'data.metafieldDefinitions.nodes.0.id', '');
        if ($existingId !== '') {
            Cache::put($cacheKey, 1, now()->addDays(7));

            return ['ok' => true];
        }

        $mutation = <<<'GQL'
mutation CreateDef($definition: MetafieldDefinitionInput!) {
  metafieldDefinitionCreate(definition: $definition) {
    createdDefinition { id }
    userErrors { field message }
  }
}
GQL;

        $create = $this->client->query($shop, $mutation, [
            'definition' => [
                'name' => 'Prestashop Custom ID',
                'namespace' => self::CUSTOM_ID_NAMESPACE,
                'key' => self::CUSTOM_ID_KEY,
                'ownerType' => 'PRODUCT',
                'type' => 'id',
                'pin' => true,
            ],
        ]);

        if (isset($create['errors'])) {
            return ['errors' => $create['errors']];
        }

        $userErrors = data_get($create, 'data.metafieldDefinitionCreate.userErrors', []);
        if (is_array($userErrors) && count($userErrors) > 0) {
            // "Key is in use" means the definition already exists — treat as success.
            $nonFatal = array_filter($userErrors, function ($e) {
                $msg = strtolower((string) data_get($e, 'message', ''));
                return str_contains($msg, 'key is in use') || str_contains($msg, 'already exists');
            });
            if (count($nonFatal) === count($userErrors)) {
                Cache::put($cacheKey, 1, now()->addDays(7));
                return ['ok' => true];
            }
            return ['userErrors' => $userErrors];
        }

        Cache::put($cacheKey, 1, now()->addDays(7));

        return ['ok' => true];
    }

    /**
     * @param  array<string, mixed>  $res
     * @return array<string, string>
     */
    private function variantMapFromProductSetResponse(array $res): array
    {
        $nodes = data_get($res, 'data.productSet.product.variants.nodes', []);
        $nodes = is_array($nodes) ? $nodes : [];

        $map = [];
        foreach ($nodes as $n) {
            $variantId = (string) data_get($n, 'id', '');
            $swId = (string) data_get($n, 'metafield.value', '');
            if ($variantId !== '' && $swId !== '') {
                $map[$swId] = $variantId;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, array{namespace: string, key: string, type: string, value: string}>  $metafields
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function setProductMetafields(Shop $shop, string $productGid, array $metafields): array
    {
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
            if (! is_array($m)) {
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
                'ownerId' => $productGid,
                'namespace' => $ns,
                'key' => $key,
                'type' => $type,
                'value' => is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
        }

        if (count($inputs) === 0) {
            return ['ok' => true];
        }

        // Shopify's metafieldsSet mutation accepts up to ~25 metafields per call.
        // Products with many features + specific prices + custom fields can exceed this,
        // so we batch in chunks of 20.
        $allUserErrors = [];
        foreach (array_chunk($inputs, 20) as $chunk) {
            $res = $this->client->query($shop, $mutation, [
                'metafields' => $chunk,
            ]);

            if (isset($res['errors'])) {
                return ['errors' => $res['errors']];
            }

            $userErrors = data_get($res, 'data.metafieldsSet.userErrors', []);
            $userErrors = is_array($userErrors) ? $userErrors : [];
            foreach ($userErrors as $ue) {
                $allUserErrors[] = $ue;
            }
        }

        if (count($allUserErrors) > 0) {
            return ['userErrors' => $allUserErrors];
        }

        return ['ok' => true];
    }
}
