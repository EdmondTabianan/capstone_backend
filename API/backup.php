<?php
declare(strict_types=1);

/**
 * Admin-only database backup and restore.
 *
 *   GET  backup.php                      -> downloads leslys-backup-YYYYMMDD-HHMMSS.json
 *   POST backup.php (multipart/form-data)
 *        file    = a backup file made by GET
 *        confirm = RESTORE
 *
 * The backup is plain JSON built from SHOW CREATE TABLE and SELECT *, so it does not
 * depend on the table list or column names. Restore replaces the rows of every table in
 * the file inside one transaction (all or nothing). It never drops a table, and it saves
 * a snapshot of the current data to backups/ first.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$config = @parse_ini_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
require __DIR__ . DIRECTORY_SEPARATOR . 'cors.php';
configureApiCors($config);
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

const BACKUP_FORMAT = 'leslys-backup';
const BACKUP_VERSION = 1;
const BACKUP_MAX_UPLOAD_BYTES = 32 * 1024 * 1024;
const BACKUP_KEEP_SNAPSHOTS = 5;

$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST, OPTIONS');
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
$sessionUserId = $_SESSION['user_id'];
// Release the session lock so a long backup does not block the rest of the app.
session_write_close();

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Quote a table or column name. Names come from the database or an uploaded file. */
function backupQuote(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

/** array_is_list() needs PHP 8.1; XAMPP installs on PHP 8.0 do not have it. */
function backupIsList(array $value): bool
{
    return $value === [] || array_keys($value) === range(0, count($value) - 1);
}

function backupValidName(mixed $name): bool
{
    return is_string($name) && $name !== '' && strlen($name) <= 64
        && preg_match('/[\x00-\x1f`]/', $name) !== 1;
}

/** @return list<string> */
function backupBaseTables(PDO $pdo): array
{
    $tables = [];
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $row) {
        $tables[] = (string) $row[0];
    }
    sort($tables, SORT_STRING);
    return $tables;
}

function backupEncodeValue(mixed $value): mixed
{
    if ($value === null || is_int($value) || is_float($value)) {
        return $value;
    }
    $value = (string) $value;
    if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
        return $value;
    }
    return ['b64' => base64_encode($value)];
}

function backupJson(mixed $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($json === false) {
        throw new RuntimeException('Unable to encode backup data.');
    }
    return $json;
}

/**
 * Streams the whole database as JSON through $write. Uses one consistent snapshot so the
 * file is a single point in time, and UTC so TIMESTAMP columns restore to the same instant.
 *
 * @param callable(string): void $write
 * @return array{tables:int, rows:int}
 */
function backupExport(PDO $pdo, array $tables, callable $write): array
{
    $pdo->exec("SET SESSION time_zone = '+00:00'");
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    $totalRows = 0;
    try {
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $write('{"format":' . backupJson(BACKUP_FORMAT)
            . ',"version":' . BACKUP_VERSION
            . ',"database":' . backupJson($database)
            . ',"created":' . backupJson(gmdate('c'))
            . ',"time_zone":"+00:00","tables":{');

        $firstTable = true;
        foreach ($tables as $table) {
            $quoted = backupQuote($table);
            $create = (string) $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM)[1];
            $columns = [];
            $selects = [];
            foreach ($pdo->query('SHOW COLUMNS FROM ' . $quoted)->fetchAll() as $info) {
                $field = (string) $info['Field'];
                $columns[] = $field;
                // BIT values come back as raw bytes; export them as plain numbers instead.
                $selects[] = stripos((string) $info['Type'], 'bit') === 0
                    ? 'CAST(' . backupQuote($field) . ' AS UNSIGNED) AS ' . backupQuote($field)
                    : backupQuote($field);
            }

            $write(($firstTable ? '' : ',') . backupJson($table)
                . ':{"create":' . backupJson($create)
                . ',"columns":' . backupJson($columns) . ',"rows":[');
            $firstTable = false;

            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $statement = $pdo->query('SELECT ' . implode(', ', $selects) . ' FROM ' . $quoted);
            $count = 0;
            $chunk = '';
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $chunk .= ($count > 0 ? ',' : '') . backupJson(array_map('backupEncodeValue', $row));
                $count++;
                if ($count % 100 === 0) {
                    $write($chunk);
                    $chunk = '';
                }
            }
            $statement->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

            $write($chunk . '],"row_count":' . $count . '}');
            $totalRows += $count;
        }
        $write('},"complete":true}');
    } finally {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        try {
            $pdo->exec('COMMIT');
        } catch (Throwable $ignored) {
        }
    }

    return ['tables' => count($tables), 'rows' => $totalRows];
}

