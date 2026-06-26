<?php

namespace App\Services\Migration;

use App\Models\ShopifyIdMapping;

class ProductPayloadMapper
{
    public function mapParentWithVariants(array $parent, array $children, string $locationGid, ?int $shopId = null): array
    {
        $title = $this->normalizeText(
            $this->extractLanguageValue(data_get($parent, 'translated.name'))
            ?: $this->extractLanguageValue(data_get($parent, 'name'))
            ?: data_get($parent, 'productNumber')
            ?: data_get($parent, 'reference')
        ) ?: 'Untitled';

        $descriptionHtml = $this->normalizeText(
            $this->extractLanguageValue(data_get($parent, 'translated.description'))
            ?: $this->extractLanguageValue(data_get($parent, 'description'))
        );

        $seoTitle = $this->normalizeText(
            $this->extractLanguageValue(data_get($parent, 'translated.meta_title'))
            ?: $this->extractLanguageValue(data_get($parent, 'meta_title'))
            ?: $this->extractLanguageValue(data_get($parent, 'metaTitle'))
        );
        $seoDescription = $this->normalizeText(
            $this->extractLanguageValue(data_get($parent, 'translated.meta_description'))
            ?: $this->extractLanguageValue(data_get($parent, 'meta_description'))
            ?: $this->extractLanguageValue(data_get($parent, 'metaDescription'))
        );

        $vendor = $this->resolveVendor($parent, $shopId);

        $tags = $this->buildTagsFromPrestashop($parent);

        $productType = $this->normalizeText(data_get($parent, '_product_type', ''));

        if ($productType === '') {
            $firstCategory = data_get($parent, 'categories.0');
            if (is_array($firstCategory)) {
                $productType = $this->normalizeText(
                    $this->extractLanguageValue(data_get($firstCategory, 'translated.name'))
                    ?: $this->extractLanguageValue(data_get($firstCategory, 'name'))
                );
            }
        }

        $handle = $this->makeHandle(
            $this->extractLanguageValue(data_get($parent, 'link_rewrite')) ?: '',
            $title
        );

        $productOptions = $this->buildProductOptions($parent, $children);

        $variants = $this->buildVariants($parent, $children, $productOptions, $locationGid);

        $productSet = [
            'title' => $title,
            'descriptionHtml' => $descriptionHtml,
            'handle' => $handle,
            'vendor' => $vendor,
            'tags' => $tags,
            'status' => $this->mapProductStatus($parent),
            'productType' => $productType,
            'productOptions' => $productOptions,
            'variants' => $variants,
        ];

        if ($seoTitle !== '' || $seoDescription !== '') {
            $productSet['seo'] = $this->removeEmpty([
                'title' => $seoTitle,
                'description' => $seoDescription,
            ]);
        }

        return $productSet;
    }

    /**
     * @param  array<string, mixed>  $parent
     */
    private function resolveVendor(array $parent, ?int $shopId): string
    {
        // PrestaShop uses 'id_manufacturer' in its REST API response.
        $manufacturerId = trim((string) (
            data_get($parent, 'id_manufacturer') ?:
            data_get($parent, 'manufacturerId') ?:
            ''
        ));
        if ($shopId !== null && $manufacturerId !== '' && $manufacturerId !== '0') {
            $mapped = ShopifyIdMapping::query()
                ->where('shop_id', $shopId)
                ->where('entity_type', 'manufacturer')
                ->where('source_id', $manufacturerId)
                ->value('shopify_gid');
            if (is_string($mapped) && trim($mapped) !== '') {
                return trim($mapped);
            }
        }

        // Fallback: use manufacturer name embedded in product data (PrestaShop returns this as 'manufacturer_name').
        $vendor = $this->normalizeText(
            $this->extractLanguageValue(data_get($parent, 'manufacturer_name'))
            ?: $this->extractLanguageValue(data_get($parent, 'manufacturer.name'))
            ?: ''
        );
        if ($vendor === '') {
            $vendor = 'Unknown';
        }

        return $vendor;
    }

