<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$shop = \App\Models\Shop::first();
$client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);

$query = <<<GQL
query {
  files(first: 10, query: "media_type:FILE") {
    nodes {
      id
      fileStatus
      alt
      ... on GenericFile {
        url
      }
    }
  }
}
GQL;

$res = $client->query($shop, $query);
print_r($res);
