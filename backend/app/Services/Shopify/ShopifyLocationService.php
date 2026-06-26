<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Support\Facades\Log;

class ShopifyLocationService
{
    public function __construct(
        private ShopifyAdminGraphqlClient $client,
        private PrestashopClient $prestashopClient
    ) {}

    public function syncLocationCountry(Shop $shop, string $locationGid): void
    {
        if (trim($locationGid) === '') {
            return;
        }

        // Fetch location details from Shopify to get its name and address
        $query = <<<'GQL'
query GetLocation($id: ID!) {
  location(id: $id) {
    id
    name
    address {
      address1
      address2
      city
      countryCode
      provinceCode
      zip
      phone
    }
  }
}
GQL;

        try {
            $res = $this->client->query($shop, $query, ['id' => $locationGid]);
            $locationNode = data_get($res, 'data.location');
            $locationName = data_get($locationNode, 'name', '');

            if (strtolower(trim($locationName)) === 'shop location') {
                Log::info('ShopifyLocationService: Selected location is "Shop location". Checking PrestaShop country mapping.');
                
                $conn = $shop->prestashopConnection;
                if ($conn && $conn->api_url && $conn->api_key) {
                    $psShops = $this->prestashopClient->fetchShops($conn);
                    $activeShopId = $conn->prestashop_shop_id;
                    $countryIso = null;

                    foreach ($psShops as $psShop) {
                        if (!$activeShopId || (string)$psShop['id'] === (string)$activeShopId) {
                            $countryIso = $psShop['default_country_iso'] ?? null;
                            break;
                        }
                    }

                    if ($countryIso) {
                        $countryIso = strtoupper(trim($countryIso));
                        $currentCountry = data_get($locationNode, 'address.countryCode');

                        if ($currentCountry !== $countryIso) {
                            Log::info("ShopifyLocationService: Updating location country from {$currentCountry} to match PrestaShop's {$countryIso}");

                            $existingAddress = data_get($locationNode, 'address') ?: [];
                            $addressInput = [
                                'countryCode' => $countryIso,
                            ];

                            foreach (['address1', 'address2', 'city', 'provinceCode', 'zip', 'phone'] as $field) {
                                if (isset($existingAddress[$field]) && trim((string)$existingAddress[$field]) !== '') {
                                    $addressInput[$field] = $existingAddress[$field];
                                }
                            }

                            if (empty($addressInput['address1'])) {
                                $addressInput['address1'] = 'Main Street';
                            }
                            if (empty($addressInput['city'])) {
                                $addressInput['city'] = 'City';
                            }
                            if (empty($addressInput['zip'])) {
                                $addressInput['zip'] = '12345';
                            }

                            $mutation = <<<'GQL'
mutation LocationEdit($id: ID!, $input: LocationEditInput!) {
  locationEdit(id: $id, input: $input) {
    location {
      id
      address {
        countryCode
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

                            $editRes = $this->client->query($shop, $mutation, [
                                'id' => $locationGid,
                                'input' => [
                                    'address' => $addressInput,
                                ]
                            ]);

                            if (isset($editRes['errors']) || !empty(data_get($editRes, 'data.locationEdit.userErrors'))) {
                                Log::warning('ShopifyLocationService: Failed to update Shopify location country', [
                                    'location_gid' => $locationGid,
                                    'country' => $countryIso,
                                    'response' => $editRes,
                                ]);
                            } else {
                                Log::info('ShopifyLocationService: Successfully updated Shopify location country to match PrestaShop default country.', [
                                    'location_gid' => $locationGid,
                                    'country' => $countryIso,
                                ]);
                            }
                        } else {
                            Log::info("ShopifyLocationService: Location country already matches PrestaShop's country ({$countryIso}). Skipping update.");
                        }
                    }
                }
            } else {
                Log::info("ShopifyLocationService: Selected location '{$locationName}' is a custom location. Skipping country auto-assign.");
            }
        } catch (\Throwable $e) {
            Log::warning('ShopifyLocationService: Error during shop location country synchronization', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}
