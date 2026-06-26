<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StartUrlRedirectMigrationRequest;
use App\Models\Shop;
use App\Models\UrlRedirectMapping;
use App\Services\Migration\UrlRedirectMigrationService;
use App\Services\Prestashop\PrestashopClient;
use App\Services\QueueHealthService;
use Illuminate\Http\Request;

class UrlRedirectMigrationController extends Controller
{
    use RespondsAndContinues;

    private UrlRedirectMigrationService $service;

    public function __construct(UrlRedirectMigrationService $service)
    {
        $this->service = $service;
    }

    public function preview(Request $request)
    {
        $shop = $request->attributes->get('shop');
        $conn = $shop ? $shop->prestashopConnection : null;

        if (!$shop || !$conn) {
            return response()->json(['error' => 'Missing Prestashop connection'], 422);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'products_enabled' => ['nullable', 'boolean'],
            'categories_enabled' => ['nullable', 'boolean'],
        ]);

        $limit = (int) ($validated['limit'] ?? 5);
        $productsEnabled = (bool) ($validated['products_enabled'] ?? false);
        $categoriesEnabled = (bool) ($validated['categories_enabled'] ?? false);

        $prestashop = app(PrestashopClient::class);
        $items = [];

        if ($productsEnabled) {
            $res = $prestashop->searchProducts($conn, $limit, 1);
            $products = $res['products'] ?? [];
            $products = is_array($products) ? $products : [];
            $parents = array_values(array_filter($products, fn($p) => empty($p['parentId'])));

            foreach (array_slice($parents, 0, $limit) as $p) {
                $sourceId = (string) ($p['id'] ?? '');
                if ($sourceId === '') {
                    continue;
                }

                $linkRewrite = $this->extractLanguageValue(data_get($p, 'link_rewrite'));
                $name = $this->extractLanguageValue(data_get($p, 'translated.name'))
                    ?: $this->extractLanguageValue(data_get($p, 'name'));
                $handle = $this->makeHandle($linkRewrite, $name);

                $items[] = [
                    'source_type' => 'product',
                    'source_id' => $sourceId,
                    'name' => $name,
                    'old_url' => $handle !== '' ? '/' . $sourceId . '-' . $handle : '',
                    'new_url' => $handle !== '' ? '/products/' . $handle : '',
                ];
            }
        }

        if ($categoriesEnabled) {
            $res = $prestashop->searchCategories($conn, $limit, 1);
            $categories = $res['categories'] ?? [];
            $categories = is_array($categories) ? $categories : [];

            foreach (array_slice($categories, 0, $limit) as $c) {
                $sourceId = (string) ($c['id'] ?? '');
                if ($sourceId === '') {
                    continue;
                }

                $linkRewrite = $this->extractLanguageValue(data_get($c, 'link_rewrite'));
                $name = $this->extractLanguageValue(data_get($c, 'translated.name'))
                    ?: $this->extractLanguageValue(data_get($c, 'name'));
                $handle = $this->makeHandle($linkRewrite, $name);

                $items[] = [
                    'source_type' => 'category',
                    'source_id' => $sourceId,
                    'name' => $name,
                    'old_url' => $handle !== '' ? '/' . $sourceId . '-' . $handle : '',
                    'new_url' => $handle !== '' ? '/collections/' . $handle : '',
                ];
            }
        }

