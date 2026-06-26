<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerGroupMapping;
use App\Models\OrderStatusMapping;
use App\Models\Shop;
use App\Models\StateMapping;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Http\Request;

class AssignmentController extends Controller
{
    public function entities(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $prestashop = app(PrestashopClient::class);

        $result = [];
        $errors = [];

        // 1. Order Statuses
        try {
            $psStates = $prestashop->fetchOrderStates($conn);
            $savedOrderStatuses = OrderStatusMapping::query()
                ->where('shop_id', $shop->id)
                ->get()
                ->keyBy('prestashop_state_id');

            $defaultOrderStatuses = OrderStatusMappingController::defaultMappings();
            $defaultOrderStatusesByName = [];
            foreach ($defaultOrderStatuses as $d) {
                $defaultOrderStatusesByName[strtolower(trim($d['name']))] = $d;
            }

            $orderStatuses = [];
            foreach ($psStates as $psState) {
                $stateId = $psState['id'];
                $stateName = $psState['name'];
                $nameKey = strtolower(trim($stateName));

                if (isset($savedOrderStatuses[$stateId])) {
                    $m = $savedOrderStatuses[$stateId];
                    $orderStatuses[] = [
                        'prestashop_state_id' => $stateId,
                        'prestashop_state_name' => $stateName,
                        'shopify_financial_status' => $m->shopify_financial_status,
                        'shopify_fulfillment_status' => $m->shopify_fulfillment_status,
                        'shopify_order_status' => $m->shopify_order_status,
                    ];
                } elseif (isset($defaultOrderStatusesByName[$nameKey])) {
                    $dflt = $defaultOrderStatusesByName[$nameKey];
                    $orderStatuses[] = [
                        'prestashop_state_id' => $stateId,
                        'prestashop_state_name' => $stateName,
                        'shopify_financial_status' => $dflt['financial'],
                        'shopify_fulfillment_status' => $dflt['fulfillment'],
                        'shopify_order_status' => $dflt['order_status'],
                    ];
                } else {
                    $orderStatuses[] = [
                        'prestashop_state_id' => $stateId,
                        'prestashop_state_name' => $stateName,
                        'shopify_financial_status' => '',
                        'shopify_fulfillment_status' => '',
                        'shopify_order_status' => 'open',
                    ];
                }
            }
            $result['order_statuses'] = $orderStatuses;
            $result['order_status_options'] = OrderStatusMappingController::shopifyOptions();
        } catch (\Throwable $e) {
            $errors['order_statuses'] = $e->getMessage();
            $result['order_statuses'] = [];
            $result['order_status_options'] = OrderStatusMappingController::shopifyOptions();
        }

        // 2. Payment Methods
        try {
            $psPaymentMethods = $prestashop->fetchPaymentMethods($conn);
            $savedPaymentMethods = StateMapping::query()
                ->where('shop_id', $shop->id)
                ->where('state_type', 'payment_methods')
                ->get()
                ->keyBy('prestashop_state');

            $paymentMethods = [];
            foreach ($psPaymentMethods as $pm) {
                $name = $pm['displayName'] ?: $pm['name'];
                $key = $pm['name'];
                $mapped = isset($savedPaymentMethods[$key]) ? $savedPaymentMethods[$key]->shopify_status : '';
                $paymentMethods[] = [
                    'id' => $pm['id'],
                    'name' => $name,
                    'technical_name' => $key,
                    'shopify_status' => $mapped,
                ];
            }
            $result['payment_methods'] = $paymentMethods;
            $result['payment_method_options'] = StateMappingController::shopifyOptions()['payment_methods'] ?? [];
        } catch (\Throwable $e) {
            $errors['payment_methods'] = $e->getMessage();
            $result['payment_methods'] = [];
            $result['payment_method_options'] = StateMappingController::shopifyOptions()['payment_methods'] ?? [];
        }

        // 3. Shipping Carriers
        try {
            $psCarriers = $prestashop->fetchShippingMethods($conn);
            $savedShippingMethods = StateMapping::query()
                ->where('shop_id', $shop->id)
                ->where('state_type', 'shipping_methods')
                ->get()
                ->keyBy('prestashop_state');

            $shippingMethods = [];
            foreach ($psCarriers as $carrier) {
                $name = $carrier['name'];
                $key = $carrier['id'];
                $mapped = isset($savedShippingMethods[$name]) ? $savedShippingMethods[$name]->shopify_status : '';
                $shippingMethods[] = [
                    'id' => $key,
                    'name' => $name,
                    'delay' => $carrier['delay'] ?? '',
                    'shopify_status' => $mapped,
                ];
            }
            $result['shipping_carriers'] = $shippingMethods;
            $result['shipping_carrier_options'] = StateMappingController::shopifyOptions()['shipping_methods'] ?? [];
        } catch (\Throwable $e) {
            $errors['shipping_carriers'] = $e->getMessage();
            $result['shipping_carriers'] = [];
            $result['shipping_carrier_options'] = StateMappingController::shopifyOptions()['shipping_methods'] ?? [];
        }

        // 4. Customer Groups
        try {
            $psGroups = $prestashop->fetchCustomerGroups($conn);
            $savedGroups = CustomerGroupMapping::query()
                ->where('shop_id', $shop->id)
                ->get()
                ->keyBy('prestashop_group_id');

            $customerGroups = [];
            foreach ($psGroups as $group) {
                $gid = $group['id'];
                if (isset($savedGroups[$gid])) {
                    $m = $savedGroups[$gid];
                    $customerGroups[] = [
                        'prestashop_group_id' => $gid,
                        'prestashop_group_name' => $group['name'],
                        'shopify_tag' => $m->shopify_tag,
                    ];
                } else {
                    $tag = 'customer_group_' . strtolower(str_replace(' ', '_', $group['name']));
                    $customerGroups[] = [
                        'prestashop_group_id' => $gid,
                        'prestashop_group_name' => $group['name'],
                        'shopify_tag' => $tag,
                    ];
                }
            }
            $result['customer_groups'] = $customerGroups;
        } catch (\Throwable $e) {
            $errors['customer_groups'] = $e->getMessage();
            $result['customer_groups'] = [];
        }

        // 5. Shopify options for state mappings
        $result['state_mapping_options'] = StateMappingController::shopifyOptions();

        return response()->json([
            'entities' => $result,
            'errors' => $errors,
        ]);
    }

