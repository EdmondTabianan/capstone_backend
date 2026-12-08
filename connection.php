<?php
declare(strict_types=1);

$config = parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW);
if ($config === false) {
    throw new RuntimeException('Unable to read backend .env configuration.');
}

foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET'] as $key) {
    $value = getenv($key);
    if ($value !== false) {
        $config[$key] = $value;
    }
}

foreach (['DB_HOST', 'DB_NAME', 'DB_USER'] as $key) {
    if (empty($config[$key])) {
        throw new RuntimeException("Missing {$key} in backend configuration.");
    }
}

$port = $config['DB_PORT'] ?? '3306';
$charset = $config['DB_CHARSET'] ?? 'utf8mb4';
if (!ctype_digit((string) $port) || (int) $port < 1 || (int) $port > 65535) {
    throw new RuntimeException('DB_PORT must be a valid TCP port number.');
}
if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
    throw new RuntimeException('DB_CHARSET contains invalid characters.');
}

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $config['DB_HOST'],
    (int) $port,
    $config['DB_NAME'],
    $charset
);

$pdo = new PDO($dsn, $config['DB_USER'], $config['DB_PASS'] ?? '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
