<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$shop = \App\Models\Shop::first();
$client = app(\App\Services\Shopify\ShopifyAdminGraphqlClient::class);

$stageMutation = <<<'GQL'
mutation StagedUploadsCreate($input: [StagedUploadInput!]!) {
  stagedUploadsCreate(input: $input) {
    stagedTargets { url resourceUrl parameters { name value } }
    userErrors { field message }
  }
}
GQL;

$res = $client->query($shop, $stageMutation, [
    'input' => [[
        'resource'   => 'IMAGE',
        'filename'   => 'test_proper_image.png',
        'mimeType'   => 'image/png',
        'httpMethod' => 'POST',
        'fileSize'   => (string) filesize('/var/www/html/ICTECHP2SMigrator/backend/test.png'),
    ]],
]);

$target = $res['data']['stagedUploadsCreate']['stagedTargets'][0];
$resourceUrl = $target['resourceUrl'];

$multipart = [];
foreach ($target['parameters'] as $p) {
    $multipart[] = ['name' => $p['name'], 'contents' => $p['value']];
}
$multipart[] = [
    'name' => 'file',
    'contents' => fopen('/var/www/html/ICTECHP2SMigrator/backend/test.png', 'rb'),
    'filename' => 'test_proper_image.png',
    'headers' => ['Content-Type' => 'image/png'],
];

$http = new \GuzzleHttp\Client();
$http->post($target['url'], ['multipart' => $multipart]);

$createMutation = <<<'GQL'
mutation FileCreate($files: [FileCreateInput!]!) {
  fileCreate(files: $files) {
    files {
      id
      fileStatus
      ... on MediaImage { image { url } }
    }
  }
}
GQL;

$createRes = $client->query($shop, $createMutation, [
    'files' => [[
        'originalSource' => $resourceUrl,
        'contentType'    => 'IMAGE',
    ]],
]);

print_r($createRes);
