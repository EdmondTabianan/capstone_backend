<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
require __DIR__ . DIRECTORY_SEPARATOR . 'API' . DIRECTORY_SEPARATOR . 'cors.php';
configureApiCors($config);
header('Access-Control-Allow-Methods: GET, OPTIONS');

$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? '';
if ($requestMethod === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($requestMethod !== 'GET') {
    header('Allow: GET, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

$from = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
$to = is_string($_GET['to'] ?? null) ? $_GET['to'] : '';
$isValidDate = static function (string $value): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $value));
    return checkdate($month, $day, $year);
};
if (!$isValidDate($from) || !$isValidDate($to) || $from > $to) {
    $respond(400, ['error' => 'A valid dashboard date range is required.']);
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

    $auth = $pdo->prepare(
        'SELECT u.account_status, r.role_name
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         WHERE u.user_id = :user_id'
    );
    $auth->execute(['user_id' => $_SESSION['user_id']]);
    $authenticatedUser = $auth->fetch();
    if (!$authenticatedUser || $authenticatedUser['account_status'] !== 'Active') {
        $_SESSION = [];
        session_destroy();
        $respond(401, ['error' => 'Authentication required.']);
    }

    $range = ['from_date' => $from, 'to_date' => $to];
    $sales = [];
    $expenses = [];

    if ($authenticatedUser['role_name'] === 'Admin') {
        $salesStatement = $pdo->prepare(
            'SELECT s.sale_id, s.invoice_number, s.sale_date, s.total_items,
                    s.subtotal, s.discount, s.total_amount, s.sale_status,
                    si.sale_item_id, si.product_id, si.quantity, si.unit_price,
                    si.unit_cost, si.subtotal AS item_subtotal,
                    p.product_name, c.category_name
             FROM sales s
             LEFT JOIN sale_items si ON si.sale_id = s.sale_id
             LEFT JOIN products p ON p.product_id = si.product_id
             LEFT JOIN categories c ON c.category_id = p.category_id
             WHERE s.sale_date >= :from_date
               AND s.sale_date < DATE_ADD(:to_date, INTERVAL 1 DAY)
             ORDER BY s.sale_date DESC, s.sale_id DESC, si.sale_item_id'
        );
        $salesStatement->execute([
            'from_date' => $from,
            'to_date' => $to,
        ]);
        foreach ($salesStatement->fetchAll() as $row) {
            $saleId = (int) $row['sale_id'];
            if (!isset($sales[$saleId])) {
                $sales[$saleId] = [
                    'id' => $saleId,
                    'invoiceNumber' => $row['invoice_number'],
                    'date' => $row['sale_date'],
                    'totalItems' => (int) $row['total_items'],
                    'subtotal' => (float) $row['subtotal'],
                    'discount' => (float) $row['discount'],
                    'total' => (float) $row['total_amount'],
                    'status' => $row['sale_status'],
                    'items' => [],
                ];
            }
            if ($row['sale_item_id'] !== null) {
                $sales[$saleId]['items'][] = [
                    'productId' => (int) $row['product_id'],
                    'name' => $row['product_name'] ?? 'Unknown product',
                    'category' => $row['category_name'] ?? 'Uncategorized',
                    'quantity' => (int) $row['quantity'],
                    'unitPrice' => (float) $row['unit_price'],
                    'unitCost' => (float) $row['unit_cost'],
                    'subtotal' => (float) $row['item_subtotal'],
                ];
            }
        }
        $sales = array_values($sales);

        $expenseStatement = $pdo->prepare(
            'SELECT expense_id, expense_name, expense_category, amount,
                    expense_date, description
             FROM expenses
             WHERE expense_date >= :from_date
               AND expense_date <= :to_date
             ORDER BY expense_date DESC, expense_id DESC'
        );
        $expenseStatement->execute([
            'from_date' => $from,
            'to_date' => $to,
        ]);
        $expenses = array_map(static function (array $row): array {
            return [
                'id' => (int) $row['expense_id'],
                'name' => $row['expense_name'],
                'category' => $row['expense_category'],
                'amount' => (float) $row['amount'],
                'date' => $row['expense_date'],
                'description' => $row['description'] ?? '',
            ];
        }, $expenseStatement->fetchAll());
    }

    $productSalesStatement = $pdo->prepare(
        'SELECT si.product_id, p.product_name, c.category_name,
                SUM(si.quantity) AS units_sold
         FROM sale_items si
         INNER JOIN sales s ON s.sale_id = si.sale_id
         INNER JOIN products p ON p.product_id = si.product_id
         LEFT JOIN categories c ON c.category_id = p.category_id
         WHERE s.sale_status = \'Completed\'
           AND s.sale_date >= :from_date
           AND s.sale_date < DATE_ADD(:to_date, INTERVAL 1 DAY)
         GROUP BY si.product_id, p.product_name, c.category_name
         ORDER BY units_sold DESC, p.product_name'
    );
    $productSalesStatement->execute($range);
    $topProducts = array_map(static function (array $row): array {
        return [
            'productId' => (int) $row['product_id'],
            'name' => $row['product_name'],
            'category' => $row['category_name'] ?? 'Uncategorized',
            'unitsSold' => (int) $row['units_sold'],
        ];
    }, $productSalesStatement->fetchAll());

    $activityStatement = $pdo->prepare(
        'SELECT log_id, action, module, description, created_at
         FROM activity_logs
         WHERE created_at >= :from_date
           AND created_at < DATE_ADD(:to_date, INTERVAL 1 DAY)
         ORDER BY created_at DESC, log_id DESC
         LIMIT 50'
    );
    $activityStatement->execute($range);
    $activities = array_map(static function (array $row): array {
        return [
            'id' => (int) $row['log_id'],
            'action' => $row['action'],
            'module' => $row['module'],
            'description' => $row['description'] ?? '',
            'date' => $row['created_at'],
        ];
    }, $activityStatement->fetchAll());

    $respond(200, [
        'sales' => $sales,
        'expenses' => $expenses,
        'topProducts' => $topProducts,
        'activities' => $activities,
    ]);
} catch (Throwable $exception) {
    error_log((string) $exception);
    $isProduction = in_array(
        strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
        ['prod', 'production'],
        true
    );
    $respond(500, [
        'error' => $isProduction
            ? 'Unable to load dashboard reports right now.'
            : $exception->getMessage(),
    ]);
}
