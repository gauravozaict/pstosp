<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Support\ShopifyReauthResponse;
use App\Models\Shop;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use App\Services\Shopify\ShopifyScopeChecker;
use App\Services\Shopify\ShopifyLocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ShopifyController extends Controller
{
    public function __construct(
        private ShopifyAdminGraphqlClient $client,
        private ShopifyScopeChecker $scopeChecker,
        private ShopifyLocationService $locationService,
    ) {}

    public function me(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $missingScopes = $this->scopeChecker->missingScopes($shop);
        $needsReauth   = count($missingScopes) > 0;

        return response()->json([
            'shop_domain' => $shop->shop_domain,
            'installed_at' => $shop->installed_at?->toIso8601String(),
            'location_gid' => $shop->location_gid,
            'granted_scopes' => $this->scopeChecker->grantedScopes($shop),
            'required_scopes' => $this->scopeChecker->requiredScopes(),
            'missing_scopes' => $missingScopes,
            'needs_reauth' => $needsReauth,
            'reauth_url' => $needsReauth ? ShopifyReauthResponse::reauthUrl($request, $shop) : null,
        ]);
    }

    public function saveLocation(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $data = $request->validate([
            'location_gid' => ['required', 'string', 'max:255'],
        ]);

        $locationGid = $data['location_gid'];

        $this->locationService->syncLocationCountry($shop, $locationGid);

        $shop->location_gid = $locationGid;
        $shop->save();

        return response()->json(['location_gid' => $shop->location_gid]);
    }

    public function locations(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $query = <<<'GQL'
query Locations($first: Int!) {
  locations(first: $first) {
    nodes {
      id
      name
      isActive
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['first' => 50]);

        $reauth = ShopifyReauthResponse::fromGraphqlResponse($request, $shop, $res);
        if ($reauth !== null) {
            return $reauth;
        }

        $nodes = data_get($res, 'data.locations.nodes', []);
        if (! is_array($nodes)) {
            $nodes = [];
        }

        return response()->json([
            'locations' => array_values(array_map(function ($n) {
                return [
                    'id' => $n['id'] ?? null,
                    'name' => $n['name'] ?? null,
                    'is_active' => $n['isActive'] ?? null,
                ];
            }, $nodes)),
        ]);
    }
}