    private function buildVariants(array $parent, array $children, array $productOptions, string $locationGid): array
    {
        $optionNames = array_map(fn ($o) => $o['name'], $productOptions);

        $variants = [];
        $seen = [];

        if (count($children) === 0) {
            $v = $this->variantFromPrestashop($parent, $optionNames, $locationGid, $parent);
            $sig = $this->variantSignature($v);
            if (!isset($seen[$sig])) {
                $seen[$sig] = true;
                $variants[] = $v;
            }
            return $variants;
        }

        foreach ($children as $child) {
            $v = $this->variantFromPrestashop($child, $optionNames, $locationGid, $parent);
            $sig = $this->variantSignature($v);
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            $variants[] = $v;
        }

        return $variants;
    }

    private function variantSignature(array $variantPayload): string
    {
        $parts = [];

        $opt = $variantPayload['optionValues'] ?? [];
        $pairs = [];
        if (is_array($opt)) {
            foreach ($opt as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $n = $this->normalizeText($row['optionName'] ?? '');
                $v = $this->normalizeText($row['name'] ?? '');
                if ($n === '' && $v === '') {
                    continue;
                }
                $pairs[] = [$n, $v];
            }
        }

        if (count($pairs) > 0) {
            usort($pairs, function ($a, $b) {
                return strcmp((string) $a[0], (string) $b[0]);
            });

            foreach ($pairs as [$n, $v]) {
                $parts[] = 'opt:'.$n.'='.$v;
            }

            return implode('|', $parts);
        }

        $sku = $this->normalizeText($variantPayload['sku'] ?? '');
        if ($sku !== '') {
            return 'sku:'.$sku;
        }

        return md5(json_encode($variantPayload));
    }

    private function variantFromPrestashop(array $variant, array $optionOrder, string $locationGid, array $fallbackParent): array
    {
        $price     = $this->moneyToPrice($variant, $fallbackParent);
        $compareAt = $this->moneyToCompareAtPrice($variant, $fallbackParent);

        $inventoryQty = $this->numericInt(data_get($variant, '_stock'));

        $closeout        = data_get($variant, 'isCloseout') ?? data_get($fallbackParent, 'isCloseout');
        $inventoryPolicy = ($closeout === false) ? 'CONTINUE' : 'DENY';

        // Virtual products are digital — always allow purchase regardless of stock
        // and do not track inventory (tracking is disabled via inventoryItem.tracked=false
        // in the bulk variant update after product creation).
        $isVirtual = (string) data_get($fallbackParent, '_product_type_ps', '') === 'virtual';
        if ($isVirtual) {
            $inventoryPolicy = 'CONTINUE';
        }

        // Weight: PrestaShop stores weight on the product (and optionally as an impact on combinations)
        $weight = $this->resolveVariantWeight($variant, $fallbackParent);

        // Barcode: prefer EAN13, fall back to UPC, ISBN, MPN (reference)
        $barcode = $this->resolveBarcode($variant, $fallbackParent);

        $optionValues = [];
        $pairs  = $this->deriveVariantOptionPairs($variant);
        $byName = [];
        foreach ($pairs as $p) {
            $byName[$p['name']] = $p['value'];
        }
        foreach (array_slice($optionOrder, 0, 3) as $name) {
            $optionValues[] = [
                'optionName' => $name,
                'name'       => $byName[$name] ?? 'Default',
            ];
        }

        $payload = [
            'price'           => $price,
            'sku'             => $this->normalizeText(data_get($variant, 'reference'))
                                    ?: $this->normalizeText(data_get($variant, 'productNumber')),
            'barcode'         => $barcode,
            // taxable = false when the parent product has no tax rules group (id_tax_rules_group = 0)
            'taxable'         => ((int) data_get($fallbackParent, 'id_tax_rules_group', 0)) !== 0,
            'inventoryPolicy' => $inventoryPolicy,
            'optionValues'    => $optionValues,
            'inventoryQuantities' => [
                [
                    'locationId' => $locationGid,
                    'name'       => 'available',
                    'quantity'   => $inventoryQty,
                ],
            ],
        ];

        // Weight is set via productVariantsBulkUpdate after creation
        // (ProductVariantSetInput does not accept weight/weightUnit)

        // Set the PrestaShop variant ID as a metafield so Shopify's productSet
        // response can map it back to the correct Shopify variant GID.
        $psVariantId = (string) data_get($variant, 'id', '');
        if ($psVariantId !== '') {
            $payload['metafields'] = [
                [
                    'namespace' => 'prestashop',
                    'key'       => 'variant_id',
                    'type'      => 'single_line_text_field',
                    'value'     => $psVariantId,
                ],
            ];
        }

        if ($compareAt !== null) {
            $payload['compareAtPrice'] = $compareAt;
        }

        return $this->removeEmpty($payload);
    }