    public function saveMappings(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:order_statuses,payment_methods,shipping_carriers,customer_groups'],
            'mappings' => ['required', 'array'],
        ]);

        $type = $validated['type'];
        $mappings = $validated['mappings'];

        if ($type === 'order_statuses') {
            $request->validate([
                'mappings.*.prestashop_state_id' => ['required', 'string', 'max:64'],
                'mappings.*.prestashop_state_name' => ['required', 'string', 'max:255'],
                'mappings.*.shopify_financial_status' => ['nullable', 'string', 'max:64'],
                'mappings.*.shopify_fulfillment_status' => ['nullable', 'string', 'max:64'],
                'mappings.*.shopify_order_status' => ['nullable', 'string', 'max:64'],
            ]);
            foreach ($mappings as $mapping) {
                OrderStatusMapping::query()->updateOrCreate(
                    ['shop_id' => $shop->id, 'prestashop_state_id' => $mapping['prestashop_state_id']],
                    [
                        'prestashop_state_name' => $mapping['prestashop_state_name'],
                        'shopify_financial_status' => $mapping['shopify_financial_status'] ?? '',
                        'shopify_fulfillment_status' => $mapping['shopify_fulfillment_status'] ?? '',
                        'shopify_order_status' => $mapping['shopify_order_status'] ?? 'open',
                    ]
                );
            }
        } elseif ($type === 'payment_methods') {
            foreach ($mappings as $mapping) {
                $key = $mapping['technical_name'] ?? $mapping['name'];
                StateMapping::query()->updateOrCreate(
                    ['shop_id' => $shop->id, 'state_type' => 'payment_methods', 'prestashop_state' => $key],
                    ['shopify_status' => $mapping['shopify_status'] ?? '']
                );
            }
        } elseif ($type === 'shipping_carriers') {
            foreach ($mappings as $mapping) {
                StateMapping::query()->updateOrCreate(
                    ['shop_id' => $shop->id, 'state_type' => 'shipping_methods', 'prestashop_state' => $mapping['name']],
                    ['shopify_status' => $mapping['shopify_status'] ?? '']
                );
            }
        } elseif ($type === 'customer_groups') {
            foreach ($mappings as $mapping) {
                CustomerGroupMapping::query()->updateOrCreate(
                    ['shop_id' => $shop->id, 'prestashop_group_id' => $mapping['prestashop_group_id']],
                    [
                        'prestashop_group_name' => $mapping['prestashop_group_name'],
                        'shopify_tag' => $mapping['shopify_tag'] ?? '',
                    ]
                );
            }
        }

        return response()->json(['saved' => true]);
    }
}
