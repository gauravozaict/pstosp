<?php

namespace App\Services\Migration;

use App\Models\Shop;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Syncs PrestaShop translated content to Shopify via two mechanisms:
 *
 * 1. Shopify Translations API (translationsRegister mutation) — pushes locale-specific
 *    strings into Shopify's native multilingual system for storefront display.
 *
 * 2. Shopify Metafields — stores a JSON snapshot of all translations under the
 *    'prestashop_translations' namespace for reference/custom usage.
 *
 * Design principles:
 * - NEVER throws exceptions — all errors are logged and returned as soft failures.
 * - Zero overhead when no languages are configured (early return).
 * - All locales batched into a single translationsRegister call per resource.
 */
class ShopifyTranslationSyncService
{
    private ShopifyAdminGraphqlClient $client;

    /**
     * Mapping from PrestaShop translation field name → Shopify translation key.
     * These are the standard keys recognised by Shopify's Translations API.
     */
    private const FIELD_MAP = [
        'name'              => 'title',
        'description'       => 'body_html',
        'description_short' => 'body_html',
        'meta_title'        => 'meta_title',
        'metaTitle'         => 'meta_title',
        'meta_description'  => 'meta_description',
        'metaDescription'   => 'meta_description',
    ];

    /**
     * Mapping for Collection translation keys.
     */
    private const COLLECTION_FIELD_MAP = [
        'name'              => 'title',
        'description'       => 'body_html',
        'meta_title'        => 'meta_title',
        'metaTitle'         => 'meta_title',
        'meta_description'  => 'meta_description',
        'metaDescription'   => 'meta_description',
    ];

    public function __construct(ShopifyAdminGraphqlClient $client)
    {
        $this->client = $client;
    }

