<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Models\ShopifyIdMapping;
use App\Services\Prestashop\PrestashopClient;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncProductVendorsFromManufacturersJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 600;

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
        $client = app(ShopifyAdminGraphqlClient::class);

        $productMappings = ShopifyIdMapping::query()
            ->where('shop_id', $shop->id)
            ->where('entity_type', 'product')
            ->get(['source_id', 'shopify_gid']);

        if (count($productMappings) === 0) {
            return;
        }

        $updated = 0;
        $failed = 0;

        foreach ($productMappings as $mapping) {
            try {
                $productId = $mapping->source_id;
                $productGid = $mapping->shopify_gid;

                // Fetch product from PrestaShop to get id_manufacturer
                $product = $prestashop->fetchResourceById($conn, 'products', $productId);
                if (! is_array($product)) {
                    $failed++;
                    continue;
                }

                $manufacturerId = trim((string) (data_get($product, 'id_manufacturer') ?: data_get($product, 'manufacturerId') ?: ''));
                if ($manufacturerId === '' || $manufacturerId === '0') {
                    continue;
                }

                // Look up the vendor name from manufacturer mapping
                $vendorName = ShopifyIdMapping::query()
                    ->where('shop_id', $shop->id)
                    ->where('entity_type', 'manufacturer')
                    ->where('source_id', $manufacturerId)
                    ->value('shopify_gid');

                if (! is_string($vendorName) || trim($vendorName) === '') {
                    continue;
                }

                $vendorName = trim($vendorName);

                // Get current Shopify product vendor
                $currentVendor = $this->getProductVendor($client, $shop, $productGid);
                if ($currentVendor === null) {
                    $failed++;
                    continue;
                }

                // Skip if already correct
                if ($currentVendor === $vendorName) {
                    continue;
                }

                // Update via productUpdate mutation
                $res = $client->query($shop, <<<'GQL'
mutation ProductUpdate($input: ProductInput!) {
  productUpdate(input: $input) {
    product { id vendor }
    userErrors { field message }
  }
}
GQL, [
                    'input' => [
                        'id' => $productGid,
                        'vendor' => $vendorName,
                    ],
                ]);

                $userErrors = data_get($res, 'data.productUpdate.userErrors', []);
                if (is_array($userErrors) && count($userErrors) > 0) {
                    Log::warning('Vendor sync failed for product', [
                        'product_gid' => $productGid,
                        'vendor' => $vendorName,
                        'errors' => $userErrors,
                    ]);
                    $failed++;
                } elseif (empty($res['errors'])) {
                    $updated++;
                    Log::info('Product vendor updated', [
                        'product_gid' => $productGid,
                        'from' => $currentVendor,
                        'to' => $vendorName,
                    ]);
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                Log::warning('Vendor sync exception', [
                    'product_id' => $mapping->source_id ?? '?',
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        Log::info('Product vendor sync complete', [
            'shop_id' => $shop->id,
            'total' => count($productMappings),
            'updated' => $updated,
            'failed' => $failed,
        ]);
    }

    private function getProductVendor(ShopifyAdminGraphqlClient $client, Shop $shop, string $productGid): ?string
    {
        $res = $client->query($shop, <<<'GQL'
query ProductVendor($id: ID!) {
  product(id: $id) {
    id
    vendor
  }
}
GQL, ['id' => $productGid]);

        if (! empty($res['errors'])) {
            return null;
        }

        $vendor = data_get($res, 'data.product.vendor');

        return is_string($vendor) ? $vendor : null;
    }
}