function backupSnapshotDir(): string
{
    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the backups folder.');
    }
    $htaccess = $directory . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "Options -Indexes\nRequire all denied\n");
    }
    if (!is_writable($directory)) {
        throw new RuntimeException('The backups folder is not writable.');
    }
    return $directory;
}

/** Saves the current database before a restore. Returns the file name. */
function backupWriteSnapshot(PDO $pdo, array $tables): string
{
    $directory = backupSnapshotDir();
    $name = 'pre-restore-' . date('Ymd-His') . '.json';
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    $handle = @fopen($path, 'wb');
    if ($handle === false) {
        throw new RuntimeException('Unable to write the pre-restore snapshot.');
    }
    try {
        backupExport($pdo, $tables, static function (string $chunk) use ($handle, $path): void {
            if (fwrite($handle, $chunk) === false) {
                throw new RuntimeException('Unable to write the pre-restore snapshot (disk full?).');
            }
        });
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($path);
        throw $exception;
    }
    fclose($handle);

    $snapshots = glob($directory . DIRECTORY_SEPARATOR . 'pre-restore-*.json') ?: [];
    rsort($snapshots, SORT_STRING);
    foreach (array_slice($snapshots, BACKUP_KEEP_SNAPSHOTS) as $old) {
        @unlink($old);
    }
    return $name;
}

/**
 * Columns a restore may write to. Generated (virtual/stored) columns are computed by the
 * database, so they are exported but never inserted.
 *
 * @return array<string, string> column name => column type
 */
function backupInsertableColumns(PDO $pdo, string $table): array
{
    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM ' . backupQuote($table))->fetchAll() as $info) {
        if (stripos((string) ($info['Extra'] ?? ''), 'GENERATED') === false) {
            $columns[(string) $info['Field']] = (string) $info['Type'];
        }
    }
    return $columns;
}

function backupDecodeValue(mixed $value): mixed
{
    if (is_array($value)) {
        $decoded = isset($value['b64']) && is_string($value['b64']) ? base64_decode($value['b64'], true) : false;
        if ($decoded === false) {
            throw new InvalidArgumentException('The backup file contains an invalid binary value.');
        }
        return $decoded;
    }
    if ($value !== null && !is_scalar($value)) {
        throw new InvalidArgumentException('The backup file contains an invalid value.');
    }
    return is_bool($value) ? (int) $value : $value;
}

// ---------------------------------------------------------------------------
// Authorization and database
// ---------------------------------------------------------------------------

try {
    require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'connection.php';

    $currentUser = $pdo->prepare(
        'SELECT u.account_status, r.role_name
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         WHERE u.user_id = :user_id'
    );
    $currentUser->execute(['user_id' => $sessionUserId]);
    $authenticatedUser = $currentUser->fetch();

    if (!$authenticatedUser || $authenticatedUser['account_status'] !== 'Active') {
        $respond(401, ['error' => 'Authentication required.']);
    }
    if ($authenticatedUser['role_name'] !== 'Admin') {
        $respond(403, ['error' => 'Administrator access required.']);
    }
} catch (Throwable $exception) {
    error_log('backup.php auth: ' . $exception->getMessage());
    $respond(500, ['error' => 'Unable to verify your account.']);
}

@set_time_limit(0);
@ini_set('memory_limit', '512M');
@ini_set('serialize_precision', '-1');

// ---------------------------------------------------------------------------
// GET: download a backup
// ---------------------------------------------------------------------------

