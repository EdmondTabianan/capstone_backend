
<?php
declare(strict_types=1);

require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

$config = @parse_ini_file(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env',
    false,
    INI_SCANNER_RAW
) ?: [];

$isProduction = in_array(
    strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
    ['prod', 'production'],
    true
);

$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

// Allow GET only
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

// Start session
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

// Authentication
if (!isset($_SESSION['user_id'])) {
    $respond(401, ['error' => 'Authentication required.']);
}

try {
    $auth = $pdo->prepare(
        'SELECT account_status FROM users WHERE user_id = :user_id'
    );

    $auth->execute([
        'user_id' => $_SESSION['user_id']
    ]);

    if ($auth->fetchColumn() !== 'Active') {
        $_SESSION = [];
        session_destroy();

        $respond(401, ['error' => 'Authentication required.']);
    }

    // Retrieve categories
    $categories = $pdo->query(
        'SELECT
            category_id AS id,
            category_name AS name
         FROM categories
         ORDER BY category_name'
    )->fetchAll(PDO::FETCH_ASSOC);

    $respond(200, $categories);

} catch (Throwable $exception) {
    error_log((string) $exception);

    $respond(500, [
        'error' => $isProduction
            ? 'Unable to load categories right now.'
            : $exception->getMessage()
    ]);
}
