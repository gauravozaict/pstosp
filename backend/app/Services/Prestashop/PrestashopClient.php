<?php

namespace App\Services\Prestashop;

use App\Models\PrestashopConnection;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PrestashopClient
{
    public static ?array $activeLanguageConfig = null;
    public static ?string $shopifyPrimaryLocale = null;
    public ?string $shopContextId = null;
    private array $inMemoryTimezoneCache = [];

    public function getTimezone(PrestashopConnection $conn): string
    {
        $connId = $conn->id;
        if (isset($this->inMemoryTimezoneCache[$connId])) {
            return $this->inMemoryTimezoneCache[$connId];
        }

        try {
            // First check if Laravel cache has it (valid for 1 hour)
            $cacheKey = 'prestashop_timezone_' . $connId;
            $tz = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if ($tz && is_string($tz)) {
                $this->inMemoryTimezoneCache[$connId] = $tz;
                return $tz;
            }

            $res = $this->requestJson($conn, 'GET', 'configurations', [
                'query' => [
                    'filter[name]' => 'PS_TIMEZONE',
                    'display' => 'full',
                    'output_format' => 'JSON',
                ]
            ]);

            $configs = $res['configurations'] ?? [];
            if (is_array($configs) && count($configs) > 0) {
                // If there are multiple, grab the first one (usually shop independent or defaults to main shop)
                $tzValue = (string) data_get($configs[0], 'value', 'UTC');
                if ($tzValue !== '') {
                    // PrestaShop timezones are standard IANA timezones e.g. "Europe/Paris"
                    \Illuminate\Support\Facades\Cache::put($cacheKey, $tzValue, 3600);
                    $this->inMemoryTimezoneCache[$connId] = $tzValue;
                    return $tzValue;
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to fetch PS_TIMEZONE from PrestaShop', [
                'conn_id' => $connId,
                'error' => $e->getMessage()
            ]);
        }

        $this->inMemoryTimezoneCache[$connId] = 'UTC';
        return 'UTC';
    }

    private Client $http;

    public function __construct(?Client $http = null)
    {
        $this->http = $http ?? new Client([
            'timeout' => 60,
        ]);
    }

    /**
     * @return array{products: array<int, mixed>, total: int}
     */
    public function searchProducts(PrestashopConnection $conn, int $limit = 50, int $page = 1, array $filter = [], ?array $associations = null, bool $includeTotalCount = true): array
    {
        $products = $this->searchResource($conn, 'products', $limit, $page, $filter);
        $total = $this->countResource($conn, 'products', $filter);

        return ['products' => $products, 'total' => $total];
    }

    /**
     * Retrieve all product IDs associated with a specific shop context in PrestaShop.
     *
     * @return array<int, string>
     */
    public function fetchShopProductIds(PrestashopConnection $conn, string $shopId): array
    {
        $shopId = trim($shopId);
        if ($shopId === '') {
            return [];
        }

        try {
            $productIds = [];
            $limit = 250;
            $page = 1;
            $hasNext = true;

            while ($hasNext) {
                $rows = $this->searchResource($conn, 'stock_availables', $limit, $page, [
                    'id_shop' => $shopId,
                ]);

                if (empty($rows)) {
                    break;
                }

                foreach ($rows as $row) {
                    $pid = trim((string) ($row['id_product'] ?? ''));
                    if ($pid !== '') {
                        $productIds[] = $pid;
                    }
                }

                if (count($rows) < $limit) {
                    $hasNext = false;
                } else {
                    $page++;
                }
            }

            return array_values(array_unique($productIds));
        } catch (\Throwable $e) {
            Log::error('fetchShopProductIds failed', [
                'shop_id' => $shopId,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * @return array<int, mixed>
     */
    public function fetchVariantChildren(PrestashopConnection $conn, string $parentId): array
    {
        $combinations = $this->searchResource($conn, 'combinations', 100, 1, [
            'id_product' => $parentId,
        ]);

        return $this->enrichCombinationOptions($conn, $this->hydrateCombinationsById($conn, $combinations));
    }

    /**
     * Enrich each combination with resolved option names/groups.
     * PrestaShop combinations only contain numeric option-value IDs via
     * associations.product_option_values; this method fetches the referenced
     * product_option_values and product_options (attribute groups) and embeds
     * human-readable name/value pairs at the "options" key so downstream
     * processing doesn't need to do extra lookups.
     *
     * @param array<int, mixed> $combinations
     * @return array<int, mixed>
     */
    private function enrichCombinationOptions(PrestashopConnection $conn, array $combinations): array
    {
        if (count($combinations) === 0) {
            return $combinations;
        }

        // Collect all unique option value IDs referenced across combinations.
        $optionValueIds = [];
        foreach ($combinations as $combo) {
            foreach ($this->extractOptionValueIdsFromCombo($combo) as $id) {
                $optionValueIds[$id] = true;
            }
        }

        if (count($optionValueIds) === 0) {
            return $combinations;
        }

        // Fetch every referenced product_option_value.
        $optionValues = [];
        foreach (array_keys($optionValueIds) as $id) {
            $ov = $this->fetchResourceById($conn, 'product_option_values', $id);
            if (is_array($ov)) {
                $optionValues[$id] = $ov;
            }
        }

        // Collect unique attribute-group (product_option) IDs.
        $groupIds = [];
        foreach ($optionValues as $ov) {
            $gid = trim((string) ($ov['id_attribute_group'] ?? ''));
            if ($gid !== '') {
                $groupIds[$gid] = true;
            }
        }

        // Fetch every referenced product_option (attribute group).
        $groups = [];
        foreach (array_keys($groupIds) as $gid) {
            $g = $this->fetchResourceById($conn, 'product_options', $gid);
            if (is_array($g)) {
                $groups[$gid] = $g;
            }
        }

        // Embed resolved options into each combination.
        foreach ($combinations as &$combo) {
            $ids = $this->extractOptionValueIdsFromCombo($combo);
            $opts = [];
            foreach ($ids as $id) {
                if (!isset($optionValues[$id])) {
                    continue;
                }
                $ov = $optionValues[$id];
                $gid = trim((string) ($ov['id_attribute_group'] ?? ''));
                if ($gid === '' || !isset($groups[$gid])) {
                    continue;
                }

                $optionName = $this->extractLanguageValue($ov['name'] ?? '');
                $groupName = $this->extractLanguageValue($groups[$gid]['name'] ?? '');

                if ($groupName !== '' && $optionName !== '') {
                    $opts[] = [
                        'group' => ['name' => $groupName],
                        'name' => $optionName,
                    ];
                }
            }
            if (count($opts) > 0) {
                $combo['options'] = $opts;
            }
        }
        unset($combo);

        return $combinations;
    }

    /**
     * Extract the list of product_option_value IDs from a combination's associations.
     * Handles both flat and wrapped PrestaShop JSON formats.
     *
     * @return list<string>
     */
    private function extractOptionValueIdsFromCombo(array $combo): array
    {
        $ids = [];

        // PrestaShop JSON may return associations.product_option_values as:
        //   [{"id": "1"}, {"id": "2"}]           (modern format)
        //   {"product_option_value": [{"id": "1"}]}  (wrapped format)
        //   {"id": "1"}                          (single value, unwrapped)
        $values = data_get($combo, 'associations.product_option_values', []);
        if (!is_array($values)) {
            return $ids;
        }

        // Unwrap wrapped format: {"product_option_value": [...]}
        if (!array_is_list($values) && !isset($values['id'])) {
            $inner = array_values($values)[0] ?? [];
            if (is_array($inner)) {
                $values = $inner;
            }
        }

        if (isset($values['id'])) {
            $values = [$values];
        }

        foreach ($values as $v) {
            $id = trim((string) ($v['id'] ?? ''));
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Extract the first non-empty language value from a PrestaShop language field.
     *
     * Accepts:
     *   - a plain string (already resolved)
     *   - {"language": [{"id": "1", "value": "..."}]}
     *   - [{"id": "1", "value": "..."}]
     */
    public static function extractLanguageValue(mixed $field): string
    {
        if (is_string($field)) {
            return trim($field);
        }
        if (!is_array($field)) {
            return '';
        }

        $languagesList = [];
        if (isset($field['language'])) {
            $lang = $field['language'];
            if (is_array($lang)) {
                if (array_is_list($lang)) {
                    $languagesList = $lang;
                } else {
                    $languagesList = [$lang];
                }
            }
        } else {
            if (array_is_list($field)) {
                $languagesList = $field;
            } else {
                $languagesList = [$field];
            }
        }

        $valuesById = [];
        foreach ($languagesList as $item) {
            if (is_string($item)) {
                $trimmed = trim($item);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
            if (!is_array($item)) {
                continue;
            }
            $langId = trim((string) ($item['id'] ?? $item['@attributes']['id'] ?? ''));
            $val = trim((string) ($item['value'] ?? ''));

            if ($langId === '' && count($item) > 0) {
                foreach ($item as $k => $v) {
                    if (is_numeric($k)) {
                        $strVal = is_array($v) ? trim((string)($v['value'] ?? '')) : trim((string)$v);
                        if ($strVal !== '') {
                            $valuesById[(string)$k] = $strVal;
                        }
                    }
                }
                continue;
            }

            if ($langId !== '' && $val !== '') {
                $valuesById[$langId] = $val;
            }
        }

        if (empty($valuesById)) {
            if (isset($field['value']) && is_string($field['value'])) {
                return trim($field['value']);
            }
            $first = reset($field);
            if (is_string($first)) {
                return trim($first);
            }
            return '';
        }

        $prioritizedIds = [];
        if (is_array(self::$activeLanguageConfig) && count(self::$activeLanguageConfig) > 0) {
            $primaryLocale = self::$shopifyPrimaryLocale ? strtolower(trim(self::$shopifyPrimaryLocale)) : 'en';
            $primaryPrefix = explode('-', $primaryLocale)[0];

            foreach (self::$activeLanguageConfig as $lang) {
                if (!empty($lang['enabled'])) {
                    $langLocale = strtolower(trim((string)($lang['locale'] ?? '')));
                    $langPrefix = explode('-', $langLocale)[0];
                    if ($langLocale === $primaryLocale || ($langPrefix !== '' && $langPrefix === $primaryPrefix)) {
                        $prioritizedIds[] = (string)$lang['id'];
                        break;
                    }
                }
            }

            foreach (self::$activeLanguageConfig as $lang) {
                if (!empty($lang['enabled'])) {
                    $idStr = (string)$lang['id'];
                    if (!in_array($idStr, $prioritizedIds, true)) {
                        $prioritizedIds[] = $idStr;
                    }
                }
            }
        }

        foreach ($prioritizedIds as $pId) {
            if (isset($valuesById[$pId]) && $valuesById[$pId] !== '') {
                return $valuesById[$pId];
            }
        }

        foreach ($valuesById as $val) {
            if ($val !== '') {
                return $val;
            }
        }

        return '';
    }

    /**
     * Fetch active languages from PrestaShop API.
     *
     * @return array<int, array{id: string, name: string, locale: string}>
     */
    public function fetchLanguages(PrestashopConnection $conn): array
    {
        $cacheKey = 'prestashop_languages:' . $conn->id;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $shops = [];
            try {
                $shops = $this->fetchShops($conn);
            } catch (\Throwable $e) {
                // ignore
            }

            $shopIds = count($shops) > 0 ? array_column($shops, 'id') : ['1'];
            $languages = [];
            $seenIds = [];

            // Temporarily store original shop context id to restore it later
            $originalShopContextId = $this->shopContextId;

            foreach ($shopIds as $shopId) {
                $this->shopContextId = $shopId;
                
                try {
                    $rows = $this->searchResource($conn, 'languages', 100, 1);
                    foreach ($rows as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $id = trim((string) ($row['id'] ?? ''));
                        $name = trim((string) ($row['name'] ?? ''));
                        $iso = trim((string) ($row['iso_code'] ?? ''));
                        $locale = trim((string) ($row['language_code'] ?? ''));
                        $active = (string) ($row['active'] ?? '0');

                        if ($id === '' || $active !== '1') {
                            continue;
                        }

                        if (in_array($id, $seenIds, true)) {
                            continue;
                        }

                        if ($locale === '') {
                            $locale = $iso;
                        }

                        $seenIds[] = $id;
                        $languages[] = [
                            'id' => $id,
                            'name' => $name !== '' ? $name : $locale,
                            'locale' => $locale,
                        ];
                    }
                } catch (\Throwable $e) {
                    Log::warning('fetchLanguages: failed for shop ' . $shopId, [
                        'error' => $e->getMessage()
                    ]);
                }
            }

            // Restore original shop context
            $this->shopContextId = $originalShopContextId;

            usort($languages, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));

            Cache::put($cacheKey, $languages, now()->addHour());
            return $languages;
        } catch (\Throwable $e) {
            Log::warning('PrestashopClient: Failed to fetch languages', [
                'connection_id' => $conn->id,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    public function fetchShops(PrestashopConnection $conn): array
    {
        $cacheKey = 'prestashop_shops:' . $conn->id;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $rows = $this->searchResource($conn, 'shops', 100, 1);
            
            // Fetch shop URLs
            $urls = [];
            try {
                $urls = $this->searchResource($conn, 'shop_urls', 100, 1);
            } catch (\Throwable $e) {
                // ignore
            }

            $urlsByShop = [];
            foreach ($urls as $url) {
                if (is_array($url)) {
                    $sId = trim((string) ($url['id_shop'] ?? ''));
                    if ($sId !== '') {
                        $urlsByShop[$sId][] = $url;
                    }
                }
            }

            // Fetch shop groups
            $groups = [];
            try {
                $groups = $this->searchResource($conn, 'shop_groups', 100, 1);
            } catch (\Throwable $e) {
                // ignore
            }

            $groupsById = [];
            foreach ($groups as $g) {
                if (is_array($g)) {
                    $gId = trim((string) ($g['id'] ?? ''));
                    $gName = trim((string) ($g['name'] ?? ''));
                    if ($gId !== '' && $gName !== '') {
                        $groupsById[$gId] = $gName;
                    }
                }
            }

            $shops = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? ''));
                $name = trim((string) ($row['name'] ?? ''));
                $active = (string) ($row['active'] ?? '0');
                $deleted = (string) ($row['deleted'] ?? '0');

                if ($id === '' || $active !== '1' || $deleted === '1') {
                    continue;
                }

                $groupId = trim((string) ($row['id_shop_group'] ?? ''));
                $groupName = $groupsById[$groupId] ?? ('Group #' . $groupId);

                // Resolve default country
                $countryIso = null;
                try {
                    $countryId = $this->getPrestashopConfig($conn, 'PS_COUNTRY_DEFAULT', $id)
                        ?? $this->getPrestashopConfig($conn, 'PS_COUNTRY_DEFAULT');
                    if ($countryId) {
                        $country = $this->fetchResourceById($conn, 'countries', $countryId);
                        if ($country && isset($country['iso_code'])) {
                            $countryIso = strtoupper(trim((string)$country['iso_code']));
                        }
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('PrestashopClient: Failed to resolve default country for shop ' . $id, ['error' => $e->getMessage()]);
                }

                // Resolve default language
                $locale = 'en';
                try {
                    $langId = $this->getPrestashopConfig($conn, 'PS_LANG_DEFAULT', $id)
                        ?? $this->getPrestashopConfig($conn, 'PS_LANG_DEFAULT');
                    if ($langId) {
                        $lang = $this->fetchResourceById($conn, 'languages', $langId);
                        if ($lang) {
                            $locale = trim((string) ($lang['language_code'] ?? $lang['locale'] ?? $lang['iso_code'] ?? 'en'));
                        }
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('PrestashopClient: Failed to resolve default language for shop ' . $id, ['error' => $e->getMessage()]);
                }

                // Resolve domains
                $shopUrls = $urlsByShop[$id] ?? [];
                $domainsList = [];
                foreach ($shopUrls as $su) {
                    $domain = trim((string) ($su['domain'] ?? ''));
                    $physical = trim((string) ($su['physical_uri'] ?? ''), '/');
                    $virtual = trim((string) ($su['virtual_uri'] ?? ''), '/');
                    $fullPath = '/' . implode('/', array_filter([$physical, $virtual]));
                    if ($domain !== '') {
                        $domainsList[] = [
                            'host' => $domain,
                            'url' => 'http://' . $domain . $fullPath,
                        ];
                    }
                }

                $shops[] = [
                    'id' => $id,
                    'name' => $name !== '' ? $name : ('Shop #' . $id),
                    'default_country_iso' => $countryIso ?: 'US',
                    'default_locale' => $locale ?: 'en',
                    'domains' => $domainsList,
                    'group_id' => $groupId,
                    'group_name' => $groupName,
                ];
            }

            Cache::put($cacheKey, $shops, now()->addHour());
            return $shops;
        } catch (\Throwable $e) {
            Log::warning('PrestashopClient: Failed to fetch shops', [
                'connection_id' => $conn->id,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    private function getPrestashopConfig(PrestashopConnection $conn, string $name, ?string $shopId = null): ?string
    {
        $filter = ['name' => $name];
        if ($shopId !== null && $shopId !== '') {
            $filter['id_shop'] = $shopId;
        }
        try {
            $rows = $this->searchResource($conn, 'configurations', 10, 1, $filter);
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['name']) && $row['name'] === $name) {
                    return trim((string) ($row['value'] ?? ''));
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }
        return null;
    }

    /**
     * Extract all translations from a PrestaShop localized field.
     * Maps language locale code to the translation value.
     *
     * @return array<string, string> locale => value
     */
    public static function extractTranslationsFromField(mixed $field, array $enabledLanguages): array
    {
        if (empty($enabledLanguages) || empty($field)) {
            return [];
        }

        $localeById = [];
        foreach ($enabledLanguages as $lang) {
            $id = trim((string) ($lang['id'] ?? ''));
            $locale = trim((string) ($lang['locale'] ?? ''));
            if ($id !== '' && $locale !== '') {
                $localeById[$id] = $locale;
            }
        }

        $translations = [];
        $languagesList = [];

        if (is_array($field)) {
            if (isset($field['language'])) {
                $lang = $field['language'];
                if (is_array($lang)) {
                    if (array_is_list($lang)) {
                        $languagesList = $lang;
                    } else {
                        $languagesList = [$lang];
                    }
                }
            } else {
                if (array_is_list($field)) {
                    $languagesList = $field;
                } else {
                    $languagesList = [$field];
                }
            }
        }

        foreach ($languagesList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $langId = trim((string) ($item['id'] ?? $item['@attributes']['id'] ?? ''));
            $val = trim((string) ($item['value'] ?? ''));

            if ($langId === '' && count($item) > 0) {
                foreach ($item as $k => $v) {
                    if (is_numeric($k)) {
                        $locale = $localeById[(string)$k] ?? null;
                        if ($locale !== null) {
                            $strVal = is_array($v) ? trim((string)($v['value'] ?? '')) : trim((string)$v);
                            if ($strVal !== '') {
                                $translations[$locale] = $strVal;
                            }
                        }
                    }
                }
                continue;
            }

            $locale = $localeById[$langId] ?? null;
            if ($locale !== null && $val !== '') {
                $translations[$locale] = $val;
            }
        }

        if (empty($translations) && is_string($field) && trim($field) !== '') {
            $first = reset($enabledLanguages);
            if ($first) {
                $translations[$first['locale']] = trim($field);
            }
        }

        return $translations;
    }

    /**
     * Extract translations for specified fields of a PrestaShop entity.
     *
     * @return array<string, array<string, string>> locale => [field => value]
     */
    public static function extractTranslationsFromEntity(array $entity, array $enabledLanguages, array $fields = ['name', 'description', 'description_short', 'meta_title', 'meta_description', 'metaTitle', 'metaDescription']): array
    {
        $result = [];
        foreach ($fields as $field) {
            $fieldVal = $entity[$field] ?? null;
            if ($fieldVal === null) {
                continue;
            }

            $extracted = self::extractTranslationsFromField($fieldVal, $enabledLanguages);
            foreach ($extracted as $locale => $val) {
                if ($val !== '') {
                    $result[$locale][$field] = $val;
                }
            }
        }
        return $result;
    }


    /**
     * @return array<int, mixed>
     */
    public function fetchStockAvailables(PrestashopConnection $conn, string $productId): array
    {
        return $this->searchResource($conn, 'stock_availables', 100, 1, [
            'id_product' => $productId,
        ]);
    }

    /**
     * Fetch pack component items for a pack product.
     *
     * @return array<int, array{product_id: string, quantity: int}>
     */
    public function fetchPackComponents(PrestashopConnection $conn, string $productId): array
    {
        // Try the PrestaShop "pack" resource which has id_product_packed and quantity
        try {
            $items = $this->searchResource($conn, 'pack', 100, 1, [
                'id_product_packed' => $productId,
            ]);

            $components = [];
            foreach ($items as $item) {
                $componentId = trim((string) ($item['id_product_item'] ?? ''));
                $qty = (int) ($item['quantity'] ?? 1);
                if ($componentId !== '') {
                    $components[] = [
                        'product_id' => $componentId,
                        'quantity' => max(1, $qty),
                    ];
                }
            }

            return $components;
        } catch (\Throwable $e) {
            // The "pack" resource may not be exposed in all PrestaShop versions
            if ($conn->debug_mode) {
                Log::warning('Could not fetch pack components via pack resource', [
                    'product_id' => $productId,
                    'message' => $e->getMessage(),
                ]);
            }
            return [];
        }
    }

    /**
     * Extract pack components from the product's own associations.product_bundle.
     * PrestaShop versions that don't expose the "pack" resource still include
     * bundle data in the product API response under associations.product_bundle.
     *
     * @return array<int, array{product_id: string, quantity: int}>
     */
    public function extractPackComponentsFromProductBundle(array $parent): array
    {
        $bundle = data_get($parent, 'associations.product_bundle', []);
        if (!is_array($bundle) || count($bundle) === 0) {
            return [];
        }

        // PrestaShop sometimes wraps in a singular key
        if (!array_is_list($bundle) && count($bundle) === 1) {
            $inner = reset($bundle);
            if (is_array($inner)) {
                $bundle = $inner;
            }
        }

        if (!array_is_list($bundle)) {
            $bundle = [$bundle];
        }

        $components = [];
        foreach ($bundle as $item) {
            if (!is_array($item)) {
                continue;
            }
            $componentId = trim((string) ($item['id'] ?? ''));
            $qty = (int) ($item['quantity'] ?? 1);
            if ($componentId !== '') {
                $components[] = [
                    'product_id' => $componentId,
                    'quantity' => max(1, $qty),
                ];
            }
        }

        return $components;
    }

    public function isPackProduct(array $product): bool
    {
        return (string) data_get($product, 'cache_is_pack', '0') === '1';
    }

    /**
     * Fetch product download records for a virtual product.
     * Tries multiple strategies because PrestaShop webservice configurations vary:
     *   1. Filter product_downloads by id_product (standard)
     *   2. Fetch all product_downloads and filter in PHP (fallback for installs
     *      that don't support the id_product filter on this resource)
     *   3. Read download IDs from the product's own associations and fetch each by ID
     *
     * @return array<int, array{id: string, display_filename: string, filename: string, file_url: string, file_url_candidates: list<string>, nb_days: int, nb_downloadable: int, date_expiration: string}>
     */
    public function fetchProductDownloads(PrestashopConnection $conn, string $productId): array
    {
        // Strategy 1: filter by id_product
        try {
            $items = $this->searchResource($conn, 'product_downloads', 100, 1, [
                'id_product' => $productId,
            ]);

            $downloads = $this->normalizeDownloadItems($conn, $items, $productId);
            if (count($downloads) > 0) {
                if ($conn->debug_mode) {
                    Log::info('fetchProductDownloads: strategy 1 (filter) found records', [
                        'product_id' => $productId,
                        'count'      => count($downloads),
                    ]);
                }
                return $downloads;
            }
        } catch (\Throwable $e) {
            if ($conn->debug_mode) {
                Log::warning('fetchProductDownloads: strategy 1 failed', [
                    'product_id' => $productId,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        // Strategy 2: fetch all and filter in PHP
        try {
            $all = $this->searchResource($conn, 'product_downloads', 200, 1);
            $filtered = array_values(array_filter($all, function ($item) use ($productId) {
                return trim((string) ($item['id_product'] ?? '')) === $productId;
            }));

            $downloads = $this->normalizeDownloadItems($conn, $filtered, $productId);
            if (count($downloads) > 0) {
                if ($conn->debug_mode) {
                    Log::info('fetchProductDownloads: strategy 2 (PHP filter) found records', [
                        'product_id' => $productId,
                        'count'      => count($downloads),
                    ]);
                }
                return $downloads;
            }
        } catch (\Throwable $e) {
            if ($conn->debug_mode) {
                Log::warning('fetchProductDownloads: strategy 2 failed', [
                    'product_id' => $productId,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        // Strategy 3: fetch by ID from product associations
        try {
            $product = $this->fetchResourceById($conn, 'products', $productId);
            if (is_array($product)) {
                $downloads = $this->extractDownloadsFromProductAssociations($product, $conn);
                if (count($downloads) > 0) {
                    if ($conn->debug_mode) {
                        Log::info('fetchProductDownloads: strategy 3 (associations) found records', [
                            'product_id' => $productId,
                            'count'      => count($downloads),
                        ]);
                    }
                    return $downloads;
                }
            }
        } catch (\Throwable $e) {
            if ($conn->debug_mode) {
                Log::warning('fetchProductDownloads: strategy 3 failed', [
                    'product_id' => $productId,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        // Strategy 4: ICTECH Bridge script (supports all PS versions including 8.x).
        // Place ict-bridge.php in your PrestaShop root directory.
        try {
            $base = rtrim($conn->api_url, '/');
            if (str_ends_with($base, '/api')) {
                $base = substr($base, 0, -4);
            }
            $base = rtrim($base, '/');

            $bridgeUrl = $base . '/ict-bridge.php?action=list_downloads&id_product=' . urlencode($productId) . '&ws_key=' . urlencode($conn->api_key);

            $bridgeRes = $this->http->get($bridgeUrl, [
                'timeout' => 15,
                'headers' => ['Accept' => 'application/json'],
            ]);

            $status = $bridgeRes->getStatusCode();
            if ($status >= 200 && $status < 300) {
                $body = (string) $bridgeRes->getBody();
                $data = json_decode($body, true);
                if (is_array($data) && count($data) > 0) {
                    $downloads = $this->normalizeDownloadItems($conn, $data, $productId);
                    if (count($downloads) > 0) {
                        if ($conn->debug_mode) {
                            Log::info('fetchProductDownloads: strategy 4 (bridge) found records', [
                                'product_id' => $productId,
                                'count'      => count($downloads),
                            ]);
                        }
                        return $downloads;
                    }
                }
            }
        } catch (\Throwable $e) {
            if ($conn->debug_mode) {
                Log::warning('fetchProductDownloads: strategy 4 (bridge) failed', [
                    'product_id' => $productId,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        Log::warning('fetchProductDownloads: all strategies returned 0 records', [
            'product_id' => $productId,
        ]);
        return [];
    }

    /**
     * Normalize a list of raw download items into the standard download record format.
     *
     * @param  array<int, mixed>  $items
     * @return array<int, array{id: string, display_filename: string, filename: string, file_url: string, file_url_candidates: list<string>, nb_days: int, nb_downloadable: int, date_expiration: string}>
     */
    private function normalizeDownloadItems(PrestashopConnection $conn, array $items, string $productId): array
    {
        $downloads = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            // If the item only has an id (stub from associations), fetch the full record
            if (count($item) <= 2 && isset($item['id'])) {
                $full = $this->fetchProductDownloadById($conn, (string) $item['id']);
                if (is_array($full)) {
                    $item = array_merge($item, $full);
                }
            }
            $download = $this->normalizeProductDownloadRecord($conn, $item);
            if ($download !== null) {
                $downloads[] = $download;
            }
        }
        return $downloads;
    }

    public function isVirtualProduct(array $product): bool
    {
        $isVirtual = (string) data_get($product, 'is_virtual', '0');
        if ($isVirtual === '1' || strtolower($isVirtual) === 'true') {
            return true;
        }

        $productType = strtolower(trim((string) (
            data_get($product, 'product_type')
            ?: data_get($product, 'type')
            ?: data_get($product, 'productType')
            ?: ''
        )));

        return in_array($productType, ['virtual', 'downloadable', 'digital'], true);
    }

    /**
     * Fallback: extract virtual product download info from the product's own API associations
     * when the product_downloads resource is not exposed in the PrestaShop webservice.
     *
     * @return array<int, array{id: string, display_filename: string, filename: string, file_url: string}>
     */
    private function extractDownloadsFromProductAssociations(array $parent, PrestashopConnection $conn): array
    {
        $raw = data_get($parent, 'associations.product_downloads', []);
        if (!is_array($raw) || count($raw) === 0) {
            return [];
        }

        // PrestaShop sometimes wraps in a singular key like: {"product_download": [...]}
        if (!array_is_list($raw) && count($raw) === 1) {
            $inner = reset($raw);
            if (is_array($inner)) {
                $raw = $inner;
            }
        }

        // Ensure it's a list
        if (!array_is_list($raw)) {
            $raw = [$raw];
        }

        $downloads = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }

            $download = null;
            $id = trim((string) data_get($item, 'id', ''));
            if ($id !== '') {
                $full = $this->fetchProductDownloadById($conn, $id);
                if (is_array($full)) {
                    $download = $this->normalizeProductDownloadRecord($conn, array_merge($item, $full));
                }
            }

            if ($download === null) {
                $download = $this->normalizeProductDownloadRecord($conn, $item);
            }

            if ($download === null) {
                continue;
            }

            $downloads[] = $download;
        }

        return $downloads;
    }

    /**
     * Fallback: extract downloadable files from PrestaShop's "attachments" resource.
     * Some PrestaShop versions don't expose product_downloads but do expose attachments,
     * which are associated with products via associations.attachments.
     *
     * @return array<int, array{id: string, display_filename: string, filename: string, file_url: string, file_url_candidates: list<string>, nb_days: int, nb_downloadable: int, date_expiration: string}>
     */
    private function extractDownloadsFromProductAttachments(array $parent, PrestashopConnection $conn): array
    {
        $raw = data_get($parent, 'associations.attachments', []);
        if (!is_array($raw) || count($raw) === 0) {
            return [];
        }

        // Normalize to list
        if (!array_is_list($raw)) {
            $raw = [$raw];
        }

        $base = rtrim($conn->api_url, '/');
        if (str_ends_with($base, '/api')) {
            $base = substr($base, 0, -4);
        }
        $base = rtrim($base, '/');

        $downloads = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }

            $attachmentId = trim((string) ($item['id'] ?? ''));
            if ($attachmentId === '') {
                continue;
            }

            // Fetch full attachment record
            try {
                $attachment = $this->fetchResourceById($conn, 'attachments', $attachmentId);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($attachment)) {
                continue;
            }

            $fileName = trim((string) ($attachment['file_name'] ?? ''));
            $fileHash = trim((string) ($attachment['file'] ?? ''));
            $mime = trim((string) ($attachment['mime'] ?? 'application/octet-stream'));

            if ($fileName === '' && $fileHash === '') {
                continue;
            }

            $wsKey = urlencode($conn->api_key);
            $candidateUrls = array_values(array_unique(array_filter([
                $fileHash !== '' ? $base . '/ict-bridge.php?action=download&ws_key=' . $wsKey . '&hash=' . ltrim($fileHash, '/') : '',
                $fileHash !== '' ? $base . '/download/' . ltrim($fileHash, '/') : '',
                $fileHash !== '' ? $base . '/upload/' . ltrim($fileHash, '/') : '',
            ])));

            $downloads[] = [
                'id' => $attachmentId,
                'display_filename' => $fileName,
                'filename' => $fileHash,
                'file_url' => $candidateUrls[0] ?? '',
                'file_url_candidates' => $candidateUrls,
                'nb_days' => 0,
                'nb_downloadable' => 0,
                'date_expiration' => '',
            ];
        }

        return $downloads;
    }

    private function fetchProductDownloadById(PrestashopConnection $conn, string $id): ?array
    {
        try {
            $download = $this->fetchResourceById($conn, 'product_downloads', $id);
            if (is_array($download)) {
                return $download;
            }
        } catch (\Throwable $e) {
            // Try the singular resource name below; some installations expose
            // custom webservice resources differently.
        }

        try {
            return $this->fetchResourceById($conn, 'product_download', $id);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{id: string, display_filename: string, filename: string, file_url: string, file_url_candidates: list<string>, nb_days: int, nb_downloadable: int, date_expiration: string}|null
     */
    private function normalizeProductDownloadRecord(PrestashopConnection $conn, array $item): ?array
    {
        $id = trim((string) (
            data_get($item, 'id')
            ?: data_get($item, 'id_product_download')
            ?: ''
        ));

        $filename = trim((string) (
            data_get($item, 'filename')
            ?: data_get($item, 'physical_filename')
            ?: data_get($item, 'physically_filename')
            ?: ''
        ));

        $displayFilename = trim((string) (
            data_get($item, 'display_filename')
            ?: data_get($item, 'displayFilename')
            ?: data_get($item, 'name')
            ?: $filename
        ));

        if ($id === '' && $filename === '' && $displayFilename === '') {
            return null;
        }

        $base = rtrim($conn->api_url, '/');
        if (str_ends_with($base, '/api')) {
            $base = substr($base, 0, -4);
        }
        $base = rtrim($base, '/');

        $candidateUrls = [];
        if ($filename !== '') {
            $wsKey = urlencode($conn->api_key);
            $candidateUrls[] = $base . '/ict-bridge.php?action=download&ws_key=' . $wsKey . '&hash=' . ltrim($filename, '/');
            // PrestaShop stores virtual product binaries in /download with a
            // hashed filename. /upload is kept only as legacy fallback.
            $candidateUrls[] = $base . '/download/' . ltrim($filename, '/');
            $candidateUrls[] = $base . '/upload/' . ltrim($filename, '/');
        }

        if ($id !== '') {
            $apiBase = rtrim($conn->api_url, '/');
            $candidateUrls[] = $apiBase . '/product_downloads/' . $id;
            $candidateUrls[] = $apiBase . '/product_download/' . $id;
        }

        return [
            'id' => $id,
            'display_filename' => $displayFilename,
            'filename' => $filename,
            'file_url' => $candidateUrls[0] ?? '',
            'file_url_candidates' => array_values(array_unique($candidateUrls)),
            'nb_days' => (int) (data_get($item, 'nb_days_accessible') ?: data_get($item, 'nb_days') ?: 0),
            'nb_downloadable' => (int) (data_get($item, 'nb_downloadable') ?: 0),
            'date_expiration' => (string) data_get($item, 'date_expiration', ''),
        ];
    }

    /**
     * Filter items by date_add in PHP (fallback when PrestaShop API doesn't support date_add filter).
     *
     * @param array<int, array> $items
     * @param string $dateFilter  e.g. ">[2024-01-01 00:00:00]" or "[2024-01-01 00:00:00 2024-02-01 23:59:59]"
     * @return array<int, array>
     */
    public function filterByDateAdd(array $items, string $dateFilter): array
    {
        if ($dateFilter === '' || count($items) === 0) {
            return $items;
        }

        return array_values(array_filter($items, function ($item) use ($dateFilter) {
            $dateAdd = $item['date_add'] ?? null;
            if (!is_string($dateAdd) || $dateAdd === '') {
                return false;
            }

            try {
                $itemDate = new \Carbon\CarbonImmutable($dateAdd);
            } catch (\Throwable $e) {
                return false;
            }

            if (preg_match('/^>\[(.+)\]$/', $dateFilter, $m)) {
                $threshold = new \Carbon\CarbonImmutable(trim($m[1]));

                return $itemDate->greaterThan($threshold);
            }

            if (preg_match('/^<\[(.+)\]$/', $dateFilter, $m)) {
                $threshold = new \Carbon\CarbonImmutable(trim($m[1]));

                return $itemDate->lessThanOrEqualTo($threshold);
            }

            if (preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]$/', $dateFilter, $m)) {
                $from = new \Carbon\CarbonImmutable($m[1]);
                $to = new \Carbon\CarbonImmutable($m[2]);

                return $itemDate->between($from, $to);
            }

            return true;
        }));
    }

    /**
     * Fetch product features (characteristics) for a product.
     * Returns array of [{feature_name, feature_value}].
     *
     * @return array<int, array{feature_name: string, feature_value: string}>
     */
    public function fetchProductFeatures(PrestashopConnection $conn, array $product): array
    {
        $featureValues = data_get($product, 'associations.product_features', []);
        if (!is_array($featureValues) || count($featureValues) === 0) {
            return [];
        }

        // Unwrap wrapped format
        if (!array_is_list($featureValues) && !isset($featureValues['id'])) {
            $inner = array_values($featureValues)[0] ?? [];
            $featureValues = is_array($inner) ? $inner : [];
        }
        if (isset($featureValues['id'])) {
            $featureValues = [$featureValues];
        }

        $features = [];
        foreach ($featureValues as $fv) {
            $featureId      = trim((string) ($fv['id'] ?? ''));
            $featureValueId = trim((string) ($fv['id_feature_value'] ?? ''));
            if ($featureId === '' && $featureValueId === '') {
                continue;
            }

            $featureName  = '';
            $featureValue = '';

            if ($featureId !== '') {
                $featureData = $this->fetchResourceById($conn, 'product_features', $featureId);
                if (is_array($featureData)) {
                    $featureName = $this->extractLanguageValue($featureData['name'] ?? '');
                }
            }

            if ($featureValueId !== '') {
                $valueData = $this->fetchResourceById($conn, 'product_feature_values', $featureValueId);
                if (is_array($valueData)) {
                    $featureValue = $this->extractLanguageValue($valueData['value'] ?? '');
                    if ($featureName === '') {
                        $fid2 = trim((string) ($valueData['id_feature'] ?? ''));
                        if ($fid2 !== '') {
                            $fd2 = $this->fetchResourceById($conn, 'product_features', $fid2);
                            if (is_array($fd2)) {
                                $featureName = $this->extractLanguageValue($fd2['name'] ?? '');
                            }
                        }
                    }
                }
            }

            if ($featureName !== '' && $featureValue !== '') {
                $features[] = [
                    'feature_name'  => $featureName,
                    'feature_value' => $featureValue,
                ];
            }
        }

        return $features;
    }

    /**
     * Fetch specific prices (sale rules, customer group prices, tier prices) for a product.
     * Returns raw specific_price records enriched with group name where available.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchSpecificPrices(PrestashopConnection $conn, string $productId): array
    {
        try {
            $items = $this->searchResource($conn, 'specific_prices', 200, 1, [
                'id_product' => $productId,
            ]);

            if (count($items) === 0) {
                return [];
            }

            // Resolve group names once
            $groupCache = [];
            $resolveGroup = function (string $groupId) use ($conn, &$groupCache): string {
                if ($groupId === '0' || $groupId === '') {
                    return 'all';
                }
                if (isset($groupCache[$groupId])) {
                    return $groupCache[$groupId];
                }
                $g = $this->fetchResourceById($conn, 'groups', $groupId);
                $name = is_array($g) ? $this->extractLanguageValue($g['name'] ?? '') : '';
                $groupCache[$groupId] = $name !== '' ? $name : 'group_' . $groupId;
                return $groupCache[$groupId];
            };

            $result = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $groupId = trim((string) ($item['id_group'] ?? '0'));
                $item['_group_name'] = $resolveGroup($groupId);
                $result[] = $item;
            }

            return $result;
        } catch (\Throwable $e) {
            if ($conn->debug_mode) {
                Log::warning('Could not fetch specific prices', [
                    'product_id' => $productId,
                    'message'    => $e->getMessage(),
                ]);
            }
            return [];
        }
    }

    /**
     * @return array{parent: array<string, mixed>|null, children: array<int, mixed>}
     */
    public function fetchProductWithChildren(PrestashopConnection $conn, string $sourceId): array
    {
        $parent   = $this->fetchResourceById($conn, 'products', $sourceId);
        $children = $this->fetchVariantChildren($conn, $sourceId);

        if (is_array($parent)) {
            $associationChildren = $this->fetchVariantChildrenFromProductAssociations($conn, $parent);
            if (count($associationChildren) > 0) {
                $childrenById = [];
                foreach ($children as $child) {
                    $childId = (string) data_get($child, 'id', '');
                    if ($childId !== '') {
                        $childrenById[$childId] = $child;
                    }
                }
                foreach ($associationChildren as $child) {
                    $childId = (string) data_get($child, 'id', '');
                    if ($childId !== '') {
                        $childrenById[$childId] = array_merge($childrenById[$childId] ?? [], $child);
                    }
                }
                $children = array_values($childrenById);
            }
        }

        $stocks = $this->fetchStockAvailables($conn, $sourceId);
        $stockByAttribute = [];
        foreach ($stocks as $s) {
            $attrId = (string) ($s['id_product_attribute'] ?? '0');
            $stockByAttribute[$attrId] = (int) ($s['quantity'] ?? 0);
        }

        if (is_array($parent)) {
            $parent['_stock'] = $stockByAttribute['0'] ?? 0;

            // Fetch features (characteristics) → stored as metafields
            $features = $this->fetchProductFeatures($conn, $parent);
            if (count($features) > 0) {
                $parent['_features'] = $features;
            }

            // Fetch specific prices (sale rules, group prices, tier prices)
            $specificPrices = $this->fetchSpecificPrices($conn, $sourceId);
            if (count($specificPrices) > 0) {
                $parent['_specific_prices'] = $specificPrices;
            }

            // Detect and attach product type info
            if ($this->isPackProduct($parent)) {
                $parent['_product_type_ps'] = 'pack';
                $parent['_pack_stock_type'] = (int) ($parent['pack_stock_type'] ?? 0);
                $packComponents = $this->fetchPackComponents($conn, $sourceId);
                if (count($packComponents) === 0) {
                    $packComponents = $this->extractPackComponentsFromProductBundle($parent);
                }
                if (count($packComponents) > 0) {
                    $parent['_pack_components'] = $packComponents;
                }
            } elseif ($this->isVirtualProduct($parent)) {
                $parent['_product_type_ps'] = 'virtual';
                $downloads = $this->fetchProductDownloads($conn, $sourceId);

                // Fallback 1: try reading from product associations (product_downloads)
                if (count($downloads) === 0) {
                    $downloads = $this->extractDownloadsFromProductAssociations($parent, $conn);
                }

                // Fallback 2: try reading from product attachments (e.g. PDF manuals)
                if (count($downloads) === 0) {
                    $downloads = $this->extractDownloadsFromProductAttachments($parent, $conn);
                }

                Log::info('Virtual product download records', [
                    'product_id'     => $sourceId,
                    'download_count' => count($downloads),
                    'downloads'      => array_map(fn ($d) => [
                        'id'           => $d['id'] ?? '',
                        'filename'     => $d['filename'] ?? '',
                        'display_name' => $d['display_filename'] ?? '',
                        'file_url'     => $d['file_url'] ?? '',
                        'candidates'   => $d['file_url_candidates'] ?? [],
                    ], $downloads),
                ]);

                if (count($downloads) > 0) {
                    $parent['_product_downloads'] = $downloads;
                }
            } else {
                $parent['_product_type_ps'] = 'standard';
            }

            // Normalize categories from associations.categories → top-level categories.
            // PrestaShop API nests them under associations, but downstream code reads categories
            // at the top level. Handle all JSON shapes: list, single object, or {"category": [...]}.
            if (! isset($parent['categories'])) {
                $assocCategories = data_get($parent, 'associations.categories', []);
                $normalized = [];
                if (is_array($assocCategories)) {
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
                        if (is_array($cat) && isset($cat['id'])) {
                            $normalized[] = $cat;
                        }
                    }
                }
                // Also ensure id_category_default is present
                $defaultId = trim((string) ($parent['id_category_default'] ?? ''));
                if ($defaultId !== '' && $defaultId !== '0') {
                    $defaultIdPresent = false;
                    foreach ($normalized as $entry) {
                        if (($entry['id'] ?? '') === $defaultId) {
                            $defaultIdPresent = true;
                            break;
                        }
                    }
                    if (! $defaultIdPresent) {
                        $normalized[] = ['id' => $defaultId];
                    }
                }
                $parent['categories'] = $normalized;
            }

            // Fetch tax rules group info and attach as _tax_info for metafield export
            $taxGroupId = trim((string) ($parent['id_tax_rules_group'] ?? ''));
            if ($taxGroupId !== '' && $taxGroupId !== '0') {
                $taxInfo = $this->fetchTaxRulesGroup($conn, $taxGroupId);
                if ($taxInfo !== null) {
                    $parent['_tax_info'] = $taxInfo;
                }
            }
        }

        foreach ($children as &$child) {
            $childId = (string) ($child['id'] ?? '0');
            $child['_stock'] = $stockByAttribute[$childId] ?? 0;
        }
        unset($child);

        return [
            'parent'   => $parent,
            'children' => $children,
        ];
    }

    /**
     * Fetch the Tax Rules Group and its individual tax rules (with rates) from PrestaShop.
     * Returns a structured array suitable for JSON metafield storage, or null on failure.
     *
     * Shape:
     * {
     *   "id": "3",
     *   "name": "EU Tax Rate",
     *   "rules": [
     *     { "id_tax": "5", "name": "VAT 20%", "rate": "20.000", "country": "GB", "state": "0", "zip_code": "" }
     *   ]
     * }
     *
     * @return array<string, mixed>|null
     */
    public function fetchTaxRulesGroup(PrestashopConnection $conn, string $taxGroupId): ?array
    {
        $taxGroupId = trim($taxGroupId);
        if ($taxGroupId === '' || $taxGroupId === '0') {
            return null;
        }

        try {
            // 1. Fetch the tax_rules_group record (name, active)
            // PrestaShop API uses 'tax_rule_groups' (singular "rule") — not 'tax_rules_groups'
            $group = $this->fetchResourceById($conn, 'tax_rule_groups', $taxGroupId);
            if (! is_array($group)) {
                // Fallback: some PS versions use the plural form
                $group = $this->fetchResourceById($conn, 'tax_rules_groups', $taxGroupId);
                if (! is_array($group)) {
                    return null;
                }
            }

            $result = [
                'id'     => $taxGroupId,
                'name'   => (string) ($group['name'] ?? ''),
                'active' => (string) ($group['active'] ?? '1'),
                'rules'  => [],
            ];

            // 2. Fetch all tax_rules belonging to this group
            // The filter field on the tax_rules resource is 'id_tax_rules_group'
            $rules = $this->searchResource($conn, 'tax_rules', 200, 1, [
                'id_tax_rules_group' => ['value' => $taxGroupId, 'operator' => '='],
            ]);

            if (! is_array($rules) || count($rules) === 0) {
                Log::info('fetchTaxRulesGroup: no tax_rules found for group', [
                    'tax_group_id' => $taxGroupId,
                    'group_name'   => $result['name'],
                ]);
                return $result;
            }

            // 3. Enrich each rule with the actual tax rate from the taxes endpoint
            $taxRateCache = [];
            foreach ($rules as $rule) {
                if (! is_array($rule)) {
                    continue;
                }

                $idTax    = trim((string) ($rule['id_tax'] ?? ''));
                $taxName  = '';
                $taxRate  = '';

                if ($idTax !== '' && $idTax !== '0') {
                    if (! isset($taxRateCache[$idTax])) {
                        $taxRecord = $this->fetchResourceById($conn, 'taxes', $idTax);
                        $taxRateCache[$idTax] = is_array($taxRecord) ? $taxRecord : [];
                    }
                    $taxData = $taxRateCache[$idTax];
                    $taxName = self::extractLanguageValue($taxData['name'] ?? '') ?: (string) ($taxData['name'] ?? '');
                    $taxRate = (string) ($taxData['rate'] ?? '');
                }

                $result['rules'][] = [
                    'id_tax'        => $idTax,
                    'name'          => $taxName,
                    'rate'          => $taxRate,
                    'id_country'    => (string) ($rule['id_country'] ?? ''),
                    'id_state'      => (string) ($rule['id_state'] ?? ''),
                    'zipcode_from'  => (string) ($rule['zipcode_from'] ?? ''),
                    'zipcode_to'    => (string) ($rule['zipcode_to'] ?? ''),
                    'behavior'      => (string) ($rule['behavior'] ?? ''),
                    'description'   => (string) ($rule['description'] ?? ''),
                ];
            }

            return $result;

        } catch (\Throwable $e) {
            Log::warning('fetchTaxRulesGroup failed', [
                'tax_group_id' => $taxGroupId,
                'error'        => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Some PrestaShop installations return incomplete or empty filtered
     * combination lists, while the product itself still exposes combination IDs.
     *
     * @return array<int, mixed>
     */
    private function fetchVariantChildrenFromProductAssociations(PrestashopConnection $conn, array $parent): array
    {
        $ids = $this->extractCombinationIdsFromProduct($parent);
        if (count($ids) === 0) {
            return [];
        }

        $children = [];
        foreach ($ids as $id) {
            $combo = $this->fetchResourceById($conn, 'combinations', $id);
            if (is_array($combo)) {
                $children[] = $combo;
            }
        }

        return $this->enrichCombinationOptions($conn, $children);
    }

    /**
     * @param array<int, mixed> $combinations
     * @return array<int, mixed>
     */
    private function hydrateCombinationsById(PrestashopConnection $conn, array $combinations): array
    {
        $hydrated = [];
        foreach ($combinations as $combo) {
            if (! is_array($combo)) {
                continue;
            }

            $id = trim((string) ($combo['id'] ?? ''));
            if ($id === '') {
                $hydrated[] = $combo;
                continue;
            }

            $full = $this->fetchResourceById($conn, 'combinations', $id);
            $hydrated[] = is_array($full) ? array_merge($combo, $full) : $combo;
        }

        return $hydrated;
    }

    /**
     * @return list<string>
     */
    private function extractCombinationIdsFromProduct(array $product): array
    {
        $raw = data_get($product, 'associations.combinations', []);
        if (! is_array($raw) || count($raw) === 0) {
            return [];
        }

        if (! array_is_list($raw) && ! isset($raw['id'])) {
            $inner = array_values($raw)[0] ?? [];
            if (is_array($inner)) {
                $raw = $inner;
            }
        }

        if (isset($raw['id'])) {
            $raw = [$raw];
        }

        $ids = [];
        foreach ($raw as $row) {
            $id = trim((string) data_get($row, 'id', ''));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * @return array{cart_rules: array<int, mixed>, total: int}
     */
    public function searchCartRules(PrestashopConnection $conn, int $limit = 50, int $page = 1): array
    {
        $total = $this->countResource($conn, 'cart_rules');
        $cartRules = $this->searchResource($conn, 'cart_rules', $limit, $page);

        return ['cart_rules' => $cartRules, 'total' => $total];
    }

    /**
     * @return array{customers: array<int, mixed>, total: int}
     */
    public function searchCustomers(PrestashopConnection $conn, int $limit = 50, int $page = 1, array $filter = []): array
    {
        $customers = $this->searchResource($conn, 'customers', $limit, $page, $filter);

        return ['customers' => $customers, 'total' => count($customers)];
    }

    public function enrichCustomerForMigration(PrestashopConnection $conn, array $customer): array
    {
        $customerId = (string) ($customer['id'] ?? '');
        if ($customerId === '') {
            return $customer;
        }

        // Fetch addresses for this customer
        $addresses = $this->searchResource($conn, 'addresses', 50, 1, ['id_customer' => $customerId]);
        $mappedAddresses = [];
        foreach ($addresses as $addr) {
            $mappedAddresses[] = $this->mapPrestashopAddress($addr, $conn);
        }

        $customer['addresses'] = $mappedAddresses;

        // Set defaultBillingAddress and defaultShippingAddress if available
        if (count($mappedAddresses) > 0) {
            $customer['defaultBillingAddress'] = $mappedAddresses[0];
            $customer['defaultShippingAddress'] = $mappedAddresses[0];
        }

        // Resolve group
        $groupId = (string) ($customer['id_default_group'] ?? '');
        $groupName = '';
        if ($groupId !== '' && $groupId !== '0') {
            $group = $this->fetchResourceById($conn, 'groups', $groupId);
            if (is_array($group)) {
                $groupName = self::extractLanguageValue($group['name'] ?? '');
            }
        }
        $customer['group_name'] = $groupName;
        $customer['groupId'] = $groupId;

        return $customer;
    }

    /**
     * Fetch a single manufacturer by its Prestashop ID.
     */
    public function fetchManufacturerById(PrestashopConnection $conn, string $id): ?array
    {
        return $this->fetchResourceById($conn, 'manufacturers', $id);
    }

    /**
     * @return array{manufacturers: array<int, mixed>, total: int}
     */
    public function searchManufacturers(PrestashopConnection $conn, int $limit = 50, int $page = 1, array $filter = []): array
    {
        // Resolve real total by fetching just IDs first (cheap), then fetch the full page.
        $total = $this->countResource($conn, 'manufacturers', $filter);
        $manufacturers = $this->searchResource($conn, 'manufacturers', $limit, $page, $filter);

        return ['manufacturers' => $manufacturers, 'total' => $total];
    }

    /**
     * @return array{recipients: array<int, mixed>, total: int}
     */
    public function searchNewsletterRecipients(PrestashopConnection $conn, int $limit = 100, int $page = 1, array $filter = []): array
    {
        $customers = $this->searchResource($conn, 'customers', $limit, $page, $filter);
        $recipients = array_values(array_filter($customers, function ($customer) {
            return filter_var($customer['newsletter'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }));

        return ['recipients' => $recipients, 'total' => count($recipients)];
    }

    /**
     * @return array{orders: array<int, mixed>, total: int}
     */
    public function searchOrders(PrestashopConnection $conn, int $limit = 50, int $page = 1, array $filter = []): array
    {
        $total = $this->countResource($conn, 'orders', $filter);
        $orders = $this->searchResource($conn, 'orders', $limit, $page, $filter);

        return ['orders' => $orders, 'total' => $total];
    }

    public function enrichOrderForMigration(PrestashopConnection $conn, array $order): array
    {
        $sourceId = (string) ($order['id'] ?? '');
        if ($sourceId === '') {
            return $order;
        }

        $full = $this->fetchOrderForMigration($conn, $sourceId);
        $data = is_array($full) ? $full : $order;

        $data['orderNumber'] = (string) (data_get($data, 'reference') ?: $sourceId);

        $customerId = (string) (data_get($data, 'id_customer') ?: '');
        if ($customerId !== '') {
            $customer = $this->fetchResourceById($conn, 'customers', $customerId);
            if (is_array($customer)) {
                $email = (string) data_get($customer, 'email', '');
                $data['orderCustomer'] = [
                    'customerId' => $customerId,
                    'email' => $email,
                    'customer' => [
                        'id' => $customerId,
                        'email' => $email,
                    ],
                ];
            }
        }

        $data['amountTotal'] = (string) (data_get($data, 'total_paid_tax_incl') ?: data_get($data, 'total_paid') ?: '0');
        $data['currencyId'] = (string) data_get($data, 'id_currency', '');
        $rawDate = (string) data_get($data, 'date_add', '');
        if ($rawDate !== '') {
            try {
                $tz = $this->getTimezone($conn);
                $data['orderDateTime'] = \Carbon\CarbonImmutable::createFromFormat('Y-m-d H:i:s', $rawDate, $tz)
                    ->toIso8601String();
            } catch (\Throwable $e) {
                $data['orderDateTime'] = \Carbon\CarbonImmutable::parse($rawDate)->toIso8601String();
            }
        } else {
            $data['orderDateTime'] = '';
        }
        $data['shippingTotal'] = (string) (data_get($data, 'total_shipping_tax_incl') ?: data_get($data, 'total_shipping') ?: '0');

        $paymentMethod = (string) data_get($data, 'payment', '');
        if ($paymentMethod !== '') {
            $data['transactions'] = [[
                'paymentMethod' => [
                    'name' => $paymentMethod,
                    'translated' => ['name' => $paymentMethod],
                ],
            ]];
        }

        $carrierId = (string) data_get($data, 'id_carrier', '');
        if ($carrierId !== '' && $carrierId !== '0') {
            $carrierName = $this->resolveShippingMethodName($conn, $carrierId);
            if ($carrierName === null) {
                $carrierName = 'Standard';
            }
            $data['deliveries'] = [[
                'shippingMethod' => [
                    'name' => $carrierName,
                    'translated' => ['name' => $carrierName],
                ],
                'shippingCosts' => [
                    'totalPrice' => (string) (data_get($data, 'total_shipping_tax_incl') ?: data_get($data, 'total_shipping') ?: '0'),
                ],
            ]];
        }

        $rows = data_get($data, 'associations.order_rows', []);
        if (is_array($rows) && count($rows) > 0) {
            if (!array_is_list($rows) && isset($rows['order_row'])) {
                $rows = $rows['order_row'];
            }
            if (isset($rows['id'])) {
                $rows = [$rows];
            }
            $lineItems = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $qty = (int) (data_get($row, 'product_quantity') ?: 1);
                $unitPrice = (float) (data_get($row, 'unit_price_tax_incl') ?: data_get($row, 'unit_price') ?: 0);
                $totalPrice = (float) (data_get($row, 'total_price_tax_incl') ?: data_get($row, 'total_price') ?: 0);
                $productName = (string) (data_get($row, 'product_name') ?: 'Imported item');
                $productId = (string) (data_get($row, 'product_id') ?: '');
                $productRef = (string) (data_get($row, 'product_reference') ?: '');

                $lineItem = [
                    'quantity' => $qty,
                    'label' => $productName,
                    'unitPrice' => $unitPrice,
                    'price' => [
                        'totalPrice' => $totalPrice > 0 ? $totalPrice : ($unitPrice * $qty),
                    ],
                    'identifier' => $productRef ?: $productId,
                    'payload' => [
                        'productNumber' => $productRef ?: $productId,
                    ],
                ];
                $lineItems[] = $lineItem;
            }
            if (count($lineItems) > 0) {
                $data['lineItems'] = $lineItems;
            }
        }

        $invAddrId = (string) data_get($data, 'id_address_invoice', '');
        $delAddrId = (string) data_get($data, 'id_address_delivery', '');
        $addresses = data_get($data, 'associations.addresses', []);
        if (is_array($addresses) && !array_is_list($addresses) && isset($addresses['address'])) {
            $addresses = $addresses['address'];
        }
        if (isset($addresses['id'])) {
            $addresses = [$addresses];
        }
        $addresses = is_array($addresses) ? $addresses : [];

        $resolvedAddresses = [];
        $seenIds = [];
        foreach ([$invAddrId, $delAddrId] as $addrId) {
            if ($addrId === '' || isset($seenIds[$addrId])) {
                continue;
            }
            $seenIds[$addrId] = true;
            $addr = null;
            foreach ($addresses as $a) {
                if ((string) data_get($a, 'id', '') === $addrId) {
                    $addr = $a;
                    break;
                }
            }
            if ($addr === null) {
                $addr = $this->fetchResourceById($conn, 'addresses', $addrId);
            }
            if (is_array($addr)) {
                $mapped = $this->mapPrestashopAddress($addr, $conn);
                $resolvedAddresses[] = $mapped;
                if ($addrId === $invAddrId) {
                    $data['billingAddress'] = $mapped;
                    $data['billingAddressId'] = $addrId;
                }
                if ($addrId === $delAddrId) {
                    if (is_array(data_get($data, 'deliveries.0'))) {
                        $data['deliveries'][0]['shippingOrderAddress'] = $mapped;
                    }
                }
            }
        }
        if (count($resolvedAddresses) > 0) {
            $data['addresses'] = $resolvedAddresses;
        }

        $note = (string) data_get($data, 'note', '');
        if ($note !== '') {
            $data['customerComment'] = $note;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapPrestashopAddress(array $addr, PrestashopConnection $conn): array
    {
        $countryId = trim((string) data_get($addr, 'id_country', ''));
        $countryIso = '';
        $stateShortCode = '';
        if ($countryId !== '' && $countryId !== '0') {
            $country = $this->fetchResourceById($conn, 'countries', $countryId);
            if (is_array($country)) {
                $countryIso = strtoupper((string) (data_get($country, 'iso_code') ?: ''));
                if ($countryIso === '') {
                    $countryIso = strtoupper((string) data_get($country, 'iso_code', ''));
                }
            }
        }

        $stateId = trim((string) data_get($addr, 'id_state', ''));
        if ($stateId !== '' && $stateId !== '0') {
            $state = $this->fetchResourceById($conn, 'states', $stateId);
            if (is_array($state)) {
                $stateShortCode = strtoupper((string) data_get($state, 'iso_code', ''));
            }
        }

        return [
            'id' => (string) data_get($addr, 'id', ''),
            'firstName' => (string) data_get($addr, 'firstname', ''),
            'lastName' => (string) data_get($addr, 'lastname', ''),
            'company' => (string) data_get($addr, 'company', ''),
            'street' => (string) data_get($addr, 'address1', ''),
            'additionalAddressLine1' => (string) data_get($addr, 'address2', ''),
            'zipcode' => (string) data_get($addr, 'postcode', ''),
            'city' => (string) data_get($addr, 'city', ''),
            'country' => [
                'iso' => $countryIso,
            ],
            'countryState' => [
                'shortCode' => $stateShortCode,
            ],
            'phoneNumber' => (string) (data_get($addr, 'phone_mobile') ?: data_get($addr, 'phone') ?: ''),
        ];
    }

    public function fetchOrderForMigration(PrestashopConnection $conn, string $orderId): ?array
    {
        return $this->fetchResourceById($conn, 'orders', $orderId);
    }

    public function resolveCurrencyIsoCode(PrestashopConnection $conn, string $currencyId): ?string
    {
        $currency = $this->fetchResourceById($conn, 'currencies', $currencyId);

        return is_array($currency) ? strtoupper((string) ($currency['iso_code'] ?? '')) ?: null : null;
    }

    public function resolveStateTechnicalName(PrestashopConnection $conn, string $stateId): ?string
    {
        $state = $this->fetchResourceById($conn, 'order_states', $stateId);
        if (!is_array($state)) {
            return null;
        }

        $name = $this->extractLanguageValue($state['name'] ?? '');
        if ($name !== '') {
            return $name;
        }

        $name = $this->extractLanguageValue($state['template'] ?? '');
        if ($name !== '') {
            return $name;
        }

        return (string) ($state['id'] ?? '') ?: null;
    }

    public function resolvePaymentMethodName(PrestashopConnection $conn, string $paymentMethodId): ?string
    {
        return $paymentMethodId !== '' ? $paymentMethodId : null;
    }

    public function resolveShippingMethodName(PrestashopConnection $conn, string $shippingMethodId): ?string
    {
        $carrier = $this->fetchResourceById($conn, 'carriers', $shippingMethodId);

        return is_array($carrier) ? (string) ($carrier['name'] ?? $carrier['id'] ?? '') ?: null : null;
    }

    /**
     * @return array{categories: array<int, mixed>, total: int}
     */
    public function searchCategories(PrestashopConnection $conn, int $limit = 50, int $page = 1, array $filter = []): array
    {
        $total = $this->countResource($conn, 'categories', $filter);
        $categories = $this->searchResource($conn, 'categories', $limit, $page, $filter);

        return ['categories' => $categories, 'total' => $total];
    }

    public function fetchCategoryById(PrestashopConnection $conn, string $id): ?array
    {
        return $this->fetchResourceById($conn, 'categories', $id);
    }

    public function fetchSalutations(PrestashopConnection $conn): array
    {
        return [];
    }

    public function fetchPaymentMethods(PrestashopConnection $conn): array
    {
        try {
            $query = [
                'output_format' => 'JSON',
                'display' => 'full',
                'sort' => '[id_DESC]',
                'limit' => '0,200',
            ];

            $payload = $this->requestJson($conn, 'GET', 'orders', ['query' => $query]);
            $orders = $this->rowsFromPayload($payload, 'orders');

            $seen = [];
            $result = [];
            foreach ($orders as $order) {
                if (!is_array($order)) {
                    continue;
                }
                $name = trim((string) ($order['payment'] ?? ''));
                if ($name === '' || isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $result[] = [
                    'id' => $name,
                    'name' => $name,
                    'displayName' => $name,
                ];
            }

            return $result;
        } catch (\Throwable $e) {
            if ($conn->debug_mode) {
                Log::warning('Failed to fetch payment methods from orders', [
                    'message' => $e->getMessage(),
                ]);
            }
            return [];
        }
    }

    public function fetchShippingMethods(PrestashopConnection $conn): array
    {
        $carriers = $this->searchResource($conn, 'carriers', 100, 1);
        $result = [];
        foreach ($carriers as $carrier) {
            if (!is_array($carrier)) {
                continue;
            }
            $id = (string) ($carrier['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $name = $this->extractLanguageValue($carrier['name'] ?? '');
            if ($name === '') {
                $name = (string) ($carrier['id'] ?? '');
            }
            $result[] = [
                'id' => $id,
                'name' => $name,
                'delay' => $this->extractLanguageValue($carrier['delay'] ?? ''),
            ];
        }
        return $result;
    }

    public function fetchCustomerGroups(PrestashopConnection $conn): array
    {
        $groups = $this->searchResource($conn, 'groups', 100, 1);
        $result = [];
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            $id = (string) ($group['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $name = $this->extractLanguageValue($group['name'] ?? '');
            if ($name === '') {
                $name = 'Group '.$id;
            }
            $result[] = [
                'id' => $id,
                'name' => $name,
                'reduction' => (string) ($group['reduction'] ?? '0'),
                'priceDisplayMethod' => (int) ($group['price_display_method'] ?? 0),
            ];
        }
        return $result;
    }

    /**
     * Count total resources matching the given flat filter (field => value pairs).
     * Uses the PrestaShop count API (limit=0) to get the real total efficiently.
     */
    private function countResource(PrestashopConnection $conn, string $resource, array $filter = []): int
    {
        $query = [
            'output_format' => 'JSON',
            'display' => '[id]',
            'limit' => '0,9999',
        ];

        foreach ($filter as $field => $value) {
            if (is_scalar($value) && $value !== '') {
                $strVal = (string) $value;
                if (preg_match('/^[><!]|\[/', $strVal)) {
                    $query['filter['.$field.']'] = $strVal;
                } else {
                    $query['filter['.$field.']'] = '['.$strVal.']';
                }
            }
        }



        $payload = $this->requestJson($conn, 'GET', $resource, ['query' => $query]);
        $rows = $this->rowsFromPayload($payload, $resource);

        return count($rows);
    }

    /**
     * @return array<int, mixed>
     */
    private function searchResource(PrestashopConnection $conn, string $resource, int $limit, int $page, array $filter = []): array
    {
        $offset = max(0, ($page - 1) * $limit);
        $query = [
            'output_format' => 'JSON',
            'display' => 'full',
            'limit' => $offset.','.$limit,
        ];

        foreach ($filter as $field => $value) {
            if (is_scalar($value) && $value !== '') {
                $strVal = (string) $value;
                // PrestaShop syntax: if value already contains brackets or operator prefix (> < !),
                // use it as-is. Otherwise wrap in brackets for exact match.
                if (preg_match('/^[><!]|\[/', $strVal)) {
                    $query['filter['.$field.']'] = $strVal;
                } else {
                    $query['filter['.$field.']'] = '['.$strVal.']';
                }
            }
        }



        $payload = $this->requestJson($conn, 'GET', $resource, ['query' => $query]);

        return $this->rowsFromPayload($payload, $resource);
    }

    public function fetchResourceById(PrestashopConnection $conn, string $resource, string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }

        try {
            $payload = $this->requestJson($conn, 'GET', $resource.'/'.$id, [
                'query' => [
                    'output_format' => 'JSON',
                    'display' => 'full',
                ],
            ]);

            $rows = $this->rowsFromPayload($payload, $resource);

            return $rows[0] ?? null;
        } catch (\Throwable $e) {
            if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()) {
                $statusCode = $e->getResponse()->getStatusCode();
                if ($statusCode === 404) {
                    return null;
                }
            }
            if (method_exists($e, 'getResponse') && $e->getResponse()) {
                $statusCode = $e->getResponse()->getStatusCode();
                if ($statusCode === 404) {
                    return null;
                }
            }
            if (str_contains($e->getMessage(), '404 Not Found') || str_contains($e->getMessage(), '131')) {
                return null;
            }
            throw $e;
        }
    }

    private function requestJson(PrestashopConnection $conn, string $method, string $path, array $options = []): array
    {
        $base = rtrim($conn->api_url, '/');
        if (str_ends_with($base, '/api')) {
            $base = substr($base, 0, -4);
        }
        $url = $base.'/api/'.ltrim($path, '/');
        $options['auth'] = [(string) $conn->api_key, ''];
        $options['headers'] = array_merge([
            'Accept' => 'application/json',
        ], $options['headers'] ?? []);

        if ($this->shopContextId !== null && $this->shopContextId !== '') {
            if (!isset($options['query'])) {
                $options['query'] = [];
            }
            if (!isset($options['query']['id_shop'])) {
                $options['query']['id_shop'] = $this->shopContextId;
            }
        }

        try {
            $response = $this->requestWithRetry($method, $url, $options);
            $payload = json_decode((string) $response->getBody(), true);

            return is_array($payload) ? $payload : [];
        } catch (GuzzleException $e) {
            if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()) {
                $body = (string) $e->getResponse()->getBody();
                if (
                    str_contains($body, 'No permission for this key on this shop')
                    || str_contains($body, '"code":132')
                    || str_contains($body, '"code": 132')
                ) {
                    throw new \RuntimeException(
                        "PrestaShop Webservice API authentication/permissions error: The API key does not have permission for the selected store/shop. " .
                        "To fix this, please go to Advanced Parameters > Webservice in your PrestaShop Back Office, edit your API key, scroll to the 'Shop Association' section, and check the boxes to associate it with all of your shops."
                    );
                }
            }

            if ($conn->debug_mode) {
                Log::warning('Prestashop webservice request failed', [
                    'method' => $method,
                    'url' => $url,
                    'message' => $e->getMessage(),
                ]);
            }

            throw $e;
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function rowsFromPayload(array $payload, string $resource): array
    {
        $singular = $this->singularize($resource);
        $data = $payload[$resource] ?? $payload[$singular] ?? [];

        if (! is_array($data)) {
            return [];
        }

        // PrestaShop XML-to-JSON can nest array under a singular key:
        //   { "order_states": { "order_state": [...] } }
        if (!array_is_list($data) && isset($data[$singular]) && is_array($data[$singular])) {
            $data = $data[$singular];
        }

        if (array_is_list($data)) {
            return array_values(array_filter($data, 'is_array'));
        }

        return [$data];
    }

    private function singularize(string $resource): string
    {
        $irregular = [
            'categories' => 'category',
        ];
        return $irregular[$resource] ?? rtrim($resource, 's');
    }

    public function fetchOrderStates(PrestashopConnection $conn): array
    {
        $states = $this->searchResource($conn, 'order_states', 200, 1);
        $result = [];

        foreach ($states as $state) {
            if (!is_array($state)) {
                continue;
            }

            $id = (string) ($state['id'] ?? '');
            if ($id === '') {
                continue;
            }

            $name = $this->extractLanguageValue($state['name'] ?? '');
            if ($name === '') {
                $name = (string) ($state['template'] ?? '');
                if ($name === '') {
                    $name = $id;
                }
            }

            $result[] = [
                'id' => $id,
                'name' => $name,
                'color' => (string) ($state['color'] ?? ''),
                'logable' => (int) ($state['logable'] ?? 0),
                'shipped' => (int) ($state['shipped'] ?? 0),
                'paid' => (int) ($state['paid'] ?? 0),
                'deleted' => (int) ($state['deleted'] ?? 0),
                'send_email' => (int) ($state['send_email'] ?? 0),
            ];
        }

        return $result;
    }

    private function requestWithRetry(string $method, string $url, array $options)
    {
        $max = max(1, (int) config('shopify.http_max_retries', 3));
        $baseMs = max(100, (int) config('shopify.http_base_backoff_ms', 300));
        $attempt = 0;

        beginning:
        try {
            return $this->http->request($method, $url, $options);
        } catch (GuzzleException $e) {
            $attempt++;
            if ($attempt >= $max) {
                throw $e;
            }

            usleep(($baseMs * $attempt) * 1000);
            goto beginning;
        }
    }
}
