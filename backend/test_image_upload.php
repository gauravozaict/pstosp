<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$shop = \App\Models\Shop::first();
$client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);

$service = new \App\Services\Shopify\ShopifyMediaService($client);
$res = $service->uploadGenericFile($shop, '/var/www/html/ICTECHP2SMigrator/backend/test.png', 'test_from_api_image.png', 'image/png');

print_r($res);
