<?php

namespace App\Jobs;

use App\Models\Shop;
use App\Models\PrestashopConnection;
use App\Models\MigrationRun;
use App\Models\UrlRedirectMapping;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessAppUninstalledJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        private string $shopDomain
    ) {}

    public function handle(): void
    {
        $shop = Shop::query()->where('shop_domain', $this->shopDomain)->first();
        if (!$shop) {
            Log::info('App uninstalled: shop not found; ignoring', ['shop' => $this->shopDomain]);
            return;
        }

        $shopId = $shop->id;

        UrlRedirectMapping::query()->where('shop_id', $shopId)->delete();
        MigrationRun::query()->where('shop_id', $shopId)->delete();
        PrestashopConnection::query()->where('shop_id', $shopId)->delete();

        $shop->forceFill([
            'access_token' => null,
            'uninstalled_at' => now(),
        ])->save();

        Log::info('App uninstalled: shop data cleaned up', ['shop' => $this->shopDomain, 'shop_id' => $shopId]);
    }
}
