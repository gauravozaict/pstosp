<?php

namespace App\Jobs;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Models\PrestashopConnection;
use App\Models\Shop;
use App\Models\ShopifyIdMapping;
use App\Services\Migration\ImageMigrationService;
use App\Services\Migration\ProductFingerprint;
use App\Services\Migration\ProductPayloadMapper;
use App\Services\Migration\ShopifyCollectionSyncService;
use App\Services\Migration\ShopifyProductSyncService;
use App\Services\Migration\ShopifyPublicationService;
use App\Services\Migration\MigrationRunReportWriter;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use App\Services\Shopify\ShopifyMediaService;
use App\Services\Prestashop\PrestashopClient;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessProductMigrationItemJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 1200;

    private int $runId;

    private string $sourceId;

    /**
     * SAFE CHANGE: This job processes exactly one Prestashop parent product ID.
     * It is idempotent via:
     * - migration_items unique key (run+entity+source)
     * - Shopify productSet customId upsert
     */
    public function __construct(int $runId, string $sourceId)
    {
        $this->runId = $runId;
        $this->sourceId = $sourceId;
    }

    public function handle(): void
    {
        $run = MigrationRun::query()->with('shop.prestashopConnection')->find($this->runId);
        if (! $run) {
            return;
        }

        if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
            return;
        }

        $shop = $run->shop;
        $conn = $shop ? $shop->prestashopConnection : null;

        if (! $shop || ! $conn) {
            return;
        }

        PrestashopClient::$activeLanguageConfig = $conn->language_config;
        try {
            $localesInfo = app(\App\Services\Migration\ShopifyTranslationSyncService::class)->getShopLocales($shop);
            PrestashopClient::$shopifyPrimaryLocale = $localesInfo['primary'] ?? 'en';
        } catch (\Throwable $localesException) {
            \Illuminate\Support\Facades\Log::warning('Failed to get Shopify shop locales context: ' . $localesException->getMessage());
            PrestashopClient::$shopifyPrimaryLocale = 'en';
        }

        if (! $run->shopify_location_gid) {
            return;
        }

        $sourceId = trim((string) $this->sourceId);
        if ($sourceId === '') {
            return;
        }

        $item = MigrationItem::query()->firstOrCreate([
            'migration_run_id' => $run->id,
            'entity_type' => 'product',
            'source_id' => $sourceId,
        ], [
            'status' => 'queued',
        ]);

        // If already completed, do nothing (resume-safe).
        if (in_array($item->status, ['skipped', 'succeeded'], true)) {
            return;
        }

        $item->status = 'running';
        $item->started_at = now();
        $item->error_message = null;
        $item->error_context = null;
        $item->save();

        $prestashop = app(PrestashopClient::class);
        $prestashopShopId = $run->redirect_config['prestashop_shop_id'] ?? null;
        if ($prestashopShopId === null || $prestashopShopId === '') {
            $cacheKeyMap = "migration:product_shop_map:{$run->id}";
            $productShopMap = Cache::get($cacheKeyMap);
            if (is_array($productShopMap) && isset($productShopMap[(string)$sourceId])) {
                $prestashopShopId = $productShopMap[(string)$sourceId];
            } else {
                if ($conn) {
                    $shopsList = $prestashop->fetchShops($conn);
                    if (count($shopsList) === 1) {
                        $prestashopShopId = $conn->prestashop_shop_id;
                    }
                }
            }
        }
        $resolvedShopId = $prestashopShopId;
        if ($resolvedShopId !== null && $resolvedShopId !== '') {
            $prestashop->shopContextId = $resolvedShopId;
        }
        $mapper = app(ProductPayloadMapper::class);
        $fingerprints = app(ProductFingerprint::class);
        $sync = app(ShopifyProductSyncService::class);
        $publication = app(ShopifyPublicationService::class);
        $collectionSync = app(ShopifyCollectionSyncService::class);
        $imageService = app(ImageMigrationService::class);
        $imageService->setAuth((string) $conn->api_key, '');
        $reportWriter = app(MigrationRunReportWriter::class);
        $translationSync = app(\App\Services\Migration\ShopifyTranslationSyncService::class);


        $t0 = microtime(true);
        $tPrestashopParent = 0.0;
        $tPrestashopChildren = 0.0;
        $tMap = 0.0;
        $tShopifyUpsert = 0.0;
        $tMedia = 0.0;
        $tCollections = 0.0;

        $fp = null;
        $payload = null;
        $productGidForReport = null;
        $variantCountForReport = 0;


        try {
            // Fetch the parent and its variant children from Prestashop in a single request when possible.
            $tStep = microtime(true);
            $result = $prestashop->fetchProductWithChildren($conn, $sourceId);
            $parent = $result['parent'] ?? null;
            $children = $result['children'] ?? [];
            $tPrestashopParent += (microtime(true) - $tStep);

            $enabledLanguages = [];
            try {
                $allLanguages = $prestashop->fetchLanguages($conn);
                if (is_array($conn->language_config) && count($conn->language_config) > 0) {
                    $enabledIds = [];
                    foreach ($conn->language_config as $lang) {
                        if (!empty($lang['enabled'])) {
                            $enabledIds[] = (string) $lang['id'];
                        }
                    }
                    $enabledLanguages = array_values(array_filter($allLanguages, function ($l) use ($enabledIds) {
                        return in_array((string) $l['id'], $enabledIds, true);
                    }));
                } else {
                    $enabledLanguages = $allLanguages;
                }
            } catch (\Throwable $langException) {
                Log::warning('Failed to fetch Prestashop languages: ' . $langException->getMessage());
            }

            if (! is_array($parent) || empty($parent['id'])) {
                $this->markFailed($run, $item, 'Prestashop product not found', ['source_id' => $sourceId]);

                return;
            }

            $isVirtual = (string) data_get($parent, 'is_virtual', '0') === '1' || (string) data_get($parent, '_product_type_ps', '') === 'virtual';
            $virtualProductsMode = data_get($run->redirect_config, 'virtual_products_mode');
            if (empty($virtualProductsMode)) {
                $virtualProductsMode = 'skip';
            }

            if ($isVirtual && $virtualProductsMode === 'skip') {
                $item->status = 'skipped';
                $item->finished_at = now();
                $item->error_message = 'Virtual product skipped (no migration option selected)';
                $item->save();
                return;
            }

            if (! is_array($children)) {
                $children = [];
            }

            if (count($children) > 100) {
                $this->markFailed($run, $item, 'Variant count exceeds Shopify limit (100)', ['child_count' => count($children)]);

                return;
            }

            // Resolve the default category name for productType from PrestaShop
            // using a per-job cache to avoid redundant API calls.
            $defaultCategoryId = trim((string) ($parent['id_category_default'] ?? ''));
            if ($defaultCategoryId !== '' && $defaultCategoryId !== '0') {
                $catName = $this->resolveDefaultCategoryName($prestashop, $conn, $defaultCategoryId);
                if ($catName !== '') {
                    $parent['_product_type'] = $catName;
                }
            }

            $tStep = microtime(true);
            $payload = $mapper->mapParentWithVariants($parent, $children, (string) $run->shopify_location_gid, $shop->id);
            $fp = $fingerprints->makeFromRawProduct($payload, $parent, $children);
            $tMap += (microtime(true) - $tStep);

            $variantCountForReport = count(is_array($children) ? $children : []);

            // Ensure feature metafield definitions exist — runs for ALL products,
            // even skipped ones, so that feature metafields display properly in Shopify.
            $features = data_get($parent, '_features', []);
            if (is_array($features) && count($features) > 0) {
                $sync->ensureFeatureMetafieldDefinitions($shop, $features);
            }


            // Track whether we can skip the Shopify upsert (fingerprint match)
            $skipUpsert = false;
            $productGid = null;

            $previousFp = $this->latestSucceededFingerprint($shop->id, $sourceId);
            if (is_string($previousFp) && $previousFp !== '' && is_string($fp) && $fp !== '' && hash_equals($previousFp, $fp)) {
                $mapping = ShopifyIdMapping::query()
                    ->where('shop_id', $shop->id)
                    ->where('entity_type', 'product')
                    ->where('source_id', $sourceId)
                    ->first();

                if ($mapping && is_string($mapping->shopify_gid) && $mapping->shopify_gid !== '') {
                    $exists = $this->shopifyProductExists($shop, $mapping->shopify_gid);
                    if ($exists) {
                        $productGid = $mapping->shopify_gid;
                        $skipUpsert = true;
                    } else {
                        $mapping->delete();
                    }
                }
            }

            if ($skipUpsert) {
                $pubRes = $publication->publishToOnlineStore($shop, $productGid);
                if (! empty($pubRes['errors']) || ! empty($pubRes['userErrors'])) {
                    $ctx = is_array($item->error_context) ? $item->error_context : [];
                    $ctx['publication_sync'] = $pubRes;
                    $item->error_context = $ctx;
                }

                if ($resolvedShopId !== null && $resolvedShopId !== '') {
                    $marketGid = \App\Models\ShopifyIdMapping::query()
                        ->where('shop_id', $shop->id)
                        ->where('entity_type', 'market')
                        ->where('source_id', $resolvedShopId)
                        ->value('shopify_gid');

                    if ($marketGid) {
                        $marketPubRes = $publication->publishToMarket($shop, $productGid, $marketGid);
                        if (! empty($marketPubRes['errors']) || ! empty($marketPubRes['userErrors'])) {
                            $ctx = is_array($item->error_context) ? $item->error_context : [];
                            $ctx['market_publication_sync'] = $marketPubRes;
                            $item->error_context = $ctx;
                        }
                    }
                }

                // --- Translation sync (non-blocking) even for skipped products ---
                try {
                    if (count($enabledLanguages) > 0) {
                        $translationsByLocale = PrestashopClient::extractTranslationsFromEntity($parent, $enabledLanguages, ['name', 'description', 'description_short', 'meta_title', 'meta_description']);
                        if (count($translationsByLocale) > 0) {
                            $transRes = $translationSync->syncTranslations($shop, $productGid, $translationsByLocale);
                            if (!empty($transRes['translation_api_errors']) || !empty($transRes['metafield_errors'])) {
                                $ctx = is_array($item->error_context) ? $item->error_context : [];
                                $ctx['translation_sync'] = $transRes;
                                $item->error_context = $ctx;
                            }
                        }
                    }
                } catch (\Throwable $translationException) {
                    Log::warning('Product translation sync failed for skipped product', [
                        'run_id'    => $run->id,
                        'shop'      => $shop->shop_domain,
                        'source_id' => $sourceId,
                        'error'     => $translationException->getMessage(),
                    ]);
                }

                $item->status = 'skipped';
                $item->fingerprint = $fp;
                $item->finished_at = now();
                $item->save();
                try {
                    app(MigrationRunReportWriter::class)->appendRow($run, [
                        'prestashop_product_id'       => $item->source_id,
                        'prestashop_variant_id'       => '',
                        'product_type'                => (string) data_get($parent, '_product_type_ps', ''),
                        'product_title'               => (string) data_get($payload, 'title', ''),
                        'variant_count'               => $variantCountForReport,
                        'status'                      => 'skipped',
                        'reason'                      => 'No changes detected',
                        'shopify_product_gid'         => $productGid,
                        'shopify_variant_gids'        => '',
                        'error_context'               => '',
                        'migrated_at_utc'             => $item->finished_at ? $item->finished_at->toDateTimeString() : '',
                    ]);
                } catch (\Throwable $ignore) {}

                $this->incrementRunCounters($run->id, ['processed' => 1]);

                return;
            }

            // ── Non-skipped (new or changed product) ──
            // Serialize Shopify writes per shop with sharding to allow controlled parallelism.
            $lock = Cache::lock($this->productWriteLockKey($shop->id, $sourceId), 300);
            $tStep = microtime(true);
            $upsert = $lock->block(120, function () use ($sync, $shop, $sourceId, $payload) {
                return $sync->upsertByCustomId($shop, $sourceId, $payload);
            });
            $tShopifyUpsert += (microtime(true) - $tStep);

            if (! empty($upsert['errors'])) {
                $err0 = is_array($upsert['errors']) ? ($upsert['errors'][0] ?? null) : null;
                $status = is_array($err0) ? ($err0['status'] ?? null) : null;
                $msg = is_array($err0) ? (string) ($err0['message'] ?? '') : '';

                if ($this->isShopifyRateLimited($status, $msg)) {
                    $this->requeueRateLimited($item, $fp, ['errors' => $upsert['errors']]);
                    $this->release(60);

                    return;
                }

                $this->markFailed($run, $item, 'Shopify API error', ['errors' => $upsert['errors'], 'fingerprint' => $fp]);

                return;
            }

            if (! empty($upsert['userErrors'])) {
                $firstUserErr = is_array($upsert['userErrors']) ? ($upsert['userErrors'][0] ?? null) : null;
                $userMsg = is_array($firstUserErr) ? (string) ($firstUserErr['message'] ?? '') : '';

                if ($this->isShopifyRateLimited(null, $userMsg)) {
                    $this->requeueRateLimited($item, $fp, ['userErrors' => $upsert['userErrors']]);
                    $this->release(60);

                    return;
                }

                $this->markFailed($run, $item, 'Shopify userErrors', ['userErrors' => $upsert['userErrors'], 'fingerprint' => $fp]);

                return;
            }

            $productGidForReport = (string) ($upsert['productGid'] ?? '');
            $productGid = $productGidForReport;
            if ($productGid === '') {
                $this->markFailed($run, $item, 'Shopify did not return product id', ['fingerprint' => $fp]);

                return;
            }

            ShopifyIdMapping::query()->updateOrCreate([
                'shop_id' => $shop->id,
                'entity_type' => 'product',
                'source_id' => $sourceId,
            ], [
                'shopify_gid' => $productGid,
            ]);

            $pubRes = $publication->publishToOnlineStore($shop, $productGid);
            if (! empty($pubRes['errors']) || ! empty($pubRes['userErrors'])) {
                $ctx = is_array($item->error_context) ? $item->error_context : [];
                $ctx['publication_sync'] = $pubRes;
                $item->error_context = $ctx;
            }

            if ($resolvedShopId !== null && $resolvedShopId !== '') {
                $marketGid = \App\Models\ShopifyIdMapping::query()
                    ->where('shop_id', $shop->id)
                    ->where('entity_type', 'market')
                    ->where('source_id', $resolvedShopId)
                    ->value('shopify_gid');

                if ($marketGid) {
                    $marketPubRes = $publication->publishToMarket($shop, $productGid, $marketGid);
                    if (! empty($marketPubRes['errors']) || ! empty($marketPubRes['userErrors'])) {
                        $ctx = is_array($item->error_context) ? $item->error_context : [];
                        $ctx['market_publication_sync'] = $marketPubRes;
                        $item->error_context = $ctx;
                    }
                }
            }

            // ── Post-upsert processing (metafields, virtual files, weights, images, collections) ──
            if ($productGid !== null) {
                $sync->ensureProductTypeMetafieldDefinitions($shop);

                $metafields = $mapper->mapPrestashopMetafields($parent, $children, $shop->id);
                if (count($metafields) > 0) {
                    $tStep = microtime(true);
                    $mfRes = $sync->setProductMetafields($shop, $productGid, $metafields);
                    $tShopifyUpsert += (microtime(true) - $tStep);
                    if (! empty($mfRes['errors']) || (! empty($mfRes['userErrors']) && is_array($mfRes['userErrors']))) {
                        $ctx = is_array($item->error_context) ? $item->error_context : [];
                        $ctx['metafields_sync'] = $mfRes;
                        $item->error_context = $ctx;
                        $item->save();
                    }
                }

                // Virtual products: download files from PrestaShop, upload to Shopify CDN,
                // store CDN URLs in prestashop.digital_file_url (not PrestaShop URLs).
                if ((string) data_get($parent, '_product_type_ps', '') === 'virtual') {
                    $virtualProductsMode = data_get($run->redirect_config, 'virtual_products_mode');
                    if ($virtualProductsMode === 'script') {
                        $this->syncVirtualProductFilesToShopify(
                            $shop,
                            $productGid,
                            $parent,
                            $conn,
                            $imageService,
                            $sync,
                            $item
                        );
                    }
                }

                // Set variant weights and (for virtual products) disable shipping via
                // productVariantsBulkUpdate
                $isVirtual = (string) data_get($parent, '_product_type_ps', '') === 'virtual';
                $this->updateVariantProperties($shop, $productGid, $parent, $children, $isVirtual);

                // --- Translation sync (non-blocking) ---
                try {
                    if (count($enabledLanguages) > 0) {
                        $translationsByLocale = PrestashopClient::extractTranslationsFromEntity($parent, $enabledLanguages, ['name', 'description', 'description_short', 'meta_title', 'meta_description']);
                        if (count($translationsByLocale) > 0) {
                            $transRes = $translationSync->syncTranslations($shop, $productGid, $translationsByLocale);
                            if (!empty($transRes['translation_api_errors']) || !empty($transRes['metafield_errors'])) {
                                $ctx = is_array($item->error_context) ? $item->error_context : [];
                                $ctx['translation_sync'] = $transRes;
                                $item->error_context = $ctx;
                                $item->save();
                            }
                        }
                    }
                } catch (\Throwable $translationException) {
                    Log::warning('Product translation sync failed (product still migrated)', [
                        'run_id'    => $run->id,
                        'shop'      => $shop->shop_domain,
                        'source_id' => $sourceId,
                        'error'     => $translationException->getMessage(),
                    ]);
                }
            }

            // Media + collections
            $tStep = microtime(true);
            $variantIdByPrestashopId = isset($upsert) && is_array($upsert) ? ($upsert['variantIdByPrestashopId'] ?? null) : null;
            $variantIdByPrestashopId = is_array($variantIdByPrestashopId) ? $variantIdByPrestashopId : null;

            if ($variantIdByPrestashopId === null && is_array($children) && count($children) > 0) {
                $variantIdByPrestashopId = $this->fetchVariantMapFromShopify($shop, $productGid, $children);
            }
            $mediaRes = ['total' => 0, 'created' => 0, 'failed' => 0];
            try {
                $mediaRes = $imageService->migrateProductImages(
                    $shop,
                    $productGid,
                    (string) $conn->api_url,
                    $parent,
                    $children,
                    $variantIdByPrestashopId
                );
                if (! empty($mediaRes['errors'])) {
                    $ctx = is_array($item->error_context) ? $item->error_context : [];
                    $ctx['media_sync'] = $mediaRes;
                    $item->error_context = $ctx;
                    $item->save();
                }
            } catch (\Throwable $mediaException) {
                Log::warning('Product media sync failed (product still migrated)', [
                    'run_id' => $run->id,
                    'shop' => $shop->shop_domain,
                    'source_id' => $sourceId,
                    'product_gid' => $productGid,
                    'error' => $mediaException->getMessage(),
                ]);
                $ctx = is_array($item->error_context) ? $item->error_context : [];
                $ctx['media_sync'] = [
                    'exception' => get_class($mediaException),
                    'message' => $mediaException->getMessage(),
                ];
                $item->error_context = $ctx;
                $item->save();
            }
            $tMedia += (microtime(true) - $tStep);

            if (! empty($mediaRes['failed']) && $mediaRes['failed'] > 0) {
                ProcessProductImageJob::dispatch($shop->id, $sourceId, $productGid);
            }

            $categories = data_get($parent, 'categories', []);
            if (is_array($categories) && count($categories) > 0) {
                foreach ($categories as $cat) {
                    $tCatStart = microtime(true);
                    $cid = (string) data_get($cat, 'id', '');
                    if ($cid === '') {
                        $tCollections += (microtime(true) - $tCatStart);

                        continue;
                    }

                    $fullCategory = $prestashop->fetchCategoryById($conn, $cid);
                    $catPayload = is_array($fullCategory) ? $fullCategory : (is_array($cat) ? $cat : ['name' => 'Category']);

                    // Cache category images globally to avoid redundant uploads
                    if (! array_key_exists($cid, self::$categoryImageCache)) {
                        self::$categoryImageCache[$cid] = $imageService->migrateCategoryImage(
                            $shop, (string) $conn->api_url, $cid
                        );
                    }
                    $catImageId = self::$categoryImageCache[$cid];
                    if ($catImageId !== null) {
                        $catPayload['_shopify_image_src'] = $catImageId;
                    }

                    $title = PrestashopClient::extractLanguageValue(data_get($catPayload, 'translated.name'))
                        ?: PrestashopClient::extractLanguageValue(data_get($catPayload, 'name'))
                        ?: 'Category';
                    $colRes = $collectionSync->upsertCollectionForCategoryAndAddProduct($shop, $cid, $catPayload, $productGid, true, $enabledLanguages);
                    $tCollections += (microtime(true) - $tCatStart);
                    if (! empty($colRes['errors']) || (! empty($colRes['userErrors']) && is_array($colRes['userErrors']))) {
                        $ctx = is_array($item->error_context) ? $item->error_context : [];
                        $ctx['collection_sync'] = $ctx['collection_sync'] ?? [];
                        $ctx['collection_sync'][] = [
                            'category_id' => $cid,
                            'title' => $title,
                            'result' => $colRes,
                        ];
                        $item->error_context = $ctx;
                        $item->save();
                    }
                }
            }

            if ($skipUpsert) {
                $item->status = 'skipped';
                $item->fingerprint = $fp;
                $item->finished_at = now();
                $item->save();

                $runNumber = $reportWriter->getRunNumber($run);
                $reportWriter->appendRow($run, $this->buildProductReportRow(
                    $run, $item, $parent, $children, $payload,
                    'skipped', 'No changes detected — product already up to date in Shopify',
                    (string) ($productGidForReport ?? ''), $runNumber, []
                ));

                $this->incrementRunCounters($run->id, [
                    'processed' => 1,
                ]);
            } else {
                $item->status      = 'succeeded';
                $item->fingerprint = $fp;
                $item->shopify_gid = $productGid;
                $item->finished_at = now();

                // Store a field-level snapshot so the preview can show granular change details
                $existingCtx = is_array($item->error_context) ? $item->error_context : [];
                $existingCtx['field_snapshot'] = [
                    'title'    => (string) data_get($payload, 'title', ''),
                    'status'   => (string) data_get($payload, 'status', ''),
                    'price'    => (string) data_get($payload, 'variants.0.price', ''),
                    'compare'  => (string) data_get($payload, 'variants.0.compareAtPrice', ''),
                    'sku'      => (string) data_get($payload, 'variants.0.sku', ''),
                    'weight'   => (string) data_get($payload, 'variants.0.weight', ''),
                    'vendor'   => (string) data_get($payload, 'vendor', ''),
                    'handle'   => (string) data_get($payload, 'handle', ''),
                    'seo_t'    => (string) data_get($payload, 'seo.title', ''),
                    'seo_d'    => (string) data_get($payload, 'seo.description', ''),
                    'var_cnt'  => (string) count((array) data_get($payload, 'variants', [])),
                    'img_cnt'  => (string) count(app(\App\Services\Migration\ProductFingerprint::class)->extractImageIds($parent, $children)),
                    'cat_ids'  => implode(',', app(\App\Services\Migration\ProductFingerprint::class)->extractCategoryIds($parent)),
                    'tags'     => implode(',', (array) data_get($payload, 'tags', [])),
                    'desc_len' => (string) strlen((string) data_get($payload, 'descriptionHtml', '')),
                ];
                $item->error_context = $existingCtx;
                $item->save();

                $runNumber = $reportWriter->getRunNumber($run);
                $previousSnapshot = $this->previousFieldSnapshot($shop->id, $sourceId);
                $changedFields    = $this->detectChangedFields($existingCtx['field_snapshot'], $previousSnapshot);

                $reportWriter->appendRow($run, $this->buildProductReportRow(
                    $run, $item, $parent, $children, $payload,
                    'succeeded', '',
                    (string) $productGidForReport, $runNumber, $changedFields
                ));

                $this->incrementRunCounters($run->id, [
                    'processed' => 1,
                    'succeeded' => 1,
                ]);
            }

            $totalSec = microtime(true) - $t0;
            Log::info('Product migrated timing', [
                'run_id' => $run->id,
                'shop' => $shop->shop_domain,
                'source_id' => $sourceId,
                'shopify_gid' => $productGid,
                'sec_total' => round($totalSec, 3),
                'sec_prestashop_parent' => round($tPrestashopParent, 3),
                'sec_prestashop_children' => round($tPrestashopChildren, 3),
                'sec_map' => round($tMap, 3),
                'sec_shopify_upsert' => round($tShopifyUpsert, 3),
                'sec_media' => round($tMedia, 3),
                'sec_collections' => round($tCollections, 3),
            ]);

            Log::info('Product migrated', [
                'run_id' => $run->id,
                'shop' => $shop->shop_domain,
                'source_id' => $sourceId,
                'shopify_gid' => $productGid,
            ]);
        } catch (\Throwable $e) {
            Log::error('Product migration item failed', [
                'run_id' => $run->id,
                'shop' => $shop->shop_domain,
                'source_id' => $sourceId,
                'error' => $e->getMessage(),
            ]);

            $this->markFailed($run, $item, $e->getMessage(), [
                'fingerprint' => $fp,
                'exception' => get_class($e),
                'payload_present' => is_array($payload),
            ]);
        }
    }

    /**
     * Download virtual product files from PrestaShop, upload to Shopify Files/CDN,
     * and persist Shopify URLs in product metafields.
     */
    private function syncVirtualProductFilesToShopify(
        Shop $shop,
        string $productGid,
        array $parent,
        PrestashopConnection $conn,
        ImageMigrationService $imageService,
        ShopifyProductSyncService $sync,
        MigrationItem $item
    ): void {
        $downloads = data_get($parent, '_product_downloads', []);
        if (! is_array($downloads) || count($downloads) === 0) {
            return;
        }

        $fileRes = $imageService->migrateVirtualProductFiles(
            $shop,
            $downloads,
            (string) $conn->api_key
        );

        $metafields = [];

        $cdnUrls = array_values(array_filter($fileRes['file_urls'] ?? [], fn ($u) => is_string($u) && trim($u) !== ''));
        if (count($cdnUrls) > 0) {
            $urlsJson = json_encode($cdnUrls, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($urlsJson)) {
                $metafields[] = [
                    'namespace' => 'prestashop',
                    'key'       => 'digital_file_url',
                    'type'      => 'list.single_line_text_field',
                    'value'     => $urlsJson,
                ];
            }
        }

        $fileIds = array_values(array_filter($fileRes['file_ids'] ?? [], fn ($id) => is_string($id) && trim($id) !== ''));
        if (count($fileIds) > 0) {
            $idsJson = json_encode($fileIds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($idsJson)) {
                $metafields[] = [
                    'namespace' => 'prestashop',
                    'key'       => 'digital_file_id',
                    'type'      => 'list.single_line_text_field',
                    'value'     => $idsJson,
                ];
            }
        }

        $fileNames = array_values(array_filter($fileRes['file_names'] ?? [], fn ($n) => is_string($n) && trim($n) !== ''));
        if (count($fileNames) > 0) {
            $namesJson = json_encode($fileNames, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($namesJson)) {
                $metafields[] = [
                    'namespace' => 'prestashop',
                    'key'       => 'digital_file_name',
                    'type'      => 'list.single_line_text_field',
                    'value'     => $namesJson,
                ];
            }
        }

        if (count($metafields) > 0) {
            $mfRes = $sync->setProductMetafields($shop, $productGid, $metafields);
            if (! empty($mfRes['errors']) || (! empty($mfRes['userErrors']) && is_array($mfRes['userErrors']))) {
                $ctx = is_array($item->error_context) ? $item->error_context : [];
                $ctx['virtual_files_metafields'] = $mfRes;
                $item->error_context = $ctx;
                $item->save();
            }
        }

        if (! empty($fileRes['errors'])) {
            $ctx = is_array($item->error_context) ? $item->error_context : [];
            $ctx['virtual_files_sync'] = $fileRes;
            $item->error_context = $ctx;
            $item->save();

            Log::warning('Virtual product file migration had errors', [
                'shop'       => $shop->shop_domain,
                'product_id' => (string) data_get($parent, 'id', ''),
                'errors'     => $fileRes['errors'],
            ]);
        }
    }

    private function updateVariantProperties(Shop $shop, string $productGid, array $parent, array $children, bool $isVirtual): void
    {
        $variantGids = $this->fetchAllVariantGids($shop, $productGid);
        if (count($variantGids) === 0) {
            return;
        }

        // Resolve weight per variant
        $weightByPsId = [];
        if (count($children) === 0) {
            $weight = $this->resolveWeightForVariant($parent, $parent);
            if ($weight !== null) {
                $weightByPsId[''] = $weight;
            }
        } else {
            foreach ($children as $child) {
                $childId = (string) data_get($child, 'id', '');
                if ($childId === '') {
                    continue;
                }
                $weight = $this->resolveWeightForVariant($child, $parent);
                if ($weight !== null) {
                    $weightByPsId[$childId] = $weight;
                }
            }
        }

        // Map PrestaShop variant IDs to Shopify variant GIDs via metafields
        $variantMap = $this->fetchVariantMapFromShopify($shop, $productGid, $children);

        $variantsInput = [];
        if (count($variantMap) > 0) {
            foreach ($variantMap as $psId => $shopifyGid) {
                $entry = ['id' => $shopifyGid];
                $inventoryItem = [];
                $weight = $weightByPsId[$psId] ?? null;
                if ($weight !== null) {
                    $inventoryItem['measurement'] = [
                        'weight' => [
                            'value' => $weight,
                            'unit' => 'KILOGRAMS',
                        ],
                    ];
                }
                if ($isVirtual) {
                    $inventoryItem['requiresShipping'] = false;
                    $inventoryItem['tracked']          = false;
                }
                if (count($inventoryItem) > 0) {
                    $entry['inventoryItem'] = $inventoryItem;
                }
                $variantsInput[] = $entry;
            }
        }

        // Fallback: set same properties on all variants when variant map unavailable
        if (count($variantsInput) === 0) {
            foreach ($variantGids as $gid) {
                $entry = ['id' => $gid];
                $inventoryItem = [];
                if (count($weightByPsId) > 0) {
                    $weight = reset($weightByPsId);
                    if ($weight !== null) {
                        $inventoryItem['measurement'] = [
                            'weight' => [
                                'value' => $weight,
                                'unit' => 'KILOGRAMS',
                            ],
                        ];
                    }
                }
                if ($isVirtual) {
                    $inventoryItem['requiresShipping'] = false;
                    $inventoryItem['tracked']          = false;
                }
                if (count($inventoryItem) > 0) {
                    $entry['inventoryItem'] = $inventoryItem;
                }
                $variantsInput[] = $entry;
            }
        }

        if (count($variantsInput) === 0) {
            return;
        }

        $client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);
        $mutation = <<<'GQL'