if ($method === 'GET') {
    try {
        $tables = backupBaseTables($pdo);
        foreach ($tables as $table) {
            if (!backupValidName($table)) {
                throw new RuntimeException('A table name cannot be backed up.');
            }
        }
    } catch (Throwable $exception) {
        error_log('backup.php list: ' . $exception->getMessage());
        $respond(500, ['error' => 'Unable to read the database.']);
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    @ini_set('zlib.output_compression', '0');
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="leslys-backup-' . date('Ymd-His') . '.json"');
    header('X-Content-Type-Options: nosniff');

    $written = 0;
    try {
        backupExport($pdo, $tables, static function (string $chunk) use (&$written): void {
            echo $chunk;
            $written++;
            if ($written % 20 === 0) {
                flush();
            }
        });
    } catch (Throwable $exception) {
        // Headers are already sent; the file will be incomplete JSON and restore will refuse it.
        error_log('backup.php export: ' . $exception->getMessage());
    }
    exit;
}

// ---------------------------------------------------------------------------
// POST: restore from an uploaded backup
// ---------------------------------------------------------------------------

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 0 && $_FILES === [] && $_POST === []) {
    $respond(413, ['error' => 'The file is larger than the server allows (check post_max_size and upload_max_filesize in php.ini).']);
}
if (($_POST['confirm'] ?? '') !== 'RESTORE') {
    $respond(400, ['error' => 'Type RESTORE to confirm.']);
}
$upload = $_FILES['file'] ?? null;
if (!is_array($upload) || !is_string($upload['tmp_name'] ?? null)) {
    $respond(400, ['error' => 'Choose a backup file.']);
}
$uploadError = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
    $respond(413, ['error' => 'The file is larger than the server allows (check upload_max_filesize in php.ini).']);
}
if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
    $respond(400, ['error' => 'The file could not be uploaded. Please try again.']);
}
if ((int) ($upload['size'] ?? 0) > BACKUP_MAX_UPLOAD_BYTES) {
    $respond(413, ['error' => 'The backup file is larger than 32 MB.']);
}

