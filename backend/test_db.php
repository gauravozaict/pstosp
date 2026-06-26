<?php
require '/var/www/html/ICTECHP2SMigrator/backend/vendor/autoload.php';
$app = require '/var/www/html/ICTECHP2SMigrator/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$conn = \App\Models\PrestashopConnection::first();
echo "URL: " . $conn->api_url . "\n";
echo "Key: " . $conn->api_key . "\n";