    /**
     * Resolve the variant weight in kg.
     * For combinations, PrestaShop stores a weight_impact; add it to the base product weight.
     */
    private function resolveVariantWeight(array $variant, array $fallbackParent): ?float
    {
        $baseRaw = data_get($fallbackParent, 'weight');
        $base    = is_numeric($baseRaw) ? (float) $baseRaw : 0.0;

        // Combination weight impact
        $impactRaw = data_get($variant, 'weight');
        $impact    = is_numeric($impactRaw) ? (float) $impactRaw : 0.0;

        $isCombination = data_get($variant, 'id_product') !== null;
        $total = $isCombination ? ($base + $impact) : $base;

        return $total > 0 ? round($total, 4) : null;
    }

    /**
     * Resolve the best barcode value: EAN13 > UPC > ISBN > MPN (reference).
     * Shopify barcode field accepts any of these.
     */
    private function resolveBarcode(array $variant, array $fallbackParent): string
    {
        $ean  = $this->normalizeText(data_get($variant, 'ean13') ?: data_get($variant, 'ean') ?: data_get($fallbackParent, 'ean13') ?: data_get($fallbackParent, 'ean'));
        $upc  = $this->normalizeText(data_get($variant, 'upc')  ?: data_get($fallbackParent, 'upc'));
        $isbn = $this->normalizeText(data_get($variant, 'isbn') ?: data_get($fallbackParent, 'isbn'));
        $mpn  = $this->normalizeText(data_get($variant, 'mpn')  ?: data_get($fallbackParent, 'mpn'));

        return $ean ?: $upc ?: $isbn ?: $mpn;
    }

