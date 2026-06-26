<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Models\ShopifyMediaMapping;
use App\Services\Migration\ImageMigrationService;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessProductImageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 300;

    public int $maxExceptions = 3;

    private int $shopId;

    private string $productSourceId;

    private string $productGid;

    public function __construct(int $shopId, string $productSourceId, string $productGid)
    {
        $this->shopId = $shopId;
        $this->productSourceId = $productSourceId;
        $this->productGid = $productGid;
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
        $imageService = app(ImageMigrationService::class);

        try {
            $result = $prestashop->fetchProductWithChildren($conn, $this->productSourceId);
            $parent = $result['parent'] ?? null;
            $children = $result['children'] ?? [];

            if (! is_array($parent) || empty($parent['id'])) {
                $this->markMappingFailed('PrestaShop product not found for image retry');
                return;
            }

            if (! is_array($children)) {
                $children = [];
            }

            $variantMap = [];
            if (count($children) > 0) {
                // Fetch variant map from Shopify product
                $variantMap = $this->fetchShopifyVariantMap($shop);
            }

            $imageService->migrateProductImages(
                $shop,
                $this->productGid,
                (string) $conn->api_url,
                $parent,
                $children,
                $variantMap
            );

        } catch (\Throwable $e) {
            Log::error('Product image job failed', [
                'shop_id' => $this->shopId,
                'product_source_id' => $this->productSourceId,
                'error' => $e->getMessage(),
            ]);

            $this->markMappingFailed($e->getMessage());

            if ($this->attempts() < $this->maxExceptions) {
                $this->release(30 * $this->attempts());
            }
        }
    }

    private function markMappingFailed(string $message): void
    {
        ShopifyMediaMapping::query()
            ->where('shop_id', $this->shopId)
            ->where('prestashop_product_id', $this->productSourceId)
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'error_message' => $message,
                'last_attempt_at' => now(),
            ]);
    }

    private function fetchShopifyVariantMap(Shop $shop): array
    {
        $client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);
        $query = <<<'GQL'
query VariantMap($id: ID!) {
  product(id: $id) {
    variants(first: 100) {
      nodes {
        id
        metafield(namespace: "prestashop", key: "variant_id") {
          value
        }
      }
    }
  }
}
GQL;

        $res = $client->query($shop, $query, ['id' => $this->productGid]);
        if (isset($res['errors'])) {
            return [];
        }

        $nodes = data_get($res, 'data.product.variants.nodes', []);
        $nodes = is_array($nodes) ? $nodes : [];

        $map = [];
        foreach ($nodes as $n) {
            $variantId = (string) ($n['id'] ?? '');
            $swId = (string) data_get($n, 'metafield.value', '');
            if ($variantId !== '' && $swId !== '') {
                $map[$swId] = $variantId;
            }
        }

        return $map;
    }
}
