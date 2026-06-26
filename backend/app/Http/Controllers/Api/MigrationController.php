<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StartProductMigrationRequest;
use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Models\Shop;
use App\Services\Migration\ProductFingerprint;
use App\Services\Migration\ProductMigrationService;
use App\Services\Migration\ProductPayloadMapper;
use App\Services\DateFilterService;
use App\Services\QueueHealthService;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Http\Request;

class MigrationController extends Controller
{
    use RespondsAndContinues;
    private ProductMigrationService $service;

    public function __construct(ProductMigrationService $service)
    {
        $this->service = $service;
    }

    public function preview(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $validated = $request->validate([
            'limit'                 => ['nullable', 'integer', 'min:1', 'max:100'],
            'page'                  => ['nullable', 'integer', 'min:1', 'max:1000'],
            'location_gid'          => ['required', 'string', 'max:255'],
            'include_payload'       => ['nullable', 'boolean'],
            'virtual_products_mode' => ['nullable', 'string', 'in:script,manual,skip'],
            'prestashop_shop_id'    => ['nullable', 'string', 'max:255'],
        ]);

        $virtualProductsMode = (string) ($validated['virtual_products_mode'] ?? 'script');
        $prestashopShopId = $validated['prestashop_shop_id'] ?? null;

        $limit          = (int) ($validated['limit'] ?? 20);
        $page           = (int) ($validated['page'] ?? 1);
        $locationGid    = (string) $validated['location_gid'];
        $includePayload = (bool) ($validated['include_payload'] ?? false);

        $this->currentShopId = $shop->id;

        $prestashop   = app(PrestashopClient::class);
        if ($prestashopShopId === null || $prestashopShopId === '') {
            $shopsList = $prestashop->fetchShops($conn);
            if (count($shopsList) === 1) {
                $prestashopShopId = (string) ($shopsList[0]['id'] ?? $conn->prestashop_shop_id);
            }
        }

        if ($prestashopShopId !== null && $prestashopShopId !== '') {
            $prestashop->shopContextId = $prestashopShopId;
        }

        $mapper       = app(ProductPayloadMapper::class);
        $fingerprints = app(ProductFingerprint::class);

        $isReMigration = $this->isProductReMigrationMode($shop->id);

        $res      = $prestashop->searchProducts($conn, 50, $page);
        $products = $res['products'] ?? [];
        if (!is_array($products) || count($products) === 0) {
            return response()->json([
                'page'            => $page,
                'total'           => (int) ($res['total'] ?? 0),
                'items'           => [],
                'is_re_migration' => $isReMigration,
            ]);
        }

        $parents = array_values(array_filter($products, fn ($p) => empty($p['parentId'])));

        $items = [];
        foreach (array_slice($parents, 0, $limit) as $p) {
            $sourceId = (string) ($p['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }

            $children = $prestashop->fetchVariantChildren($conn, $sourceId);

            // Resolve default category name for productType
            $defaultCatId = trim((string) ($p['id_category_default'] ?? ''));
            if ($defaultCatId !== '' && $defaultCatId !== '0') {
                $defaultCat = $prestashop->fetchCategoryById($conn, $defaultCatId);
                if (is_array($defaultCat)) {
                    $p['_product_type'] = trim((string) (
                        $prestashop->extractLanguageValue(data_get($defaultCat, 'name')) ?:
                        $prestashop->extractLanguageValue(data_get($defaultCat, 'link_rewrite')) ?:
                        ''
                    ));
                }
            }

            $payload = $mapper->mapParentWithVariants($p, $children, $locationGid, $shop->id);

            // Use the SAME fingerprint as the migration job so change detection is accurate
            $fp         = $fingerprints->makeFromRawProduct($payload, $p, $children);
            $previousFp = $this->previousProductFingerprint($shop->id, $sourceId);

            $changeStatus = $previousFp === null ? 'new'
                : (hash_equals($previousFp, $fp) ? 'unchanged' : 'updated');

            // In re-migration mode, skip unchanged products from preview
            // to avoid pagination gaps. The frontend already knows the total count.

            // Build human-readable change details
            $changes = $this->buildChangeDetails($payload, $p, $children, $previousFp, $changeStatus, $fingerprints);

            $childCount           = is_array($children) ? count($children) : 0;
            $expectedVariantCount = $childCount > 0 ? $childCount : 1;
            $variants             = data_get($payload, 'variants', []);
            $productOptions       = data_get($payload, 'productOptions', []);
            $variantCount         = is_array($variants) ? count($variants) : 0;
            $optionCount          = is_array($productOptions) ? count($productOptions) : 0;

            $childSample = [];
            foreach (array_slice(is_array($children) ? $children : [], 0, 10) as $c) {
                $childSample[] = ['id' => $c['id'] ?? null, 'sku' => $c['productNumber'] ?? null];
            }

            $mediaCount = 0;
            $media      = data_get($p, 'associations.images', []);
            if (is_array($media)) {
                if (!array_is_list($media)) {
                    $inner = array_values($media)[0] ?? [];
                    $media = is_array($inner) ? $inner : [];
                }
                if (isset($media['id'])) {
                    $media = [$media];
                }
                $mediaCount = count(array_filter($media, fn ($m) => is_array($m) && !empty($m['id'])));
            }

            $categorySummaries = [];
            foreach ((array) data_get($p, 'categories', []) as $c) {
                $cid   = (string) data_get($c, 'id', '');
                $cname = (string) (data_get($c, 'translated.name') ?: data_get($c, 'name') ?: '');
                if ($cid !== '' || $cname !== '') {
                    $categorySummaries[] = ['id' => $cid ?: null, 'name' => $cname ?: null];
                }
            }

            $variantSample = null;
            if (is_array($variants) && count($variants) > 0 && is_array($variants[0])) {
                $variantSample = [
                    'sku'        => data_get($variants[0], 'sku'),
                    'price'      => data_get($variants[0], 'price'),
                    'compare_at' => data_get($variants[0], 'compareAtPrice'),
                    'qty'        => data_get($variants[0], 'inventoryQuantities.0.quantity'),
                    'weight'     => data_get($variants[0], 'weight'),
                ];
            }

            $issues = [];
            if ($variantCount > 100) {
                $issues[] = 'Variant count exceeds Shopify limit (100).';
            }
            if ($optionCount > 3) {
                $issues[] = 'Option count exceeds Shopify limit (3).';
            }
            if ($variantCount === 0) {
                $issues[] = 'No variants generated (unexpected).';
            }
            if ($variantCount !== $expectedVariantCount) {
                $issues[] = 'Variant audit mismatch: mapped count does not match PrestaShop child count.';
            }

            $psProductType = 'standard';
            if ((string) data_get($p, 'cache_is_pack', '0') === '1') {
                $psProductType = 'pack';
            } elseif ((string) data_get($p, 'is_virtual', '0') === '1') {
                $psProductType = 'virtual';
            }

            if ($psProductType === 'virtual' && $virtualProductsMode === 'skip') {
                continue;
            }

            $json         = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $payloadBytes = is_string($json) ? strlen($json) : null;

            $out = [
                'source_id'              => $sourceId,
                'title'                  => (string) data_get($payload, 'title', ''),
                'vendor'                 => (string) data_get($payload, 'vendor', ''),
                'product_type'           => (string) data_get($payload, 'productType', ''),
                'ps_product_type'        => $psProductType,
                'seo_present'            => ((string) data_get($payload, 'seo.title', '') !== '' || (string) data_get($payload, 'seo.description', '') !== ''),
                'media_count'            => $mediaCount,
                'has_cover'              => $mediaCount > 0,
                'categories'             => $categorySummaries,
                'variant_sample'         => $variantSample,
                'prestashop_child_count' => $childCount,
                'expected_variant_count' => $expectedVariantCount,
                'variant_count'          => $variantCount,
                'option_count'           => $optionCount,
                'fingerprint'            => $fp,
                'change_status'          => $changeStatus,
                'changes'                => $changes,
                'payload_bytes'          => $payloadBytes,
                'child_sample'           => $childSample,
                'issues'                 => $issues,
            ];

            if ($includePayload) {
                $out['payload'] = $payload;
            }

            $items[] = $out;
        }

        return response()->json([
            'page'            => $page,
            'total'           => (int) ($res['total'] ?? 0),
            'items'           => $items,
            'is_re_migration' => $isReMigration,
        ]);
    }

    public function status(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $run = $this->service->status($shop);

        if (!$run) {
            return response()->json(['run' => null]);
        }

        $recentFailed = $run->items()
            ->where('status', 'failed')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'source_id', 'error_message', 'error_context', 'finished_at']);

        $recentFailedOut = [];
        foreach ($recentFailed as $it) {
            $recentFailedOut[] = [
                'id' => $it->id,
                'source_id' => $it->source_id,
                'error_message' => $it->error_message,
                'error_context' => $it->error_context,
                'finished_at' => $it->finished_at,
            ];
        }

        $durationSeconds = null;
        if ($run->started_at) {
            $end = $run->finished_at ?: now();
            $durationSeconds = max(0, $run->started_at->diffInSeconds($end));
        }

        return response()->json([
            'run' => [
                'id' => $run->id,
                'type' => $run->type,
                'status' => $run->status,
                'processed' => $run->processed,
                'succeeded' => $run->succeeded,
                'failed' => $run->failed,
                'shopify_location_gid' => $run->shopify_location_gid,
                'started_at' => $run->started_at,
                'finished_at' => $run->finished_at,
                'duration_seconds' => $durationSeconds,
                'report_available' => is_string($run->report_path) && trim((string) $run->report_path) !== '' && is_file((string) $run->report_path),
                'report_download_url' => '/api/migration/runs/' . $run->id . '/report',
                'pdf_available' => in_array((string) $run->status, ['finished', 'cancelled'], true) && is_string($run->report_path) && trim((string) $run->report_path) !== '' && is_file((string) $run->report_path),
                'pdf_download_url' => '/api/migration/runs/' . $run->id . '/report-pdf',
            ],
            'recent_failed_items' => $recentFailedOut,
        ]);
    }

