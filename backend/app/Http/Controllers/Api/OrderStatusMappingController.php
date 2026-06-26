<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderStatusMapping;
use App\Models\Shop;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Http\Request;

class OrderStatusMappingController extends Controller
{
    public static function defaultMappings(): array
    {
        return [
            ['name' => 'Awaiting Check Payment',          'financial' => 'pending',  'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
            ['name' => 'Awaiting Bank Wire Payment',       'financial' => 'pending',  'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
            ['name' => 'Awaiting PayPal Payment',          'financial' => 'pending',  'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
            ['name' => 'Payment Accepted',                 'financial' => 'paid',     'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
            ['name' => 'Processing in Progress',           'financial' => 'paid',     'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
            ['name' => 'Shipped',                          'financial' => 'paid',     'fulfillment' => 'fulfilled',   'order_status' => 'open'],
            ['name' => 'Delivered',                        'financial' => 'paid',     'fulfillment' => 'fulfilled',   'order_status' => 'archived'],
            ['name' => 'Canceled',                         'financial' => 'voided',   'fulfillment' => 'unfulfilled', 'order_status' => 'canceled'],
            ['name' => 'Refunded',                         'financial' => 'refunded', 'fulfillment' => 'unfulfilled', 'order_status' => 'archived'],
            ['name' => 'Payment Error',                    'financial' => 'voided',   'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
            ['name' => 'On Backorder (paid)',              'financial' => 'paid',     'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
            ['name' => 'On Backorder (unpaid)',            'financial' => 'pending',  'fulfillment' => 'unfulfilled', 'order_status' => 'open'],
        ];
    }

    public static function shopifyOptions(): array
    {
        return [
            'financial_status' => [
                ['value' => 'pending',           'label' => 'Pending'],
                ['value' => 'paid',              'label' => 'Paid'],
                ['value' => 'partially_paid',    'label' => 'Partially Paid'],
                ['value' => 'refunded',          'label' => 'Refunded'],
                ['value' => 'partially_refunded','label' => 'Partially Refunded'],
                ['value' => 'voided',            'label' => 'Voided'],
                ['value' => 'cancelled',         'label' => 'Cancelled'],
                ['value' => 'open',              'label' => 'Open'],
            ],
            'fulfillment_status' => [
                ['value' => 'unfulfilled', 'label' => 'Unfulfilled'],
                ['value' => 'fulfilled',   'label' => 'Fulfilled'],
                ['value' => 'partial',     'label' => 'Partial'],
                ['value' => 'restocked',   'label' => 'Restocked'],
            ],
            'order_status' => [
                ['value' => 'open',     'label' => 'Open'],
                ['value' => 'archived', 'label' => 'Archived'],
                ['value' => 'canceled', 'label' => 'Canceled'],
            ],
        ];
    }

    public function index(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $prestashop = app(PrestashopClient::class);

        $psStates = [];
        $fetchError = null;
        try {
            $psStates = $prestashop->fetchOrderStates($conn);
        } catch (\Throwable $e) {
            $fetchError = $e->getMessage();
        }

        $savedMappings = OrderStatusMapping::query()
            ->where('shop_id', $shop->id)
            ->get()
            ->keyBy('prestashop_state_id');

        $defaults = self::defaultMappings();
        $defaultsByName = [];
        foreach ($defaults as $d) {
            $defaultsByName[strtolower(trim($d['name']))] = $d;
        }

        $mappings = [];
        foreach ($psStates as $psState) {
            $stateId = $psState['id'];
            $stateName = $psState['name'];
            $nameKey = strtolower(trim($stateName));

            if (isset($savedMappings[$stateId])) {
                $mapped = $savedMappings[$stateId];
                $mappings[] = [
                    'prestashop_state_id' => $stateId,
                    'prestashop_state_name' => $stateName,
                    'shopify_financial_status' => $mapped->shopify_financial_status,
                    'shopify_fulfillment_status' => $mapped->shopify_fulfillment_status,
                    'shopify_order_status' => $mapped->shopify_order_status,
                ];
            } elseif (isset($defaultsByName[$nameKey])) {
                $dflt = $defaultsByName[$nameKey];
                $mappings[] = [
                    'prestashop_state_id' => $stateId,
                    'prestashop_state_name' => $stateName,
                    'shopify_financial_status' => $dflt['financial'],
                    'shopify_fulfillment_status' => $dflt['fulfillment'],
                    'shopify_order_status' => $dflt['order_status'],
                ];
            } else {
                $mappings[] = [
                    'prestashop_state_id' => $stateId,
                    'prestashop_state_name' => $stateName,
                    'shopify_financial_status' => '',
                    'shopify_fulfillment_status' => '',
                    'shopify_order_status' => 'open',
                ];
            }
        }

        $response = [
            'mappings' => $mappings,
            'options' => self::shopifyOptions(),
        ];
        if ($fetchError) {
            $response['fetch_error'] = $fetchError;
        }

        return response()->json($response);
    }

    public function store(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $validated = $request->validate([
            'mappings' => ['required', 'array'],
            'mappings.*.prestashop_state_id' => ['required', 'string', 'max:64'],
            'mappings.*.prestashop_state_name' => ['required', 'string', 'max:255'],
            'mappings.*.shopify_financial_status' => ['nullable', 'string', 'max:64'],
            'mappings.*.shopify_fulfillment_status' => ['nullable', 'string', 'max:64'],
            'mappings.*.shopify_order_status' => ['nullable', 'string', 'max:64'],
        ]);

        foreach ($validated['mappings'] as $mapping) {
            OrderStatusMapping::query()->updateOrCreate(
                [
                    'shop_id' => $shop->id,
                    'prestashop_state_id' => $mapping['prestashop_state_id'],
                ],
                [
                    'prestashop_state_name' => $mapping['prestashop_state_name'],
                    'shopify_financial_status' => $mapping['shopify_financial_status'] ?? '',
                    'shopify_fulfillment_status' => $mapping['shopify_fulfillment_status'] ?? '',
                    'shopify_order_status' => $mapping['shopify_order_status'] ?? 'open',
                ]
            );
        }

        return response()->json(['saved' => true]);
    }

    public static function loadForShop(Shop $shop): array
    {
        return OrderStatusMapping::query()
            ->where('shop_id', $shop->id)
            ->get()
            ->keyBy('prestashop_state_name')
            ->toArray();
    }
}
