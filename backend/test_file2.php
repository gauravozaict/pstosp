<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$shop = \App\Models\Shop::first();
$client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);

$query = <<<GQL
query {
  files(first: 5, sortKey: CREATED_AT, reverse: true) {
    nodes {
      id
      fileStatus
      alt
      __typename
      ... on GenericFile {
        url
      }
      ... on MediaImage {
        image { url }
      }
    }
  }
}
GQL;

$res = $client->query($shop, $query);
print_r($res);
