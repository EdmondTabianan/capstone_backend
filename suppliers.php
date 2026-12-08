<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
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
        'SELECT s.supplier_id, s.supplier_name, s.contact_number, s.address,
                s.notes, s.supplier_status,
                COUNT(b.bale_id) AS bale_count,
                COALESCE(SUM(b.total_cost), 0) AS total_spent
         FROM suppliers s
         LEFT JOIN bales b ON b.supplier_id = s.supplier_id
         GROUP BY s.supplier_id, s.supplier_name, s.contact_number, s.address,
                  s.notes, s.supplier_status
         ORDER BY s.supplier_id'
    )->fetchAll();

    $suppliers = array_map(static function (array $row): array {
        return [
            'id' => (string) $row['supplier_id'],
            'name' => $row['supplier_name'],
            'contact' => $row['contact_number'] ?? '',
            'address' => $row['address'] ?? '',
            'notes' => $row['notes'] ?? '',
            'status' => strtoupper((string) $row['supplier_status']),
            'bales' => (int) $row['bale_count'],
            'spent' => (float) $row['total_spent'],
        ];
    }, $rows);

    $respond(200, $suppliers);
} catch (Throwable $exception) {
    error_log((string) $exception);
    $isProduction = in_array(
        strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
        ['prod', 'production'],
        true
    );
    $respond(500, [
        'error' => $isProduction ? 'Unable to load suppliers right now.' : $exception->getMessage(),
    ]);
}