    public function start(StartProductMigrationRequest $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $queueHealth = app(QueueHealthService::class);
        $workerOnline = $queueHealth->probe();
        if (!$workerOnline) {
            return response()->json([
                'error' => 'Queue worker is not running. Migration cannot start until the worker process is online.',
            ], 409);
        }

        $prestashopShopId = $request->input('prestashop_shop_id');
        if ($prestashopShopId === null || $prestashopShopId === '') {
            $conn = $shop->prestashopConnection;
            if ($conn) {
                $shopsList = app(PrestashopClient::class)->fetchShops($conn);
                if (count($shopsList) === 1) {
                    $prestashopShopId = (string) ($shopsList[0]['id'] ?? $conn->prestashop_shop_id);
                }
            }
        }

        $run = $this->service->start(
            $shop,
            (string) $request->validated('location_gid'),
            (string) $request->input('virtual_products_mode', 'script'),
            $prestashopShopId
        );

        return $this->respondAndContinue(
            response()->json([
                'run_id' => $run->id,
                'status' => $run->status,
            ], 202),
            fn () => $this->service->dispatchRun($run),
        );
    }

    public function cancel(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $cancelled = $this->service->cancel($shop);

        return response()->json(['cancelled' => $cancelled]);
    }

    public function previewFiltered(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $validated = $request->validate([
            'mode'            => ['required', 'string', 'in:after,between'],
            'after'           => ['nullable', 'date_format:Y-m-d'],
            'before'          => ['nullable', 'date_format:Y-m-d'],
            'location_gid'    => ['required', 'string', 'max:255'],
            'limit'           => ['nullable', 'integer', 'min:1', 'max:100'],
            'page'            => ['nullable', 'integer', 'min:1', 'max:100000'],
            'include_payload' => ['nullable', 'boolean'],
            'prestashop_shop_id' => ['nullable', 'string', 'max:255'],
        ]);

        $mode   = (string) $validated['mode'];
        $after  = isset($validated['after'])  ? (string) $validated['after']  : null;
        $before = isset($validated['before']) ? (string) $validated['before'] : null;
        $dateFilter = app(DateFilterService::class)->buildCreatedAtFilter($mode, $after, $before);
        if (isset($dateFilter['error'])) {
            return response()->json(['error' => $dateFilter['error']], 422);
        }

        $limit      = (int) ($validated['limit'] ?? 20);
        $page       = (int) ($validated['page'] ?? 1);
        $locationGid = (string) $validated['location_gid'];
        $prestashopShopId = $validated['prestashop_shop_id'] ?? null;

        $prestashop = app(PrestashopClient::class);
        if ($prestashopShopId === null || $prestashopShopId === '') {
            $shopsList = $prestashop->fetchShops($conn);
            if (count($shopsList) === 1) {
                $prestashopShopId = (string) ($shopsList[0]['id'] ?? $conn->prestashop_shop_id);
            }
        }

        if ($prestashopShopId !== null && $prestashopShopId !== '') {
            $prestashop->shopContextId = $prestashopShopId;
        }

        // PrestaShop API does not support date_add filter for products.
        // Fetch without date filter and apply it in PHP.
        $res      = $prestashop->searchProducts($conn, 50, $page, []);
        $products = $res['products'] ?? [];
        $allTotal = (int) ($res['total'] ?? 0);

        $dateFilterValue = $dateFilter['date_add'] ?? '';
        if ($dateFilterValue !== '') {
            $filtered = $prestashop->filterByDateAdd($products, $dateFilterValue);
            $total = count($filtered);
        } else {
            $filtered = $products;
            $total = $allTotal;
        }

        return response()->json([
            'page'  => $page,
            'total' => $total,
            'all_total' => $allTotal,
            'items' => [],
        ]);
    }

