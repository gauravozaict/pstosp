<?php

namespace App\Jobs;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Models\ShopifyIdMapping;
use App\Services\Migration\CategoryFingerprint;
use App\Services\Migration\ImageMigrationService;
use App\Services\Migration\MigrationRunReportWriter;
use App\Services\Migration\ShopifyCollectionSyncService;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessCategoryMigrationItemJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 300;

    private int $runId;

    private string $sourceId;

    public function __construct(int $runId, string $sourceId)
    {
        $this->runId = $runId;
        $this->sourceId = trim($sourceId);
    }

    public function handle(): void
    {
        $run = MigrationRun::query()->with('shop.prestashopConnection')->find($this->runId);
        if (! $run || in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
            return;
        }

        $shop = $run->shop;
        $conn = $shop ? $shop->prestashopConnection : null;
        if (! $shop || ! $conn || $this->sourceId === '') {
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

        $item = MigrationItem::query()->firstOrCreate([
            'migration_run_id' => $run->id,
            'entity_type' => 'category',
            'source_id' => $this->sourceId,
        ], [
            'status' => 'queued',
        ]);

        if (in_array($item->status, ['skipped', 'succeeded'], true)) {
            return;
        }

        $item->status = 'running';
        $item->started_at = now();
        $item->error_message = null;
        $item->save();

        try {
            $prestashop = app(PrestashopClient::class);
            $fingerprints = app(CategoryFingerprint::class);

            $category = $prestashop->fetchCategoryById($conn, $this->sourceId);
            if (! is_array($category)) {
                $this->markFailed($run, $item, 'Prestashop category not found');

                return;
            }

            $name = trim(
                PrestashopClient::extractLanguageValue(data_get($category, 'name')) ?:
                PrestashopClient::extractLanguageValue(data_get($category, 'link_rewrite')) ?:
                ''
            );
            if ($name === '') {
                $this->markFailed($run, $item, 'Category has no name');

                return;
            }

            $fp = $fingerprints->make($category);
            $previousFp = $this->latestSucceededFingerprint($shop->id, $this->sourceId);
            if (is_string($previousFp) && $previousFp !== '' && hash_equals($previousFp, $fp)) {
                $collectionGid = ShopifyIdMapping::query()
                    ->where('shop_id', $shop->id)
                    ->where('entity_type', 'collection')
                    ->where('source_id', $this->sourceId)
                    ->value('shopify_gid');

                if ($collectionGid) {
                    // --- Translation sync (non-blocking) ---
                    try {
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
                            Log::warning('Failed to fetch Prestashop languages for category translation: ' . $langException->getMessage());
                        }

                        if (count($enabledLanguages) > 0) {
                            $translationsByLocale = PrestashopClient::extractTranslationsFromEntity($category, $enabledLanguages, ['name', 'description', 'meta_title', 'meta_description']);
                            if (count($translationsByLocale) > 0) {
                                $translationSync = app(\App\Services\Migration\ShopifyTranslationSyncService::class);
                                $transRes = $translationSync->syncCollectionTranslations($shop, $collectionGid, $translationsByLocale);
                                if (!empty($transRes['translation_api_errors']) || !empty($transRes['metafield_errors'])) {
                                    $ctx = is_array($item->error_context) ? $item->error_context : [];
                                    $ctx['translation_sync'] = $transRes;
                                    $item->error_context = $ctx;
                                }
                            }
                        }
                    } catch (\Throwable $translationException) {
                        Log::warning('Category translation sync failed on skipped category', [
                            'run_id'    => $run->id,
                            'shop'      => $shop->shop_domain,
                            'source_id' => $this->sourceId,
                            'error'     => $translationException->getMessage(),
                        ]);
                    }
                }

                $item->status = 'skipped';
                $item->fingerprint = $fp;
                $item->finished_at = now();
                $item->save();
                try {
                    app(MigrationRunReportWriter::class)->appendRow($run, [
                        'prestashop_category_id' => $item->source_id,
                        'category_name' => $name,
                        'status' => 'skipped',
                        'reason' => 'No changes detected (fingerprint matched)',
                        'shopify_collection_gid' => '',
                        'migrated_at_utc' => $item->finished_at ? $item->finished_at->toDateTimeString() : '',
                    ]);
                } catch (\Throwable) {
                    // ignore
                }
                $this->incrementRunCounters($run->id, ['processed' => 1]);

                return;
            }

            // Create/update the Shopify collection for this category
            $collectionSync = app(ShopifyCollectionSyncService::class);
            
            // Migrate category image
            $imageService = app(ImageMigrationService::class);
            $imageService->setAuth((string) $conn->api_key, '');
            $catImageId = $imageService->migrateCategoryImage($shop, (string) $conn->api_url, $this->sourceId);
            if ($catImageId !== null) {
                $category['_shopify_image_src'] = $catImageId;
            }
            
            $result = $collectionSync->ensureCollection($shop, $this->sourceId, $category);

            if (! empty($result['errors']) || ! empty($result['userErrors'])) {
                $errMsg = 'Collection sync failed';
                if (! empty($result['userErrors'])) {
                    $msgs = [];
                    foreach ($result['userErrors'] as $ue) {
                        if (is_string($ue['message'] ?? null)) {
                            $msgs[] = $ue['message'];
                        }
                    }
                    if (count($msgs) > 0) {
                        $errMsg = implode('; ', $msgs);
                    }
                }
                $this->markFailed($run, $item, $errMsg, $result);

                return;
            }

            $collectionGid = (string) ($result['collectionGid'] ?? '');
            if ($collectionGid === '') {
                $this->markFailed($run, $item, 'Collection created but no GID returned');

                return;
            }

            // --- Translation sync (non-blocking) ---
            try {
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
                    Log::warning('Failed to fetch Prestashop languages for category translation: ' . $langException->getMessage());
                }

                if (count($enabledLanguages) > 0) {
                    $translationsByLocale = PrestashopClient::extractTranslationsFromEntity($category, $enabledLanguages, ['name', 'description', 'meta_title', 'meta_description']);
                    if (count($translationsByLocale) > 0) {
                        $translationSync = app(\App\Services\Migration\ShopifyTranslationSyncService::class);
                        $transRes = $translationSync->syncCollectionTranslations($shop, $collectionGid, $translationsByLocale);
                        if (!empty($transRes['translation_api_errors']) || !empty($transRes['metafield_errors'])) {
                            $ctx = is_array($item->error_context) ? $item->error_context : [];
                            $ctx['translation_sync'] = $transRes;
                            $item->error_context = $ctx;
                            $item->save();
                        }
                    }
                }
            } catch (\Throwable $translationException) {
                Log::warning('Category translation sync failed (category still migrated)', [
                    'run_id'    => $run->id,
                    'shop'      => $shop->shop_domain,
                    'source_id' => $this->sourceId,
                    'error'     => $translationException->getMessage(),
                ]);
            }

            $item->status = 'succeeded';
            $item->fingerprint = $fp;
            $item->finished_at = now();
            $item->save();
            try {
                app(MigrationRunReportWriter::class)->appendRow($run, [
                    'prestashop_category_id' => $item->source_id,
                    'category_name' => $name,
                    'status' => 'succeeded',
                    'reason' => '',
                    'shopify_collection_gid' => $collectionGid,
                    'migrated_at_utc' => $item->finished_at ? $item->finished_at->toDateTimeString() : '',
                ]);
            } catch (\Throwable) {
                // ignore
            }

            $this->incrementRunCounters($run->id, [
                'processed' => 1,
                'succeeded' => 1,
            ]);
        } catch (\Throwable $e) {
            Log::error('Category migration item failed', [
                'run_id' => $run->id,
                'source_id' => $this->sourceId,
                'error' => $e->getMessage(),
            ]);
            $this->markFailed($run, $item, $e->getMessage());
        }
    }

    private function latestSucceededFingerprint(int $shopId, string $sourceId): ?string
    {
        $fp = MigrationItem::query()
            ->join('migration_runs', 'migration_runs.id', '=', 'migration_items.migration_run_id')
            ->where('migration_runs.shop_id', $shopId)
            ->where('migration_runs.type', 'categories')
            ->where('migration_items.entity_type', 'category')
            ->where('migration_items.source_id', $sourceId)
            ->where('migration_items.status', 'succeeded')
            ->orderByDesc('migration_items.id')
            ->value('migration_items.fingerprint');

        return is_string($fp) && $fp !== '' ? $fp : null;
    }

    /**
     * @param  array{processed?: int, succeeded?: int, failed?: int}  $delta
     */
    private function incrementRunCounters(int $runId, array $delta): void
    {
        DB::transaction(function () use ($runId, $delta) {
            $run = MigrationRun::query()->lockForUpdate()->find($runId);
            if (! $run) {
                return;
            }
            $run->processed = (int) $run->processed + (int) ($delta['processed'] ?? 0);
            $run->succeeded = (int) $run->succeeded + (int) ($delta['succeeded'] ?? 0);
            $run->failed = (int) $run->failed + (int) ($delta['failed'] ?? 0);
            $run->save();
        });
    }

    private function markFailed(MigrationRun $run, MigrationItem $item, string $message, array $context = []): void
    {
        $item->status = 'failed';
        $item->error_message = $message;
        $item->error_context = count($context) > 0 ? $context : null;
        $item->finished_at = now();
        $item->save();
        try {
            $writer = app(MigrationRunReportWriter::class);
            $writer->appendRow($run, [
                'prestashop_category_id' => $item->source_id,
                'category_name' => '',
                'status' => 'failed',
                'reason' => $writer->humanizeFailureReason($item),
                'shopify_collection_gid' => '',
                'migrated_at_utc' => $item->finished_at ? $item->finished_at->toDateTimeString() : '',
            ]);
        } catch (\Throwable) {
            // ignore
        }

        $this->incrementRunCounters($run->id, [
            'processed' => 1,
            'failed' => 1,
        ]);
    }
}
