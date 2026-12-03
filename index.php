<?php
declare(strict_types=1);

$config = parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
$environment = strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development'));
$isProduction = in_array($environment, ['prod', 'production'], true);

ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');
error_reporting($isProduction ? 0 : E_ALL);
header('Content-Type: application/json; charset=utf-8');

try {
    require __DIR__ . DIRECTORY_SEPARATOR . 'connection.php';
    $pdo->query('SELECT 1');

    echo json_encode(['status' => 'ok']);
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(500);

    echo json_encode([
        'status' => 'error',
        'message' => $isProduction ? 'Service unavailable.' : $exception->getMessage(),
    ]);
}
