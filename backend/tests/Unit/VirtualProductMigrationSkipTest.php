<?php

namespace Tests\Unit;

use App\Jobs\ProcessProductMigrationItemJob;
use App\Models\MigrationItem;
use App\Models\MigrationRun;
use App\Models\PrestashopConnection;
use App\Models\Shop;
use App\Services\Prestashop\PrestashopClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class VirtualProductMigrationSkipTest extends TestCase
{
    use DatabaseTransactions;

    public function test_virtual_product_is_skipped_when_mode_is_skip(): void
    {
        $shop = Shop::query()->create([
            'shop_domain' => 'test-skip-virtual-' . uniqid() . '.myshopify.com',
            'access_token' => 'token',
        ]);

        $conn = PrestashopConnection::query()->create([
            'shop_id' => $shop->id,
            'api_url' => 'https://prestashop.example/api',
            'api_key' => 'key',
        ]);

        $run = MigrationRun::query()->create([
            'shop_id' => $shop->id,
            'type' => 'products',
            'status' => 'running',
            'shopify_location_gid' => 'gid://shopify/Location/1',
            'redirect_config' => ['virtual_products_mode' => 'skip'],
        ]);

        // Mock PrestashopClient to return a virtual product
        $clientMock = $this->createMock(PrestashopClient::class);
        $clientMock->method('fetchProductWithChildren')->willReturn([
            'parent' => [
                'id' => '123',
                'is_virtual' => '1',
                'id_category_default' => '0',
            ],
            'children' => [],
        ]);
        $this->app->instance(PrestashopClient::class, $clientMock);

        $job = new ProcessProductMigrationItemJob($run->id, '123');
        $job->handle();

        $item = MigrationItem::query()
            ->where('migration_run_id', $run->id)
            ->where('source_id', '123')
            ->first();

        $this->assertNotNull($item);
        $this->assertSame('skipped', $item->status);
        $this->assertStringContainsString('skipped', $item->error_message);
    }
}