    public function startFiltered(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $queueHealth = app(QueueHealthService::class);
        if (!$queueHealth->probe()) {
            return response()->json([
                'error' => 'Queue worker is not running. Migration cannot start until the worker process is online.',
            ], 409);
        }

        $validated = $request->validate([
            'mode'                  => ['required', 'string', 'in:after,between'],
            'after'                 => ['nullable', 'date_format:Y-m-d'],
            'before'                => ['nullable', 'date_format:Y-m-d'],
            'location_gid'          => ['required', 'string', 'max:255', 'regex:/^gid:\/\/shopify\/Location\/[0-9]+$/'],
            'virtual_products_mode' => ['nullable', 'string', 'in:script,manual,skip'],
            'prestashop_shop_id'    => ['nullable', 'string', 'max:255'],
        ]);

        $mode   = (string) $validated['mode'];
        $after  = isset($validated['after'])  ? (string) $validated['after']  : null;
        $before = isset($validated['before']) ? (string) $validated['before'] : null;
        $filter = app(DateFilterService::class)->buildCreatedAtFilter($mode, $after, $before);
        if (isset($filter['error'])) {
            return response()->json(['error' => $filter['error']], 422);
        }

        $locationGid = (string) $validated['location_gid'];
        $virtualProductsMode = (string) ($validated['virtual_products_mode'] ?? 'skip');
        $prestashopShopId = $validated['prestashop_shop_id'] ?? null;
        if ($prestashopShopId === null || $prestashopShopId === '') {
            $conn = $shop->prestashopConnection;
            if ($conn) {
                $shopsList = app(PrestashopClient::class)->fetchShops($conn);
                if (count($shopsList) === 1) {
                    $prestashopShopId = (string) ($shopsList[0]['id'] ?? $conn->prestashop_shop_id);
                }
            }
        }
        $run = $this->service->startFiltered($shop, $locationGid, $filter, $virtualProductsMode, $prestashopShopId);

        return $this->respondAndContinue(
            response()->json([
                'run_id' => $run->id,
                'status' => $run->status,
            ], 202),
            fn () => $this->service->dispatchRun($run, $filter),
        );
    }

