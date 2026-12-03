<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$config = @parse_ini_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
$isProduction = in_array(
    strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
    ['prod', 'production'],
    true
);
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');
error_reporting($isProduction ? 0 : E_ALL);

$allowedOrigin = getenv('FRONTEND_ORIGIN') ?: ($config['FRONTEND_ORIGIN'] ?? 'http://localhost:3000');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin === $allowedOrigin) {
    header("Access-Control-Allow-Origin: {$allowedOrigin}");
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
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

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

try {
    $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    $respond(400, ['error' => 'Request body must be valid JSON.']);
}

if (!is_array($input)) {
    $respond(400, ['error' => 'Request body must be a JSON object.']);
}

$identifier = $input['login'] ?? $input['username'] ?? $input['email'] ?? null;
$password = $input['password'] ?? null;
if (!is_string($identifier) || trim($identifier) === '' || !is_string($password) || $password === '') {
    $respond(400, ['error' => 'Login and password are required.']);
}

try {
    require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'connection.php';

    $statement = $pdo->prepare(
        'SELECT u.user_id, u.full_name, u.username, u.email, u.password, u.account_status,
                u.failed_login_attempts, u.locked_until, r.role_name
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         WHERE u.username = :username OR u.email = :email
         LIMIT 1'
    );
    $statement->execute([
        'username' => trim($identifier),
        'email' => trim($identifier),
    ]);
    $user = $statement->fetch();

    if ($user && $user['locked_until'] !== null && strtotime($user['locked_until']) > time()) {
        $respond(401, ['error' => 'Invalid login or password.']);
    }

    if (!$user || !password_verify($password, $user['password'])) {
        if ($user) {
            $failedLogin = $pdo->prepare(
                'UPDATE users
                 SET locked_until = CASE
                     WHEN failed_login_attempts + 1 >= 5 THEN DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)
                     ELSE locked_until
                 END,
                 failed_login_attempts = failed_login_attempts + 1
                 WHERE user_id = :user_id'
            );
            $failedLogin->execute(['user_id' => $user['user_id']]);
        }
        $respond(401, ['error' => 'Invalid login or password.']);
    }

    if ($user['account_status'] !== 'Active') {
        $respond(403, ['error' => 'This account is not active.']);
    }

    $update = $pdo->prepare(
        'UPDATE users
         SET last_login = CURRENT_TIMESTAMP, failed_login_attempts = 0, locked_until = NULL
         WHERE user_id = :user_id'
    );
    $update->execute(['user_id' => $user['user_id']]);

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['user_id'];
    $_SESSION['role'] = $user['role_name'];

    $respond(200, [
        'ok' => true,
        'user' => [
            'id' => (int) $user['user_id'],
            'name' => $user['full_name'],
            'username' => $user['username'],
            'email' => $user['email'],
            'role' => $user['role_name'],
        ],
    ]);
} catch (Throwable $exception) {
    error_log((string) $exception);
    $respond(500, [
        'error' => $isProduction ? 'Unable to process login right now.' : $exception->getMessage(),
    ]);
}