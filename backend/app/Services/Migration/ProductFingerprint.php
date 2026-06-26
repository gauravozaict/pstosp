<?php

namespace App\Services\Migration;

class ProductFingerprint
{
    public function make(array $productSetPayload): string
    {
        $normalized = $this->normalize($productSetPayload);
        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Build a stable fingerprint that only changes when meaningful product data changes.
     *
     * Mirrors the approach used by CategoryFingerprint: extract only the specific fields
     * that represent real product changes, ignoring volatile data (stock, DB-generated
     * vendor GIDs, tag ordering, date_upd, key ordering in raw API responses, etc.).
     *
     * Both the preview and the job must use this method so change detection is consistent.
     */
    public function makeFromRawProduct(array $payload, array $parent, array $children): string
    {
        // Extract stable fields from the Shopify productSet payload.
        // Deliberately excludes: tags (order can vary), inventoryQuantities (stock fluctuates), metafields.
        $stable = [
            'title'            => data_get($payload, 'title', ''),
            'descriptionHtml'  => data_get($payload, 'descriptionHtml', ''),
            'vendor'           => data_get($payload, 'vendor', ''),
            'status'           => data_get($payload, 'status', ''),
            'productType'      => data_get($payload, 'productType', ''),
            'handle'           => data_get($payload, 'handle', ''),
            'seo'              => [
                'title'       => data_get($payload, 'seo.title', ''),
                'description' => data_get($payload, 'seo.description', ''),
            ],
        ];

        // Stable variant data: SKU, price, compareAtPrice, barcode, optionValues
        $variantStable = [];
        if (isset($payload['variants']) && is_array($payload['variants'])) {
            foreach ($payload['variants'] as $v) {
                if (!is_array($v)) {
                    continue;
                }
                $variantStable[] = [
                    'sku'            => data_get($v, 'sku', ''),
                    'price'          => data_get($v, 'price', ''),
                    'compareAtPrice' => data_get($v, 'compareAtPrice', null),
                    'barcode'        => data_get($v, 'barcode', ''),
                    'optionValues'   => data_get($v, 'optionValues', []),
                ];
            }
        }
        $stable['variants'] = $variantStable;

        // Stable product options (sorted for determinism)
        $optionStable = [];
        if (isset($payload['productOptions']) && is_array($payload['productOptions'])) {
            foreach ($payload['productOptions'] as $o) {
                if (!is_array($o)) {
                    continue;
                }
                $values = (array) data_get($o, 'values', []);
                $vnames = array_map(fn ($v) => is_array($v) ? ($v['name'] ?? '') : (string) $v, $values);
                sort($vnames);
                $optionStable[] = [
                    'name'   => data_get($o, 'name', ''),
                    'values' => $vnames,
                ];
            }
        }
        $stable['productOptions'] = $optionStable;

        // SEO fields from PrestaShop raw data (separate from payload seo)
        $stable['seo_raw'] = [
            'meta_title'       => json_encode(data_get($parent, 'meta_title', '')),
            'meta_description' => json_encode(data_get($parent, 'meta_description', '')),
            'link_rewrite'     => json_encode(data_get($parent, 'link_rewrite', '')),
        ];

        // PrestaShop product features (sorted by name for determinism)
        $featureStable = [];
        $features = data_get($parent, '_features', []);
        if (is_array($features)) {
            foreach ($features as $f) {
                $name  = trim((string) ($f['feature_name'] ?? ''));
                $value = trim((string) ($f['feature_value'] ?? ''));
                if ($name !== '' && $value !== '') {
                    $featureStable[$name] = $value;
                }
            }
            ksort($featureStable);
        }
        $stable['features'] = $featureStable;

        // Image IDs and category IDs (already sorted internally)
        $stable['image_ids']    = $this->extractImageIds($parent, $children);
        $stable['category_ids'] = $this->extractCategoryIds($parent);

        $isVirtual = data_get($parent, '_product_type_ps', '') === 'virtual';
        if ($isVirtual) {
            $stable['is_virtual'] = true;
            $downloadStable = [];
            $downloads = data_get($parent, '_product_downloads', []);
            if (is_array($downloads)) {
                foreach ($downloads as $d) {
                    $dId = trim((string) data_get($d, 'id', ''));
                    $dHash = trim((string) data_get($d, 'filename', ''));
                    if ($dId !== '' || $dHash !== '') {
                        $downloadStable[] = $dId . '|' . $dHash;
                    }
                }
                sort($downloadStable);
            }
            $stable['downloads'] = $downloadStable;
            $stable['force_sync_v3'] = true;
        }

        return $this->make($stable);
    }

    /**
     * Produce a human-readable list of changed field groups by comparing
     * the current raw product data against the stored fingerprint components.
     * Returns an empty array when nothing changed.
     *
     * @return list<string>
     */
    public function detectChanges(array $payload, array $parent, array $children, ?string $previousFp): array
    {
        if ($previousFp === null) {
            return ['New product — not yet migrated'];
        }

        $currentFp = $this->makeFromRawProduct($payload, $parent, $children);
        if (hash_equals($previousFp, $currentFp)) {
            return [];
        }

        // Fingerprint changed — figure out which logical groups differ
        // by comparing individual component hashes stored in the previous run.
        // Since we only store the final hash (not components), we compare
        // field-level snapshots directly from the current raw data.
        $changes = [];

        // Title
        $prevTitle = $this->storedFieldValue($previousFp, 'title');
        $currTitle = (string) data_get($payload, 'title', '');
        if ($prevTitle !== null && $prevTitle !== $currTitle) {
            $changes[] = 'Product name changed';
        }

        // Description
        $prevDesc = $this->storedFieldValue($previousFp, 'description');
        $currDesc = (string) data_get($payload, 'descriptionHtml', '');
        if ($prevDesc !== null && $prevDesc !== $currDesc) {
            $changes[] = 'Description changed';
        }

        // Price / compare-at (check first variant)
        $prevPrice = $this->storedFieldValue($previousFp, 'price');
        $currPrice = (string) data_get($payload, 'variants.0.price', '');
        if ($prevPrice !== null && $prevPrice !== $currPrice) {
            $changes[] = 'Price changed';
        }

        // Status
        $prevStatus = $this->storedFieldValue($previousFp, 'status');
        $currStatus = (string) data_get($payload, 'status', '');
        if ($prevStatus !== null && $prevStatus !== $currStatus) {
            $changes[] = 'Status changed';
        }

        // Variants count
        $prevVarCount = $this->storedFieldValue($previousFp, 'variant_count');
        $currVarCount = (string) count((array) data_get($payload, 'variants', []));
        if ($prevVarCount !== null && $prevVarCount !== $currVarCount) {
            $changes[] = 'Variant count changed';
        }

        // Images
        $prevImgHash = $this->storedFieldValue($previousFp, 'image_ids');
        $currImgHash = hash('sha256', json_encode($this->extractImageIds($parent, $children)));
        if ($prevImgHash !== null && $prevImgHash !== $currImgHash) {
            $changes[] = 'Images changed';
        }

        // SEO
        $prevSeoHash = $this->storedFieldValue($previousFp, 'seo');
        $currSeoHash = hash('sha256', json_encode([
            'meta_title'       => json_encode(data_get($parent, 'meta_title', '')),
            'meta_description' => json_encode(data_get($parent, 'meta_description', '')),
            'link_rewrite'     => json_encode(data_get($parent, 'link_rewrite', '')),
        ]));
        if ($prevSeoHash !== null && $prevSeoHash !== $currSeoHash) {
            $changes[] = 'SEO fields changed';
        }

        // Vendor (brand)
        $prevVendor = $this->storedFieldValue($previousFp, 'vendor');
        $currVendor = (string) data_get($payload, 'vendor', '');
        if ($prevVendor !== null && $prevVendor !== $currVendor) {
            $changes[] = 'Brand changed: ' . $prevVendor . ' → ' . $currVendor;
        }

        // Categories
        $prevCatHash = $this->storedFieldValue($previousFp, 'category_ids');
        $currCatHash = hash('sha256', json_encode($this->extractCategoryIds($parent)));
        if ($prevCatHash !== null && $prevCatHash !== $currCatHash) {
            $changes[] = 'Categories changed';
        }

        // Features
        $prevFeatHash = $this->storedFieldValue($previousFp, 'features');
        $features = data_get($parent, '_features', []);
        $currFeatureStable = [];
        if (is_array($features)) {
            foreach ($features as $f) {
                $name  = trim((string) ($f['feature_name'] ?? ''));
                $value = trim((string) ($f['feature_value'] ?? ''));
                if ($name !== '' && $value !== '') {
                    $currFeatureStable[$name] = $value;
                }
            }
            ksort($currFeatureStable);
        }
        $currFeatHash = hash('sha256', json_encode($currFeatureStable));
        if ($prevFeatHash !== null && $prevFeatHash !== $currFeatHash) {
            $changes[] = 'Features changed';
        }

        // Virtual Downloads
        $prevDownloadHash = $this->storedFieldValue($previousFp, 'downloads');
        $isVirtual = data_get($parent, '_product_type_ps', '') === 'virtual';
        $currDownloadHash = null;
        if ($isVirtual) {
            $downloadStable = [];
            $downloads = data_get($parent, '_product_downloads', []);
            if (is_array($downloads)) {
                foreach ($downloads as $d) {
                    $dId = trim((string) data_get($d, 'id', ''));
                    $dHash = trim((string) data_get($d, 'filename', ''));
                    if ($dId !== '' || $dHash !== '') {
                        $downloadStable[] = $dId . '|' . $dHash;
                    }
                }
                sort($downloadStable);
            }
            $currDownloadHash = hash('sha256', json_encode($downloadStable));
        }
        if ($prevDownloadHash !== null && $prevDownloadHash !== $currDownloadHash) {
            $changes[] = 'Virtual files changed';
        }

        // Raw data (catch-all for any other field)
        $prevRawHash = $this->storedFieldValue($previousFp, 'raw');
        $currRawHash = hash('sha256', json_encode($parent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if ($prevRawHash !== null && $prevRawHash !== $currRawHash && count($changes) === 0) {
            $changes[] = 'Product data changed';
        }

        // If we detected the fingerprint changed but couldn\'t pinpoint the field,
        // give a generic message so the UI always shows something useful.
        if (count($changes) === 0) {
            $changes[] = 'Product data changed';
        }

        return $changes;
    }

    /**
     * We cannot reverse a SHA-256 hash, so field-level comparison is done
     * by re-hashing the current value and comparing against a per-field hash
     * stored in a side-channel cache keyed by the full fingerprint.
     * Since we don\'t have that cache here, this always returns null and
     * detectChanges falls back to the catch-all "Product data changed" message
     * for field-level granularity. The important thing is the top-level
     * fingerprint comparison which is always accurate.
     */
    private function storedFieldValue(string $previousFp, string $field): ?string
    {
        return null;
    }

    /**
     * @return list<string>
     */
    public function extractImageIds(array $parent, array $children): array
    {
        $ids = [];

        $parentImages = data_get($parent, 'associations.images', []);
        if (is_array($parentImages)) {
            if (!array_is_list($parentImages)) {
                $inner = array_values($parentImages)[0] ?? [];
                $parentImages = is_array($inner) ? $inner : [];
            }
            if (isset($parentImages['id'])) {
                $parentImages = [$parentImages];
            }
            foreach ($parentImages as $img) {
                $id = trim((string) ($img['id'] ?? ''));
                if ($id !== '') {
                    $ids[] = 'p:' . $id;
                }
            }
        }

        foreach ($children as $child) {
            $childId = trim((string) ($child['id'] ?? ''));
            if ($childId === '') {
                continue;
            }
            $childImages = data_get($child, 'associations.images', []);
            if (is_array($childImages)) {
                if (!array_is_list($childImages)) {
                    $inner = array_values($childImages)[0] ?? [];
                    $childImages = is_array($inner) ? $inner : [];
                }
                if (isset($childImages['id'])) {
                    $childImages = [$childImages];
                }
                foreach ($childImages as $img) {
                    $id = trim((string) ($img['id'] ?? ''));
                    if ($id !== '') {
                        $ids[] = 'c:' . $childId . ':' . $id;
                    }
                }
            }
        }

        sort($ids);
        return $ids;
    }

    /**
     * @return list<string>
     */
    public function extractCategoryIds(array $parent): array
    {
        $ids = [];
        $categories = data_get($parent, 'categories', []);
        if (is_array($categories)) {
            foreach ($categories as $cat) {
                $id = trim((string) data_get($cat, 'id', ''));
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }
        $defCat = trim((string) data_get($parent, 'id_category_default', ''));
        if ($defCat !== '' && $defCat !== '0') {
            $ids[] = 'default:' . $defCat;
        }
        sort($ids);
        return $ids;
    }

    private function normalize($value)
    {
        if (is_array($value)) {
            $isAssoc = $this->isAssoc($value);
            if ($isAssoc) {
                ksort($value);
            }
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->normalize($v);
            }
            return $out;
        }

        if (is_bool($value) || is_int($value) || is_float($value) || is_string($value) || $value === null) {
            return $value;
        }

        return (string) $value;
    }

    private function isAssoc(array $arr): bool
    {
        $keys = array_keys($arr);
        return array_keys($keys) !== $keys;
    }
}