try {
    $backup = json_decode((string) file_get_contents($upload['tmp_name']), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    $respond(422, ['error' => 'This is not a valid backup file (it may be incomplete).']);
}
if (
    !is_array($backup)
    || ($backup['format'] ?? null) !== BACKUP_FORMAT
    || ($backup['version'] ?? null) !== BACKUP_VERSION
    || ($backup['complete'] ?? null) !== true
    || !is_array($backup['tables'] ?? null)
    || $backup['tables'] === []
) {
    $respond(422, ['error' => 'This file is not a Lesly\'s backup, or it is from an unsupported version.']);
}

$snapshotName = null;
$tablesCreated = [];
$transactionOpen = false;

try {
    $existingTables = backupBaseTables($pdo);
    $existingLookup = array_flip($existingTables);

    // 1. Validate everything before changing anything.
    $plans = [];
    foreach ($backup['tables'] as $table => $entry) {
        $table = (string) $table;
        if (!backupValidName($table) || !is_array($entry)) {
            $respond(422, ['error' => 'The backup contains an invalid table name.']);
        }
        $columns = $entry['columns'] ?? null;
        $rows = $entry['rows'] ?? null;
        $create = $entry['create'] ?? null;
        if (!is_array($columns) || !backupIsList($columns) || !is_array($rows) || !backupIsList($rows) || !is_string($create)) {
            $respond(422, ['error' => "Table {$table} in the backup is malformed."]);
        }
        foreach ($columns as $column) {
            if (!backupValidName($column)) {
                $respond(422, ['error' => "Table {$table} has an invalid column name."]);
            }
        }
        foreach ($rows as $rowIndex => $row) {
            if (!is_array($row) || !backupIsList($row) || count($row) !== count($columns)) {
                $respond(422, ['error' => "Table {$table}, row " . ($rowIndex + 1) . ' does not match its columns.']);
            }
        }
        if (isset($entry['row_count']) && (int) $entry['row_count'] !== count($rows)) {
            $respond(422, ['error' => "Table {$table} is incomplete in the backup file."]);
        }
        if (!isset($existingLookup[$table]) && !str_starts_with($create, 'CREATE TABLE ' . backupQuote($table) . ' (')) {
            $respond(422, ['error' => "Table {$table} is missing and the backup has no usable definition for it."]);
        }
        $plans[$table] = ['create' => $create, 'columns' => $columns, 'rows' => $rows];
    }

    foreach ($plans as $table => $plan) {
        if (!isset($existingLookup[$table])) {
            continue;
        }
        $all = [];
        foreach ($pdo->query('SHOW COLUMNS FROM ' . backupQuote((string) $table))->fetchAll() as $columnInfo) {
            $all[(string) $columnInfo['Field']] = true;
        }
        $unknown = array_values(array_filter($plan['columns'], static fn (string $c): bool => !isset($all[$c])));
        if ($unknown !== []) {
            $respond(422, ['error' => "Table {$table} no longer has these columns: " . implode(', ', $unknown) . '. This backup is from a different database design.']);
        }
    }

    // 2. Safety net: save the current data first. If this fails, nothing is touched.
    $snapshotName = backupWriteSnapshot($pdo, $existingTables);

    // 3. Create tables that do not exist yet (DDL commits, so it happens before the transaction).
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $pdo->setAttribute(PDO::MYSQL_ATTR_MULTI_STATEMENTS, false);
    } catch (Throwable $ignored) {
    }
    foreach ($plans as $table => $plan) {
        if (!isset($existingLookup[$table])) {
            $pdo->exec($plan['create']);
            $tablesCreated[] = $table;
        }
    }

    // 4. Replace rows, all or nothing.
    $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
    $pdo->exec("SET SESSION time_zone = '+00:00'");
    $pdo->beginTransaction();
    $transactionOpen = true;

    // Empty every table first. A second pass clears rows that delete-triggers may have written.
    for ($pass = 0; $pass < 2; $pass++) {
        foreach (array_keys($plans) as $table) {
            $pdo->exec('DELETE FROM ' . backupQuote((string) $table));
        }
    }

    $totalRows = 0;
    foreach ($plans as $table => $plan) {
        $table = (string) $table;
        $quoted = backupQuote($table);

        $insertable = backupInsertableColumns($pdo, $table);
        $keep = [];
        $placeholders = [];
        foreach ($plan['columns'] as $index => $column) {
            if (isset($insertable[$column])) {
                $keep[$index] = $column;
                // BIT columns take a number, not a byte string.
                $placeholders[$index] = stripos($insertable[$column], 'bit') === 0 ? 'CAST(? AS UNSIGNED)' : '?';
            }
        }
        if ($plan['rows'] === [] || $keep === []) {
            continue;
        }
        $insert = $pdo->prepare(
            'INSERT INTO ' . $quoted
            . ' (' . implode(', ', array_map('backupQuote', $keep)) . ') VALUES ('
            . implode(', ', $placeholders) . ')'
        );
        foreach ($plan['rows'] as $row) {
            $values = [];
            foreach ($keep as $index => $column) {
                $values[] = backupDecodeValue($row[$index]);
            }
            $insert->execute($values);
        }
        $totalRows += count($plan['rows']);
    }

    // Verify every table last, so a trigger that changed another table is caught too.
    foreach ($plans as $table => $plan) {
        $stored = (int) $pdo->query('SELECT COUNT(*) FROM ' . backupQuote((string) $table))->fetchColumn();
        if ($stored !== count($plan['rows'])) {
            throw new RuntimeException("Row count check failed for {$table}: expected " . count($plan['rows']) . ", found {$stored}. A database trigger may have changed it.");
        }
    }

    $pdo->commit();
    $transactionOpen = false;
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
} catch (Throwable $exception) {
    if ($transactionOpen && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $ignored) {
    }
    error_log('backup.php restore: ' . $exception->getMessage());
    // Admin-only endpoint, so the real reason is shown; otherwise a failure cannot be diagnosed.
    $detail = ' [' . get_class($exception) . '] ' . substr($exception->getMessage(), 0, 300);
    $created = $tablesCreated === [] ? '' : ' Tables created during this attempt: ' . implode(', ', $tablesCreated) . ' (they are empty).';
    $respond(500, ['error' => 'Restore failed and your existing data was not changed.' . $detail . $created]);
}

// 5. Report. The signed-in admin may not exist in an older backup.
$sessionStillValid = false;
try {
    $check = $pdo->prepare(
        "SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.role_id = u.role_id
         WHERE u.user_id = :id AND u.account_status = 'Active' AND r.role_name = 'Admin'"
    );
    $check->execute(['id' => $sessionUserId]);
    $sessionStillValid = (int) $check->fetchColumn() === 1;
} catch (Throwable $ignored) {
}

$respond(200, [
    'ok' => true,
    'tables_restored' => count($plans),
    'rows_restored' => $totalRows,
    'tables_created' => $tablesCreated,
    'tables_not_in_backup' => array_values(array_diff($existingTables, array_keys($plans))),
    'snapshot' => $snapshotName,
    'backup_created' => is_string($backup['created'] ?? null) ? $backup['created'] : null,
    'session_valid' => $sessionStillValid,
]);