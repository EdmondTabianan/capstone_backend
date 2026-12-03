<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
$allowedOrigin = getenv('FRONTEND_ORIGIN') ?: ($config['FRONTEND_ORIGIN'] ?? 'http://localhost:3000');

if (($_SERVER['HTTP_ORIGIN'] ?? '') === $allowedOrigin) {
    header("Access-Control-Allow-Origin: {$allowedOrigin}");
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Credentials: true');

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

    $categories = $pdo->query(
        'SELECT category_id AS id, category_name AS name
         FROM categories
         ORDER BY category_name'
    )->fetchAll();
    $respond(200, $categories);
} catch (Throwable $exception) {
    error_log((string) $exception);
    $isProduction = in_array(
        strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
        ['prod', 'production'],
        true
    );
    $respond(500, [
        'error' => $isProduction ? 'Unable to load categories right now.' : $exception->getMessage(),
    ]);
}