mutation UpdateVariants($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  productVariantsBulkUpdate(productId: $productId, variants: $variants) {
    productVariants {
      id
      inventoryItem {
        requiresShipping
        tracked
        measurement {
          weight {
            value
            unit
          }
        }
      }
    }
    userErrors { field message }
  }
}
GQL;

        $res = $client->query($shop, $mutation, [
            'productId' => $productGid,
            'variants' => $variantsInput,
        ]);

        $userErrors = data_get($res, 'data.productVariantsBulkUpdate.userErrors', []);
        if (is_array($userErrors) && count($userErrors) > 0) {
            Log::warning('productVariantsBulkUpdate userErrors', [
                'product_gid' => $productGid,
                'is_virtual' => $isVirtual,
                'userErrors' => $userErrors,
            ]);
        } elseif (! empty($res['errors'])) {
            Log::warning('productVariantsBulkUpdate failed', [
                'product_gid' => $productGid,
                'is_virtual' => $isVirtual,
                'errors' => $res['errors'],
            ]);
        }
    }

    private function resolveWeightForVariant(array $variant, array $fallbackParent): ?float
    {
        $baseRaw = data_get($fallbackParent, 'weight');
        $base    = is_numeric($baseRaw) ? (float) $baseRaw : 0.0;

        $impactRaw = data_get($variant, 'weight');
        $impact    = is_numeric($impactRaw) ? (float) $impactRaw : 0.0;

        $isCombination = data_get($variant, 'id_product') !== null;
        $total = $isCombination ? ($base + $impact) : $base;

        return $total > 0 ? round($total, 4) : null;
    }

    private function fetchAllVariantGids(Shop $shop, string $productGid): array
    {
        $client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);
        $q = <<<'GQL'
