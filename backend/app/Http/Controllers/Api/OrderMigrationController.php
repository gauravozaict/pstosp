<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StartOrderMigrationRequest;
use App\Models\Shop;
use App\Services\Migration\OrderFingerprint;
use App\Services\Migration\OrderMigrationService;
use App\Services\Migration\OrderPayloadMapper;
use App\Services\DateFilterService;
use App\Services\QueueHealthService;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Http\Request;

class OrderMigrationController extends Controller
{
    use RespondsAndContinues;
    private OrderMigrationService $service;

    public function __construct(OrderMigrationService $service)
    {
        $this->service = $service;
    }

    public function previewFiltered(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:after,between'],
            'after' => ['nullable', 'date_format:Y-m-d'],
            'before' => ['nullable', 'date_format:Y-m-d'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'include_payload' => ['nullable', 'boolean'],
        ]);

        $mode = (string) $validated['mode'];
        $after = isset($validated['after']) ? (string) $validated['after'] : null;
        $before = isset($validated['before']) ? (string) $validated['before'] : null;
        $filter = app(DateFilterService::class)->buildCreatedAtFilter($mode, $after, $before);
        if (isset($filter['error'])) {
            return response()->json(['error' => $filter['error']], 422);
        }

        $limit = (int) ($validated['limit'] ?? 5);
        $page = (int) ($validated['page'] ?? 1);
        $includePayload = (bool) ($validated['include_payload'] ?? false);

        $prestashop = app(PrestashopClient::class);
        $mapper = app(OrderPayloadMapper::class);
        $fingerprints = app(OrderFingerprint::class);

        $apiFilter = $filter;
        $dateFilterValue = '';
        if (isset($apiFilter['date_add'])) {
            $dateFilterValue = $apiFilter['date_add'];
            unset($apiFilter['date_add']);
        }

        $res = $prestashop->searchOrders($conn, 50, $page, $apiFilter);
        $orders = $res['orders'] ?? [];
        $allTotal = (int) ($res['total'] ?? 0);

        if ($dateFilterValue !== '') {
            $filtered = $prestashop->filterByDateAdd($orders, $dateFilterValue);
            $total = count($filtered);
        } else {
            $filtered = $orders;
            $total = $allTotal;
        }

        if (!is_array($filtered) || count($filtered) === 0) {
            return response()->json([
                'page' => $page,
                'total' => $total,
                'all_total' => $allTotal,
                'items' => [],
            ]);
        }

        $items = [];
        foreach (array_slice($filtered, 0, $limit) as $o) {
            $sourceId = (string) ($o['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }

            if ($shop->prestashopConnection) {
                $o = $prestashop->enrichOrderForMigration($shop->prestashopConnection, $o);
            }

            $mapped = $mapper->mapOrder($shop, $o);
            $payload = $mapped['order'];
            $fp = $fingerprints->make($payload);

            $out = [
                'source_id' => $sourceId,
                'order_number' => (string) data_get($o, 'orderNumber', ''),
                'email' => (string) data_get($payload, 'email', ''),
                'amount_total' => data_get($o, 'amountTotal'),
                'currency' => (string) data_get($payload, 'currency', ''),
                'line_items_count' => is_array(data_get($payload, 'lineItems')) ? count((array) data_get($payload, 'lineItems')) : 0,
                'fingerprint' => $fp,
            ];

            if ($includePayload) {
                $out['payload'] = $payload;
                $out['prestashop_metafields'] = $mapped['metafields'];
                $out['prestashop_raw'] = $mapped['prestashop_raw'];
            }

            $items[] = $out;
        }

        return response()->json([
            'page' => $page,
            'total' => $total,
            'all_total' => $allTotal,
            'items' => $items,
        ]);
    }

    public function preview(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'include_payload' => ['nullable', 'boolean'],
        ]);

        $limit = (int) ($validated['limit'] ?? 5);
        $page = (int) ($validated['page'] ?? 1);
        $includePayload = (bool) ($validated['include_payload'] ?? false);

        $prestashop = app(PrestashopClient::class);
        $mapper = app(OrderPayloadMapper::class);
        $fingerprints = app(OrderFingerprint::class);

        $res = $prestashop->searchOrders($conn, 50, $page);
        $orders = $res['orders'] ?? [];
        if (!is_array($orders) || count($orders) === 0) {
            return response()->json([
                'page' => $page,
                'total' => (int) ($res['total'] ?? 0),
                'items' => [],
            ]);
        }

