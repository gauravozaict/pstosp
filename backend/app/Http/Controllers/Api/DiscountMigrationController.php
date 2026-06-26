<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Support\ShopifyReauthResponse;
use App\Models\Shop;
use App\Services\Migration\DiscountMigrationService;
use App\Services\Prestashop\PrestashopClient;
use App\Services\QueueHealthService;
use App\Services\Shopify\ShopifyScopeChecker;
use Illuminate\Http\Request;

class DiscountMigrationController extends Controller
{
    use RespondsAndContinues;

    public function __construct(private DiscountMigrationService $service) {}

    public function preview(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (! $shop || ! $conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page'  => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 10);
        $page  = (int) ($validated['page'] ?? 1);

        $res       = app(PrestashopClient::class)->searchCartRules($conn, $limit, $page);
        $cartRules = $res['cart_rules'] ?? [];

        $items = [];
        foreach ($cartRules as $rule) {
            $reductionPercent = (float) ($rule['reduction_percent'] ?? 0);
            $reductionAmount  = (float) ($rule['reduction_amount'] ?? 0);

            $items[] = [
                'source_id'          => (string) ($rule['id'] ?? ''),
                'name'               => $this->extractName($rule),
                'code'               => strtoupper(trim((string) ($rule['code'] ?? ''))),
                'active'             => (string) ($rule['active'] ?? '1') === '1',
                'discount_type'      => $reductionPercent > 0 ? 'percentage' : 'fixed_amount',
                'reduction_amount'   => $reductionAmount,
                'reduction_percent'  => $reductionPercent,
                'minimum_amount'     => (float) ($rule['minimum_amount'] ?? 0),
                'quantity'           => (int) ($rule['quantity'] ?? 0),
                'quantity_per_user'  => (int) ($rule['quantity_per_user'] ?? 0),
                'date_from'          => (string) ($rule['date_from'] ?? ''),
                'date_to'            => (string) ($rule['date_to'] ?? ''),
            ];
        }

        return response()->json([
            'page'  => $page,
            'total' => (int) ($res['total'] ?? 0),
            'items' => $items,
        ]);
    }

    public function status(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');
        $run  = $this->service->status($shop);

        if (! $run) {
            return response()->json(['run' => null]);
        }

        $recentFailed = $run->items()
            ->where('status', 'failed')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'source_id', 'error_message', 'error_context', 'finished_at']);

        $durationSeconds = null;
        if ($run->started_at) {
            $end             = $run->finished_at ?: now();
            $durationSeconds = max(0, $run->started_at->diffInSeconds($end));
        }

        $reportPath = (string) ($run->report_path ?? '');

        return response()->json([
            'run' => [
                'id'                  => $run->id,
                'type'                => $run->type,
                'status'              => $run->status,
                'processed'           => $run->processed,
                'succeeded'           => $run->succeeded,
                'failed'              => $run->failed,
                'started_at'          => $run->started_at,
                'finished_at'         => $run->finished_at,
                'duration_seconds'    => $durationSeconds,
                'report_available'    => $reportPath !== '' && is_file($reportPath),
                'report_download_url' => '/api/migration/runs/' . $run->id . '/report',
                'pdf_available'       => in_array((string) $run->status, ['finished', 'cancelled'], true) && $reportPath !== '' && is_file($reportPath),
                'pdf_download_url'    => '/api/migration/runs/' . $run->id . '/report-pdf',
            ],
            'recent_failed_items' => $recentFailed->map(fn ($it) => [
                'id'            => $it->id,
                'source_id'     => $it->source_id,
                'error_message' => $it->error_message,
                'error_context' => $it->error_context,
                'finished_at'   => $it->finished_at,
            ])->values(),
        ]);
    }

    public function start(Request $request)
    {
        /** @var Shop $shop */
        $shop = $request->attributes->get('shop');

        if (! app(ShopifyScopeChecker::class)->hasScope($shop, 'write_discounts')) {
            return ShopifyReauthResponse::build(
                $request,
                $shop,
                'Discount migration requires the write_discounts access scope. Please re-authorize the app.',
                null,
                ['write_discounts']
            );
        }

        if (! app(QueueHealthService::class)->probe()) {
            return response()->json([
                'error' => 'Queue worker is not running. Migration cannot start until the worker process is online.',
            ], 409);
        }

        $run = $this->service->start($shop);

        return $this->respondAndContinue(
            response()->json(['run_id' => $run->id, 'status' => $run->status], 202),
            fn () => $this->service->dispatchRun($run),
        );
    }

    public function cancel(Request $request)
    {
        /** @var Shop $shop */
        $shop      = $request->attributes->get('shop');
        $cancelled = $this->service->cancel($shop);

        return response()->json(['cancelled' => $cancelled]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function extractName(array $rule): string
    {
        $raw = $rule['name'] ?? '';

        if (is_string($raw)) {
            return trim($raw);
        }

        if (! is_array($raw)) {
            return '';
        }

        // Handle case where it's a direct array of language objects: [ {"id": 1, "value": "..."} ]
        if (array_is_list($raw) && count($raw) > 0 && isset($raw[0]['value'])) {
            return trim((string) $raw[0]['value']);
        }

        if (isset($raw['language'])) {
            $lang  = $raw['language'];
            $first = is_array($lang) ? (array_is_list($lang) ? ($lang[0] ?? []) : $lang) : [];
            return trim((string) ($first['value'] ?? ''));
        }

        return trim((string) ($raw['value'] ?? ''));
    }
}