        return response()->json([
            'items' => $items,
            'total' => count($items),
        ]);
    }

    public function status(Request $request)
    {
        $shop = $request->attributes->get('shop');
        $run = $this->service->status($shop);

        if (!$run) {
            return response()->json(['run' => null]);
        }

        $recentFailed = $run->items()
            ->where('entity_type', 'url_redirect')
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

        $mappingCounts = [
            'total' => UrlRedirectMapping::query()->where('shop_id', $shop->id)->count(),
            'created' => UrlRedirectMapping::query()->where('shop_id', $shop->id)->where('status', 'created')->count(),
            'pending' => UrlRedirectMapping::query()->where('shop_id', $shop->id)->where('status', 'pending')->count(),
            'failed' => UrlRedirectMapping::query()->where('shop_id', $shop->id)->where('status', 'failed')->count(),
        ];

        $reportAvailable = is_string($run->report_path) && trim((string) $run->report_path) !== '' && is_file((string) $run->report_path);
        $pdfAvailable = in_array((string) $run->status, ['finished', 'cancelled'], true) && $reportAvailable;

        return response()->json([
            'run' => [
                'id' => $run->id,
                'type' => $run->type,
                'status' => $run->status,
                'redirect_config' => $run->redirect_config,
                'processed' => $run->processed,
                'succeeded' => $run->succeeded,
                'failed' => $run->failed,
                'started_at' => $run->started_at,
                'finished_at' => $run->finished_at,
                'duration_seconds' => $durationSeconds,
                'report_download_url' => '/api/migration/runs/' . $run->id . '/report',
                'pdf_download_url' => '/api/migration/runs/' . $run->id . '/report-pdf',
                'report_available' => $reportAvailable,
                'pdf_available' => $pdfAvailable,
            ],
            'recent_failed_items' => $recentFailedOut,
            'mapping_counts' => $mappingCounts,
        ]);
    }

    public function start(StartUrlRedirectMigrationRequest $request)
    {
        $shop = $request->attributes->get('shop');

        $queueHealth = app(QueueHealthService::class);
        $workerOnline = $queueHealth->probe();
        if (!$workerOnline) {
            return response()->json([
                'error' => 'Queue worker is not running. URL redirect migration cannot start until the worker process is online.',
            ], 409);
        }

        $productsEnabled = (bool) $request->boolean('products_enabled', false);
        $categoriesEnabled = (bool) $request->boolean('categories_enabled', false);

        if (!$productsEnabled && !$categoriesEnabled) {
            return response()->json([
                'error' => 'At least one of products_enabled or categories_enabled must be true.',
            ], 422);
        }

        $run = $this->service->start($shop, $productsEnabled, $categoriesEnabled);

        return $this->respondAndContinue(
            response()->json([
                'run_id' => $run->id,
                'status' => $run->status,
                'redirect_config' => $run->redirect_config,
                'report_download_url' => '/api/migration/runs/' . $run->id . '/report',
                'pdf_download_url' => '/api/migration/runs/' . $run->id . '/report-pdf',
            ], 202),
            fn () => $this->service->dispatchRun($run),
        );
    }

    public function cancel(Request $request)
    {
        $shop = $request->attributes->get('shop');
        $cancelled = $this->service->cancel($shop);

        return response()->json(['cancelled' => $cancelled]);
    }

    public function exportMappings(Request $request)
    {
        $shop = $request->attributes->get('shop');

        $mappings = UrlRedirectMapping::query()
            ->where('shop_id', $shop->id)
            ->orderBy('source_type')
            ->orderBy('prestashop_source_id')
            ->get();

        $data = $mappings->map(fn($m) => [
            'source_type' => $m->source_type,
            'prestashop_source_id' => $m->prestashop_source_id,
            'old_url' => $m->old_url,
            'new_url' => $m->new_url,
            'shopify_redirect_id' => $m->shopify_redirect_id,
            'status' => $m->status,
        ]);

        return response()->json([
            'mappings' => $data,
            'total' => count($data),
        ]);
    }

    public function downloadMappingsCsv(Request $request)
    {
        $shop = $request->attributes->get('shop');

        $validated = $request->validate([
            'products_enabled' => ['nullable', 'boolean'],
            'categories_enabled' => ['nullable', 'boolean'],
        ]);

        $productsEnabled = (bool) ($validated['products_enabled'] ?? true);
        $categoriesEnabled = (bool) ($validated['categories_enabled'] ?? true);

        $query = UrlRedirectMapping::query()->where('shop_id', $shop->id);

        if ($productsEnabled && !$categoriesEnabled) {
            $query->where('source_type', 'product');
        } elseif ($categoriesEnabled && !$productsEnabled) {
            $query->where('source_type', 'category');
        }

        $mappings = $query
            ->orderBy('source_type')
            ->orderBy('prestashop_source_id')
            ->get();

        $fp = fopen('php://temp', 'r+b');
        fputs($fp, "\xEF\xBB\xBF");
        fputcsv($fp, [
            'source_type',
            'prestashop_source_id',
            'old_url',
            'new_url',
            'shopify_redirect_id',
            'status',
            'error_message',
        ]);

        foreach ($mappings as $m) {
            fputcsv($fp, [
                $m->source_type,
                $m->prestashop_source_id,
                $m->old_url,
                $m->new_url,
                $m->shopify_redirect_id,
                $m->status,
                $m->error_message ?? '',
            ]);
        }

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="url-redirect-mappings.csv"',
        ]);
    }

    public function importMappings(Request $request)
    {
        $shop = $request->attributes->get('shop');

        $validated = $request->validate([
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.source_type' => ['required', 'string', 'in:product,category'],
            'mappings.*.prestashop_source_id' => ['required', 'string'],
            'mappings.*.old_url' => ['required', 'string'],
            'mappings.*.new_url' => ['required', 'string'],
        ]);

        $imported = 0;
        $errors = [];

        foreach ($validated['mappings'] as $i => $mapping) {
            try {
                UrlRedirectMapping::query()->updateOrCreate([
                    'shop_id' => $shop->id,
                    'source_type' => $mapping['source_type'],
                    'prestashop_source_id' => $mapping['prestashop_source_id'],
                ], [
                    'old_url' => $mapping['old_url'],
                    'new_url' => $mapping['new_url'],
                    'status' => 'pending',
                ]);
                $imported++;
            } catch (\Throwable $e) {
                $errors[] = [
                    'index' => $i,
                    'source_type' => $mapping['source_type'],
                    'prestashop_source_id' => $mapping['prestashop_source_id'],
                    'error' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'imported' => $imported,
            'errors' => $errors,
            'total' => count($validated['mappings']),
        ]);
    }

    public function deleteMapping(Request $request, string $id)
    {
        $shop = $request->attributes->get('shop');

        $mapping = UrlRedirectMapping::query()
            ->where('id', $id)
            ->where('shop_id', $shop->id)
            ->first();

        if (!$mapping) {
            return response()->json(['error' => 'Mapping not found'], 404);
        }

        $mapping->delete();

        return response()->json(['deleted' => true]);
    }

    private function extractLanguageValue(mixed $field): string
    {
        return \App\Services\Prestashop\PrestashopClient::extractLanguageValue($field);
    }

    private function makeHandle(string $linkRewrite, string $fallbackTitle): string
    {
        $slug = $linkRewrite !== '' ? $linkRewrite : $fallbackTitle;
        $slug = mb_strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9\-]+/', '-', $slug);
        $slug = trim($slug, '-');
        $slug = preg_replace('/-+/', '-', $slug);
        return mb_substr($slug, 0, 255);
    }

    public function listMappings(Request $request)
    {
        $shop = $request->attributes->get('shop');

        $validated = $request->validate([
            'source_type' => ['nullable', 'string', 'in:product,category'],
            'status' => ['nullable', 'string', 'in:created,pending,failed'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 50);
        $page = (int) ($validated['page'] ?? 1);

        $query = UrlRedirectMapping::query()->where('shop_id', $shop->id);

        if (!empty($validated['source_type'])) {
            $query->where('source_type', $validated['source_type']);
        }
        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $total = $query->count();
        $mappings = $query->orderByDesc('id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        return response()->json([
            'mappings' => $mappings,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ]);
    }
}
