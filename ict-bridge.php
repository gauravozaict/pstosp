<?php
/**
 * ICTECH PrestaShop Bridge
 *
 * Place this file in the root directory of your PrestaShop installation
 * (e.g. https://yourstore.com/ict-bridge.php).
 *
 * Provides secure server-to-server endpoints required by the
 * ICTECH P2S Migrator Shopify app:
 *
 *   action=list_downloads  — Returns virtual product download metadata
 *                            for all PrestaShop versions including 8.x and 9.x.
 *   action=download        — Serves a virtual product file binary.
 *   action=pdf             — Generates order PDF (invoice, delivery slip).
 *
 * Security: all actions require a valid PrestaShop webservice key.
 */

// ---------------------------------------------------------------------------
// 1. Helper function for query parameters
// ---------------------------------------------------------------------------
function getParam(string $key, string $default = ''): string
{
    return $_POST[$key] ?? $_GET[$key] ?? $default;
}

// ---------------------------------------------------------------------------
// 2. Load Database Credentials (Decoupled from PrestaShop legacy bootstrapping)
// ---------------------------------------------------------------------------
$dbHost = 'localhost';
$dbPort = '3306';
$dbName = '';
$dbUser = '';
$dbPassword = '';
$dbPrefix = 'ps_';
$credentialsFound = false;

// Strategy A: PrestaShop 1.7, 8.x, 9.x parameters file
$parametersFile = dirname(__FILE__) . '/app/config/parameters.php';
if (file_exists($parametersFile)) {
    try {
        $params = require $parametersFile;
        if (is_array($params) && isset($params['parameters'])) {
            $dbHost = $params['parameters']['database_host'] ?? $dbHost;
            $dbPort = $params['parameters']['database_port'] ?? $dbPort;
            $dbName = $params['parameters']['database_name'] ?? $dbName;
            $dbUser = $params['parameters']['database_user'] ?? $dbUser;
            $dbPassword = $params['parameters']['database_password'] ?? $dbPassword;
            $dbPrefix = $params['parameters']['database_prefix'] ?? $dbPrefix;
            $credentialsFound = true;
        }
    } catch (Throwable $e) {
        // Fallback if parsing fails
    }
}

// Strategy B: Legacy config file (PrestaShop 1.6 / older fallback)
if (!$credentialsFound) {
    $settingsFile = dirname(__FILE__) . '/config/settings.inc.php';
    if (file_exists($settingsFile)) {
        try {
            include_once $settingsFile;
            if (defined('_DB_SERVER_')) {
                $dbHost = _DB_SERVER_;
                $dbName = _DB_NAME_;
                $dbUser = _DB_USER_;
                $dbPassword = _DB_PASSWD_;
                $dbPrefix = _DB_PREFIX_;
                $credentialsFound = true;
            }
        } catch (Throwable $e) {
            // Fallback
        }
    }
}

if ($dbName === '' || $dbUser === '') {
    header('HTTP/1.0 500 Internal Server Error');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unable to read PrestaShop database credentials.']);
    exit;
}

// ---------------------------------------------------------------------------
// 3. Establish PDO Connection
// ---------------------------------------------------------------------------
try {
    $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser, $dbPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    header('HTTP/1.0 500 Internal Server Error');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]);
    exit;
}

// ---------------------------------------------------------------------------
// 4. Authenticate via PrestaShop webservice key
// ---------------------------------------------------------------------------
$wsKey = getParam('ws_key', '');
if ($wsKey === '') {
    header('HTTP/1.0 401 Unauthorized');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Missing ws_key parameter.']);
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT `key` FROM `' . $dbPrefix . 'webservice_account` WHERE `key` = :ws_key AND `active` = 1');
    $stmt->execute(['ws_key' => $wsKey]);
    $account = $stmt->fetch();
} catch (PDOException $e) {
    header('HTTP/1.0 500 Internal Server Error');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Webservice authentication query failed: ' . $e->getMessage()]);
    exit;
}

if (!$account) {
    header('HTTP/1.0 401 Unauthorized');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid webservice key.']);
    exit;
}

// ---------------------------------------------------------------------------
// 5. Route Action
// ---------------------------------------------------------------------------
$action = getParam('action', '');

switch ($action) {
    case 'list_downloads':
        handleListDownloads($pdo, $dbPrefix);
        break;

    case 'download':
        handleDownload($pdo, $dbPrefix);
        break;

    case 'pdf':
        handlePdf();
        break;

    default:
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unknown action. Supported: list_downloads, download, pdf.']);
        break;
}

// ---------------------------------------------------------------------------
// 6. Handlers
// ---------------------------------------------------------------------------

/**
 * list_downloads — Returns virtual product download records for a product.
 */
