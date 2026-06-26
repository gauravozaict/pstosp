<?php

namespace App\Services\Migration;

use App\Models\Shop;
use App\Models\ShopifyIdMapping;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use App\Services\Prestashop\PrestashopClient;
use App\Services\Migration\ShopifyTranslationSyncService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ShopifyCollectionSyncService
{
    private ShopifyAdminGraphqlClient $client;

    private ShopifyPublicationService $publication;

    private array $runCache = [];

    public function __construct(ShopifyAdminGraphqlClient $client, ShopifyPublicationService $publication)
    {
        $this->client = $client;
        $this->publication = $publication;
    }

    /**
     * @param  array<string, mixed>  $category  Prestashop category entity
     * @return array{collectionGid?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function ensureCollection(Shop $shop, string $prestashopCategoryId, array $category): array
    {
        $input = $this->buildCollectionInput($category);

        $cacheKey = "{$shop->id}:{$prestashopCategoryId}";
        $collectionGid = $this->runCache[$cacheKey] ?? null;

        if (! $collectionGid) {
            $ensure = $this->ensureCollectionExists($shop, $prestashopCategoryId, $input, null);
            if (! empty($ensure['errors']) || ! empty($ensure['userErrors'])) {
                return $ensure;
            }
            $collectionGid = $ensure['collectionGid'];
            $this->runCache[$cacheKey] = $collectionGid;
        }

        return ['collectionGid' => $collectionGid];
    }

    /**
     * @param  array<string, mixed>  $category  Prestashop category entity (from product.categories)
     * @param  bool  $forceUpdate  If true, bypasses the content-hash cache and always pushes updates to Shopify
     * @param  array  $enabledLanguages  Active languages list from PrestaShop
     * @return array{collectionGid?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function upsertCollectionForCategoryAndAddProduct(Shop $shop, string $prestashopCategoryId, array $category, string $productGid, bool $forceUpdate = false, array $enabledLanguages = []): array
    {
        $input = $this->buildCollectionInput($category);
        $cacheKey = "{$shop->id}:{$prestashopCategoryId}";
        $collectionGid = $this->runCache[$cacheKey] ?? null;

        if ($forceUpdate) {
            // Force re-check: clear per-run cache so ensureCollectionExists runs again
            unset($this->runCache[$cacheKey]);
            $collectionGid = null;
        }

        if (! $collectionGid) {
            $ensure = $this->ensureCollectionExists($shop, $prestashopCategoryId, $input, $productGid, $forceUpdate);
            if (! empty($ensure['errors']) || ! empty($ensure['userErrors'])) {
                return $ensure;
            }
            $collectionGid = $ensure['collectionGid'];
            $this->runCache[$cacheKey] = $collectionGid;
        }

        $result = $this->addProductToCollection($shop, $collectionGid, $productGid);

        // --- Non-blocking collection translation sync ---
        if ($collectionGid && count($enabledLanguages) > 0) {
            try {
                $translationsByLocale = PrestashopClient::extractTranslationsFromEntity($category, $enabledLanguages, ['name', 'description', 'meta_title', 'meta_description']);
                if (count($translationsByLocale) > 0) {
                    $translationSync = app(ShopifyTranslationSyncService::class);
                    $translationSync->syncCollectionTranslations($shop, $collectionGid, $translationsByLocale);
                }
            } catch (\Throwable $e) {
                Log::warning('Collection translation sync failed (collection still migrated)', [
                    'shop'                  => $shop->shop_domain,
                    'prestashop_cat_id'     => $prestashopCategoryId,
                    'collection_gid'        => $collectionGid,
                    'error'                 => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $category
     * @return array<string, mixed>
     */
    private function buildCollectionInput(array $category): array
    {
        $title = $this->normalizeText(
            $this->extractLanguageValue(data_get($category, 'translated.name'))
            ?: $this->extractLanguageValue(data_get($category, 'name'))
        ) ?: 'Category';

        $descriptionHtml = $this->normalizeText(
            $this->extractLanguageValue(data_get($category, 'translated.description'))
            ?: $this->extractLanguageValue(data_get($category, 'description'))
        );

        $seoTitle = $this->normalizeText(
            $this->extractLanguageValue(data_get($category, 'translated.meta_title'))
            ?: $this->extractLanguageValue(data_get($category, 'meta_title'))
            ?: $this->extractLanguageValue(data_get($category, 'metaTitle'))
        );
        $seoDescription = $this->normalizeText(
            $this->extractLanguageValue(data_get($category, 'translated.meta_description'))
            ?: $this->extractLanguageValue(data_get($category, 'meta_description'))
            ?: $this->extractLanguageValue(data_get($category, 'metaDescription'))
        );

        $handle = $this->makeHandle(
            $this->extractLanguageValue(data_get($category, 'link_rewrite')) ?: '',
            $title
        );

        $input = [
            'title' => $title,
            'handle' => $handle,
        ];

        if ($descriptionHtml !== '') {
            $input['descriptionHtml'] = $descriptionHtml;
        }

        if ($seoTitle !== '' || $seoDescription !== '') {
            $seo = [];
            if ($seoTitle !== '') {
                $seo['title'] = $seoTitle;
            }
            if ($seoDescription !== '') {
                $seo['description'] = $seoDescription;
            }
            $input['seo'] = $seo;
        }

        // PrestaShop public image URL — Shopify fetches and processes it directly.
        // If the URL points to localhost, skip it (Shopify servers can't reach it).
        $shopifyImageSrc = data_get($category, '_shopify_image_src');
        if (is_string($shopifyImageSrc) && $shopifyImageSrc !== '' && !str_contains($shopifyImageSrc, 'localhost') && !str_contains($shopifyImageSrc, '127.0.0.1') && !str_contains($shopifyImageSrc, '::1')) {
            $input['image'] = ['src' => $shopifyImageSrc];
        }
        // Fallback: legacy _shopify_image_id (fileCreate-based MediaImage ID) for
        // stores that previously migrated with the fileCreate approach.
        $shopifyImageId = data_get($category, '_shopify_image_id');
        if (!isset($input['image']) && is_string($shopifyImageId) && $shopifyImageId !== '') {
            $input['image'] = ['id' => $shopifyImageId];
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>  $category
     */
    private function categoryImageUrl(array $category): ?string
    {
        $media = data_get($category, 'media');
        if (! is_array($media)) {
            return null;
        }

        foreach ($media as $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = trim((string) (data_get($item, 'media.url') ?: data_get($item, 'url') ?: ''));
            if ($url !== '' && (str_starts_with($url, 'http://') || str_starts_with($url, 'https://'))) {
                return $url;
            }
        }

        return null;
    }

    private function extractLanguageValue(mixed $field): string
    {
        return \App\Services\Prestashop\PrestashopClient::extractLanguageValue($field);
    }

    private function normalizeText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_array($value)) {
            return '';
        }
        if (!is_string($value)) {
            return '';
        }

        return trim($value);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  bool  $forceUpdate  If true, bypass content-hash cache and always push collection update to Shopify
     * @return array{collectionGid?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function ensureCollectionExists(Shop $shop, string $categoryId, array $input, ?string $productGid, bool $forceUpdate = false): array
    {
        $title = (string) ($input['title'] ?? 'Category');
        $contentHash = md5(json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $cacheKey = 'shopify:collection_gid:'.$shop->id.':'.$categoryId;
        $cachedGid = Cache::get($cacheKey);
        $existingGid = is_string($cachedGid) ? $cachedGid : '';

        $gidIsFromDb = false;
        $mapping = null;
        if ($existingGid === '') {
            $mapping = ShopifyIdMapping::query()->where([
                'shop_id' => $shop->id,
                'entity_type' => 'collection',
                'source_id' => $categoryId,
            ])->first();

            $existingGid = $mapping ? (string) $mapping->shopify_gid : '';
            if ($existingGid !== '') {
                Cache::put($cacheKey, $existingGid, now()->addDays(7));
                $gidIsFromDb = true;
            }
        }

        if ($existingGid !== '') {
            if (! $gidIsFromDb && ! $this->collectionExistsCached($shop, $existingGid)) {
                $mapping?->delete();
                $existingGid = '';
                Cache::forget($cacheKey);
            }
        }

        if ($existingGid !== '') {
            $updateKey = 'shopify:collection_updated:'.$shop->id.':'.$existingGid.':'.$contentHash;
            $recentlyUpdated = (bool) Cache::get($updateKey, 0);

            $shouldUpdate = $forceUpdate || ! $recentlyUpdated;
            $update = ['ok' => true];
            if ($shouldUpdate) {
                $update = $this->updateCollection($shop, $existingGid, $input);
                if (empty($update['errors']) && empty($update['userErrors'])) {
                    Cache::put($updateKey, 1, now()->addHours(6));
                }
            }
            if (! empty($update['errors']) || ! empty($update['userErrors'])) {
                Log::warning('Collection update failed', [
                    'shop' => $shop->shop_domain,
                    'category_id' => $categoryId,
                    'collection_gid' => $existingGid,
                    'title' => $title,
                    'result' => $update,
                ]);
                if ($this->looksLikeDeletedCollection($update)) {
                    $mapping?->delete();
                    $existingGid = '';
                    Cache::forget($cacheKey);
                    Cache::forget('shopify:collection_exists:'.$shop->id.':'.$existingGid);
                    Cache::forget($updateKey);
                } else {
                    return $update;
                }
            }

            if ($existingGid !== '') {
                $this->tryPublishCollection($shop, $existingGid);
                if ($productGid !== null) {
                    $add = $this->addProductToCollection($shop, $existingGid, $productGid);
                    if (! empty($add['errors']) || ! empty($add['userErrors'])) {
                        Log::warning('Add product to collection failed', [
                            'shop' => $shop->shop_domain,
                            'category_id' => $categoryId,
                            'collection_gid' => $existingGid,
                            'product_gid' => $productGid,
                            'result' => $add,
                        ]);
                        if ($this->looksLikeDeletedCollection($add)) {
                            $mapping?->delete();
                            $existingGid = '';
                            Cache::forget($cacheKey);
                            Cache::forget($updateKey);
                        } else {
                            return $add + ['collectionGid' => $existingGid];
                        }
                    }
                }

                if ($existingGid !== '') {
                    return ['collectionGid' => $existingGid];
                }
            }
        }

        $create = $this->createCollection($shop, $input);
        if (! empty($create['errors']) || ! empty($create['userErrors'])) {
            Log::warning('Collection create failed', [
                'shop' => $shop->shop_domain,
                'category_id' => $categoryId,
                'title' => $title,
                'result' => $create,
            ]);

            return $create;
        }

        $gid = (string) ($create['collectionGid'] ?? '');
        if ($gid !== '') {
            ShopifyIdMapping::query()->updateOrCreate([
                'shop_id' => $shop->id,
                'entity_type' => 'collection',
                'source_id' => $categoryId,
            ], [
                'shopify_gid' => $gid,
            ]);

            Cache::put($cacheKey, $gid, now()->addDays(7));
            Cache::put('shopify:collection_updated:'.$shop->id.':'.$gid.':'.$contentHash, 1, now()->addHours(6));

            $this->tryPublishCollection($shop, $gid);

            if ($productGid !== null) {
                $add = $this->addProductToCollection($shop, $gid, $productGid);
                if (! empty($add['errors']) || ! empty($add['userErrors'])) {
                    Log::warning('Add product to newly created collection failed', [
                        'shop' => $shop->shop_domain,
                        'category_id' => $categoryId,
                        'collection_gid' => $gid,
                        'product_gid' => $productGid,
                        'result' => $add,
                    ]);

                    return $add + ['collectionGid' => $gid];
                }
            }

            return ['collectionGid' => $gid];
        }

        return ['userErrors' => [['message' => 'collectionCreate did not return a collection id']]];
    }

    private function collectionExists(Shop $shop, string $collectionGid): bool
    {
        $query = <<<'GQL'
query CollectionExists($id: ID!) {
  node(id: $id) {
    __typename
    ... on Collection { id }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['id' => $collectionGid]);
        if (isset($res['errors'])) {
            return true;
        }

        $type = (string) data_get($res, 'data.node.__typename', '');
        $id = (string) data_get($res, 'data.node.id', '');

        return $type === 'Collection' && $id !== '';
    }

    private function collectionExistsCached(Shop $shop, string $collectionGid): bool
    {
        $k = 'shopify:collection_exists:'.$shop->id.':'.$collectionGid;
        $cached = Cache::get($k);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $exists = $this->collectionExists($shop, $collectionGid);
        Cache::put($k, $exists ? 1 : 0, now()->addHours(6));

        return $exists;
    }

    /**
     * @param  array{userErrors?: array<int, mixed>, errors?: mixed}  $result
     */
    private function looksLikeDeletedCollection(array $result): bool
    {
        $msgs = [];

        $errors = $result['errors'] ?? null;
        if (is_array($errors)) {
            foreach ($errors as $e) {
                $m = data_get($e, 'message');
                if (is_string($m) && $m !== '') {
                    $msgs[] = $m;
                }
            }
        }

        $userErrors = $result['userErrors'] ?? null;
        if (is_array($userErrors)) {
            foreach ($userErrors as $e) {
                $m = data_get($e, 'message');
                if (is_string($m) && $m !== '') {
                    $msgs[] = $m;
                }
            }
        }

        $joined = strtolower(implode(' | ', $msgs));
        if ($joined === '') {
            return false;
        }

        return str_contains($joined, 'not found')
            || str_contains($joined, 'does not exist')
            || str_contains($joined, 'invalid id')
            || str_contains($joined, 'could not find');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{collectionGid?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function createCollection(Shop $shop, array $input): array
    {
        $mutation = <<<'GQL'
mutation CollectionCreate($input: CollectionInput!) {
  collectionCreate(input: $input) {
    userErrors { field message }
    collection { id }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'input' => $input,
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.collectionCreate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        $id = data_get($res, 'data.collectionCreate.collection.id');
        if (is_string($id) && $id !== '') {
            return ['collectionGid' => $id, 'userErrors' => $userErrors];
        }

        return ['userErrors' => $userErrors];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{collectionGid?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function updateCollection(Shop $shop, string $collectionGid, array $input): array
    {
        $mutation = <<<'GQL'
mutation CollectionUpdate($input: CollectionInput!) {
  collectionUpdate(input: $input) {
    userErrors { field message }
    collection { id }
  }
}
GQL;

        $input['id'] = $collectionGid;

        $res = $this->client->query($shop, $mutation, [
            'input' => $input,
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.collectionUpdate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        $id = data_get($res, 'data.collectionUpdate.collection.id');
        if (is_string($id) && $id !== '') {
            return ['collectionGid' => $id, 'userErrors' => $userErrors];
        }

        return ['userErrors' => $userErrors];
    }

    /**
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function addProductToCollection(Shop $shop, string $collectionGid, string $productGid): array
    {
        if ($this->isAutomatedCollectionCached($shop, $collectionGid)) {
            return ['ok' => true, 'skipped' => true];
        }

        $mutation = <<<'GQL'
mutation CollectionAddProducts($id: ID!, $productIds: [ID!]!) {
  collectionAddProducts(id: $id, productIds: $productIds) {
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'id' => $collectionGid,
            'productIds' => [$productGid],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.collectionAddProducts.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        return ['ok' => true];
    }

    private function isAutomatedCollection(Shop $shop, string $collectionGid): bool
    {
        $query = <<<'GQL'
query CollectionRuleSet($id: ID!) {
  node(id: $id) {
    __typename
    ... on Collection {
      id
      ruleSet {
        appliedDisjunctively
        rules {
          column
          relation
          condition
        }
      }
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['id' => $collectionGid]);
        if (isset($res['errors'])) {
            return false;
        }

        $type = (string) data_get($res, 'data.node.__typename', '');
        if ($type !== 'Collection') {
            return false;
        }

        $ruleSet = data_get($res, 'data.node.ruleSet');
        if (! is_array($ruleSet)) {
            return false;
        }

        $rules = data_get($ruleSet, 'rules', []);
        $rules = is_array($rules) ? $rules : [];

        return count($rules) > 0;
    }

    private function tryPublishCollection(Shop $shop, string $collectionGid): void
    {
        $cacheKey = 'shopify:collection_published:'.$shop->id.':'.$collectionGid;
        if (Cache::get($cacheKey)) {
            return;
        }

        $res = $this->publication->publishToOnlineStore($shop, $collectionGid);
        if (! empty($res['errors']) || ! empty($res['userErrors'])) {
            Log::warning('Collection publish to Online Store failed', [
                'shop' => $shop->shop_domain,
                'collection_gid' => $collectionGid,
                'result' => $res,
            ]);

            return;
        }

        Cache::put($cacheKey, 1, now()->addHours(6));
    }

    private function isAutomatedCollectionCached(Shop $shop, string $collectionGid): bool
    {
        $k = 'shopify:collection_is_automated:'.$shop->id.':'.$collectionGid;
        $cached = Cache::get($k);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $isAutomated = $this->isAutomatedCollection($shop, $collectionGid);
        Cache::put($k, $isAutomated ? 1 : 0, now()->addHours(6));

        return $isAutomated;
    }

    private function makeHandle(string $linkRewrite, string $fallbackTitle): string
    {
        $slug = $linkRewrite !== '' ? $linkRewrite : $fallbackTitle;
        $slug = mb_strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9\-]+/', '-', $slug);
        $slug = trim($slug, '-');
        $slug = preg_replace('/-+/', '-', $slug);

        return mb_substr($slug, 0, 255);
    }
}
