<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
require __DIR__ . DIRECTORY_SEPARATOR . 'cors.php';
configureApiCors($config);
<<<<<<< HEAD
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
=======
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
>>>>>>> 5a6259336064d39ada2e6b4dad9058e0c1955357

$respond = static function (int $status, $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
<<<<<<< HEAD
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST', 'PUT'], true)) {
    header('Allow: GET, POST, PUT, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['POST', 'PUT'], true)) {
=======
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
    header('Allow: GET, POST, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
>>>>>>> 5a6259336064d39ada2e6b4dad9058e0c1955357
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($contentType !== 'application/json') {
        $respond(415, ['error' => 'Content-Type must be application/json.']);
    }

    try {
        $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        $respond(400, ['error' => 'Request body must be valid JSON.']);
    }
    if (!is_array($input)) {
        $respond(400, ['error' => 'Request body must be a JSON object.']);
    }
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

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $name = trim(is_string($input['name'] ?? null) ? $input['name'] : '');
        $username = trim(is_string($input['username'] ?? null) ? $input['username'] : '');
        $email = trim(is_string($input['email'] ?? null) ? $input['email'] : '');
        $password = $input['password'] ?? null;
        $role = trim(is_string($input['role'] ?? null) ? $input['role'] : 'Staff');

        if ($name === '' || $username === '' || $email === '' || !is_string($password) || $password === '') {
            $respond(400, ['error' => 'Name, username, email, and password are required.']);
        }
        if (strlen($name) > 100 || strlen($username) > 50 || strlen($email) > 150) {
            $respond(400, ['error' => 'Name, username, or email exceeds the allowed length.']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $respond(400, ['error' => 'Enter a valid email address.']);
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            $respond(400, ['error' => 'Password must be between 8 and 72 bytes.']);
        }

        $roleStatement = $pdo->prepare('SELECT role_id FROM roles WHERE role_name = :role');
        $roleStatement->execute(['role' => $role]);
        $roleId = $roleStatement->fetchColumn();
        if ($roleId === false) {
            $respond(400, ['error' => 'Selected role is not available.']);
        }

        $duplicate = $pdo->prepare(
            'SELECT username, email FROM users WHERE username = :username OR email = :email LIMIT 1'
        );
        $duplicate->execute(['username' => $username, 'email' => $email]);
        $existing = $duplicate->fetch();
        if ($existing) {
            $respond(409, ['error' => 'That username or email address is already in use.']);
        }

        try {
            $insert = $pdo->prepare(
                'INSERT INTO users (role_id, full_name, username, email, password, account_status)
                 VALUES (:role_id, :full_name, :username, :email, :password, :account_status)'
            );
            $insert->execute([
                'role_id' => $roleId,
                'full_name' => $name,
                'username' => $username,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'account_status' => 'Active',
            ]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[0] ?? $exception->getCode()) === '23000') {
                $respond(409, ['error' => 'That username or email address is already in use.']);
            }
            throw $exception;
        }

        $respond(201, [
            'user' => [
                'id' => (int) $pdo->lastInsertId(),
                'username' => $username,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'status' => 'Active',
            ],
        ]);
    }

<<<<<<< HEAD
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'PUT') {
        $userId = filter_var(
            $input['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($userId === false) {
            $respond(400, ['error' => 'A valid account ID is required.']);
        }

        $accountStatement = $pdo->prepare(
            'SELECT u.user_id AS id, u.username, u.full_name AS name, u.email,
                    u.account_status AS status, r.role_name AS role
             FROM users u
             INNER JOIN roles r ON r.role_id = u.role_id
             WHERE u.user_id = :user_id'
        );
        $accountStatement->execute(['user_id' => $userId]);
        $account = $accountStatement->fetch();
        if (!$account) {
            $respond(404, ['error' => 'Account not found.']);
        }

        if (array_key_exists('status', $input)) {
            $status = $input['status'];
            if (!in_array($status, ['Active', 'Inactive'], true)) {
                $respond(400, ['error' => 'Status must be Active or Inactive.']);
            }
            if ($status === 'Inactive' && (int) $userId === (int) $_SESSION['user_id']) {
                $respond(409, ['error' => 'You cannot suspend your own account.']);
            }
            if (
                $status === 'Inactive'
                && $account['status'] === 'Active'
                && $account['role'] === 'Admin'
            ) {
                $activeAdmins = (int) $pdo->query(
                    "SELECT COUNT(*)
                     FROM users u
                     INNER JOIN roles r ON r.role_id = u.role_id
                     WHERE r.role_name = 'Admin' AND u.account_status = 'Active'"
                )->fetchColumn();
                if ($activeAdmins <= 1) {
                    $respond(409, ['error' => 'The last active administrator cannot be suspended.']);
                }
            }

            $updateStatus = $pdo->prepare(
                'UPDATE users SET account_status = :status WHERE user_id = :user_id'
            );
            $updateStatus->execute(['status' => $status, 'user_id' => $userId]);
            $account['status'] = $status;
        } else {
            $name = trim(is_string($input['name'] ?? null) ? $input['name'] : '');
            $username = trim(is_string($input['username'] ?? null) ? $input['username'] : '');
            $email = trim(is_string($input['email'] ?? null) ? $input['email'] : '');
            $role = trim(is_string($input['role'] ?? null) ? $input['role'] : '');

            if ($name === '' || $username === '' || $email === '' || $role === '') {
                $respond(400, ['error' => 'Name, username, email, and role are required.']);
            }
            if (strlen($name) > 100 || strlen($username) > 50 || strlen($email) > 150) {
                $respond(400, ['error' => 'Name, username, or email exceeds the allowed length.']);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $respond(400, ['error' => 'Enter a valid email address.']);
            }
            if ((int) $userId === (int) $_SESSION['user_id'] && $role !== $account['role']) {
                $respond(409, ['error' => 'You cannot change your own account role.']);
            }

            $roleStatement = $pdo->prepare('SELECT role_id FROM roles WHERE role_name = :role');
            $roleStatement->execute(['role' => $role]);
            $roleId = $roleStatement->fetchColumn();
            if ($roleId === false) {
                $respond(400, ['error' => 'Selected role is not available.']);
            }

            $duplicate = $pdo->prepare(
                'SELECT user_id FROM users
                 WHERE (username = :username OR email = :email) AND user_id <> :user_id
                 LIMIT 1'
            );
            $duplicate->execute([
                'username' => $username,
                'email' => $email,
                'user_id' => $userId,
            ]);
            if ($duplicate->fetch()) {
                $respond(409, ['error' => 'That username or email address is already in use.']);
            }

            if (
                $role !== 'Admin'
                && $account['role'] === 'Admin'
                && $account['status'] === 'Active'
            ) {
                $activeAdmins = (int) $pdo->query(
                    "SELECT COUNT(*)
                     FROM users u
                     INNER JOIN roles r ON r.role_id = u.role_id
                     WHERE r.role_name = 'Admin' AND u.account_status = 'Active'"
                )->fetchColumn();
                if ($activeAdmins <= 1) {
                    $respond(409, ['error' => 'The last active administrator cannot be changed to Staff.']);
                }
            }

            $updateAccount = $pdo->prepare(
                'UPDATE users
                 SET full_name = :name, username = :username, email = :email, role_id = :role_id
                 WHERE user_id = :user_id'
            );
            $updateAccount->execute([
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'role_id' => $roleId,
                'user_id' => $userId,
            ]);
            $account['name'] = $name;
            $account['username'] = $username;
            $account['email'] = $email;
            $account['role'] = $role;
        }

        $account['id'] = (int) $account['id'];
        $respond(200, ['user' => $account]);
    }

=======
>>>>>>> 5a6259336064d39ada2e6b4dad9058e0c1955357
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
