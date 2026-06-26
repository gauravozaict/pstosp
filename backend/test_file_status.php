<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$shop = \App\Models\Shop::where('shop_domain', 'ps-to-sp.myshopify.com')->first();
$client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);

$query = <<<GQL
query {
  node(id: "gid://shopify/GenericFile/28456633630805") {
    ... on GenericFile {
      url
      fileStatus
      fileErrors { code message }
    }
  }
}
GQL;

$res = $client->query($shop, $query);
print_r($res);