    /**
     * Sync translations for a Shopify resource (product, collection, etc.).
     *
     * @param  array<string, array<string, string>>  $translationsByLocale
     *         Format: ['fr-FR' => ['name' => '...', 'description' => '...'], ...]
     * @param  array<string, string>  $fieldMap  Optional override of FIELD_MAP
     * @return array{ok?: bool, errors?: mixed}
     */
    public function syncTranslations(
        Shop $shop,
        string $resourceGid,
        array $translationsByLocale,
        array $fieldMap = []
    ): array {
        if (empty($translationsByLocale)) {
            return ['ok' => true];
        }

        $map = !empty($fieldMap) ? $fieldMap : self::FIELD_MAP;

        $shopLocalesInfo = $this->getShopLocales($shop);
        $primaryLocale = $shopLocalesInfo['primary'] ?? 'en';
        $publishedLocales = $shopLocalesInfo['published'] ?? [];

        // Fetch translatable content digests from Shopify
        $digests = $this->getTranslatableContentDigests($shop, $resourceGid);

        // Build all TranslationInput entries, grouped by locale
        $translationInputs = [];
        foreach ($translationsByLocale as $locale => $fields) {
            if (!is_array($fields) || $locale === '') {
                continue;
            }

            $mappedLocale = $this->matchLocale($locale, $publishedLocales);
            if ($mappedLocale === null || strtolower($mappedLocale) === strtolower($primaryLocale)) {
                continue;
            }

            foreach ($fields as $psField => $value) {
                $shopifyKey = $map[$psField] ?? null;
                if ($shopifyKey === null) {
                    continue;
                }
                $value = trim((string) $value);
                if ($value === '') {
                    continue;
                }

                // If the key is not in Shopify's translatableContent list, we skip it
                $digest = $digests[$shopifyKey] ?? null;
                if ($digest === null) {
                    continue;
                }

                $translationInputs[] = [
                    'locale' => $mappedLocale,
                    'key'    => $shopifyKey,
                    'value'  => $value,
                    'translatableContentDigest' => $digest,
                ];
            }
        }

        if (empty($translationInputs)) {
            return ['ok' => true];
        }

        $result = ['ok' => true];

        // --- 1. Shopify Translations API ---
        try {
            $transResult = $this->pushTranslationsApi($shop, $resourceGid, $translationInputs);
            if (!empty($transResult['errors']) || !empty($transResult['userErrors'])) {
                Log::warning('ShopifyTranslationSyncService: translationsRegister partial failure', [
                    'resource_gid' => $resourceGid,
                    'result'       => $transResult,
                    'translation_inputs' => $translationInputs,
                    'shop_locales' => $shopLocalesInfo,
                ]);
                $result['translation_api_errors'] = $transResult;
            }
        } catch (\Throwable $e) {
            Log::warning('ShopifyTranslationSyncService: translationsRegister exception (non-fatal)', [
                'resource_gid' => $resourceGid,
                'error'        => $e->getMessage(),
            ]);
            $result['translation_api_exception'] = $e->getMessage();
        }

        // --- 2. Store as metafield JSON snapshot ---
        try {
            $mfResult = $this->storeTranslationsMetafield($shop, $resourceGid, $translationsByLocale);
            if (!empty($mfResult['errors']) || !empty($mfResult['userErrors'])) {
                Log::warning('ShopifyTranslationSyncService: metafield storage partial failure', [
                    'resource_gid' => $resourceGid,
                    'result'       => $mfResult,
                ]);
                $result['metafield_errors'] = $mfResult;
            }
        } catch (\Throwable $e) {
            Log::warning('ShopifyTranslationSyncService: metafield storage exception (non-fatal)', [
                'resource_gid' => $resourceGid,
                'error'        => $e->getMessage(),
            ]);
            $result['metafield_exception'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Sync collection translations using the collection-specific field map.
     *
     * @param  array<string, array<string, string>>  $translationsByLocale
     */
    public function syncCollectionTranslations(
        Shop $shop,
        string $collectionGid,
        array $translationsByLocale
    ): array {
        return $this->syncTranslations($shop, $collectionGid, $translationsByLocale, self::COLLECTION_FIELD_MAP);
    }

    /**
     * Push translations via Shopify's Translations API.
     * All locales are sent in a single mutation call.
     *
     * @param  array<int, array{locale: string, key: string, value: string, translatableContentDigest: string}>  $translationInputs
     */
    private function pushTranslationsApi(Shop $shop, string $resourceGid, array $translationInputs): array
    {
        $mutation = <<<'GQL'
mutation TranslationsRegister($resourceId: ID!, $translations: [TranslationInput!]!) {
  translationsRegister(resourceId: $resourceId, translations: $translations) {
    translations {
      locale
      key
      value
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'resourceId'   => $resourceGid,
            'translations' => $translationInputs,
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.translationsRegister.userErrors', []);
        if (is_array($userErrors) && count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    /**
     * Store all translations as a single JSON metafield for reference.
     * Namespace: 'prestashop_translations', key: 'all_translations'
     *
     * @param  array<string, array<string, string>>  $translationsByLocale
     */
    private function storeTranslationsMetafield(Shop $shop, string $resourceGid, array $translationsByLocale): array
    {
        $json = json_encode($translationsByLocale, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || $json === '') {
            return ['ok' => true];
        }

        // Shopify metafield value limit is 512KB
        if (strlen($json) > 512000) {
            return ['ok' => true, 'skipped' => 'translations_too_large'];
        }

        $mutation = <<<'GQL'
mutation SetTranslationMeta($metafields: [MetafieldsSetInput!]!) {
  metafieldsSet(metafields: $metafields) {
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'metafields' => [[
                'ownerId'   => $resourceGid,
                'namespace' => 'prestashop_translations',
                'key'       => 'all_translations',
                'type'      => 'json',
                'value'     => $json,
            ]],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.metafieldsSet.userErrors', []);
        if (is_array($userErrors) && count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    /**
     * Fetch digests for all translatable content of the given resource GID.
     *
     * @return array<string, string> Key-to-digest mapping
     */
    private function getTranslatableContentDigests(Shop $shop, string $resourceGid): array
    {
        $query = <<<'GQL'
query getTranslatableResource($id: ID!) {
  translatableResource(resourceId: $id) {
    translatableContent {
      key
      digest
    }
  }
}
GQL;
        try {
            $res = $this->client->query($shop, $query, ['id' => $resourceGid]);
            $digests = [];
            $contents = data_get($res, 'data.translatableResource.translatableContent', []);
            if (is_array($contents)) {
                foreach ($contents as $item) {
                    if (isset($item['key'], $item['digest'])) {
                        $digests[$item['key']] = $item['digest'];
                    }
                }
            }
            return $digests;
        } catch (\Throwable $e) {
            Log::warning('ShopifyTranslationSyncService: Failed to fetch translatable resource digests', [
                'resource_gid' => $resourceGid,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    /**
     * Fetch the list of published locales and primary locale for the shop.
     * Caches the list for 24 hours to minimize API overhead.
     *
     * @return array{primary: string, published: array<string>}
     */
    public function getShopLocales(Shop $shop): array
    {
        $cacheKey = 'shopify_shop_locales:' . $shop->id;
        $locales = Cache::get($cacheKey);
        if (is_array($locales) && !empty($locales['published'])) {
            return $locales;
        }

        $query = <<<'GQL'
query {
  shopLocales {
    locale
    primary
    published
  }
}
GQL;
        try {
            $res = $this->client->query($shop, $query);
            $primary = 'en';
            $published = [];
            $data = data_get($res, 'data.shopLocales', []);
            if (is_array($data)) {
                foreach ($data as $item) {
                    if (is_array($item)) {
                        $locale = strtolower(trim((string)$item['locale']));
                        if ($item['primary'] ?? false) {
                            $primary = $locale;
                        }
                        if ($item['published'] ?? false) {
                            $published[] = $locale;
                        }
                    }
                }
            }
            $result = [
                'primary' => $primary,
                'published' => $published,
            ];

            if (!empty($published)) {
                Cache::put($cacheKey, $result, now()->addDay());
            } else {
                Cache::put($cacheKey, $result, now()->addSeconds(10));
            }

            return $result;
        } catch (\Throwable $e) {
            Log::warning('ShopifyTranslationSyncService: Failed to query shopLocales', [
                'shop' => $shop->shop_domain,
                'error' => $e->getMessage()
            ]);
            return [
                'primary' => 'en',
                'published' => [],
            ];
        }
    }

    /**
     * Match the target locale to one of the shop's published locales.
     * e.g., 'de-DE' -> 'de'
     *
     * @param  array<string>  $shopLocales
     */
    private function matchLocale(string $target, array $shopLocales): ?string
    {
        $targetLower = strtolower(trim($target));
        if ($targetLower === '') {
            return null;
        }

        $shopLocalesLower = array_map('strtolower', $shopLocales);

        // 1. Exact match (case-insensitive)
        $exactIdx = array_search($targetLower, $shopLocalesLower, true);
        if ($exactIdx !== false) {
            return $shopLocales[$exactIdx];
        }

        // 2. Base language prefix match (e.g. 'fr-FR' or 'fr-CA' -> match first locale with same base prefix 'fr')
        $targetParts = explode('-', str_replace('_', '-', $targetLower));
        $targetBase = $targetParts[0];

        foreach ($shopLocales as $sl) {
            $slLower = strtolower($sl);
            $slParts = explode('-', str_replace('_', '-', $slLower));
            $slBase = $slParts[0];
            if ($slBase === $targetBase) {
                return $sl;
            }
        }

        // 3. Fallback: if no match, just return the target as-is and let Shopify API handle/reject it.
        return $target;
    }
}
