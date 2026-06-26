<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require_once '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$conn = App\Models\PrestashopConnection::first();
$ps = app(App\Services\Prestashop\PrestashopClient::class);

$res = $ps->searchCartRules($conn, 5, 1);
$rules = $res['cart_rules'] ?? [];
print_r(array_map(function($r) { return ['id' => $r['id'], 'name' => $r['name'], 'code' => $r['code']]; }, $rules));