    /**
     * @return array<int, array{namespace: string, key: string, type: string, value: string}>
     */
    public function mapPrestashopMetafields(array $parent, array $children = [], ?int $shopId = null): array
    {
        $out = [];

        $this->pushProductMetafield($out, 'product_id', (string) data_get($parent, 'id', ''));
        $this->pushProductMetafield($out, 'product_number', (string) data_get($parent, 'productNumber', ''));
        $this->pushProductMetafield($out, 'reference', (string) data_get($parent, 'reference', ''));

        if (array_key_exists('active', $parent)) {
            $this->pushProductMetafield($out, 'active', (bool) $parent['active'] ? 'true' : 'false');
        }

        $weight = data_get($parent, 'weight');
        if (is_numeric($weight) && (float) $weight > 0) {
            $this->pushProductMetafield($out, 'weight_kg', (string) (float) $weight);
        }

        $customFields = data_get($parent, 'customFields');
        if (is_array($customFields)) {
            $this->appendCustomFieldsMetafields($out, $customFields, 'product');
        }

        $this->pushProductMetafield($out, 'price', (string) data_get($parent, 'price', ''));
        $this->pushProductMetafield($out, 'wholesale_price', (string) data_get($parent, 'wholesale_price', ''));
        $this->pushProductMetafield($out, 'id_tax_rules_group', (string) data_get($parent, 'id_tax_rules_group', ''));

        // Tax Rules Group – full JSON (group name + every rule with rate, country, state, zip)
        $taxInfo = data_get($parent, '_tax_info');
        if (is_array($taxInfo) && count($taxInfo) > 0) {
            $taxJson = json_encode($taxInfo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($taxJson)) {
                $this->pushProductMetafield($out, 'tax_info', $taxJson, 'json');
            }
        }
        $this->pushProductMetafield($out, 'on_sale', (string) data_get($parent, 'on_sale', ''));
        $this->pushProductMetafield($out, 'reduction_price', (string) data_get($parent, 'reduction_price', ''));
        $this->pushProductMetafield($out, 'reduction_percent', (string) data_get($parent, 'reduction_percent', ''));
        $this->pushProductMetafield($out, 'ecotax', (string) data_get($parent, 'ecotax', ''));
        $this->pushProductMetafield($out, 'condition', (string) data_get($parent, 'condition', ''));
        $this->pushProductMetafield($out, 'available_for_order', (string) data_get($parent, 'available_for_order', ''));
        $this->pushProductMetafield($out, 'show_price', (string) data_get($parent, 'show_price', ''));
        $this->pushProductMetafield($out, 'manufacturer_name', (string) data_get($parent, 'manufacturer_name', ''));
        $this->pushProductMetafield($out, 'id_manufacturer', (string) data_get($parent, 'id_manufacturer', ''));

        $productTypePs = (string) data_get($parent, '_product_type_ps', '');
        if ($productTypePs === 'pack') {
            $this->pushProductMetafield($out, 'is_pack', 'true', 'boolean');
            $packStockType = (int) data_get($parent, '_pack_stock_type', 0);
            $this->pushProductMetafield($out, 'pack_stock_type', (string) $packStockType, 'number_integer');
            $packComponents = data_get($parent, '_pack_components', []);
            if (is_array($packComponents) && count($packComponents) > 0) {
                $resolvedComponents = $this->resolvePackComponentGids($packComponents, $shopId);
                $componentsJson = json_encode($resolvedComponents, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($componentsJson)) {
                    $this->pushProductMetafield($out, 'pack_components', $componentsJson, 'json');
                }
            }
        } elseif ($productTypePs === 'virtual') {
            $this->pushProductMetafield($out, 'is_virtual', 'true', 'boolean');
            // digital_file_url / digital_file_name are set after upload to Shopify CDN
            // in ProcessProductMigrationItemJob (not PrestaShop storefront URLs).
        }

        // ── Features → Metafields ────────────────────────────────────────────────
        // PrestaShop product features (characteristics) are stored as individual
        // metafields under the key "feature_{sanitized_name}".
        $features = data_get($parent, '_features', []);
        if (is_array($features)) {
            foreach ($features as $feature) {
                $fname = $this->normalizeText($feature['feature_name'] ?? '');
                $fval  = $this->normalizeText($feature['feature_value'] ?? '');
                if ($fname === '' || $fval === '') {
                    continue;
                }
                $key = 'feature_' . strtolower(preg_replace('/[^a-z0-9_]/i', '_', $fname));
                $this->pushProductMetafield($out, $key, $fval);
            }
        }

        // ── Specific Prices → Metafields ─────────────────────────────────────────
        // Split into three logical groups stored as JSON metafields:
        //   specific_prices        – general sale/promo rules (no group, no min qty)
        //   customer_group_prices  – rules scoped to a customer group
        //   tier_prices            – rules with a minimum quantity (qty > 1)
        $specificPrices = data_get($parent, '_specific_prices', []);
        if (is_array($specificPrices) && count($specificPrices) > 0) {
            $salePrices   = [];
            $groupPrices  = [];
            $tierPrices   = [];

            foreach ($specificPrices as $sp) {
                if (!is_array($sp)) {
                    continue;
                }

                $groupId  = trim((string) ($sp['id_group'] ?? '0'));
                $minQty   = (int) ($sp['from_quantity'] ?? 1);
                $groupName = (string) ($sp['_group_name'] ?? 'all');

                $entry = [
                    'reduction'      => (string) ($sp['reduction'] ?? ''),
                    'reduction_type' => (string) ($sp['reduction_type'] ?? 'amount'),
                    'price'          => (string) ($sp['price'] ?? ''),
                    'from_quantity'  => $minQty,
                    'group'          => $groupName,
                    'from'           => (string) ($sp['from'] ?? ''),
                    'to'             => (string) ($sp['to'] ?? ''),
                ];

                if ($minQty > 1) {
                    $tierPrices[] = $entry;
                } elseif ($groupId !== '0' && $groupId !== '') {
                    $groupPrices[] = $entry;
                } else {
                    $salePrices[] = $entry;
                }
            }

            if (count($salePrices) > 0) {
                $json = json_encode($salePrices, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($json)) {
                    $this->pushProductMetafield($out, 'specific_prices', $json, 'json');
                }
            }
            if (count($groupPrices) > 0) {
                $json = json_encode($groupPrices, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($json)) {
                    $this->pushProductMetafield($out, 'customer_group_prices', $json, 'json');
                }
            }
            if (count($tierPrices) > 0) {
                $json = json_encode($tierPrices, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($json)) {
                    $this->pushProductMetafield($out, 'tier_prices', $json, 'json');
                }
            }
        }

        return $out;
    }