    private function buildChangeDetails(
        array $payload,
        array $parent,
        array $children,
        ?string $previousFp,
        string $changeStatus,
        ProductFingerprint $fingerprints
    ): array {
        if ($changeStatus === 'new') {
            return ['New product — will be created in Shopify'];
        }

        if ($changeStatus === 'unchanged') {
            return [];
        }

        // Product changed — compare field-level snapshots between previous and current
        $changes = [];

        // Retrieve the stored field snapshot from the last succeeded migration item
        $stored = $this->previousProductFieldSnapshot($this->getShopIdFromContext(), (string) ($parent['id'] ?? ''));

        $currTitle   = (string) data_get($payload, 'title', '');
        $currDesc    = (string) data_get($payload, 'descriptionHtml', '');
        $currStatus  = (string) data_get($payload, 'status', '');
        $currPrice   = (string) data_get($payload, 'variants.0.price', '');
        $currCompare = (string) data_get($payload, 'variants.0.compareAtPrice', '');
        $currSku     = (string) data_get($payload, 'variants.0.sku', '');
        $currWeight  = (string) data_get($payload, 'variants.0.weight', '');
        $currVendor  = (string) data_get($payload, 'vendor', '');
        $currHandle  = (string) data_get($payload, 'handle', '');
        $currSeoT    = (string) data_get($payload, 'seo.title', '');
        $currSeoD    = (string) data_get($payload, 'seo.description', '');
        $currVarCnt  = (string) count((array) data_get($payload, 'variants', []));
        $currImgCnt  = (string) count($fingerprints->extractImageIds($parent, $children));
        $currCatIds  = implode(',', $fingerprints->extractCategoryIds($parent));
        $currTags    = implode(',', (array) data_get($payload, 'tags', []));

        if ($stored !== null) {
            if (isset($stored['title'])    && $stored['title']    !== $currTitle)   $changes[] = 'Product name changed: "' . $stored['title'] . '" → "' . $currTitle . '"';
            if (isset($stored['status'])   && $stored['status']   !== $currStatus)  $changes[] = 'Status changed: ' . $stored['status'] . ' → ' . $currStatus;
            if (isset($stored['price'])    && $stored['price']    !== $currPrice)   $changes[] = 'Price changed: ' . $stored['price'] . ' → ' . $currPrice;
            if (isset($stored['compare'])  && $stored['compare']  !== $currCompare) $changes[] = 'Compare-at price changed';
            if (isset($stored['sku'])      && $stored['sku']      !== $currSku)     $changes[] = 'SKU changed';
            if (isset($stored['weight'])   && $stored['weight']   !== $currWeight)  $changes[] = 'Weight changed';
            if (isset($stored['vendor'])   && $stored['vendor']   !== $currVendor)  $changes[] = 'Vendor changed: ' . $stored['vendor'] . ' → ' . $currVendor;
            if (isset($stored['handle'])   && $stored['handle']   !== $currHandle)  $changes[] = 'URL handle (slug) changed';
            if (isset($stored['seo_t'])    && $stored['seo_t']    !== $currSeoT)    $changes[] = 'SEO title changed';
            if (isset($stored['seo_d'])    && $stored['seo_d']    !== $currSeoD)    $changes[] = 'SEO description changed';
            if (isset($stored['var_cnt'])  && $stored['var_cnt']  !== $currVarCnt)  $changes[] = 'Variant count changed: ' . $stored['var_cnt'] . ' → ' . $currVarCnt;
            if (isset($stored['img_cnt'])  && $stored['img_cnt']  !== $currImgCnt)  $changes[] = 'Image count changed: ' . $stored['img_cnt'] . ' → ' . $currImgCnt;
            if (isset($stored['cat_ids'])  && $stored['cat_ids']  !== $currCatIds)  $changes[] = 'Categories changed';
            if (isset($stored['tags'])     && $stored['tags']     !== $currTags)    $changes[] = 'Tags changed';
            if (isset($stored['desc_len']) && $stored['desc_len'] !== (string) strlen($currDesc)) $changes[] = 'Description changed';
        }

        if (count($changes) === 0) {
            $changes[] = 'Product data changed (details: price rules, features, images, or raw fields updated)';
        }

        return $changes;
    }

