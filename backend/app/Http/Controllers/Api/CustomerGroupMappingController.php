<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerGroupMapping;
use App\Models\Shop;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Http\Request;

class CustomerGroupMappingController extends Controller
{
    public function index(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $prestashop = app(PrestashopClient::class);

        try {
            $psGroups = $prestashop->fetchCustomerGroups($conn);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Failed to fetch Prestashop customer groups: ' . $e->getMessage()], 502);
        }

        $savedMappings = CustomerGroupMapping::query()
            ->where('shop_id', $shop->id)
            ->get()
            ->keyBy('prestashop_group_id');

        $mappings = [];
        foreach ($psGroups as $group) {
            $gid = $group['id'];
            if (isset($savedMappings[$gid])) {
                $m = $savedMappings[$gid];
                $mappings[] = [
                    'prestashop_group_id' => $gid,
                    'prestashop_group_name' => $group['name'],
                    'shopify_tag' => $m->shopify_tag,
                ];
            } else {
                $tag = 'customer_group_' . strtolower(str_replace(' ', '_', $group['name']));
                $mappings[] = [
                    'prestashop_group_id' => $gid,
                    'prestashop_group_name' => $group['name'],
                    'shopify_tag' => $tag,
                ];
            }
        }

        return response()->json(['mappings' => $mappings]);
    }

    public function store(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $validated = $request->validate([
            'mappings' => ['required', 'array'],
            'mappings.*.prestashop_group_id' => ['required', 'string', 'max:64'],
            'mappings.*.prestashop_group_name' => ['required', 'string', 'max:255'],
            'mappings.*.shopify_tag' => ['nullable', 'string', 'max:255'],
        ]);

        foreach ($validated['mappings'] as $mapping) {
            CustomerGroupMapping::query()->updateOrCreate(
                [
                    'shop_id' => $shop->id,
                    'prestashop_group_id' => $mapping['prestashop_group_id'],
                ],
                [
                    'prestashop_group_name' => $mapping['prestashop_group_name'],
                    'shopify_tag' => $mapping['shopify_tag'] ?? '',
                ]
            );
        }

        return response()->json(['saved' => true]);
    }

    public static function loadForShop(Shop $shop): array
    {
        return CustomerGroupMapping::query()
            ->where('shop_id', $shop->id)
            ->get()
            ->keyBy('prestashop_group_id')
            ->toArray();
    }
}
