<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
$allowedOrigin = getenv('FRONTEND_ORIGIN') ?: ($config['FRONTEND_ORIGIN'] ?? 'http://localhost:3000');

if (($_SERVER['HTTP_ORIGIN'] ?? '') === $allowedOrigin) {
    header("Access-Control-Allow-Origin: {$allowedOrigin}");
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Credentials: true');

$respond = static function (int $status, $body): never {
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
    require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'connection.php';

    $currentUser = $pdo->prepare(
        'SELECT u.account_status, r.role_name
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         WHERE u.user_id = :user_id'
    );
    $currentUser->execute(['user_id' => $_SESSION['user_id']]);
    $authenticatedUser = $currentUser->fetch();

    if (!$authenticatedUser || $authenticatedUser['account_status'] !== 'Active') {
        $_SESSION = [];
        session_destroy();
        $respond(401, ['error' => 'Authentication required.']);
    }
    if ($authenticatedUser['role_name'] !== 'Admin') {
        $respond(403, ['error' => 'Administrator access required.']);
    }

    $users = $pdo->query(
        'SELECT u.user_id AS id, u.username, u.full_name AS name, u.email,
                r.role_name AS role, u.account_status AS status
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         ORDER BY u.user_id'
    )->fetchAll();

    $respond(200, $users);
} catch (Throwable $exception) {
    error_log((string) $exception);
    $isProduction = in_array(
        strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
        ['prod', 'production'],
        true
    );
    $respond(500, [
        'error' => $isProduction ? 'Unable to load users right now.' : $exception->getMessage(),
    ]);
}
