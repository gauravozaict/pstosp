<?php

namespace App\Services\Migration;

use App\Http\Controllers\Api\OrderStatusMappingController;
use App\Http\Controllers\Api\StateMappingController;
use App\Models\CustomerGroupMapping;
use App\Models\OrderStatusMapping;
use App\Models\Shop;
use App\Services\Prestashop\PrestashopClient;

class StateAssignmentMapper
{
    /**
     * @var array<int, array<string, array<string, string>>>
     */
    private array $cache = [];

    /**
     * @return array<string, array<string, string>>
     */
    public function mappingsForShop(Shop $shop): array
    {
        if (!isset($this->cache[$shop->id])) {
            $this->cache[$shop->id] = StateMappingController::loadForShop($shop);
        }

        return $this->cache[$shop->id];
    }

    public function mappedValue(Shop $shop, string $type, string $source): ?string
    {
        $source = trim($source);
        if ($source === '') {
            return null;
        }

        $mappings = $this->mappingsForShop($shop);
        $map = isset($mappings[$type]) && is_array($mappings[$type]) ? $mappings[$type] : [];

        if (array_key_exists($source, $map)) {
            $value = trim((string) $map[$source]);
            return $value !== '' ? $value : null;
        }

        $normalized = mb_strtolower($source);
        foreach ($map as $key => $value) {
            if (mb_strtolower(trim((string) $key)) !== $normalized) {
                continue;
            }

            $value = trim((string) $value);
            return $value !== '' ? $value : null;
        }

        return null;
    }

    public function optionLabel(string $type, string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $options = StateMappingController::shopifyOptions();
        $rows = isset($options[$type]) && is_array($options[$type]) ? $options[$type] : [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row['value'] ?? '') !== $value) {
                continue;
            }

