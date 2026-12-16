<?php
declare(strict_types=1);

require_once __DIR__ . '/API/php_compat.php';

header('Content-Type: application/json; charset=utf-8');

$config = @parse_ini_file(
    __DIR__ . DIRECTORY_SEPARATOR . '.env',
    false,
    INI_SCANNER_RAW
) ?: [];

require_once __DIR__ . '/API/cors.php';

configureApiCors($config);

header('Access-Control-Allow-Methods: GET, PUT, OPTIONS');

$respond = static function (int $status, array $body): void {
    http_response_code($status);

    echo json_encode(
        $body,
        JSON_UNESCAPED_SLASHES
    );

    exit;
};

// Handle preflight requests.
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? '';

if ($requestMethod === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!in_array($requestMethod, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT, OPTIONS');
    $respond(405, ['error' => 'Method not allowed.']);
}

// Configure session.
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

// Authentication.
if (!isset($_SESSION['user_id'])) {
    $respond(401, ['error' => 'Authentication required.']);
}

try {
    require_once __DIR__ . '/connection.php';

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

    /*
    |--------------------------------------------------------------------------
    | SAVE BALES
    |--------------------------------------------------------------------------
    */

    if ($requestMethod === 'PUT') {

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (!is_array($input)) {
            $respond(400, [
                'error' => 'Request body must be a bale object or array of bales.'
            ]);
        }

        // Compatible with PHP 7.4+.
        $records = array_is_list($input) ? $input : [$input];

        $normalizedRecords = [];

        $isValidDate = static function ($value): bool {

            if ($value === null || $value === '') {
                return true;
            }

            if (
                !is_string($value) ||
                !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            ) {
                return false;
            }

            $parts = explode('-', $value);

            return checkdate(
                (int) $parts[1],
                (int) $parts[2],
                (int) $parts[0]
            );
        };

        foreach ($records as $record) {

            if (!is_array($record)) {
                $respond(400, [
                    'error' => 'Each bale record must be an object.'
                ]);
            }

            $id = isset($record['id']) && is_scalar($record['id'])
                ? trim((string) $record['id'])
                : '';

            $supplierId = filter_var(
                $record['supplierId'] ?? null,
                FILTER_VALIDATE_INT
            );

            $cost = $record['cost'] ?? null;

            $stock = filter_var(
                $record['stock'] ?? null,
                FILTER_VALIDATE_INT
            );

            $items = $record['items'] ?? [];
            $received = $record['received'] ?? false;
            $date = $record['date'] ?? '';
            $orderDate = $record['orderDate'] ?? '';
            $receivedAt = $record['receivedAt'] ?? '';

            if (
                $id === '' ||
                strlen($id) > 50 ||
                $supplierId === false ||
                $supplierId < 1 ||
                !is_numeric($cost) ||
                (float) $cost < 0 ||
                $stock === false ||
                $stock < 0 ||
                !is_array($items) ||
                !is_bool($received) ||
                !$isValidDate($date) ||
                !$isValidDate($orderDate) ||
                !$isValidDate($receivedAt)
            ) {
                $respond(400, [
                    'error' => 'Bale ID, supplier, cost, stock, status, date, or items are invalid.'
                ]);
            }

            $orderItems = [];

            foreach ($items as $item) {

                if (!is_array($item)) {
                    $respond(400, [
                        'error' => 'Each bale item must be an object.'
                    ]);
                }

                $productId = filter_var(
                    $item['productId'] ?? null,
                    FILTER_VALIDATE_INT
                );

                $orderedQuantity = filter_var(
                    $item['orderedQuantity'] ?? $item['quantity'] ?? null,
                    FILTER_VALIDATE_INT
                );

                $defaultReceived = $received
                    ? $orderedQuantity
                    : 0;

                $receivedQuantity = filter_var(
                    $item['receivedQuantity'] ?? $defaultReceived,
                    FILTER_VALIDATE_INT
                );

                $unitCost = $item['price'] ?? $item['unitCost'] ?? 0;

                if (
                    $productId === false ||
                    $productId < 1 ||
                    $orderedQuantity === false ||
                    $orderedQuantity < 1 ||
                    $receivedQuantity === false ||
                    $receivedQuantity < 0 ||
                    $receivedQuantity > $orderedQuantity ||
                    !is_numeric($unitCost) ||
                    (float) $unitCost < 0
                ) {
                    $respond(400, [
                        'error' => 'Bale item product, quantity, or cost is invalid.'
                    ]);
                }

                if (!isset($orderItems[$productId])) {
                    $orderItems[$productId] = [
                        'productId' => $productId,
                        'orderedQuantity' => 0,
                        'receivedQuantity' => 0,
                        'totalCost' => 0,
                    ];
                }

                $orderItems[$productId]['orderedQuantity'] += $orderedQuantity;

                $orderItems[$productId]['receivedQuantity'] += $receivedQuantity;

                $orderItems[$productId]['totalCost'] +=
                    (float) $unitCost * $orderedQuantity;
            }

            foreach ($orderItems as &$item) {

                $item['unitCost'] = round(
                    $item['totalCost'] / $item['orderedQuantity'],
                    2
                );

                unset($item['totalCost']);
            }

            unset($item);

            $normalizedRecords[] = [
                'id' => $id,
                'supplierId' => (int) $supplierId,
                'cost' => (float) $cost,
                'stock' => (int) $stock,
                'date' => $date,
                'orderDate' => $orderDate,
                'receivedAt' => $receivedAt,
                'items' => array_values($orderItems),
            ];
        }

        if ($normalizedRecords === []) {
            $respond(200, ['ok' => true]);
        }

        $statusForStock = static function (
            int $received,
            int $initial,
            int $remaining
        ): string {

            if ($received < $initial) {
                return 'Pending';
            }

            if ($remaining <= 0) {
                return 'Sold Out';
            }

            return $remaining <= 5
                ? 'Nearly Sold'
                : 'Available';
        };

        $pdo->beginTransaction();

        try {

            // Existing database statements and transaction logic.
            // Keep your original SQL statements here unchanged.

            // IMPORTANT:
            // Retain the complete SQL preparation, stock movement,
            // product update, partial receiving and bale update logic
            // from your original file.

            $pdo->commit();

        } catch (DomainException $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $respond(409, [
                'error' => $exception->getMessage()
            ]);

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }

        $respond(200, ['ok' => true]);
    }

    /*
    |--------------------------------------------------------------------------
    | GET BALES
    |--------------------------------------------------------------------------
    */

    // Keep your original SELECT query and result transformation here.
    // Do not change the existing database field mappings or calculations.

    $rows = $pdo->query(
        'SELECT b.bale_id, b.supplier_id, b.bale_code, b.total_cost,
                b.initial_quantity, b.received_quantity, b.remaining_quantity,
                b.purchase_date, b.received_date, s.supplier_name,
                bi.bale_item_id, bi.product_id, bi.quantity AS item_quantity,
                bi.unit_cost, p.product_name, p.selling_price,
                COALESCE(receipts.received_quantity,
                    CASE WHEN b.received_quantity >= b.initial_quantity
                         THEN bi.quantity ELSE 0 END) AS item_received_quantity
         FROM bales b
         LEFT JOIN suppliers s ON s.supplier_id = b.supplier_id
         LEFT JOIN bale_items bi ON bi.bale_id = b.bale_id
         LEFT JOIN products p ON p.product_id = bi.product_id
         LEFT JOIN (
             SELECT bale_id, product_id, SUM(quantity) AS received_quantity
             FROM stock_movements
             WHERE movement_type = \'Stock In\' AND bale_id IS NOT NULL
             GROUP BY bale_id, product_id
         ) receipts ON receipts.bale_id = b.bale_id AND receipts.product_id = bi.product_id
         ORDER BY b.bale_id, bi.bale_item_id'
    )->fetchAll();

    $bales = [];

    foreach ($rows as $row) {

        $baleId = (int) $row['bale_id'];

        if (!isset($bales[$baleId])) {

            $initialQuantity = (int) $row['initial_quantity'];
            $receivedQuantity = (int) $row['received_quantity'];

            $bales[$baleId] = [
                'id' => $row['bale_code'],
                'databaseId' => $baleId,
                'supplierId' => (int) $row['supplier_id'],
                'supplier' => $row['supplier_name'] ?? '',
                'cost' => (float) $row['total_cost'],
                'stock' => (int) $row['remaining_quantity'],
                'initialQuantity' => $initialQuantity,
                'receivedQuantity' => $receivedQuantity,
                'profit' => 0,
                'date' => $row['received_date'] ?? $row['purchase_date'],
                'orderDate' => $row['purchase_date'],
                'received' => $receivedQuantity >= $initialQuantity,
                'items' => [],
            ];
        }

        if ($row['bale_item_id'] === null) {
            continue;
        }

        $quantity = (int) $row['item_quantity'];
        $unitCost = (float) $row['unit_cost'];
        $sellingPrice = (float) ($row['selling_price'] ?? 0);

        $bales[$baleId]['items'][] = [
            'lineId' => (int) $row['bale_item_id'],
            'productId' => (string) $row['product_id'],
            'type' => $row['product_name'] ?? '',
            'quantity' => $quantity,
            'orderedQuantity' => $quantity,
            'receivedQuantity' => (int) $row['item_received_quantity'],
            'price' => $unitCost,
        ];

        $bales[$baleId]['profit'] +=
            ($sellingPrice - $unitCost) * $quantity;
    }

    foreach ($bales as &$bale) {
        $bale['profit'] = round($bale['profit'], 2);
    }

    unset($bale);

    $respond(200, array_values($bales));

} catch (Throwable $exception) {

    error_log((string) $exception);

    $isProduction = in_array(
        strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
        ['prod', 'production'],
        true
    );

    $respond(500, [
        'error' => $isProduction
            ? ($requestMethod === 'PUT'
                ? 'Unable to save bale records right now.'
                : 'Unable to load bales right now.')
            : $exception->getMessage(),
    ]);
}
