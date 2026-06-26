<?php

namespace App\Jobs;

use App\Models\MigrationRun;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class RunProductMigrationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 1200;

    private int $runId;

    private int $page;

    /** @var array<int, mixed> */
    private array $filter;

    /**
     * Create a new job instance.
     */
    public function __construct(int $runId, int $page = 1, array $filter = [])
    {
        $this->runId = $runId;
        $this->page = max(1, $page);
        $this->filter = $filter;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        set_time_limit(0);
        $run = MigrationRun::query()->with('shop.prestashopConnection')->find($this->runId);
        if (! $run) {
            return;
        }

        if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
            return;
        }

        try {
            $shop = $run->shop;
            $conn = $shop ? $shop->prestashopConnection : null;

            if (! $shop || ! $conn) {
                $run->status = 'failed';
                $run->finished_at = now();
                $run->save();

                return;
            }

            if (! $run->shopify_location_gid) {
                $run->status = 'failed';
                $run->finished_at = now();
                $run->save();

                return;
            }

            $run->status = 'running';
            $run->save();

            $prestashop = app(PrestashopClient::class);
            $prestashopShopId = $run->redirect_config['prestashop_shop_id'] ?? null;
            if ($prestashopShopId === null || $prestashopShopId === '') {
                if ($conn) {
                    $shopsList = $prestashop->fetchShops($conn);
                    if (count($shopsList) === 1) {
                        $prestashopShopId = $conn->prestashop_shop_id;
                    }
                }
            }

            // Retrieve or build the product list and shop mapping
            $cacheKeyIds = "migration:product_ids:{$run->id}";
            $cacheKeyMap = "migration:product_shop_map:{$run->id}";

            $allShopProductIds = Cache::get($cacheKeyIds);
            $productShopMap = Cache::get($cacheKeyMap);

            if ($allShopProductIds === null || $productShopMap === null) {
                $allShopProductIds = [];
                $productShopMap = [];

                if ($prestashopShopId !== null && $prestashopShopId !== '') {
                    $shopProductIds = $prestashop->fetchShopProductIds($conn, $prestashopShopId);
                    $allShopProductIds = $shopProductIds;
                    foreach ($shopProductIds as $id) {
                        $productShopMap[(string)$id] = (string)$prestashopShopId;
                    }
                } else {
                    // Global migration: fetch from all shops
                    $shops = $prestashop->fetchShops($conn);
                    foreach ($shops as $shopInfo) {
                        $sId = (string) ($shopInfo['id'] ?? '');
                        if ($sId !== '') {
                            try {
                                $shopProductIds = $prestashop->fetchShopProductIds($conn, $sId);
                                foreach ($shopProductIds as $id) {
                                    $allShopProductIds[] = (string)$id;
                                    // Map to the shop context
                                    $productShopMap[(string)$id] = $sId;
                                }
                            } catch (\Throwable $e) {
                                Log::warning("Could not fetch product IDs for shop $sId: " . $e->getMessage());
                            }
                        }
                    }
                    $allShopProductIds = array_values(array_unique($allShopProductIds));
                }

                Cache::put($cacheKeyIds, $allShopProductIds, now()->addHours(2));
                Cache::put($cacheKeyMap, $productShopMap, now()->addHours(2));
            }

            $perPage = 200;
            $total = count($allShopProductIds);

            $run->refresh();
            if ($run->status === 'cancelled') {
                return;
            }

            $pageProductIds = array_slice($allShopProductIds, ($this->page - 1) * $perPage, $perPage);

            if (empty($pageProductIds)) {
                // No more products. Finalize.
                FinalizeProductMigrationRunJob::dispatch($run->id)->delay(now()->addSeconds(2));
                return;
            }

            // Group the current page IDs by shop ID so we can fetch their details in batch
            $groupedIds = [];
            foreach ($pageProductIds as $id) {
                $sId = $productShopMap[(string)$id] ?? $prestashopShopId ?? '';
                if ($sId !== '') {
                    $groupedIds[$sId][] = $id;
                }
            }

            $products = [];
            foreach ($groupedIds as $sId => $ids) {
                $prestashop->shopContextId = $sId;
                $apiFilter = ['id' => '[' . implode('|', $ids) . ']'];
                try {
                    $res = $prestashop->searchProducts($conn, count($ids), 1, $apiFilter);
                    $products = array_merge($products, $res['products'] ?? []);
                } catch (\Throwable $e) {
                    Log::warning("Could not fetch product details for shop $sId: " . $e->getMessage());
                }
            }

            $dateFilterValue = '';
            if (isset($this->filter['date_add'])) {
                $dateFilterValue = $this->filter['date_add'];
            }
            if ($dateFilterValue !== '') {
                $products = $prestashop->filterByDateAdd($products, $dateFilterValue);
            }

            $parents = array_values(array_filter($products, function ($p) {
                return empty($p['parentId']);
            }));

            foreach ($parents as $p) {
                $sourceId = (string) ($p['id'] ?? '');
                $sourceId = trim($sourceId);
                if ($sourceId === '') {
                    continue;
                }

                // Create the MigrationItem row immediately so FinalizeProductMigrationRunJob detects remaining work
                \App\Models\MigrationItem::query()->firstOrCreate([
                    'migration_run_id' => $run->id,
                    'entity_type' => 'product',
                    'source_id' => $sourceId,
                ], [
                    'status' => 'queued',
                ]);

                // SAFE CHANGE: fan-out per parent product to enable controlled parallel processing.
                ProcessProductMigrationItemJob::dispatch($run->id, $sourceId);
            }

            $run->refresh();
            if ($run->status === 'cancelled') {
                return;
            }

            $hasMore = ($this->page * $perPage) < $total;
            if ($hasMore) {
                self::dispatch($run->id, $this->page + 1, $this->filter);
                return;
            }

            // Last page dispatched. Finalize once all items finish.
            FinalizeProductMigrationRunJob::dispatch($run->id)->delay(now()->addSeconds(2));
        } catch (\Throwable $e) {
            Log::error('Product migration run failed', [
                'run_id' => $run->id,
                'shop' => optional($run->shop)->shop_domain,
                'error' => $e->getMessage(),
            ]);

            $run->status = 'failed';
            $run->finished_at = now();
            $run->save();
        }
    }
}
