<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$shop = \App\Models\Shop::first();
$client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);

$query = <<<'GQL'
query GetFile($id: ID!) {
  node(id: $id) {
    ... on MediaImage {
      fileErrors { code message }
    }
  }
}
GQL;

$res = $client->query($shop, $query, ['id' => 'gid://shopify/MediaImage/53470724948338']);
print_r($res);