    /**
     * Resolve PrestaShop product IDs in pack components to their Shopify GIDs.
     * Enriches each component with shopify_gid when a mapping exists.
     *
     * @param  array<int, array{product_id: string, quantity: int}>  $components
     * @return array<int, array{product_id: string, quantity: int, shopify_gid?: string}>
     */
    private function resolvePackComponentGids(array $components, ?int $shopId): array
    {
        if ($shopId === null || count($components) === 0) {
            return $components;
        }

        $sourceIds = array_values(array_filter(array_map(
            fn ($c) => trim((string) ($c['product_id'] ?? '')),
            $components
        )));

        if (count($sourceIds) === 0) {
            return $components;
        }

        $mappings = ShopifyIdMapping::query()
            ->where('shop_id', $shopId)
            ->where('entity_type', 'product')
            ->whereIn('source_id', $sourceIds)
            ->pluck('shopify_gid', 'source_id')
            ->all();

        return array_map(function (array $component) use ($mappings): array {
            $psId = trim((string) ($component['product_id'] ?? ''));
            if ($psId !== '' && isset($mappings[$psId]) && is_string($mappings[$psId]) && $mappings[$psId] !== '') {
                $component['shopify_gid'] = $mappings[$psId];
            }
            return $component;
        }, $components);
    }

    private function mapProductStatus(array $parent): string
    {
        $stateName = strtolower(trim((string) (
            data_get($parent, 'state.technicalName')
            ?: data_get($parent, 'extensions.state.technicalName')
            ?: data_get($parent, 'customFields.migration_status')
            ?: ''
        )));

        if (in_array($stateName, ['archived', 'inactive', 'deleted'], true)) {
            return 'ARCHIVED';
        }

        if (!array_key_exists('active', $parent)) {
            return 'ACTIVE';
        }

        if (! (bool) $parent['active']) {
            return 'DRAFT';
        }

        $available = data_get($parent, 'available');
        if ($available === false) {
            return 'ARCHIVED';
        }

        return 'ACTIVE';
    }

