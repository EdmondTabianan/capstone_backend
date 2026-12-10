<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
$isProduction = in_array(
    strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
    ['prod', 'production'],
    true
);
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');
error_reporting($isProduction ? 0 : E_ALL);

require __DIR__ . DIRECTORY_SEPARATOR . 'API' . DIRECTORY_SEPARATOR . 'cors.php';
configureApiCors($config);
header('Access-Control-Allow-Methods: GET, OPTIONS');

$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
if (!isset($_SESSION['user_id'])) {
    $respond(401, ['error' => 'Authentication required.']);
}

try {
    require __DIR__ . DIRECTORY_SEPARATOR . 'connection.php';

    $auth = $pdo->prepare('SELECT account_status FROM users WHERE user_id = :user_id');
    $auth->execute(['user_id' => $_SESSION['user_id']]);
    if ($auth->fetchColumn() !== 'Active') {
        $_SESSION = [];
        session_destroy();
        $respond(401, ['error' => 'Authentication required.']);
    }

    $rows = $pdo->query(
<<<<<<< HEAD
        'SELECT p.product_id, p.category_id, p.product_code, p.barcode, p.product_name,
                p.original_stock, p.stock_quantity, p.sold_quantity,
                p.created_at, p.selling_price,
=======
        'SELECT p.product_id, p.product_code, p.barcode, p.product_name,
                p.original_stock, p.sold_quantity, p.selling_price,
>>>>>>> 5a6259336064d39ada2e6b4dad9058e0c1955357
                c.category_name, ct.type_name,
                source.bale_codes, source.supplier_names
         FROM products p
         LEFT JOIN categories c ON c.category_id = p.category_id
         LEFT JOIN category_types ct ON ct.category_type_id = p.category_type_id
         LEFT JOIN (
             SELECT bi.product_id,
                    GROUP_CONCAT(DISTINCT b.bale_code ORDER BY b.bale_id SEPARATOR ", ") AS bale_codes,
                    GROUP_CONCAT(DISTINCT s.supplier_name ORDER BY s.supplier_name SEPARATOR ", ") AS supplier_names
             FROM bale_items bi
             INNER JOIN bales b ON b.bale_id = bi.bale_id
             LEFT JOIN suppliers s ON s.supplier_id = b.supplier_id
             GROUP BY bi.product_id
         ) source ON source.product_id = p.product_id
         ORDER BY p.product_id'
    )->fetchAll();

    $products = array_map(static function (array $row): array {
        return [
            'id' => (int) $row['product_id'],
<<<<<<< HEAD
            'categoryId' => $row['category_id'] === null ? null : (int) $row['category_id'],
=======
>>>>>>> 5a6259336064d39ada2e6b4dad9058e0c1955357
            'productCode' => $row['product_code'],
            'barcode' => $row['barcode'],
            'type' => $row['product_name'],
            'category' => strtoupper($row['category_name'] ?? 'UNCATEGORIZED'),
            'categoryType' => $row['type_name'] ?? '',
            'price' => (float) $row['selling_price'],
            'stocks' => (int) $row['original_stock'],
<<<<<<< HEAD
            'currentStock' => (int) $row['stock_quantity'],
            'sold' => (int) $row['sold_quantity'],
            'createdAt' => $row['created_at'],
=======
            'sold' => (int) $row['sold_quantity'],
>>>>>>> 5a6259336064d39ada2e6b4dad9058e0c1955357
            'baleId' => $row['bale_codes'] ?? '',
            'supplier' => $row['supplier_names'] ?? '',
        ];
    }, $rows);

    $respond(200, $products);
} catch (Throwable $exception) {
    error_log((string) $exception);
    $respond(500, [
        'error' => $isProduction ? 'Unable to load products right now.' : $exception->getMessage(),
    ]);
}
