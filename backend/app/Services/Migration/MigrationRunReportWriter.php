<?php

namespace App\Services\Migration;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MigrationRunReportWriter
{
    private const FOOTER_SEPARATOR = '--- END OF REPORT ---';

    public function init(MigrationRun $run, array $meta = []): void
    {
        try {
            $path = $this->reportFilePath($run);
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }

            // Create/overwrite.
            $fp = @fopen($path, 'wb');
            if (! $fp) {
                return;
            }

            // UTF-8 BOM for Excel.
            @fwrite($fp, "\xEF\xBB\xBF");

            // Metadata rows as comments.
            $writer = $this->csvRowWriter($fp);

            $metaRows = $this->metadataRowsForRun($run, $meta);
            foreach ($metaRows as $row) {
                // Use single-column comment rows to keep CSV parseable.
                $writer([$row]);
            }

            // Header row for this migration type (human-friendly labels).
            $header = $this->headersForType((string) $run->type);
            $labels = array_map(fn ($h) => $this->humanHeaderLabel($h, (string) $run->type), $header);
            $writer($labels);

            @fclose($fp);

            if (! is_string($run->report_path) || trim($run->report_path) === '') {
                $run->report_path = $path;
                $run->save();
            }
        } catch (\Throwable $e) {
            Log::warning('Migration report init failed', [
                'run_id' => $run->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function finalize(int $runId, array $summary = []): void
    {
        try {
            $run = MigrationRun::query()->find($runId);
            if (! $run) {
                return;
            }

            $path = $this->reportFilePath($run);
            $fp = @fopen($path, 'ab');
            if (! $fp) {
                return;
            }

            @flock($fp, LOCK_EX);
            @fputcsv($fp, [self::FOOTER_SEPARATOR]);
            @fputcsv($fp, ['summary_label', 'value']);
            @fputcsv($fp, ['summary_processed', (string) ($summary['processed'] ?? $run->processed ?? 0)]);
            @fputcsv($fp, ['summary_succeeded', (string) ($summary['succeeded'] ?? $run->succeeded ?? 0)]);
            @fputcsv($fp, ['summary_failed', (string) ($summary['failed'] ?? $run->failed ?? 0)]);
            @fputcsv($fp, ['summary_finished_at', $run->finished_at ? $run->finished_at->toDateTimeString() : now()->toDateTimeString()]);
            @flock($fp, LOCK_UN);
            @fclose($fp);
        } catch (\Throwable $e) {
            try {
                Log::warning('Migration report finalize failed', [
                    'run_id' => $runId,
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable) {
                // ignore
            }
        }
    }

    /**
     * Append exactly one row.
     *
     * @param  array<int|string, mixed> $row
     */
    public function appendRow(MigrationRun|int $runOrId, array $row): void
    {
        try {
            $run = $runOrId instanceof MigrationRun
                ? $runOrId
                : MigrationRun::query()->find($runOrId);
            if (! $run) {
                return;
            }

            $path = $this->reportFilePath($run);
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }

            $fp = @fopen($path, 'ab');
            if (! $fp) {
                return;
            }

            // flock + fputcsv guarantees no interleaving across parallel workers.
            @flock($fp, LOCK_EX);

            // Convert keys to ordered list if associative.
            $ordered = array_is_list($row) ? array_values($row) : $this->orderedRowForType((string) $run->type, $row);

            @fputcsv($fp, $ordered);

            @flock($fp, LOCK_UN);
            @fclose($fp);
        } catch (\Throwable $e) {
            // Swallow I/O errors so migrations are never affected.
            try {
                Log::warning('Migration report appendRow failed', [
                    'run_id' => $runOrId instanceof MigrationRun ? $runOrId->id : $runOrId,
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable) {
                // ignore
            }
        }
    }

    /**
     * Map an internal column key to a human-readable label.
     */
    private function humanHeaderLabel(string $key, string $type): string
    {
        $common = [
            'status'              => 'Status',
            'reason'              => 'Reason',
            'migrated_at_utc'     => 'Migrated At (UTC)',
        ];

        $specific = match ($type) {
            'products' => [
                'run_number'              => 'Run #',
                'prestashop_product_id'   => 'PrestaShop ID',
                'product_number'          => 'Product #',
                'product_name'            => 'Product Name',
                'shopify_product_id'      => 'Shopify Product ID',
                'changed_fields'          => 'Changes',
                'shopify_status'          => 'Shopify Status',
                'product_type'            => 'Product Type',
                'vendor'                  => 'Vendor',
                'handle'                  => 'Handle',
                'price'                   => 'Price',
                'compare_at_price'        => 'Compare At Price',
                'variant_count'           => 'Variants',
                'inventory_qty'           => 'Stock',
                'weight_kg'               => 'Weight (kg)',
                'barcode'                 => 'Barcode',
                'seo_title'               => 'SEO Title',
                'seo_description'         => 'SEO Description',
                'media_count'             => 'Images',
                'categories'              => 'Categories',
                'tags'                    => 'Tags',
                'ps_product_type'         => 'PS Type',
                'has_features'            => 'Has Features',
                'has_specific_prices'     => 'Has Sales',
                'has_tier_prices'         => 'Has Tier Prices',
                'has_group_prices'        => 'Has Group Prices',
                'is_virtual'              => 'Virtual',
                'digital_file_count'      => 'Digital Files',
                'is_pack'                 => 'Pack',
                'pack_component_count'    => 'Pack Components',
            ],
            'categories' => [
                'prestashop_category_id'  => 'PrestaShop ID',
                'category_name'           => 'Category Name',
                'shopify_collection_gid'  => 'Shopify Collection ID',
            ],
            'manufacturers' => [
                'prestashop_manufacturer_id' => 'PrestaShop ID',
                'manufacturer_name'          => 'Manufacturer Name',
                'shopify_vendor'             => 'Shopify Vendor',
            ],
            'customers' => [
                'prestashop_customer_id' => 'PrestaShop ID',
                'email'                  => 'Email',
                'shopify_customer_id'    => 'Shopify Customer ID',
            ],
            'orders' => [
                'prestashop_order_id' => 'PrestaShop ID',
                'order_number'        => 'Order #',
                'shopify_order_id'    => 'Shopify Order ID',
            ],
            'newsletter' => [
                'email' => 'Email',
            ],
            'discounts' => [
                'prestashop_cart_rule_id' => 'PrestaShop ID',
                'name'                    => 'Coupon Name',
                'code'                    => 'Code',
                'discount_type'           => 'Discount Type',
                'value'                   => 'Value',
                'minimum_amount'          => 'Min Order Amount',
                'usage_limit'             => 'Usage Limit',
                'once_per_customer'       => 'Once Per Customer',
                'starts_at'               => 'Valid From',
                'ends_at'                 => 'Valid Until',
                'shopify_discount_gid'    => 'Shopify Discount ID',
            ],
            'url_redirect' => [
                'source_type'           => 'Source',
                'prestashop_source_id'  => 'PrestaShop ID',
                'old_url'               => 'Old URL',
                'new_url'               => 'New URL',
                'shopify_redirect_id'   => 'Shopify Redirect ID',
            ],
            'markets' => [
                'prestashop_shop_id'      => 'PrestaShop Shop ID',
                'shop_name'               => 'Shop Name',
                'shopify_market_gid'      => 'Shopify Market ID',
            ],
            default => [],
        };

        return $specific[$key] ?? $common[$key] ?? $key;
    }

    /**
     * Build a short plain-language reason for a failed/skipped MigrationItem.
     */
    public function humanizeFailureReason(MigrationItem $item): string
    {
        try {
            $ctx = $item->error_context;
            $msg = null;

            if (is_array($ctx)) {
                $shopifyErrMsg = data_get($ctx, 'errors.0.message')
                    ?: data_get($ctx, 'errors.0.error');
                $userErrMsg = data_get($ctx, 'userErrors.0.message');

                if (is_string($shopifyErrMsg) && $shopifyErrMsg !== '') {
                    $msg = $shopifyErrMsg;
                } elseif (is_string($userErrMsg) && $userErrMsg !== '') {
                    $msg = $userErrMsg;
                }
            }

            if (! is_string($msg) || $msg === '') {
                if (is_string($item->error_message) && trim($item->error_message) !== '') {
                    $msg = $item->error_message;
                } else {
                    $msg = 'Failed';
                }
            }

            // Ensure it stays short.
            $msg = Str::of($msg)->trim();
            if ($msg->length() > 240) {
                $msg = $msg->substr(0, 240).'…';
            }

            return (string) $msg;
        } catch (\Throwable) {
            return 'Failed';
        }
    }

    /**
     * @return array<int, string>
     */
    public function headersForType(string $type): array
    {
        return match ($type) {
            'products' => [
                'run_number',
                'prestashop_product_id',
                'product_number',
                'product_name',
                'shopify_product_id',
                'status',
                'changed_fields',
                'reason',
                'migrated_at_utc',
                'shopify_status',
                'product_type',
                'vendor',
                'handle',
                'price',
                'compare_at_price',
                'variant_count',
                'inventory_qty',
                'weight_kg',
                'barcode',
                'seo_title',
                'seo_description',
                'media_count',
                'categories',
                'tags',
                'ps_product_type',
                'has_features',
                'has_specific_prices',
                'has_tier_prices',
                'has_group_prices',
                'is_virtual',
                'digital_file_count',
                'is_pack',
                'pack_component_count',
            ],
            'categories' => [
                'prestashop_category_id',
                'category_name',
                'status',
                'reason',
                'shopify_collection_gid',
                'migrated_at_utc',
            ],
            'manufacturers' => [
                'prestashop_manufacturer_id',
                'manufacturer_name',
                'status',
                'reason',
                'shopify_vendor',
                'migrated_at_utc',
            ],
            'customers' => [
                'prestashop_customer_id',
                'email',
                'status',
                'reason',
                'shopify_customer_id',
                'migrated_at_utc',
            ],
            'orders' => [
                'prestashop_order_id',
                'order_number',
                'status',
                'reason',
                'shopify_order_id',
                'migrated_at_utc',
            ],
            'newsletter' => [
                'email',
                'status',
                'reason',
                'migrated_at_utc',
            ],
            'url_redirect' => [
                'source_type',
                'prestashop_source_id',
                'old_url',
                'new_url',
                'status',
                'reason',
                'shopify_redirect_id',
                'migrated_at_utc',
            ],
            'discounts' => [
                'prestashop_cart_rule_id',
                'name',
                'code',
                'discount_type',
                'value',
                'minimum_amount',
                'usage_limit',
                'once_per_customer',
                'starts_at',
                'ends_at',
                'status',
                'reason',
                'shopify_discount_gid',
                'migrated_at_utc',
            ],
            'markets' => [
                'prestashop_shop_id',
                'shop_name',
                'status',
                'reason',
                'shopify_market_gid',
                'migrated_at_utc',
            ],
            default => [
                'entity_id',
                'status',
                'reason',
                'migrated_at_utc',
            ],
        };
    }

    /**
     * Return the sequential run number for this shop+type (1 = first run, 2 = second, etc.).
     * Used in the CSV so repeated migrations are clearly identified.
     */
    public function getRunNumber(MigrationRun $run): int
    {
        return (int) \App\Models\MigrationRun::query()
            ->where('shop_id', $run->shop_id)
            ->where('type', $run->type)
            ->where('id', '<=', $run->id)
            ->count();
    }

    /**
     * @param  array<string, mixed> $meta
     */
    private function metadataRowsForRun(MigrationRun $run, array $meta): array
    {
        $startedAt = $run->started_at ? $run->started_at->toDateTimeString() : (string) now();
        $shop = $run->relationLoaded('shop') ? $run->shop : $run->shop()->first();
        $shopName = is_object($shop) ? (string) ($shop->shop_domain ?? ('Shop #' . $run->shop_id)) : ('Shop #' . $run->shop_id);
        $rows = [];

        $rows[] = '# ======================================';
        $rows[] = '# ICTECHP2SMigrator Migration Report';
        $rows[] = '# ======================================';
        $rows[] = '# migration_run_id=' . $run->id;
        $rows[] = '# migration_type=' . $run->type;
        $rows[] = '# shop_id=' . $run->shop_id;
        $rows[] = '# shop_name=' . $shopName;
        $rows[] = '# started_at_utc=' . $startedAt;

        if (! empty($meta['filters'])) {
            $rows[] = '# filters=' . (is_string($meta['filters']) ? $meta['filters'] : json_encode($meta['filters'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        // Optional notes.
        if (! empty($meta['notes'])) {
            $notes = is_string($meta['notes']) ? $meta['notes'] : json_encode($meta['notes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $rows[] = '# notes=' . $notes;
        }
        $rows[] = '# ======================================';

        return $rows;
    }

    private function reportFilePath(MigrationRun $run): string
    {
        // If report_path already set, use it.
        if (is_string($run->report_path) && trim($run->report_path) !== '') {
            return $run->report_path;
        }

        // Deterministic fallback.
        return storage_path(
            'app/migration-reports/shop_' . (int) $run->shop_id . '/run_' . (int) $run->id . '.csv'
        );
    }

    /**
     * Return an ordered list matching headers.
     *
     * @param  array<string, mixed> $row
     * @return array<int, mixed>
     */
    private function orderedRowForType(string $type, array $row): array
    {
        $headers = $this->headersForType($type);
        $out = [];
        foreach ($headers as $h) {
            $out[] = array_key_exists($h, $row) ? $row[$h] : '';
        }
        return $out;
    }

    /**
     * @return callable(array<int|string, mixed>): void
     */
    private function csvRowWriter($fp): callable
    {
        return function (array $row) use ($fp): void {
            @fputcsv($fp, array_values($row));
        };
    }
}
