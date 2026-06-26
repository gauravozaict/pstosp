<?php

namespace App\Jobs;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Models\Shop;
use App\Models\UrlRedirectMapping;
use App\Services\Migration\MigrationRunReportWriter;
use App\Services\Prestashop\PrestashopClient;
use App\Services\Shopify\ShopifyUrlRedirectService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessUrlRedirectItemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;

    private int $runId;

    private string $sourceType;

    private string $sourceId;

    public function __construct(int $runId, string $sourceType, string $sourceId)
    {
        $this->runId = $runId;
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
    }

    public function handle(): void
    {
        $run = MigrationRun::query()->with('shop.prestashopConnection')->find($this->runId);
        if (!$run) {
            return;
        }

        $shop = $run->shop;
        $conn = $shop ? $shop->prestashopConnection : null;
        if (!$shop || !$conn) {
            return;
        }

        $sourceKey = $this->sourceType . '_' . $this->sourceId;

        $item = MigrationItem::query()->where([
            'migration_run_id' => $run->id,
            'entity_type' => 'url_redirect',
            'source_id' => $sourceKey,
        ])->first();

        if (!$item) {
            return;
        }

        if (in_array($item->status, ['succeeded', 'skipped'], true)) {
            return;
        }

        $item->status = 'running';
        $item->started_at = now();
        $item->save();

        try {
            $prestashop = app(PrestashopClient::class);
            $redirectService = app(ShopifyUrlRedirectService::class);

            if ($this->sourceType === 'product') {
                $entity = $prestashop->fetchResourceById($conn, 'products', $this->sourceId);
            } else {
                $entity = $prestashop->fetchCategoryById($conn, $this->sourceId);
            }

            if (!is_array($entity) || empty($entity['id'])) {
                $item->status = 'failed';
                $item->error_message = $this->sourceType . ' not found in PrestaShop';
                $item->finished_at = now();
                $item->save();
                $this->writeReportRow($run, $this->sourceId, '', '', 'failed', $item->error_message, '');
                return;
            }

            $linkRewrite = $this->extractLanguageValue(data_get($entity, 'link_rewrite'));
            $name = $this->extractLanguageValue(data_get($entity, 'name'));
            $handle = $this->makeHandle($linkRewrite, $name);
            if ($handle === '') {
                $item->status = 'failed';
                $item->error_message = 'Could not generate handle for ' . $this->sourceType;
                $item->finished_at = now();
                $item->save();
                $this->writeReportRow($run, $this->sourceId, '', '', 'failed', $item->error_message, '');
                return;
            }

            if ($this->sourceType === 'product') {
                $oldPath = '/' . $this->sourceId . '-' . $handle;
                $newPath = '/products/' . $handle;
            } else {
                $oldPath = '/' . $this->sourceId . '-' . $handle;
                $newPath = '/collections/' . $handle;
            }

            if ($oldPath === '/' || $newPath === '/') {
                $item->status = 'failed';
                $item->error_message = 'Generated empty path for ' . $this->sourceType;
                $item->finished_at = now();
                $item->save();
                $this->writeReportRow($run, $this->sourceId, $oldPath, $newPath, 'failed', $item->error_message, '');
                return;
            }

            $mapping = UrlRedirectMapping::query()->where([
                'shop_id' => $shop->id,
                'source_type' => $this->sourceType,
                'prestashop_source_id' => $this->sourceId,
            ])->first();

            if ($mapping && $mapping->status === 'created' && $mapping->shopify_redirect_id) {
                $item->status = 'succeeded';
                $item->shopify_gid = $mapping->shopify_redirect_id;
                $item->finished_at = now();
                $item->save();
                $this->writeReportRow($run, $this->sourceId, $mapping->old_url, $mapping->new_url, 'succeeded', '', $mapping->shopify_redirect_id);
                return;
            }

            $result = $redirectService->createRedirect($shop, $oldPath, $newPath);

            if (!empty($result['errors'])) {
                $errMsg = 'Shopify API error: ' . json_encode($result['errors']);
                $item->status = 'failed';
                $item->error_message = $errMsg;
                $item->finished_at = now();
                $item->save();

                UrlRedirectMapping::query()->updateOrCreate([
                    'shop_id' => $shop->id,
                    'source_type' => $this->sourceType,
                    'prestashop_source_id' => $this->sourceId,
                ], [
                    'migration_run_id' => $run->id,
                    'old_url' => $oldPath,
                    'new_url' => $newPath,
                    'status' => 'failed',
                    'error_message' => $errMsg,
                ]);
                $this->writeReportRow($run, $this->sourceId, $oldPath, $newPath, 'failed', $errMsg, '');
                return;
            }

            if (!empty($result['userErrors'])) {
                $errMsg = '';
                foreach ($result['userErrors'] as $ue) {
                    $msg = (string) ($ue['message'] ?? '');
                    $rawField = $ue['field'] ?? '';
                    $field = is_array($rawField) ? implode('.', $rawField) : (string) $rawField;
                    if ($msg !== '') {
                        $errMsg .= ($field !== '' ? "[$field] " : '') . $msg . '; ';
                    }
                }
                $errMsg = $errMsg ?: 'Unknown user error';

                Log::warning('Shopify redirect userErrors', [
                    'old_url' => $oldPath,
                    'new_url' => $newPath,
                    'userErrors' => $result['userErrors'],
                ]);

                $item->status = 'failed';
                $item->error_message = $errMsg;
                $item->finished_at = now();
                $item->save();

                UrlRedirectMapping::query()->updateOrCreate([
                    'shop_id' => $shop->id,
                    'source_type' => $this->sourceType,
                    'prestashop_source_id' => $this->sourceId,
                ], [
                    'migration_run_id' => $run->id,
                    'old_url' => $oldPath,
                    'new_url' => $newPath,
                    'status' => 'failed',
                    'error_message' => $errMsg,
                ]);
                $this->writeReportRow($run, $this->sourceId, $oldPath, $newPath, 'failed', $errMsg, '');
                return;
            }

            $redirectId = $result['redirectId'] ?? '';

            UrlRedirectMapping::query()->updateOrCreate([
                'shop_id' => $shop->id,
                'source_type' => $this->sourceType,
                'prestashop_source_id' => $this->sourceId,
            ], [
                'migration_run_id' => $run->id,
                'old_url' => $oldPath,
                'new_url' => $newPath,
                'shopify_redirect_id' => $redirectId,
                'status' => 'created',
            ]);

            $item->status = 'succeeded';
            $item->shopify_gid = $redirectId;
            $item->finished_at = now();
            $item->save();
            $this->writeReportRow($run, $this->sourceId, $oldPath, $newPath, 'succeeded', '', $redirectId);
        } catch (\Throwable $e) {
            Log::error('ProcessUrlRedirectItemJob failed', [
                'run_id' => $run->id,
                'source_type' => $this->sourceType,
                'source_id' => $this->sourceId,
                'error' => $e->getMessage(),

            ]);

            $item->status = 'failed';
            $item->error_message = $e->getMessage();
            $item->finished_at = now();
            $item->save();

            UrlRedirectMapping::query()->updateOrCreate([
                'shop_id' => $shop->id,
                'source_type' => $this->sourceType,
                'prestashop_source_id' => $this->sourceId,
            ], [
                'migration_run_id' => $run->id,
                'old_url' => '',
                'new_url' => '',
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
            $this->writeReportRow($run, $this->sourceId, '', '', 'failed', $e->getMessage(), '');
        }
    }

    private function writeReportRow(MigrationRun $run, string $sourceId, string $oldUrl, string $newUrl, string $status, string $reason, string $redirectId): void
    {
        app(MigrationRunReportWriter::class)->appendRow($run, [
            'source_type' => $this->sourceType,
            'prestashop_source_id' => $sourceId,
            'old_url' => $oldUrl,
            'new_url' => $newUrl,
            'status' => $status,
            'reason' => $reason,
            'shopify_redirect_id' => $redirectId,
            'migrated_at_utc' => now()->toDateTimeString(),
        ]);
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
}