function handleListDownloads(PDO $pdo, string $dbPrefix): void
{
    $productId = (int) getParam('id_product', '0');
    if ($productId <= 0) {
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing or invalid id_product.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT id_product_download, id_product, display_filename, filename,
                   nb_days_accessible, nb_downloadable, date_expiration, active
            FROM `' . $dbPrefix . 'product_download`
            WHERE id_product = :product_id AND active = 1
        ');
        $stmt->execute(['product_id' => $productId]);
        $rows = $stmt->fetchAll();
        
        header('Content-Type: application/json');
        echo json_encode($rows ?: []);
    } catch (PDOException $e) {
        header('HTTP/1.0 500 Internal Server Error');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Database query failed: ' . $e->getMessage()]);
    }
}

/**
 * download — Serves a virtual product file binary.
 */
function handleDownload(PDO $pdo, string $dbPrefix): void
{
    $hash = getParam('hash', '');
    if ($hash === '') {
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing hash parameter.']);
        exit;
    }

    $hash = ltrim($hash, '/\\');
    $filePath = dirname(__FILE__) . '/download/' . $hash;

    if (!file_exists($filePath)) {
        header('HTTP/1.0 404 Not Found');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'File not found.']);
        exit;
    }

    $fileName = $hash;
    try {
        $stmt = $pdo->prepare('
            SELECT display_filename 
            FROM `' . $dbPrefix . 'product_download`
            WHERE filename = :filename LIMIT 1
        ');
        $stmt->execute(['filename' => $hash]);
        $row = $stmt->fetch();
        if ($row && !empty($row['display_filename'])) {
            $fileName = $row['display_filename'];
        }
    } catch (PDOException $e) {
        // Fallback to hash name if DB lookup fails
    }

    $mime = 'application/octet-stream';
    if (function_exists('mime_content_type')) {
        $mime = mime_content_type($filePath) ?: 'application/octet-stream';
    }
    $size = filesize($filePath);

    while (ob_get_level()) {
        ob_end_clean();
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    header('Content-Disposition: attachment; filename="' . addslashes($fileName) . '"');
    header('Cache-Control: private, no-cache');
    header('Pragma: no-cache');
    readfile($filePath);
    exit;
}

/**
 * pdf — Generates and returns an order PDF (requires full PrestaShop bootstrapping).
 */
function handlePdf(): void
{
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);

    $type = getParam('type', '');
    $idOrder = (int) getParam('id_order', '0');

    if ($idOrder <= 0 || !in_array($type, ['invoice', 'delivery'], true)) {
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing or invalid type/id_order parameters.']);
        exit;
    }

    // Bootstrap PrestaShop legacy config only for PDF rendering
    $configPath = dirname(__FILE__) . '/config/config.inc.php';
    if (!file_exists($configPath)) {
        header('HTTP/1.0 500 Internal Server Error');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'PrestaShop configuration file not found. Place this bridge in your PrestaShop root.']);
        exit;
    }

    require_once $configPath;

    $order = new Order($idOrder);
    if (!Validate::isLoadedObject($order)) {
        header('HTTP/1.0 404 Not Found');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Order not found']);
        exit;
    }

    $orderInvoiceList = $order->getInvoicesCollection();
    if (!count($orderInvoiceList)) {
        header('HTTP/1.0 404 Not Found');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'No invoices found for this order']);
        exit;
    }

    while (ob_get_level()) {
        ob_end_clean();
    }

    // Boot Symfony Kernel for PS 1.7 / 8 / 9 so PDF generation doesn't crash
    $kernelPath = dirname(__FILE__) . '/app/AppKernel.php';
    if (file_exists($kernelPath)) {
        require_once $kernelPath;
        $frontKernelPath = dirname(__FILE__) . '/app/FrontKernel.php';
        if (file_exists($frontKernelPath)) {
            require_once $frontKernelPath;
            if (class_exists('FrontKernel')) {
                global $kernel;
                $kernel = new FrontKernel('prod', false);
                $kernel->boot();
            }
        } elseif (class_exists('AppKernel') && !(new ReflectionClass('AppKernel'))->isAbstract()) {
            global $kernel;
            $kernel = new AppKernel('prod', false);
            $kernel->boot();
        }
    }

    try {
        $context = Context::getContext();
        $context->shop = new Shop($order->id_shop);
        $context->language = new Language($order->id_lang);
        $context->currency = new Currency($order->id_currency);
        $context->customer = new Customer($order->id_customer);

        if ($type === 'invoice') {
            $pdf = new PDF($orderInvoiceList, 'Invoice', $context->smarty);
        } else {
            $pdf = new PDF($orderInvoiceList, 'DeliverySlip', $context->smarty);
        }

        $pdf->render(true);
        exit;
    } catch (\Throwable $e) {
        header('HTTP/1.0 500 Internal Server Error');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Exception during PDF generation: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine()]);
        exit;
    }
}
