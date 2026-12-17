
<?php
declare(strict_types=1);

require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

$respond = static function (int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
};

// Allow GET requests only
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

// Configure session
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

// Check authentication
if (!isset($_SESSION['user_id'])) {
    $respond(401, ['error' => 'Authentication required.']);
}

try {
    $stmt = $pdo->query("
        SELECT *
        FROM bales
        ORDER BY bale_id DESC
    ");

    $bales = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $respond(200, $bales);

} catch (Throwable $e) {
    error_log((string) $e);

    $respond(500, [
        'error' => 'Unable to retrieve bale records.'
    ]);
}
