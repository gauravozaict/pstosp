<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Models\ShopifyIdMapping;
use App\Services\Prestashop\PrestashopClient;
use App\Services\Migration\ShopifyCollectionSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class AssignProductsToCollectionsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 3600;

    private int $shopId;

    public function __construct(int $shopId)
    {
        $this->shopId = $shopId;
    }

    public function handle(): void
    {
        $shop = Shop::query()->with('prestashopConnection')->find($this->shopId);
        if (! $shop) {
            return;
        }

        $conn = $shop->prestashopConnection;
        if (! $conn) {
            return;
        }

        $prestashop = app(PrestashopClient::class);
        $collectionSync = app(ShopifyCollectionSyncService::class);

        // Fetch all migrated products (product mappings)
        $productMappings = ShopifyIdMapping::query()
            ->where('shop_id', $shop->id)
            ->where('entity_type', 'product')
            ->get(['source_id', 'shopify_gid']);

        $assigned = 0;
        $failed = 0;
        $total = count($productMappings);

        foreach ($productMappings as $mapping) {
            try {
                $sourceId = $mapping->source_id;
                $productGid = $mapping->shopify_gid;

                if ($sourceId === '' || $productGid === '') {
                    continue;
                }

                // Fetch product from PrestaShop to get its category associations
                $product = $prestashop->fetchResourceById($conn, 'products', $sourceId);
                if (! is_array($product)) {
                    $failed++;
                    continue;
                }

                $categories = $this->extractCategoryIds($product);
                if (count($categories) === 0) {
                    continue;
                }

                foreach ($categories as $categoryId) {
                    // Look up the collection GID from category mapping
                    $collectionMapping = ShopifyIdMapping::query()
                        ->where('shop_id', $shop->id)
                        ->where('entity_type', 'collection')
                        ->where('source_id', $categoryId)
                        ->first();

                    if (! $collectionMapping || $collectionMapping->shopify_gid === '') {
                        // Collection not yet migrated — fetch category from PrestaShop and create it
                        try {
                            $category = $prestashop->fetchCategoryById($conn, $categoryId);
                            if (! is_array($category)) {
                                continue;
                            }

                            // Migrate category image
                            $imageService = app(\App\Services\Migration\ImageMigrationService::class);
                            $imageService->setAuth((string) $conn->api_key, '');
                            $catImageId = $imageService->migrateCategoryImage($shop, (string) $conn->api_url, $categoryId);
                            if ($catImageId !== null) {
                                $category['_shopify_image_src'] = $catImageId;
                            }

                            $result = $collectionSync->ensureCollection($shop, $categoryId, $category);
                            if (! empty($result['errors']) || ! empty($result['userErrors'])) {
                                Log::warning('Failed to create collection during product assignment', [
                                    'shop_id' => $shop->id,
                                    'category_id' => $categoryId,
                                    'result' => $result,
                                ]);
                                continue;
                            }

                            $collectionGid = (string) ($result['collectionGid'] ?? '');
                            if ($collectionGid === '') {
                                continue;
                            }
                        } catch (\Throwable $e) {
                            Log::warning('Exception creating collection during product assignment', [
                                'shop_id' => $shop->id,
                                'category_id' => $categoryId,
                                'error' => $e->getMessage(),
                            ]);
                            continue;
                        }
                    } else {
                        $collectionGid = $collectionMapping->shopify_gid;
                    }

                    // Add the product to the collection
                    $collectionSync->addProductToCollection($shop, $collectionGid, $productGid);
                    $assigned++;
                }
            } catch (\Throwable $e) {
                Log::warning('Product-to-collection assignment failed', [
                    'shop_id' => $shop->id,
                    'source_id' => $mapping->source_id ?? '?',
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        Log::info('Product-to-collection assignment complete', [
            'shop_id' => $shop->id,
            'total_products' => $total,
            'assigned' => $assigned,
            'failed' => $failed,
        ]);
    }

    /**
     * Extract category IDs from a PrestaShop product response.
     *
     * @return list<string>
     */
    private function extractCategoryIds(array $product): array
    {
        $ids = [];

        // Check associations.categories
        $assocCategories = data_get($product, 'associations.categories', []);
        if (is_array($assocCategories)) {
            // May be {"category": [{"id": "1"}, ...]} or [{"id": "1"}, ...] or {"id": "1"}
            if (! array_is_list($assocCategories) && ! isset($assocCategories['id'])) {
                $inner = array_values($assocCategories)[0] ?? [];
                if (is_array($inner)) {
                    $assocCategories = $inner;
                }
            }

            if (isset($assocCategories['id'])) {
                $assocCategories = [$assocCategories];
            }

            foreach ($assocCategories as $cat) {
                $id = trim((string) ($cat['id'] ?? ''));
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }

        // Also check top-level id_category_default
        $default = trim((string) ($product['id_category_default'] ?? ''));
        if ($default !== '' && ! in_array($default, $ids, true)) {
            array_unshift($ids, $default);
        }

        return $ids;
    }
}
