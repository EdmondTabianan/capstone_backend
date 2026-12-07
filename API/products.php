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

ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');
error_reporting($isProduction ? 0 : E_ALL);