<?php

namespace App\Services\Migration;

use App\Models\MigrationRun;
use App\Models\Shop;
use App\Jobs\RunUrlRedirectMigrationJob;
use Carbon\Carbon;

class UrlRedirectMigrationService
{
    public function start(Shop $shop, bool $productsEnabled, bool $categoriesEnabled): MigrationRun
    {
        $existing = MigrationRun::query()
            ->where('shop_id', $shop->id)
            ->where('type', 'url_redirect')
            ->whereIn('status', ['queued', 'running'])
            ->first();

        if ($existing) {
            return $existing;
        }

        $run = MigrationRun::query()->create([
            'shop_id' => $shop->id,
            'type' => 'url_redirect',
            'status' => 'queued',
            'redirect_config' => [
                'products_enabled' => $productsEnabled,
                'categories_enabled' => $categoriesEnabled,
            ],
            'started_at' => Carbon::now(),
        ]);

        return $run;
    }

    public function dispatchRun(MigrationRun $run): void
    {
        RunUrlRedirectMigrationJob::dispatch($run->id);
    }

    public function status(Shop $shop): ?MigrationRun
    {
        return MigrationRun::query()
            ->where('shop_id', $shop->id)
            ->where('type', 'url_redirect')
            ->orderByDesc('id')
            ->first();
    }

    public function cancel(Shop $shop): bool
    {
        $run = MigrationRun::query()
            ->where('shop_id', $shop->id)
            ->where('type', 'url_redirect')
            ->whereIn('status', ['queued', 'running'])
            ->first();

        if (!$run) {
            return false;
        }

        $run->status = 'cancelled';
        $run->finished_at = Carbon::now();
        $run->save();

        return true;
    }
}
