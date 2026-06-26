<?php
require __DIR__.'/backend/vendor/autoload.php';
$app = require_once __DIR__.'/backend/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$shop = App\Models\Shop::first();
$prestashop = app(App\Services\Prestashop\PrestashopClient::class);
$order = $prestashop->fetchOrderForMigration($shop->prestashopConnection, '10');

if (empty($order)) {
    die("Order 10 not found in PS");
}
$order = $prestashop->enrichOrderForMigration($shop->prestashopConnection, $order);

$run = App\Models\MigrationRun::latest()->first();
$run->status = 'running';
$run->save();

$item = App\Models\MigrationItem::where('migration_run_id', $run->id)
    ->where('entity_type', 'order')
    ->where('source_id', '10')
    ->first();
if ($item) {
    echo "Item status before: " . $item->status . "\n";
    $item->status = 'queued';
    $item->save();
}

$job = new App\Jobs\ProcessOrderMigrationItemJob($run->id, $order);
$run = App\Models\MigrationRun::latest()->first();
$run->status = 'running';
$run->save();

$item = App\Models\MigrationItem::where('migration_run_id', $run->id)
    ->where('entity_type', 'order')
    ->where('source_id', '10')
    ->first();
if ($item) {
    echo "Item status before: " . $item->status . "\n";
    $item->status = 'queued';
    $item->save();
}
$mapper = app(App\Services\Migration\OrderPayloadMapper::class);
$locationGid = app(App\Services\Migration\MigrationLocationResolver::class)->resolveForRun($run, $shop);
$mapped = $mapper->mapOrder($shop, $order, $locationGid);

$job->handle();
print_r($mapped['payment_capture'] ?? 'NONE');
echo "\n";
$job->handle();

echo "Job completed.\n";
$parametersFile = '/var/www/html/prestashop/app/config/parameters.php';
$params = require $parametersFile;
$dbHost = $params['parameters']['database_host'];
$dbName = $params['parameters']['database_name'];
$dbUser = $params['parameters']['database_user'];
$dbPassword = $params['parameters']['database_password'];
$dbPrefix = $params['parameters']['database_prefix'];

try {
    $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPassword);
    $stmt = $pdo->query("SELECT * FROM {$dbPrefix}product_download");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "Total product_download rows: " . count($rows) . "\n";
    print_r($rows);
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