    /**
     * @param array<int, array{namespace: string, key: string, type: string, value: string}> $out
     */
    private function appendCustomFieldsMetafields(array &$out, array $customFields, string $prefix): void
    {
        $count = 0;
        foreach ($customFields as $key => $value) {
            if ($count >= 20) {
                break;
            }
            if (!is_string($key) || trim($key) === '') {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $stringValue = $value === null ? '' : trim((string) $value);
                if ($stringValue !== '') {
                    $this->pushProductMetafield($out, $prefix.'_'.preg_replace('/[^a-z0-9_]/i', '_', $key), $stringValue);
                    $count++;
                }
                continue;
            }
            if (is_array($value)) {
                $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($json) && strlen($json) <= 5000) {
                    $this->pushProductMetafield($out, $prefix.'_'.preg_replace('/[^a-z0-9_]/i', '_', $key), $json, 'json');
                    $count++;
                }
            }
        }
    }

    /**
     * @param array<int, array{namespace: string, key: string, type: string, value: string}> $out
     */
    private function pushProductMetafield(array &$out, string $key, string $value, string $type = 'single_line_text_field'): void
    {
        $key = strtolower(trim(preg_replace('/[^a-z0-9_]/i', '_', $key) ?? '', '_'));
        $value = trim($value);
        if ($key === '' || $value === '') {
            return;
        }

        $out[] = [
            'namespace' => 'prestashop',
            'key' => $key,
            'type' => $type,
            'value' => $value,
        ];
    }

    private function buildProductOptions(array $parent, array $children): array
    {
        $defs = $this->buildOptionDefinitionsFromVariants($children);

        if (count($defs) === 0) {
            $defs = $this->deriveOptionsFromConfigurator($parent);
        }

        $defs = array_slice($defs, 0, 3);
        $options = [];
        $pos = 1;

        foreach ($defs as $def) {
            $name = $this->normalizeText($def['name'] ?? '');
            if ($name === '') {
                $name = 'Option';
            }

            $values = $def['values'] ?? [];
            $values = is_array($values) ? $values : [];
            $values = array_values(array_filter(array_map(fn ($v) => $this->normalizeText($v), $values)));

            if (count($values) === 0) {
                $values = ['Default'];
            }

            $options[] = [
                'name' => $name,
                'position' => $pos,
                'values' => array_map(fn ($v) => ['name' => $v], $values),
            ];

            $pos++;
        }

        if (count($options) === 0) {
            $options[] = [
                'name' => 'Title',
                'position' => 1,
                'values' => [
                    ['name' => 'Default'],
                ],
            ];
        }

        return $options;
    }

    private function buildTagsFromPrestashop(array $product): array
    {
        $tags = [];

        $categories = data_get($product, 'categories', []);
        if (is_array($categories)) {
            foreach ($categories as $c) {
                $name = $this->normalizeText(
                    $this->extractLanguageValue(data_get($c, 'translated.name'))
                    ?: $this->extractLanguageValue(data_get($c, 'name'))
                );
                if ($name !== '') {
                    $tags[$name] = true;
                }


            }
        }

        $manufacturer = $this->normalizeText(
            $this->extractLanguageValue(data_get($product, 'manufacturer.name'))
        );
        if ($manufacturer !== '' && $manufacturer !== 'Unknown') {
            $tags[$manufacturer] = true;
        }

        $pn = $this->normalizeText(data_get($product, 'productNumber'))
            ?: $this->normalizeText(data_get($product, 'reference'));
        if ($pn !== '') {
            $tags[$pn] = true;
        }

        $productTypePs = (string) data_get($product, '_product_type_ps', '');
        if ($productTypePs === 'pack') {
            $tags['Pack'] = true;
        } elseif ($productTypePs === 'virtual') {
            $tags['Virtual'] = true;

            $downloads = data_get($product, '_product_downloads', []);
            if (is_array($downloads) && count($downloads) > 0) {
                $tags['Digital Download'] = true;
            }
        }

        $properties = data_get($product, 'properties', []);
        if (is_array($properties)) {
            foreach ($properties as $p) {
                $groupName = $this->normalizeText(
                    $this->extractLanguageValue(data_get($p, 'group.translated.name'))
                    ?: $this->extractLanguageValue(data_get($p, 'group.name'))
                );
                $valueName = $this->normalizeText(
                    $this->extractLanguageValue(data_get($p, 'translated.name'))
                    ?: $this->extractLanguageValue(data_get($p, 'name'))
                );
                if ($groupName !== '' && $valueName !== '') {
                    $tags[$groupName.':'.$valueName] = true;
                }
            }
        }

        return array_values(array_keys($tags));
    }

    private function deriveOptionsFromConfigurator(array $product): array
    {
        $settings = data_get($product, 'configuratorSettings', []);
        if (!is_array($settings) || count($settings) === 0) {
            return [];
        }

        $groups = [];
        foreach ($settings as $s) {
            $groupName = $this->normalizeText(
                $this->extractLanguageValue(data_get($s, 'option.group.translated.name'))
                ?: $this->extractLanguageValue(data_get($s, 'option.group.name'))
            );
            $optionName = $this->normalizeText(
                $this->extractLanguageValue(data_get($s, 'option.translated.name'))
                ?: $this->extractLanguageValue(data_get($s, 'option.name'))
            );

            if ($groupName === '' || $optionName === '') {
                continue;
            }

            if (!isset($groups[$groupName])) {
                $groups[$groupName] = [];
            }

            $groups[$groupName][$optionName] = true;
        }

        $options = [];
        foreach ($groups as $name => $set) {
            $options[] = ['name' => $name, 'values' => array_values(array_keys($set))];
        }

        return $options;
    }

    private function buildOptionDefinitionsFromVariants(array $variants): array
    {
        $map = [];

        foreach ($variants as $v) {
            foreach ($this->deriveVariantOptionPairs($v) as $p) {
                $n = $p['name'];
                $val = $p['value'];
                if ($n === '' || $val === '') {
                    continue;
                }
                if (!isset($map[$n])) {
                    $map[$n] = [];
                }
                $map[$n][$val] = true;
            }
        }

        $defs = [];
        foreach ($map as $name => $set) {
            $defs[] = ['name' => $name, 'values' => array_values(array_keys($set))];
        }

        return $defs;
    }

    private function deriveVariantOptionPairs(array $variant): array
    {
        $opts = data_get($variant, 'options', []);
        if (!is_array($opts)) {
            $opts = [];
        }

        // Fallback: PrestaShop combines (combinations) store option value IDs under
        // associations.product_option_values. If the data was enriched upstream,
        // we find it via the 'options' key above. If not, try to read the raw
        // PrestaShop format so the method still produces a useful result.
        if (count($opts) === 0) {
            $rawValues = data_get($variant, 'associations.product_option_values', []);
            if (is_array($rawValues) && count($rawValues) > 0) {
                if (!array_is_list($rawValues) && !isset($rawValues['id'])) {
                    $inner = array_values($rawValues)[0] ?? [];
                    if (is_array($inner)) {
                        $rawValues = $inner;
                    }
                }
                if (isset($rawValues['id'])) {
                    $rawValues = [$rawValues];
                }
                foreach ($rawValues as $rv) {
                    $name = $this->normalizeText(
                        $this->extractLanguageValue(data_get($rv, 'group.translated.name'))
                        ?: $this->extractLanguageValue(data_get($rv, 'group.name'))
                        ?: $this->extractLanguageValue(data_get($rv, 'name'))
                    );
                    $value = $this->normalizeText(
                        $this->extractLanguageValue(data_get($rv, 'translated.name'))
                        ?: $this->extractLanguageValue(data_get($rv, 'name'))
                        ?: data_get($rv, 'id', '')
                    );
                    if ($name !== '' && $value !== '') {
                        $opts[] = ['group' => ['name' => $name], 'name' => $value];
                    }
                }
            }
        }

        $pairs = [];
        foreach ($opts as $o) {
            $name = $this->normalizeText(
                $this->extractLanguageValue(data_get($o, 'group.translated.name'))
                ?: $this->extractLanguageValue(data_get($o, 'group.name'))
            );
            $value = $this->normalizeText(
                $this->extractLanguageValue(data_get($o, 'translated.name'))
                ?: $this->extractLanguageValue(data_get($o, 'name'))
            );

            if ($name === '' || $value === '') {
                continue;
            }

            $pairs[] = ['name' => $name, 'value' => $value];
        }

        return $pairs;
    }

    private function moneyToPrice(array $product, array $fallbackProduct): string
    {
        // PrestaShop: $product is a combination (has id_product) or a simple product.
        // $product['price'] for a combination = price IMPACT on base price.
        // $product['price'] for a simple product = final price.
        $raw = data_get($product, 'price');
        $num = is_numeric($raw) ? (float) $raw : null;

        $isCombination = data_get($product, 'id_product') !== null || data_get($product, 'association_product_id') !== null;

        if ($num === null) {
            // Fallback: try base product price
            $raw = data_get($fallbackProduct, 'price');
            $num = is_numeric($raw) ? (float) $raw : null;
        }

        if ($num === null) {
            return '0.00';
        }

        // If this is a PrestaShop combination, its price is an impact on the base price.
        // Calculate: base price + impact = final variant price.
        if ($isCombination) {
            $baseRaw = data_get($fallbackProduct, 'price');
            $baseNum = is_numeric($baseRaw) ? (float) $baseRaw : 0.0;
            $num = $baseNum + $num;
        }

        // Add ecotax to the price
        $ecotaxRaw = data_get($product, 'ecotax');
        if (!is_numeric($ecotaxRaw) || (float) $ecotaxRaw <= 0) {
            $ecotaxRaw = data_get($fallbackProduct, 'ecotax');
        }
        $ecotax = is_numeric($ecotaxRaw) ? (float) $ecotaxRaw : 0.0;
        $num += $ecotax;

        if ($num < 0) {
            $num = 0;
        }

        return number_format($num, 2, '.', '');
    }

    private function moneyToCompareAtPrice(array $product, array $fallbackProduct): ?string
    {
        $source = $this->resolveDiscountSource($product, $fallbackProduct);

        // Check on_sale flag and use reduction fields for compare-at price
        $onSale = data_get($source, 'on_sale');
        $onSale = is_scalar($onSale) ? ((int) $onSale === 1 || $onSale === '1') : false;

        if ($onSale) {
            $basePrice = $this->resolveBasePrice($source);
            $reductionPrice = data_get($source, 'reduction_price');
            $reductionPercent = data_get($source, 'reduction_percent');

            if ($basePrice !== null && $basePrice > 0) {
                // Calculate original price (before reduction)
                if (is_numeric($reductionPercent) && (float) $reductionPercent > 0) {
                    $originalPrice = $basePrice / (1 - (float) $reductionPercent / 100);
                } elseif (is_numeric($reductionPrice) && (float) $reductionPrice > 0) {
                    $originalPrice = $basePrice + (float) $reductionPrice;
                } else {
                    $originalPrice = null;
                }

                if ($originalPrice !== null && $originalPrice > $basePrice) {
                    return number_format($originalPrice, 2, '.', '');
                }
            }
        }

        // Fallback: use wholesale_price as compare-at if higher than selling price
        $sellingPrice = $this->resolveBasePrice($source);
        $wholesale = data_get($source, 'wholesale_price');
        if (is_numeric($wholesale) && is_numeric($sellingPrice) && (float) $wholesale > (float) $sellingPrice) {
            return number_format((float) $wholesale, 2, '.', '');
        }

        return null;
    }

    private function resolveDiscountSource(array $product, array $fallbackProduct): array
    {
        $hasIdProduct = data_get($product, 'id_product') !== null || data_get($product, 'association_product_id') !== null;
        return $hasIdProduct ? $fallbackProduct : $product;
    }

    private function resolveBasePrice(array $source): ?float
    {
        $raw = data_get($source, 'price');
        return is_numeric($raw) ? (float) $raw : null;
    }

    private function numericInt($v): int
    {
        if (!is_numeric($v)) {
            return 0;
        }
        return (int) floor((float) $v);
    }

    private function extractLanguageValue(mixed $field): string
    {
        return \App\Services\Prestashop\PrestashopClient::extractLanguageValue($field);
    }

    private function normalizeText($v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_array($v)) {
            return '';
        }
        return trim((string) $v);
    }

    private function removeEmpty(array $payload): array
    {
        foreach (array_keys($payload) as $k) {
            if ($payload[$k] === '' || $payload[$k] === null) {
                unset($payload[$k]);
            }
        }

        return $payload;
    }

    private function makeHandle(string $linkRewrite, string $fallbackTitle): string
    {
        $slug = $linkRewrite !== '' ? $linkRewrite : $fallbackTitle;
        $slug = mb_strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9\-]+/', '-', $slug);
        $slug = trim($slug, '-');
        $slug = preg_replace('/-+/', '-', $slug);

        return mb_substr($slug, 0, 255);
    }
}