        $items = [];
        foreach (array_slice($orders, 0, $limit) as $o) {
            $sourceId = (string) ($o['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }

            if ($shop->prestashopConnection) {
                $o = $prestashop->enrichOrderForMigration($shop->prestashopConnection, $o);
            }

            $mapped = $mapper->mapOrder($shop, $o);
            $payload = $mapped['order'];
            $fp = $fingerprints->make($payload);

            $out = [
                'source_id' => $sourceId,
                'order_number' => (string) data_get($o, 'orderNumber', ''),
                'email' => (string) data_get($payload, 'email', ''),
                'amount_total' => data_get($o, 'amountTotal'),
                'currency' => (string) data_get($payload, 'currency', ''),
                'line_items_count' => is_array(data_get($payload, 'lineItems')) ? count((array) data_get($payload, 'lineItems')) : 0,
                'fingerprint' => $fp,
            ];

            if ($includePayload) {
                $out['payload'] = $payload;
                $out['prestashop_metafields'] = $mapped['metafields'];
                $out['prestashop_raw'] = $mapped['prestashop_raw'];
            }

            $items[] = $out;
        }

        return response()->json([
            'page' => $page,
            'total' => (int) ($res['total'] ?? 0),
            'items' => $items,
        ]);
    }

    public function status(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $run = $this->service->status($shop);

        if (!$run) {
            return response()->json([
                'run' => null,
                'prerequisites' => $this->service->prerequisites($shop),
            ]);
        }

        $recentFailed = $run->items()
            ->where('status', 'failed')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'source_id', 'error_message', 'error_context', 'finished_at']);

        $recentFailedOut = [];
        foreach ($recentFailed as $it) {
            $recentFailedOut[] = [
                'id' => $it->id,
                'source_id' => $it->source_id,
                'error_message' => $it->error_message,
                'error_context' => $it->error_context,
                'finished_at' => $it->finished_at,
            ];
        }

        $durationSeconds = null;
        if ($run->started_at) {
            $end = $run->finished_at ?: now();
            $durationSeconds = max(0, $run->started_at->diffInSeconds($end));
        }

        return response()->json([
            'run' => [
                'id' => $run->id,
                'type' => $run->type,
                'status' => $run->status,
                'processed' => $run->processed,
                'succeeded' => $run->succeeded,
                'failed' => $run->failed,
                'started_at' => $run->started_at,
                'finished_at' => $run->finished_at,
                'duration_seconds' => $durationSeconds,
                'report_available' => is_string($run->report_path) && trim((string) $run->report_path) !== '' && is_file((string) $run->report_path),
                'report_download_url' => '/api/migration/runs/' . $run->id . '/report',
                'pdf_available' => in_array((string) $run->status, ['finished', 'cancelled'], true) && is_string($run->report_path) && trim((string) $run->report_path) !== '' && is_file((string) $run->report_path),
                'pdf_download_url' => '/api/migration/runs/' . $run->id . '/report-pdf',
            ],
            'recent_failed_items' => $recentFailedOut,
            'prerequisites' => $this->service->prerequisites($shop),
        ]);
    }

    public function start(StartOrderMigrationRequest $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $queueHealth = app(QueueHealthService::class);
        $workerOnline = $queueHealth->probe();
        if (!$workerOnline) {
            return response()->json([
                'error' => 'Queue worker is not running. Migration cannot start until the worker process is online.',
            ], 409);
        }

        $prerequisites = $this->service->prerequisites($shop);
        if ($prerequisites['ready'] !== true) {
            return response()->json([
                'error' => 'Order migration prerequisites are not ready.',
                'prerequisites' => $prerequisites,
            ], 409);
        }

        $locationGid = (string) $request->validated('location_gid');
        $run = $this->service->start($shop, $locationGid);

        return $this->respondAndContinue(
            response()->json([
                'run_id' => $run->id,
                'status' => $run->status,
                'shopify_location_gid' => $run->shopify_location_gid,
            ], 202),
            fn () => $this->service->dispatchRun($run),
        );
    }

    public function startFiltered(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        $queueHealth = app(QueueHealthService::class);
        $workerOnline = $queueHealth->probe();
        if (!$workerOnline) {
            return response()->json([
                'error' => 'Queue worker is not running. Migration cannot start until the worker process is online.',
            ], 409);
        }

        $prerequisites = $this->service->prerequisites($shop);
        if ($prerequisites['ready'] !== true) {
            return response()->json([
                'error' => 'Order migration prerequisites are not ready.',
                'prerequisites' => $prerequisites,
            ], 409);
        }

        $validated = $request->validate([
            'location_gid' => ['required', 'string', 'max:255', 'regex:/^gid:\/\/shopify\/Location\/[0-9]+$/'],
            'mode' => ['required', 'string', 'in:after,between'],
            'after' => ['nullable', 'date_format:Y-m-d'],
            'before' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $mode = (string) $validated['mode'];
        $after = isset($validated['after']) ? (string) $validated['after'] : null;
        $before = isset($validated['before']) ? (string) $validated['before'] : null;
        $filter = app(DateFilterService::class)->buildCreatedAtFilter($mode, $after, $before);
        if (isset($filter['error'])) {
            return response()->json(['error' => $filter['error']], 422);
        }

        $locationGid = (string) $validated['location_gid'];
        $run = $this->service->startFiltered($shop, $filter, $locationGid);

        return $this->respondAndContinue(
            response()->json([
                'run_id' => $run->id,
                'status' => $run->status,
                'shopify_location_gid' => $run->shopify_location_gid,
            ], 202),
            fn () => $this->service->dispatchRun($run, $filter),
        );
    }

    public function cancel(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $cancelled = $this->service->cancel($shop);

        return response()->json(['cancelled' => $cancelled]);
    }

}
