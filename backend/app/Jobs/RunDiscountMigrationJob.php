<?php

namespace App\Jobs;

use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Models\ShopifyIdMapping;
use App\Services\Migration\MigrationRunReportWriter;
use App\Services\Shopify\ShopifyAdminGraphqlClient;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RunDiscountMigrationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 1200;

    private int $runId;
    private int $page;

    public function __construct(int $runId, int $page = 1)
    {
        $this->runId = $runId;
        $this->page  = max(1, $page);
    }

    public function handle(): void
    {
        set_time_limit(0);

        $run = MigrationRun::query()->with('shop.prestashopConnection')->find($this->runId);
        if (! $run) {
            return;
        }

        if (in_array($run->status, ['cancelled', 'finished', 'failed'], true)) {
            return;
        }

        try {
            $shop = $run->shop;
            $conn = $shop ? $shop->prestashopConnection : null;

            if (! $shop || ! $conn) {
                $run->status     = 'failed';
                $run->finished_at = now();
                $run->save();
                return;
            }

            $run->status = 'running';
            $run->save();

            $prestashop = app(PrestashopClient::class);
            $client     = app(ShopifyAdminGraphqlClient::class);
            $writer     = app(MigrationRunReportWriter::class);

            $perPage = 50;

            $run->refresh();
            if ($run->status === 'cancelled') {
                return;
            }

            $res       = $prestashop->searchCartRules($conn, $perPage, $this->page);
            $cartRules = $res['cart_rules'] ?? [];
            $total     = (int) ($res['total'] ?? 0);

            if (! is_array($cartRules) || count($cartRules) === 0) {
                $run->status     = 'finished';
                $run->finished_at = now();
                $run->save();
                $writer->finalize($run->id);
                return;
            }

            foreach ($cartRules as $rule) {
                $run->refresh();
                if ($run->status === 'cancelled') {
                    return;
                }

                $sourceId = trim((string) ($rule['id'] ?? ''));
                if ($sourceId === '') {
                    continue;
                }

                $item = MigrationItem::query()->firstOrCreate([
                    'migration_run_id' => $run->id,
                    'entity_type'      => 'discount',
                    'source_id'        => $sourceId,
                ], ['status' => 'queued']);

                // Skip already-completed items (resume safety)
                if (in_array($item->status, ['skipped', 'succeeded'], true)) {
                    continue;
                }

                $item->status      = 'running';
                $item->started_at  = now();
                $item->error_message = null;
                $item->error_context = null;
                $item->save();

                try {
                    $payload = $this->buildShopifyPayload($rule);

                    if ($payload['discountType'] === 'none') {
                        $item->status        = 'skipped';
                        $item->error_message = 'No reduction amount or percent configured';
                        $item->finished_at   = now();
                        $item->save();

                        $this->appendReportRow($writer, $run, $item, 'skipped', $rule, $payload, $item->error_message);

                        $run->processed++;
                        $run->save();
                        continue;
                    }

                    // Check if this discount code already exists in Shopify
                    // (idempotent: skip if a mapping exists and the GID is still live)
                    $existingMapping = ShopifyIdMapping::query()
                        ->where('shop_id', $shop->id)
                        ->where('entity_type', 'discount')
                        ->where('source_id', $sourceId)
                        ->first();

                    if ($existingMapping && $existingMapping->shopify_gid !== '') {
                        $item->status      = 'skipped';
                        $item->shopify_gid = $existingMapping->shopify_gid;
                        $item->finished_at = now();
                        $item->save();

                        $this->appendReportRow($writer, $run, $item, 'skipped', $rule, $payload, 'Already migrated');

                        $run->processed++;
                        $run->save();
                        continue;
                    }

                    $result = $this->upsertDiscountCode($client, $shop, $payload);

                    if (! empty($result['userErrors'])) {
                        // Code already exists in Shopify — treat as skipped/succeeded
                        $firstErr = $result['userErrors'][0] ?? [];
                        $errMsg   = (string) ($firstErr['message'] ?? '');

                        if (str_contains(strtolower($errMsg), 'has already been taken') ||
                            str_contains(strtolower($errMsg), 'already been used') ||
                            str_contains(strtolower($errMsg), 'already exists')) {
                            // Try to resolve existing GID by code lookup
                            $existingGid = $this->findExistingDiscountByCode($client, $shop, $payload['code']);

                            $gid = $existingGid ?: '';
                            $item->status      = 'skipped';
                            $item->shopify_gid = $gid;
                            $item->finished_at = now();
                            $item->save();

                            if ($gid !== '') {
                                ShopifyIdMapping::query()->updateOrCreate([
                                    'shop_id'     => $shop->id,
                                    'entity_type' => 'discount',
                                    'source_id'   => $sourceId,
                                ], ['shopify_gid' => $gid]);
                            }

                            $this->appendReportRow($writer, $run, $item, 'skipped', $rule, $payload, 'Code already exists in Shopify');

                            $run->processed++;
                            $run->save();
                            continue;
                        }

                        $item->status        = 'failed';
                        $item->error_message = 'Shopify discount userErrors: ' . $errMsg;
                        $item->error_context = ['userErrors' => $result['userErrors']];
                        $item->finished_at   = now();
                        $item->save();

                        $this->appendReportRow($writer, $run, $item, 'failed', $rule, $payload, $writer->humanizeFailureReason($item));

                        $run->processed++;
                        $run->failed++;
                        $run->save();
                        continue;
                    }

                    if (! empty($result['errors'])) {
                        $item->status        = 'failed';
                        $item->error_message = $this->formatShopifyErrors($result['errors']);
                        $item->error_context = ['errors' => $result['errors']];
                        $item->finished_at   = now();
                        $item->save();

                        $this->appendReportRow($writer, $run, $item, 'failed', $rule, $payload, $writer->humanizeFailureReason($item));

                        $run->processed++;
                        $run->failed++;
                        $run->save();
                        continue;
                    }

                    $gid = (string) ($result['discountGid'] ?? '');

                    $item->status      = 'succeeded';
                    $item->shopify_gid = $gid;
                    $item->finished_at = now();
                    $item->save();

                    ShopifyIdMapping::query()->updateOrCreate([
                        'shop_id'     => $shop->id,
                        'entity_type' => 'discount',
                        'source_id'   => $sourceId,
                    ], ['shopify_gid' => $gid]);

                    $this->appendReportRow($writer, $run, $item, 'succeeded', $rule, $payload, '');

                    $run->processed++;
                    $run->succeeded++;
                    $run->save();
                } catch (\Throwable $e) {
                    $item->status        = 'failed';
                    $item->error_message = $e->getMessage();
                    $item->error_context = ['trace' => substr($e->getTraceAsString(), 0, 2000)];
                    $item->finished_at   = now();
                    $item->save();

                    $this->appendReportRow($writer, $run, $item, 'failed', $rule, [], $e->getMessage());

                    $run->processed++;
                    $run->failed++;
                    $run->save();
                }
            }

            if (($this->page * $perPage) < max(0, $total)) {
                self::dispatch($run->id, $this->page + 1);
                return;
            }

            $run->status     = 'finished';
            $run->finished_at = now();
            $run->save();
            $writer->finalize($run->id);
        } catch (\Throwable $e) {
            Log::error('Discount migration job failed', [
                'run_id' => $run->id,
                'shop'   => optional($run->shop)->shop_domain,
                'error'  => $e->getMessage(),
            ]);
            $run->status     = 'failed';
            $run->finished_at = now();
            $run->save();
            app(MigrationRunReportWriter::class)->finalize($run->id);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Payload builder
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Map a PrestaShop cart_rule to a normalised internal payload.
     *
     * Mapped fields
     * ─────────────
     * name               → title (multilingual extraction)
     * code               → code (uppercased)
     * active             → determines status (ACTIVE / EXPIRED)
     * date_from/date_to  → startsAt / endsAt
     * quantity           → usageLimit  (0 = unlimited)
     * quantity_per_user  → appliesOncePerCustomer
     * reduction_percent  → percentage value
     * reduction_amount   → fixed-amount value (fallback)
     * minimum_amount     → minimum subtotal prerequisite
     */
    private function buildShopifyPayload(array $rule): array
    {
        $name = $this->extractName($rule);
        $code = strtoupper(trim((string) ($rule['code'] ?? '')));
        if ($code === '') {
            $code = 'PS-COUPON-' . ($rule['id'] ?? 'UNKNOWN');
        }

        $active   = (string) ($rule['active'] ?? '1') === '1';
        $startsAt = $this->parseDate($rule['date_from'] ?? null);
        $endsAt   = $this->parseDate($rule['date_to'] ?? null);

        // 0 = unlimited in PrestaShop
        $usageLimit           = (int) ($rule['quantity'] ?? 0);
        $perUser              = (int) ($rule['quantity_per_user'] ?? 0);
        $appliesOncePerCustomer = $perUser === 1;

        $reductionAmount  = (float) ($rule['reduction_amount'] ?? 0);
        $reductionPercent = (float) ($rule['reduction_percent'] ?? 0);
        $minimumAmount    = (float) ($rule['minimum_amount'] ?? 0);

        // Percentage takes precedence; fall back to fixed amount (PrestaShop stores percent as 0–100)
        if ($reductionPercent > 0) {
            $discountType = 'percentage';
            $value        = min(100, round($reductionPercent, 4));
        } elseif ($reductionAmount > 0) {
            $discountType = 'fixed_amount';
            $value        = round($reductionAmount, 2);
        } else {
            $discountType = 'none';
            $value        = 0;
        }

        return [
            'title'                  => $name ?: 'Migrated coupon ' . ($rule['id'] ?? ''),
            'code'                   => $code,
            'active'                 => $active,
            'startsAt'               => $startsAt,
            'endsAt'                 => $endsAt,
            'usageLimit'             => $usageLimit > 0 ? $usageLimit : null,
            'appliesOncePerCustomer' => $appliesOncePerCustomer,
            'discountType'           => $discountType,
            'value'                  => $value,
            'minimumAmount'          => $minimumAmount > 0 ? round($minimumAmount, 2) : null,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Shopify GraphQL helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create (or update-by-code) a Shopify basic discount code.
     *
     * @return array{discountGid: string, errors: array, userErrors: array}
     */
    private function upsertDiscountCode(ShopifyAdminGraphqlClient $client, \App\Models\Shop $shop, array $payload): array
    {
        $isPercentage = $payload['discountType'] === 'percentage';

        $customerGetsValue = $isPercentage
            ? ['percentage' => $payload['value'] / 100]
            : ['discountAmount' => [
                'amount'           => number_format((float) $payload['value'], 2, '.', ''),
                'appliesOnEachItem' => false,
            ]];

        $basicInput = [
            'title'                  => $payload['title'],
            'code'                   => $payload['code'],
            'startsAt'               => $payload['startsAt'] ?? now()->toIso8601String(),
            'appliesOncePerCustomer' => (bool) $payload['appliesOncePerCustomer'],
            'context'                => ['all' => 'ALL'],
            'customerGets'           => [
                'value' => $customerGetsValue,
                'items' => ['all' => true],
                'appliesOnOneTimePurchase' => true,
            ],
        ];

        if ($payload['endsAt'] !== null) {
            $basicInput['endsAt'] = $payload['endsAt'];
        }

        if ($payload['usageLimit'] !== null) {
            $basicInput['usageLimit'] = $payload['usageLimit'];
        }

        if ($payload['minimumAmount'] !== null) {
            $basicInput['minimumRequirement'] = [
                'subtotal' => [
                    'greaterThanOrEqualToSubtotal' => number_format((float) $payload['minimumAmount'], 2, '.', ''),
                ],
            ];
        }

        $mutation = <<<'GQL'
mutation DiscountCodeBasicCreate($basicCodeDiscount: DiscountCodeBasicInput!) {
  discountCodeBasicCreate(basicCodeDiscount: $basicCodeDiscount) {
    codeDiscountNode {
      id
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $res = $client->query($shop, $mutation, ['basicCodeDiscount' => $basicInput]);

        if (! empty($res['errors'])) {
            $errors = $res['errors'];
            if ($this->isScopeAccessDenied($errors)) {
                $errors[0]['message'] = ($errors[0]['message'] ?? 'Access denied')
                    .'. Re-authorize the app in Shopify Admin to grant write_discounts scope.';
            }

            return ['discountGid' => '', 'errors' => $errors, 'userErrors' => []];
        }

        $userErrors = (array) data_get($res, 'data.discountCodeBasicCreate.userErrors', []);
        $gid        = (string) data_get($res, 'data.discountCodeBasicCreate.codeDiscountNode.id', '');

        return ['discountGid' => $gid, 'errors' => [], 'userErrors' => $userErrors];
    }

    /**
     * Look up an existing Shopify discount code node by code string.
     * Returns the codeDiscountNode GID or empty string if not found.
     */
    private function findExistingDiscountByCode(ShopifyAdminGraphqlClient $client, \App\Models\Shop $shop, string $code): string
    {
        $query = <<<'GQL'
query FindDiscountByCode($query: String!) {
  codeDiscountNodes(first: 1, query: $query) {
    nodes {
      id
    }
  }
}
GQL;

        try {
            $res   = $client->query($shop, $query, ['query' => 'code:' . $code]);
            $nodes = data_get($res, 'data.codeDiscountNodes.nodes', []);
            return (string) data_get($nodes, '0.id', '');
        } catch (\Throwable) {
            return '';
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Report helper
    // ─────────────────────────────────────────────────────────────────────────

    private function appendReportRow(
        MigrationRunReportWriter $writer,
        MigrationRun $run,
        MigrationItem $item,
        string $status,
        array $rule,
        array $payload,
        string $reason
    ): void {
        try {
            $writer->appendRow($run, [
                'prestashop_cart_rule_id' => (string) $item->source_id,
                'name'                   => $payload['title'] ?? $this->extractName($rule),
                'code'                   => $payload['code'] ?? strtoupper(trim((string) ($rule['code'] ?? ''))),
                'discount_type'          => $payload['discountType'] ?? '',
                'value'                  => isset($payload['value']) ? (string) $payload['value'] : '',
                'minimum_amount'         => isset($payload['minimumAmount']) ? (string) $payload['minimumAmount'] : '0',
                'usage_limit'            => isset($payload['usageLimit']) ? (string) $payload['usageLimit'] : 'unlimited',
                'once_per_customer'      => isset($payload['appliesOncePerCustomer']) ? ($payload['appliesOncePerCustomer'] ? 'yes' : 'no') : 'no',
                'starts_at'              => $payload['startsAt'] ?? '',
                'ends_at'                => $payload['endsAt'] ?? '',
                'status'                 => $status,
                'reason'                 => $reason,
                'shopify_discount_gid'   => (string) ($item->shopify_gid ?? ''),
                'migrated_at_utc'        => $item->finished_at ? $item->finished_at->toDateTimeString() : '',
            ]);
        } catch (\Throwable) {
            // Never affect migration
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Utility
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Extract coupon name handling both plain string and PrestaShop multilingual array:
     *   { "language": [{ "id": "1", "value": "..." }] }
     */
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

        // { "language": [...] }
        if (isset($raw['language'])) {
            $lang = $raw['language'];
            if (is_array($lang)) {
                $first = array_is_list($lang) ? ($lang[0] ?? []) : $lang;
                return trim((string) ($first['value'] ?? ''));
            }
        }

        // Bare value
        if (isset($raw['value'])) {
            return trim((string) $raw['value']);
        }

        return '';
    }

    private function parseDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '' || $value === '0000-00-00 00:00:00') {
            return null;
        }
        try {
            return \Carbon\CarbonImmutable::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, mixed>  $errors
     */
    private function formatShopifyErrors(array $errors): string
    {
        if ($this->isScopeAccessDenied($errors)) {
            return 'Missing write_discounts scope. Re-authorize the app in Shopify Admin, then re-run discount migration.';
        }

        $messages = [];
        foreach ($errors as $err) {
            if (! is_array($err)) {
                continue;
            }
            $msg = trim((string) ($err['message'] ?? ''));
            if ($msg !== '') {
                $messages[] = $msg;
            }
        }

        return $messages !== []
            ? 'Shopify API error: ' . implode('; ', $messages)
            : 'Shopify API error creating discount';
    }

    /**
     * @param  array<int, mixed>  $errors
     */
    private function isScopeAccessDenied(array $errors): bool
    {
        $code = (string) data_get($errors, '0.extensions.code', '');
        $msg  = strtolower((string) data_get($errors, '0.message', ''));

        return $code === 'ACCESS_DENIED'
            || str_contains($msg, 'write_discounts')
            || str_contains($msg, 'access denied');
    }
}