query ProductVariants($id: ID!) {
  product(id: $id) {
    variants(first: 100) {
      nodes { id }
    }
  }
}
GQL;

        $res = $client->query($shop, $q, ['id' => $productGid]);
        if (isset($res['errors'])) {
            return [];
        }

        $nodes = data_get($res, 'data.product.variants.nodes', []);
        $nodes = is_array($nodes) ? $nodes : [];

        return array_values(array_filter(array_map(
            fn ($n) => (string) data_get($n, 'id', ''),
            $nodes
        )));
    }

    private function productWriteLockKey(int $shopId, string $sourceId): string
    {
        $shards = (int) env('SHOPIFY_PRODUCT_WRITE_SHARDS', 50);
        if ($shards < 1) {
            $shards = 1;
        }

        $shard = 0;
        if ($shards > 1) {
            $shard = (int) (abs(crc32($sourceId)) % $shards);
        }

        return 'shopify:product_write:'.$shopId.':'.$shard;
    }

    private function markFailed(MigrationRun $run, MigrationItem $item, string $message, array $context): void
    {
        $item->status = 'failed';
        $item->error_message = $message;
        $item->error_context = $context;
        $item->finished_at = now();
        $item->save();

        try {
            $reportWriter = app(MigrationRunReportWriter::class);
            $runId = $run->id;

            $productNumber = '';
            $productName = '';
            $variantCountForReport = 0;
            $shopifyProductId = is_string($item->shopify_gid) ? $item->shopify_gid : '';

            $reportWriter->appendRow($runId, [
                'run_number'            => $reportWriter->getRunNumber($run),
                'prestashop_product_id' => $item->source_id,
                'product_number'        => '',
                'product_name'          => '',
                'shopify_product_id'    => (string) $shopifyProductId,
                'status'                => 'failed',
                'changed_fields'        => '',
                'reason'                => $reportWriter->humanizeFailureReason($item),
                'migrated_at_utc'       => $item->finished_at ? $item->finished_at->toDateTimeString() : '',
            ]);
        } catch (\Throwable $e) {
            // Never affect migration.
        }


        if ($run->status !== 'cancelled') {
            $this->incrementRunCounters($run->id, [
                'processed' => 1,
                'failed' => 1,
            ]);
        }
    }

    /**
     * @param  array<string, int>  $counters
     */
    private function incrementRunCounters(int $runId, array $counters): void
    {
        $updates = ['updated_at' => now()];
        foreach ($counters as $column => $amount) {
            $amount = (int) $amount;
            if ($amount === 0) {
                continue;
            }

            $updates[$column] = DB::raw($column.' + '.$amount);
        }

        if (count($updates) <= 1) {
            return;
        }

        MigrationRun::query()
            ->whereKey($runId)
            ->where('status', '!=', 'cancelled')
            ->update($updates);
    }

    private function requeueRateLimited(MigrationItem $item, ?string $fingerprint, array $context): void
    {
        $prevRetries = (int) data_get($item->error_context, 'rate_limit_requeues', 0);

        $item->status = 'queued';
        $item->error_message = 'Shopify rate limited; will retry';
        $item->error_context = array_merge($context, [
            'fingerprint' => $fingerprint,
            'rate_limited' => true,
            'rate_limit_requeues' => $prevRetries + 1,
        ]);
        $item->started_at = null;
        $item->finished_at = null;
        $item->save();

        Log::warning('Product rate limited; requeueing', [
            'migration_run_id' => $item->migration_run_id,
            'entity_type' => $item->entity_type,
            'source_id' => $item->source_id,
            'requeues' => $prevRetries + 1,
        ]);
    }

    private function latestSucceededFingerprint(int $shopId, string $sourceId): ?string
    {
        $row = MigrationItem::query()
            ->select('migration_items.fingerprint')
            ->join('migration_runs', 'migration_runs.id', '=', 'migration_items.migration_run_id')
            ->where('migration_runs.shop_id', $shopId)
            ->where('migration_runs.type', 'products')
            ->where('migration_items.entity_type', 'product')
            ->where('migration_items.source_id', $sourceId)
            ->where('migration_items.status', 'succeeded')
            ->whereNotNull('migration_items.fingerprint')
            ->orderByDesc('migration_items.id')
            ->first();

        if (! $row) {
            return null;
        }

        $fp = $row->fingerprint;

        return is_string($fp) && $fp !== '' ? $fp : null;
    }

    private function shopifyProductExists($shop, string $productGid): bool
    {
        try {
            $client = app(ShopifyAdminGraphqlClient::class);
            $q = <<<'GQL'
query ProductExists($id: ID!) {
  product(id: $id) { id }
}
GQL;

            $res = $client->query($shop, $q, ['id' => $productGid]);
            if (isset($res['errors'])) {
                return false;
            }

            $id = (string) data_get($res, 'data.product.id', '');

            return $id !== '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function isShopifyRateLimited($status, string $message): bool
    {
        if ($status === 429) {
            return true;
        }

        $m = strtolower($message);

        return str_contains($m, 'too many attempts')
            || str_contains($m, 'throttled')
            || str_contains($m, 'throttle')
            || str_contains($m, 'rate limit');
    }

    /** @var array<string, string> */
    private static array $categoryNameCache = [];

    /** @var array<string, string|null> */
    private static array $categoryImageCache = [];

    /**
     * Extract the first non-empty language value from a PrestaShop language field.
     * PrestaShop returns multilingual fields as arrays like:
     *   {"language": [{"id": "1", "value": "..."}]}
     */
    private function extractLanguageValue(mixed $field): string
    {
        return \App\Services\Prestashop\PrestashopClient::extractLanguageValue($field);
    }

    private function resolveDefaultCategoryName(PrestashopClient $prestashop, $conn, string $categoryId): string
    {
        if (isset(self::$categoryNameCache[$categoryId])) {
            return self::$categoryNameCache[$categoryId];
        }

        $category = $prestashop->fetchCategoryById($conn, $categoryId);
        if (! is_array($category)) {
            self::$categoryNameCache[$categoryId] = '';
            return '';
        }

        $name = trim((string) (
            $this->extractLanguageValue(data_get($category, 'name'))
            ?: $this->extractLanguageValue(data_get($category, 'link_rewrite'))
            ?: ''
        ));
        self::$categoryNameCache[$categoryId] = $name;
        return $name;
    }

    /**
     * Fetch the existing variant GIDs from Shopify and build a map
     * matching PrestaShop variant IDs to Shopify variant GIDs by SKU.
     * Falls back to positional matching when SKU is unavailable.
     *
     * @param  array<int, array>  $children  PrestaShop variant children
     * @return array<string, string> prestashopVariantId => shopifyVariantGid
     */
    private function fetchVariantMapFromShopify(Shop $shop, string $productGid, array $children): array
    {
        try {
            $client = app(ShopifyAdminGraphqlClient::class);
            $query = <<<'GQL'
query VariantMap($id: ID!) {
  product(id: $id) {
    variants(first: 100) {
      nodes {
        id
        sku
      }
    }
  }
}
GQL;

            $res = $client->query($shop, $query, ['id' => $productGid]);
            if (isset($res['errors'])) {
                return [];
            }

            $nodes = data_get($res, 'data.product.variants.nodes', []);
            $nodes = is_array($nodes) ? $nodes : [];

            // Build SKU → PrestaShop variant ID map from children
            $psSkuToId = [];
            foreach ($children as $child) {
                $childId = (string) data_get($child, 'id', '');
                if ($childId === '') {
                    continue;
                }
                $sku = $this->normalizeText(data_get($child, 'reference'))
                    ?: $this->normalizeText(data_get($child, 'productNumber'));
                if ($sku !== '') {
                    $psSkuToId[$sku] = $childId;
                }
            }

            $map = [];
            foreach ($nodes as $n) {
                $variantId = (string) data_get($n, 'id', '');
                if ($variantId === '') {
                    continue;
                }
                $shopifySku = (string) data_get($n, 'sku', '');
                if ($shopifySku !== '' && isset($psSkuToId[$shopifySku])) {
                    $psId = $psSkuToId[$shopifySku];
                    $map[$psId] = $variantId;
                }
            }

            // Fallback: match by position when SKU matching produced no results
            if (count($map) === 0 && count($nodes) > 0 && count($children) > 0) {
                $childIds = array_values(array_filter(array_map(
                    fn ($c) => (string) data_get($c, 'id', ''),
                    $children
                )));
                foreach ($nodes as $i => $n) {
                    $variantId = (string) data_get($n, 'id', '');
                    $psId = $childIds[$i] ?? null;
                    if ($variantId !== '' && $psId !== null) {
                        $map[$psId] = $variantId;
                    }
                }
            }

            return $map;
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch variant map from Shopify', [
                'shop' => $shop->shop_domain,
                'product_gid' => $productGid,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    private function previousFieldSnapshot(int $shopId, string $sourceId): ?array
    {
        $item = MigrationItem::query()
            ->select('migration_items.error_context')
            ->join('migration_runs', 'migration_runs.id', '=', 'migration_items.migration_run_id')
            ->where('migration_runs.shop_id', $shopId)
            ->where('migration_runs.type', 'products')
            ->where('migration_items.entity_type', 'product')
            ->where('migration_items.source_id', $sourceId)
            ->where('migration_items.status', 'succeeded')
            ->whereNotNull('migration_items.error_context')
            ->orderByDesc('migration_items.id')
            ->first();

        if (! $item) {
            return null;
        }

        $ctx = is_array($item->error_context) ? $item->error_context : [];

        return $ctx['field_snapshot'] ?? null;
    }

    /**
     * @param  array<string, mixed>|null  $current
     * @param  array<string, mixed>|null  $previous
     */
    private function detectChangedFields(?array $current, ?array $previous): string
    {
        if ($current === null || $previous === null) {
            return '';
        }

        $changed = [];
        $labels = [
            'title'    => 'Title',
            'status'   => 'Status',
            'price'    => 'Price',
            'compare'  => 'Compare at price',
            'sku'      => 'SKU',
            'weight'   => 'Weight',
            'vendor'   => 'Vendor',
            'handle'   => 'Handle',
            'seo_t'    => 'SEO title',
            'seo_d'    => 'SEO description',
            'var_cnt'  => 'Variant count',
            'img_cnt'  => 'Image count',
            'cat_ids'  => 'Categories',
            'tags'     => 'Tags',
            'desc_len' => 'Description',
        ];

        foreach ($labels as $key => $label) {
            $prev = (string) ($previous[$key] ?? '');
            $curr = (string) ($current[$key] ?? '');
            if ($prev !== $curr) {
                $changed[] = $label;
            }
        }

        return implode(', ', $changed);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildProductReportRow(
        MigrationRun $run,
        MigrationItem $item,
        array $parent,
        array $children,
        array $payload,
        string $status,
        string $reason,
        string $productGidForReport,
        int $runNumber,
        string $changedFields
    ): array {
        $reportWriter = app(MigrationRunReportWriter::class);

        return [
            'run_number'              => (string) $runNumber,
            'prestashop_product_id'   => $item->source_id,
            'product_number'          => (string) data_get($parent, 'productNumber', '') ?: (string) data_get($parent, 'reference', ''),
            'product_name'            => $this->extractLanguageValue(data_get($parent, 'translated.name')) ?: $this->extractLanguageValue(data_get($parent, 'name')) ?: '',
            'shopify_product_id'      => $productGidForReport,
            'status'                  => $status,
            'changed_fields'          => $changedFields,
            'reason'                  => $reason,
            'migrated_at_utc'         => $item->finished_at ? $item->finished_at->toDateTimeString() : '',
            'shopify_status'          => (string) data_get($payload, 'status', ''),
            'product_type'            => (string) data_get($payload, 'productType', ''),
            'vendor'                  => (string) data_get($payload, 'vendor', ''),
            'handle'                  => (string) data_get($payload, 'handle', ''),
            'price'                   => (string) data_get($payload, 'variants.0.price', ''),
            'compare_at_price'        => (string) data_get($payload, 'variants.0.compareAtPrice', ''),
            'variant_count'           => (string) count((array) data_get($payload, 'variants', [])),
            'inventory_qty'           => '0',
            'weight_kg'               => '0',
            'barcode'                 => (string) data_get($payload, 'variants.0.barcode', ''),
            'seo_title'               => (string) data_get($payload, 'seo.title', ''),
            'seo_description'         => (string) data_get($payload, 'seo.description', ''),
            'media_count'             => '0',
            'categories'              => implode(',', app(ProductFingerprint::class)->extractCategoryIds($parent)),
            'tags'                    => implode(',', (array) data_get($payload, 'tags', [])),
            'ps_product_type'         => (string) data_get($parent, '_product_type_ps', ''),
            'has_features'            => is_array(data_get($parent, '_features')) && count(data_get($parent, '_features', [])) > 0 ? 'yes' : 'no',
            'has_specific_prices'     => is_array(data_get($parent, '_specific_prices')) && count(data_get($parent, '_specific_prices', [])) > 0 ? 'yes' : 'no',
            'has_tier_prices'         => 'no',
            'has_group_prices'        => 'no',
            'is_virtual'              => (string) data_get($parent, '_product_type_ps', '') === 'virtual' ? 'yes' : 'no',
            'digital_file_count'      => (string) count((array) data_get($parent, '_product_downloads', [])),
            'is_pack'                 => (string) data_get($parent, '_product_type_ps', '') === 'pack' ? 'yes' : 'no',
            'pack_component_count'    => (string) count((array) data_get($parent, '_pack_components', [])),
        ];
    }

    private function normalizeText(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return trim($value);
    }
}