            return trim((string) ($row['label'] ?? '')) ?: $this->humanize($value);
        }

        return $this->humanize($value);
    }

    public function financialStatusValue(string $value): ?string
    {
        $value = strtolower(trim($value));

        return match ($value) {
            'pending', 'open' => 'PENDING',
            'paid' => 'PAID',
            'partially_paid' => 'PARTIALLY_PAID',
            'refunded' => 'REFUNDED',
            'partially_refunded' => 'PARTIALLY_REFUNDED',
            'voided', 'cancelled' => 'VOIDED',
            default => null,
        };
    }

    /**
     * Resolve Shopify OrderCreate financialStatus from saved state assignments.
     *
     * Priority:
     * 1. Transaction state when it maps to a non-pending financial status (e.g. paid, refunded).
     * 2. Order state mapping (Assignments → Order States tab).
     * 3. Transaction state when it maps to pending.
     * 4. Legacy substring heuristics on raw Prestashop transaction states.
     */
    public function resolveFinancialStatus(Shop $shop, array $order): string
    {
        $fromTransaction = $this->financialStatusFromStateType(
            $shop,
            'transaction_state',
            $this->firstTransactionState($order)
        );
        $fromOrder = $this->financialStatusFromStateType(
            $shop,
            'order_state',
            $this->orderState($order)
        );

        if ($fromTransaction !== null && $fromTransaction !== '' && $fromTransaction !== 'PENDING') {
            return $fromTransaction;
        }

        if ($fromOrder !== null && $fromOrder !== '') {
            return $fromOrder;
        }

        if ($fromTransaction !== null && $fromTransaction !== '') {
            return $fromTransaction;
        }

        return $this->financialStatusFallbackFromRawStates($order);
    }

    private function financialStatusFromStateType(Shop $shop, string $type, string $state): ?string
    {
        $state = strtolower(trim($state));
        if ($state === '') {
            return null;
        }

        $mapped = $this->mappedValue($shop, $type, $state);
        if (!is_string($mapped) || $mapped === '') {
            return null;
        }

        return $this->financialStatusValue($mapped);
    }

    /**
     * Resolve Shopify OrderCreate fulfillmentStatus from saved delivery state assignments.
     */
    public function resolveFulfillmentStatus(Shop $shop, array $order): ?string
    {
        $fromDelivery = $this->fulfillmentFromStateType(
            $shop,
            'delivery_state',
            $this->firstDeliveryState($order)
        );
        if ($fromDelivery !== null && $fromDelivery !== '') {
            return $fromDelivery;
        }

        // Prestashop order search often returns no deliveries[] — use order state as delivery proxy (e.g. open → fulfilled).
        $fromOrderState = $this->fulfillmentFromStateType(
            $shop,
            'delivery_state',
            $this->orderState($order)
        );
        if ($fromOrderState !== null && $fromOrderState !== '') {
            return $fromOrderState;
        }

        return $this->fulfillmentFallbackFromRawStates($order);
    }

    private function fulfillmentFromStateType(Shop $shop, string $type, string $state): ?string
    {
        $state = strtolower(trim($state));
        if ($state === '') {
            return null;
        }

        $mapped = $this->mappedValue($shop, $type, $state);
        if (!is_string($mapped) || $mapped === '') {
            return null;
        }

        return $this->fulfillmentStatusValue($mapped);
    }

    private function firstTransactionState(array $order): string
    {
        $tx = data_get($order, 'transactions', []);
        if (!is_array($tx) || !isset($tx[0]) || !is_array($tx[0])) {
            return '';
        }

        return (string) data_get($tx[0], 'stateMachineState.technicalName', '');
    }

    private function firstDeliveryState(array $order): string
    {
        $deliveries = data_get($order, 'deliveries', []);
        if (!is_array($deliveries) || !isset($deliveries[0]) || !is_array($deliveries[0])) {
            return '';
        }

        return (string) data_get($deliveries[0], 'stateMachineState.technicalName', '');
    }

    private function orderState(array $order): string
    {
        return (string) data_get($order, 'stateMachineState.technicalName', '');
    }

    private function financialStatusFallbackFromRawStates(array $order): string
    {
        $tx = data_get($order, 'transactions', []);
        if (!is_array($tx)) {
            return 'PENDING';
        }

        $states = [];
        foreach ($tx as $t) {
            if (!is_array($t)) {
                continue;
            }
            $states[] = (string) data_get($t, 'stateMachineState.technicalName', '');
        }
        $joined = strtolower(implode('|', array_filter($states)));

        if (str_contains($joined, 'paid') || str_contains($joined, 'completed') || str_contains($joined, 'authorize')) {
            return 'PAID';
        }

        if (str_contains($joined, 'cancel') || str_contains($joined, 'fail')) {
            return 'VOIDED';
        }

        return 'PENDING';
    }

    private function fulfillmentFallbackFromRawStates(array $order): ?string
    {
        $deliveries = data_get($order, 'deliveries', []);
        if (!is_array($deliveries)) {
            return null;
        }

        $states = [];
        foreach ($deliveries as $delivery) {
            if (!is_array($delivery)) {
                continue;
            }
            $states[] = (string) data_get($delivery, 'stateMachineState.technicalName', '');
        }
        $joined = strtolower(implode('|', array_filter($states)));

        if (str_contains($joined, 'shipped') || str_contains($joined, 'delivered')) {
            return 'FULFILLED';
        }

        if (str_contains($joined, 'partial')) {
            return 'PARTIAL';
        }

        if (str_contains($joined, 'cancel') || str_contains($joined, 'returned')) {
            return 'RESTOCKED';
        }

        return null;
    }

    public function fulfillmentOptionLabel(string $value): string
    {
        return $this->optionLabel('fulfillment', $value);
    }

    public function transactionStatusForFinancialStatus(?string $financialStatus): string
    {
        return match ($financialStatus) {
            'PAID', 'PARTIALLY_PAID', 'REFUNDED', 'PARTIALLY_REFUNDED' => 'SUCCESS',
            'VOIDED' => 'FAILURE',
            default => 'PENDING',
        };
    }

    public function fulfillmentStatusValue(string $value): ?string
    {
        $value = strtolower(trim($value));
        if ($value === '' || $value === 'unfulfilled') {
            return null;
        }

        return match ($value) {
            'fulfilled' => 'FULFILLED',
            'partial' => 'PARTIAL',
            'restocked' => 'RESTOCKED',
            default => null,
        };
    }

    public function humanize(string $value): string
    {
        $value = trim(str_replace(['_', '-'], ' ', $value));
        if ($value === '') {
            return '';
        }

        return mb_convert_case($value, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Resolve order status mapping from PrestaShop order state name.
     * Returns financialStatus, fulfillmentStatus, and orderStatus.
     *
     * @return array{financialStatus: string, fulfillmentStatus: ?string, orderStatus: string}
     */
    public function resolveOrderStatusMapping(Shop $shop, string $orderStateName): array
    {
        $nameKey = strtolower(trim($orderStateName));
        if ($nameKey === '') {
            return ['financialStatus' => 'PENDING', 'fulfillmentStatus' => null, 'orderStatus' => 'open'];
        }

        $mapping = OrderStatusMapping::query()
            ->where('shop_id', $shop->id)
            ->whereRaw('LOWER(prestashop_state_name) = ?', [$nameKey])
            ->first();

        if (!$mapping) {
            return ['financialStatus' => 'PENDING', 'fulfillmentStatus' => null, 'orderStatus' => 'open'];
        }

        $financialStatus = $this->financialStatusValue($mapping->shopify_financial_status) ?? 'PENDING';
        $fulfillmentStatus = $this->fulfillmentStatusValue($mapping->shopify_fulfillment_status);
        $orderStatus = $mapping->shopify_order_status ?: 'open';

        return [
            'financialStatus' => $financialStatus,
            'fulfillmentStatus' => $fulfillmentStatus,
            'orderStatus' => $orderStatus,
        ];
    }

    /**
     * Map PrestaShop order ID -> order state name using the order's stateId.
     * Falls back to the existing state/technicalName resolution.
     */
    public function resolveOrderStateName(Shop $shop, array $order): string
    {
        $stateId = trim((string) (
            data_get($order, 'current_state')
            ?: data_get($order, 'stateId')
            ?: data_get($order, 'state_id')
            ?: ''
        ));
        if ($stateId === '') {
            return '';
        }

        $conn = $shop->prestashopConnection;
        if (!$conn) {
            return '';
        }

        try {
            $prestashop = app(PrestashopClient::class);
            $name = $prestashop->resolveStateTechnicalName($conn, $stateId);
            return is_string($name) ? $name : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function normalizeStateName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        $name = str_replace(['_', '-'], ' ', $name);
        return mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Resolve a PrestaShop customer group ID to its mapped Shopify tag.
     */
    public function resolveCustomerGroupTag(Shop $shop, string $groupId): ?string
    {
        $groupId = trim($groupId);
        if ($groupId === '') {
            return null;
        }

        $mapping = CustomerGroupMapping::query()
            ->where('shop_id', $shop->id)
            ->where('prestashop_group_id', $groupId)
            ->first();

        if (!$mapping) {
            return null;
        }

        $tag = trim($mapping->shopify_tag);
        return $tag !== '' ? $tag : null;
    }

    /**
     * Resolve all customer group IDs in an order to Shopify tags.
     * Returns flat array of unique tag strings.
     *
     * @param array<int, string> $groupIds
     * @return array<int, string>
     */
    public function resolveCustomerGroupTags(Shop $shop, array $groupIds): array
    {
        if (count($groupIds) === 0) {
            return [];
        }

        $mappings = CustomerGroupMapping::query()
            ->where('shop_id', $shop->id)
            ->whereIn('prestashop_group_id', $groupIds)
            ->get()
            ->keyBy('prestashop_group_id');

        $tags = [];
        foreach ($groupIds as $gid) {
            $m = $mappings->get($gid);
            if ($m && trim($m->shopify_tag) !== '') {
                $tags[] = trim($m->shopify_tag);
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * Check if an order status is mapped (has non-empty financial status).
     */
    public function isOrderStatusMapped(Shop $shop, string $orderStateName): bool
    {
        $nameKey = strtolower(trim($orderStateName));
        if ($nameKey === '') {
            return false;
        }

        $mapping = OrderStatusMapping::query()
            ->where('shop_id', $shop->id)
            ->whereRaw('LOWER(prestashop_state_name) = ?', [$nameKey])
            ->first();

        if (!$mapping) {
            return false;
        }

        return trim($mapping->shopify_financial_status) !== ''
            || trim($mapping->shopify_fulfillment_status) !== '';
    }
}
