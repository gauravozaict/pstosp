<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StartCustomerMigrationRequest;
use App\Models\Shop;
use App\Services\DateFilterService;
use App\Services\Migration\CustomerFingerprint;
use App\Services\Migration\CustomerMigrationService;
use App\Services\Migration\CustomerPayloadMapper;
use App\Services\QueueHealthService;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Http\Request;

class CustomerMigrationController extends Controller
{
    use RespondsAndContinues;
    private CustomerMigrationService $service;

    public function __construct(CustomerMigrationService $service)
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
            'mode' => ['required', 'string', 'in:after,before,between'],
            'after' => ['nullable', 'date_format:Y-m-d'],
            'before' => ['nullable', 'date_format:Y-m-d'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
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
        $mapper = app(CustomerPayloadMapper::class);
        $fingerprints = app(CustomerFingerprint::class);

        $apiFilter = $filter;
        $dateFilterValue = '';
        if (isset($apiFilter['date_add'])) {
            $dateFilterValue = $apiFilter['date_add'];
            unset($apiFilter['date_add']);
        }

        $res = $prestashop->searchCustomers($conn, 50, $page, $apiFilter);
        $customers = $res['customers'] ?? [];
        $allTotal = (int) ($res['total'] ?? 0);

        if ($dateFilterValue !== '') {
            $filtered = $prestashop->filterByDateAdd($customers, $dateFilterValue);
            $total = count($filtered);
        } else {
            $filtered = $customers;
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
        foreach (array_slice($filtered, 0, $limit) as $c) {
            $sourceId = (string) ($c['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }

            if ($shop->prestashopConnection) {
                $c = $prestashop->enrichCustomerForMigration($shop->prestashopConnection, $c);
            }

            $payload = $mapper->mapCustomer($c, $shop);
            $fp = $fingerprints->make($payload);

            $out = [
                'source_id' => $sourceId,
                'email' => (string) ($payload['email'] ?? ''),
                'first_name' => (string) ($payload['firstName'] ?? ''),
                'last_name' => (string) ($payload['lastName'] ?? ''),
                'addresses_count' => is_array($payload['addresses'] ?? null) ? count($payload['addresses']) : 0,
                'fingerprint' => $fp,
            ];

            if ($includePayload) {
                $out['payload'] = $payload;
                $out['prestashop_metafields'] = $mapper->mapPrestashopMetafields($c, $shop);
                $out['prestashop_raw'] = $c;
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
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'include_payload' => ['nullable', 'boolean'],
        ]);

        $limit = (int) ($validated['limit'] ?? 5);
        $page = (int) ($validated['page'] ?? 1);
        $includePayload = (bool) ($validated['include_payload'] ?? false);

        $prestashop = app(PrestashopClient::class);
        $mapper = app(CustomerPayloadMapper::class);
        $fingerprints = app(CustomerFingerprint::class);

        $res = $prestashop->searchCustomers($conn, 50, $page);
        $customers = $res['customers'] ?? [];
        if (!is_array($customers) || count($customers) === 0) {
            return response()->json([
                'page' => $page,
                'total' => (int) ($res['total'] ?? 0),
                'items' => [],
            ]);
        }

        $items = [];
        foreach (array_slice($customers, 0, $limit) as $c) {
            $sourceId = (string) ($c['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }

            if ($shop->prestashopConnection) {
                $c = $prestashop->enrichCustomerForMigration($shop->prestashopConnection, $c);
            }

            $payload = $mapper->mapCustomer($c, $shop);
            $fp = $fingerprints->make($payload);

            $out = [
                'source_id' => $sourceId,
                'email' => (string) ($payload['email'] ?? ''),
                'first_name' => (string) ($payload['firstName'] ?? ''),
                'last_name' => (string) ($payload['lastName'] ?? ''),
                'addresses_count' => is_array($payload['addresses'] ?? null) ? count($payload['addresses']) : 0,
                'fingerprint' => $fp,
            ];

            if ($includePayload) {
                $out['payload'] = $payload;
                $out['prestashop_metafields'] = $mapper->mapPrestashopMetafields($c, $shop);
                $out['prestashop_raw'] = $c;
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
            return response()->json(['run' => null]);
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
        ]);
    }

    public function start(StartCustomerMigrationRequest $request)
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

        $run = $this->service->start($shop);

        return $this->respondAndContinue(
            response()->json([
                'run_id' => $run->id,
                'status' => $run->status,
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

        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:after,before,between'],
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

        $run = $this->service->startFiltered($shop, $filter);

        return $this->respondAndContinue(
            response()->json([
                'run_id' => $run->id,
                'status' => $run->status,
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
