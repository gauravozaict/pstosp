<?php

namespace App\Jobs;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Services\Migration\MigrationRunReportWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class FinalizeProductMigrationRunJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 300;

    private int $runId;

    /**
     * SAFE CHANGE: Finishes the run only when there are no remaining queued/running items.
     * This allows RunProductMigrationJob to fan-out work in parallel without marking the run
     * finished too early.
     */
    public function __construct(int $runId)
    {
        $this->runId = $runId;
    }

    public function handle(): void
    {
        $run = MigrationRun::query()->find($this->runId);
        if (! $run) {
            return;
        }

        if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
            return;
        }

        $remaining = MigrationItem::query()
            ->where('migration_run_id', $run->id)
            ->where('entity_type', 'product')
            ->whereIn('status', ['queued', 'running'])
            ->exists();

        if ($remaining) {
            self::dispatch($run->id)->delay(now()->addSeconds(3));

            return;
        }

        $processed = MigrationItem::query()
            ->where('migration_run_id', $run->id)
            ->where('entity_type', 'product')
            ->whereIn('status', ['succeeded', 'failed', 'skipped'])
            ->count();

        $succeeded = MigrationItem::query()
            ->where('migration_run_id', $run->id)
            ->where('entity_type', 'product')
            ->where('status', 'succeeded')
            ->count();

        $failed = MigrationItem::query()
            ->where('migration_run_id', $run->id)
            ->where('entity_type', 'product')
            ->where('status', 'failed')
            ->count();

        // Align store-specific catalog products if shop context is active
        try {
            $this->alignMarketCatalogProducts($run);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('FinalizeProductMigrationRunJob: failed to align market catalog products', [
                'run_id' => $run->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        $run->processed = $processed;
        $run->succeeded = $succeeded;
        $run->failed = $failed;
        $run->status = 'finished';
        $run->finished_at = now();
        $run->save();
        app(MigrationRunReportWriter::class)->finalize($run->id);
    }

    private function alignMarketCatalogProducts(MigrationRun $run): void
    {
        $shop = $run->shop;
        if (! $shop) {
            return;
        }

        $prestashop = app(\App\Services\Prestashop\PrestashopClient::class);
        $conn = $shop->prestashopConnection;
        if (! $conn) {
            return;
        }

        // Fetch all migrated products in this Shopify store
        $mappings = \App\Models\ShopifyIdMapping::query()
            ->where('shop_id', $shop->id)
            ->where('entity_type', 'product')
            ->get();

        $publication = app(\App\Services\Migration\ShopifyPublicationService::class);

        $prestashopShopId = $run->redirect_config['prestashop_shop_id'] ?? null;

        if ($prestashopShopId !== null && $prestashopShopId !== '') {
            $marketGid = \App\Models\ShopifyIdMapping::query()
                ->where('shop_id', $shop->id)
                ->where('entity_type', 'market')
                ->where('source_id', $prestashopShopId)
                ->value('shopify_gid');

            if ($marketGid) {
                $this->alignSingleMarket($conn, $shop, (string) $prestashopShopId, $marketGid, $mappings, $prestashop, $publication);
            }
        } else {
            // Global run - align ALL market catalogs mapped in the database
            $marketMappings = \App\Models\ShopifyIdMapping::query()
                ->where('shop_id', $shop->id)
                ->where('entity_type', 'market')
                ->get();

            foreach ($marketMappings as $mMapping) {
                $this->alignSingleMarket(
                    $conn,
                    $shop,
                    (string) $mMapping->source_id,
                    $mMapping->shopify_gid,
                    $mappings,
                    $prestashop,
                    $publication
                );
            }
        }
    }

    private function alignSingleMarket(
        \App\Models\PrestashopConnection $conn,
        \App\Models\Shop $shop,
        string $prestashopShopId,
        string $marketGid,
        $mappings,
        \App\Services\Prestashop\PrestashopClient $prestashop,
        \App\Services\Migration\ShopifyPublicationService $publication
    ): void {
        try {
            // Fetch valid products associated with this store context in PrestaShop
            $shopProductIds = $prestashop->fetchShopProductIds($conn, $prestashopShopId);
            $shopProductIds = array_map('strval', $shopProductIds);

            foreach ($mappings as $mapping) {
                $sourceId = strval($mapping->source_id);
                $productGid = $mapping->shopify_gid;

                if (in_array($sourceId, $shopProductIds, true)) {
                    // Ensure it IS published to this market
                    $publication->publishToMarket($shop, $productGid, $marketGid);
                } else {
                    // Ensure it IS NOT published to this market
                    $publication->unpublishFromMarket($shop, $productGid, $marketGid);
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('FinalizeProductMigrationRunJob: failed to align single market', [
                'prestashop_shop_id' => $prestashopShopId,
                'market_gid' => $marketGid,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
