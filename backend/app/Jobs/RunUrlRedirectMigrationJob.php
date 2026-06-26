<?php

namespace App\Jobs;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Services\Migration\MigrationRunReportWriter;
use App\Services\Migration\UrlRedirectMigrationService;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RunUrlRedirectMigrationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1200;

    private int $runId;

    private int $productPage;

    private int $categoryPage;

    public function __construct(int $runId, int $productPage = 1, int $categoryPage = 1)
    {
        $this->runId = $runId;
        $this->productPage = max(1, $productPage);
        $this->categoryPage = max(1, $categoryPage);
    }

    public function handle(): void
    {
        set_time_limit(0);
        $run = MigrationRun::query()->with('shop.prestashopConnection')->find($this->runId);
        if (!$run) {
            return;
        }

        if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
            return;
        }

        $shop = $run->shop;
        $conn = $shop ? $shop->prestashopConnection : null;
        if (!$shop || !$conn) {
            $run->status = 'failed';
            $run->error_message = 'Missing shop or Prestashop connection';
            $run->finished_at = now();
            $run->save();
            return;
        }

        $run->status = 'running';
        $run->save();

        app(MigrationRunReportWriter::class)->init($run);

        $config = is_array($run->redirect_config) ? $run->redirect_config : [];
        $productsEnabled = (bool) ($config['products_enabled'] ?? false);
        $categoriesEnabled = (bool) ($config['categories_enabled'] ?? false);

        $prestashop = app(PrestashopClient::class);
        $perPage = 200;

        try {
            $run->refresh();
            if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
                return;
            }

            if ($productsEnabled) {
                $res = $prestashop->searchProducts($conn, $perPage, $this->productPage);
                $products = $res['products'] ?? [];
                $products = is_array($products) ? $products : [];

                $parents = array_values(array_filter($products, fn($p) => empty($p['parentId'])));

                foreach ($parents as $p) {
                    $sourceId = (string) ($p['id'] ?? '');
                    if ($sourceId === '') {
                        continue;
                    }

                    MigrationItem::query()->firstOrCreate([
                        'migration_run_id' => $run->id,
                        'entity_type' => 'url_redirect',
                        'source_id' => 'product_' . $sourceId,
                    ], [
                        'status' => 'queued',
                    ]);

                    ProcessUrlRedirectItemJob::dispatch($run->id, 'product', $sourceId);
                }

                $run->refresh();
                if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
                    return;
                }

                $total = (int) ($res['total'] ?? count($products));
                $processedCount = $this->productPage * $perPage;
                if ($processedCount < $total) {
                    RunUrlRedirectMigrationJob::dispatch($run->id, $this->productPage + 1, $this->categoryPage);
                    return;
                }
            }

            if ($categoriesEnabled) {
                $res = $prestashop->searchCategories($conn, $perPage, $this->categoryPage);
                $categories = $res['categories'] ?? [];
                $categories = is_array($categories) ? $categories : [];

                foreach ($categories as $cat) {
                    $sourceId = (string) ($cat['id'] ?? '');
                    if ($sourceId === '') {
                        continue;
                    }

                    MigrationItem::query()->firstOrCreate([
                        'migration_run_id' => $run->id,
                        'entity_type' => 'url_redirect',
                        'source_id' => 'category_' . $sourceId,
                    ], [
                        'status' => 'queued',
                    ]);

                    ProcessUrlRedirectItemJob::dispatch($run->id, 'category', $sourceId);
                }

                $run->refresh();
                if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
                    return;
                }

                $total = (int) ($res['total'] ?? count($categories));
                $processedCount = $this->categoryPage * $perPage;
                if ($processedCount < $total) {
                    RunUrlRedirectMigrationJob::dispatch($run->id, $this->productPage, $this->categoryPage + 1);
                    return;
                }
            }
        } catch (\Throwable $e) {
            Log::error('RunUrlRedirectMigrationJob failed', [
                'run_id' => $run->id,
                'error' => $e->getMessage(),
            ]);
            $run->status = 'failed';
            $run->error_message = $e->getMessage();
            $run->finished_at = now();
            $run->save();
            return;
        }

        FinalizeUrlRedirectMigrationRunJob::dispatch($run->id)
            ->delay(now()->addSeconds(5));
    }
}