    /** Holds the shop id set during the current request for use in buildChangeDetails. */
    private int $currentShopId = 0;

    private function getShopIdFromContext(): int
    {
        return $this->currentShopId;
    }

    /**
     * Retrieve the field-level snapshot stored alongside the last succeeded fingerprint.
     * Returns null when no previous run exists.
     *
     * @return array<string, string>|null
     */
    private function previousProductFieldSnapshot(int $shopId, string $sourceId): ?array
    {
        $row = MigrationItem::query()
            ->select('migration_items.error_context')
            ->join('migration_runs', 'migration_runs.id', '=', 'migration_items.migration_run_id')
            ->where('migration_runs.shop_id', $shopId)
            ->where('migration_runs.type', 'products')
            ->where('migration_items.entity_type', 'product')
            ->where('migration_items.source_id', $sourceId)
            ->where('migration_items.status', 'succeeded')
            ->orderByDesc('migration_items.id')
            ->first();

        if (!$row) {
            return null;
        }

        $ctx = $row->error_context;
        if (!is_array($ctx) || !isset($ctx['field_snapshot'])) {
            return null;
        }

        return is_array($ctx['field_snapshot']) ? $ctx['field_snapshot'] : null;
    }

    private function isProductReMigrationMode(int $shopId): bool
    {
        return MigrationRun::query()
            ->where('shop_id', $shopId)
            ->where('type', 'products')
            ->where('status', 'finished')
            ->where('processed', '>', 0)
            ->exists();
    }

    private function previousProductFingerprint(int $shopId, string $sourceId): ?string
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

        if (!$row) {
            return null;
        }

        $fp = $row->fingerprint;
        return is_string($fp) && $fp !== '' ? $fp : null;
    }
}
