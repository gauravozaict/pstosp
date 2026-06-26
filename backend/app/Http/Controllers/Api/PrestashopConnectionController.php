<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePrestashopConnectionRequest;
use App\Models\Shop;
use App\Models\PrestashopConnection;
use App\Services\Prestashop\PrestashopClient;
use App\Services\Shopify\ShopifyLocationService;
use Illuminate\Http\Request;

class PrestashopConnectionController extends Controller
{
    private PrestashopClient $client;
    private ShopifyLocationService $locationService;

    public function __construct(PrestashopClient $client, ShopifyLocationService $locationService)
    {
        $this->client = $client;
        $this->locationService = $locationService;
    }

    public function show(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $conn = $shop->prestashopConnection;
        if (!$conn || !$conn->api_url || !$conn->api_key) {
            return response()->json(['connected' => false]);
        }

        try {
            $this->client->searchManufacturers($conn, 1, 1);
            $connected = true;
        } catch (\Throwable $e) {
            $connected = false;
        }

        return response()->json([
            'connected' => $connected,
            'api_url' => $conn->api_url,
            'api_key_saved' => $conn->api_key ? true : false,
            'debug_mode' => (bool) $conn->debug_mode,
            'language_config' => $conn->language_config ?: [],
            'prestashop_shop_id' => $conn->prestashop_shop_id,
            'prestashop_shop_name' => $conn->prestashop_shop_name,
        ]);
    }

    public function store(StorePrestashopConnectionRequest $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $data = $request->validated();
        $conn = PrestashopConnection::query()->firstOrNew(['shop_id' => $shop->id]);

        if (array_key_exists('api_url', $data)) {
            $conn->api_url = rtrim((string) $data['api_url'], '/');
        }

        if (array_key_exists('debug_mode', $data)) {
            $conn->debug_mode = (bool) $data['debug_mode'];
        }

        if (array_key_exists('language_config', $data)) {
            $conn->language_config = $data['language_config'];
        }

        if (array_key_exists('prestashop_shop_id', $data)) {
            $conn->prestashop_shop_id = $data['prestashop_shop_id'] ?: null;
        }

        if (array_key_exists('prestashop_shop_name', $data)) {
            $conn->prestashop_shop_name = $data['prestashop_shop_name'] ?: null;
        }

        $apiKey = $data['api_key'] ?? null;
        if (!$conn->exists && (!is_string($apiKey) || trim($apiKey) === '')) {
            return response()->json([
                'message' => 'api_key is required when creating a new Prestashop connection',
                'errors' => [
                    'api_key' => ['The api_key field is required.'],
                ],
            ], 422);
        }

        if (is_string($apiKey) && trim($apiKey) !== '') {
            $conn->api_key = trim($apiKey);
        }

        // Validate connection before saving
        try {
            $this->client->searchManufacturers($conn, 1, 1);
            $conn->save();

            // Auto-update selected Shopify location's country if location GID is already selected
            if ($shop->location_gid) {
                $this->locationService->syncLocationCountry($shop, $shop->location_gid);
            }

            return response()->json([
                'connected' => true,
                'api_url' => $conn->api_url,
                'api_key_saved' => $conn->api_key ? true : false,
                'debug_mode' => (bool) $conn->debug_mode,
                'language_config' => $conn->language_config ?: [],
                'prestashop_shop_id' => $conn->prestashop_shop_id,
                'prestashop_shop_name' => $conn->prestashop_shop_name,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Connection failed: '.$e->getMessage(),
                'errors' => [
                    'api_key' => ['Invalid API URL or Webservice key.'],
                ],
                'api_url' => $conn->api_url,
                'api_key_saved' => $conn->api_key ? true : false,
                'debug_mode' => (bool) $conn->debug_mode,
                'language_config' => $conn->language_config ?: [],
            ], 422);
        }
    }

    public function languages(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $conn = $shop->prestashopConnection;
        if (!$conn || !$conn->api_url || !$conn->api_key) {
            return response()->json(['languages' => []]);
        }

        try {
            $languages = $this->client->fetchLanguages($conn);
            return response()->json(['languages' => $languages]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to fetch languages: '.$e->getMessage(),
                'languages' => [],
            ], 500);
        }
    }

    public function shops(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $conn = $shop->prestashopConnection;
        if (!$conn || !$conn->api_url || !$conn->api_key) {
            return response()->json(['shops' => []]);
        }

        try {
            $shops = $this->client->fetchShops($conn);
            return response()->json(['shops' => $shops]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to fetch shops: '.$e->getMessage(),
                'shops' => [],
            ], 500);
        }
    }
}
