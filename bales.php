<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
require __DIR__ . DIRECTORY_SEPARATOR . 'API' . DIRECTORY_SEPARATOR . 'cors.php';
configureApiCors($config);
header('Access-Control-Allow-Methods: GET, PUT, OPTIONS');

$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

if (!function_exists('array_is_list')) {
    function array_is_list(array $array): bool
    {
        if ($array === []) {
            return true;
        }
        $expectedKey = 0;
        foreach ($array as $key => $_) {
            if ($key !== $expectedKey) {
                return false;
            }
            $expectedKey++;
        }
        return true;
    }
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? '';
if ($requestMethod === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (!in_array($requestMethod, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT, OPTIONS');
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
    require __DIR__ . DIRECTORY_SEPARATOR . 'connection.php';

    $auth = $pdo->prepare('SELECT account_status FROM users WHERE user_id = :user_id');
    $auth->execute(['user_id' => $_SESSION['user_id']]);
    if ($auth->fetchColumn() !== 'Active') {
        $_SESSION = [];
        session_destroy();
        $respond(401, ['error' => 'Authentication required.']);
    }

    if ($requestMethod === 'PUT') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $respond(400, ['error' => 'Request body must be a bale object or array of bales.']);
        }

        $records = array_is_list($input) ? $input : [$input];
        $normalizedRecords = [];
        $isValidDate = static function ($value): bool {
            if ($value === null || $value === '') {
                return true;
            }
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return false;
            }
            [$year, $month, $day] = array_map('intval', explode('-', $value));
            return checkdate($month, $day, $year);
        };
        foreach ($records as $record) {
            if (!is_array($record)) {
                $respond(400, ['error' => 'Each bale record must be an object.']);
            }

            $id = isset($record['id']) && is_scalar($record['id'])
                ? trim((string) $record['id'])
                : '';
            $supplierId = filter_var($record['supplierId'] ?? null, FILTER_VALIDATE_INT);
            $cost = $record['cost'] ?? null;
            $stock = filter_var($record['stock'] ?? null, FILTER_VALIDATE_INT);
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
                $respond(400, ['error' => 'Bale ID, supplier, cost, stock, status, date, or items are invalid.']);
            }

            $orderItems = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    $respond(400, ['error' => 'Each bale item must be an object.']);
                }

                $productId = filter_var($item['productId'] ?? null, FILTER_VALIDATE_INT);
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
                    $respond(400, ['error' => 'Bale item product, quantity, or cost is invalid.']);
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
                $orderItems[$productId]['totalCost'] += (float) $unitCost * $orderedQuantity;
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

        $statusForStock = static function (int $received, int $initial, int $remaining): string {
            if ($received < $initial) {
                return 'Pending';
            }
            if ($remaining <= 0) {
                return 'Sold Out';
            }
            return $remaining <= 5 ? 'Nearly Sold' : 'Available';
        };

        $pdo->beginTransaction();
        try {
            $findBale = $pdo->prepare(
                'SELECT bale_id, initial_quantity, received_quantity, remaining_quantity,
                        bale_status, received_date
                 FROM bales WHERE bale_code = :bale_code FOR UPDATE'
            );
            $findSupplier = $pdo->prepare(
                'SELECT supplier_id FROM suppliers WHERE supplier_id = :supplier_id'
            );
            $insertBale = $pdo->prepare(
                'INSERT INTO bales
                    (supplier_id, bale_code, total_cost, initial_quantity, received_quantity,
                     remaining_quantity, bale_status, purchase_date, received_date)
                 VALUES
                    (:supplier_id, :bale_code, :total_cost, :initial_quantity, 0, 0,
                     \'Pending\', :purchase_date, NULL)'
            );
            $updateBale = $pdo->prepare(
                'UPDATE bales
                 SET supplier_id = :supplier_id, total_cost = :total_cost,
                     initial_quantity = :initial_quantity, received_quantity = :received_quantity,
                     remaining_quantity = :remaining_quantity, bale_status = :bale_status,
                     purchase_date = :purchase_date, received_date = :received_date
                 WHERE bale_id = :bale_id'
            );
            $upsertItem = $pdo->prepare(
                'INSERT INTO bale_items (bale_id, product_id, quantity, unit_cost)
                 VALUES (:bale_id, :product_id, :quantity, :unit_cost)
                 ON DUPLICATE KEY UPDATE
                    quantity = VALUES(quantity), unit_cost = VALUES(unit_cost)'
            );
            $findProduct = $pdo->prepare(
                'SELECT stock_quantity FROM products WHERE product_id = :product_id FOR UPDATE'
            );
            $findReceived = $pdo->prepare(
                'SELECT COALESCE(SUM(quantity), 0)
                 FROM stock_movements
                 WHERE bale_id = :bale_id AND product_id = :product_id
                   AND movement_type = \'Stock In\''
            );
            $updateProduct = $pdo->prepare(
                'UPDATE products
                 SET original_stock = original_stock + :original_delta,
                     stock_quantity = stock_quantity + :stock_delta,
                     product_status = :product_status
                 WHERE product_id = :product_id'
            );
            $insertMovement = $pdo->prepare(
                'INSERT INTO stock_movements
                    (product_id, user_id, bale_id, movement_type, quantity,
                     previous_stock, new_stock, remarks)
                 VALUES
                    (:product_id, :user_id, :bale_id, \'Stock In\', :quantity,
                     :previous_stock, :new_stock, :remarks)'
            );

            foreach ($normalizedRecords as $record) {
                $findSupplier->execute(['supplier_id' => $record['supplierId']]);
                if (!$findSupplier->fetchColumn()) {
                    throw new DomainException('The selected supplier no longer exists.');
                }

                $findBale->execute(['bale_code' => $record['id']]);
                $existing = $findBale->fetch();
                $orderedTotal = array_sum(array_column($record['items'], 'orderedQuantity'));
                $initialQuantity = $existing
                    ? (int) $existing['initial_quantity']
                    : ($orderedTotal > 0 ? $orderedTotal : $record['stock']);
                $isNew = !$existing;

                if ($isNew) {
                    $purchaseDate = $record['orderDate'] ?: $record['date'] ?: null;
                    $insertBale->execute([
                        'supplier_id' => $record['supplierId'],
                        'bale_code' => $record['id'],
                        'total_cost' => $record['cost'],
                        'initial_quantity' => $initialQuantity,
                        'purchase_date' => $purchaseDate,
                    ]);
                    $baleId = (int) $pdo->lastInsertId();
                    $existing = [
                        'bale_id' => $baleId,
                        'initial_quantity' => $initialQuantity,
                        'received_quantity' => 0,
                        'remaining_quantity' => 0,
                        'bale_status' => 'Pending',
                        'received_date' => null,
                    ];
                } else {
                    $baleId = (int) $existing['bale_id'];
                }

                foreach ($record['items'] as $item) {
                    $upsertItem->execute([
                        'bale_id' => $baleId,
                        'product_id' => $item['productId'],
                        'quantity' => $item['orderedQuantity'],
                        'unit_cost' => $item['unitCost'],
                    ]);
                }

                $receivedTotal = (int) $existing['received_quantity'];
                $remainingTotal = (int) $existing['remaining_quantity'];
                $receivedDate = $existing['received_date'];
                $canReceive = $isNew || $existing['bale_status'] === 'Pending';

                if ($record['items'] !== [] && $canReceive) {
                    $movementReceivedTotal = 0;
                    $deltaTotal = 0;
                    foreach ($record['items'] as $item) {
                        $findReceived->execute([
                            'bale_id' => $baleId,
                            'product_id' => $item['productId'],
                        ]);
                        $previousReceived = (int) $findReceived->fetchColumn();
                        $movementReceivedTotal += $previousReceived;
                        $delta = $item['receivedQuantity'] - $previousReceived;
                        if ($delta < 0) {
                            throw new DomainException(
                                'Received quantities cannot be reduced after stock has been added.'
                            );
                        }
                        if ($delta === 0) {
                            continue;
                        }

                        $findProduct->execute(['product_id' => $item['productId']]);
                        $product = $findProduct->fetch();
                        if (!$product) {
                            throw new DomainException('A product in this bale no longer exists.');
                        }
                        $previousStock = (int) $product['stock_quantity'];
                        $newStock = $previousStock + $delta;
                        $productStatus = $newStock <= 0
                            ? 'Out of Stock'
                            : ($newStock <= 5 ? 'Low Stock' : 'In Stock');
                        $updateProduct->execute([
                            'original_delta' => $delta,
                            'stock_delta' => $delta,
                            'product_status' => $productStatus,
                            'product_id' => $item['productId'],
                        ]);
                        $insertMovement->execute([
                            'product_id' => $item['productId'],
                            'user_id' => $_SESSION['user_id'],
                            'bale_id' => $baleId,
                            'quantity' => $delta,
                            'previous_stock' => $previousStock,
                            'new_stock' => $newStock,
                            'remarks' => 'Received bale ' . $record['id'],
                        ]);
                        $deltaTotal += $delta;
                    }

                    if (!$isNew && $movementReceivedTotal !== $receivedTotal) {
                        throw new DomainException(
                            'Bale receipt history does not match the stored quantity. Contact an administrator.'
                        );
                    }
                    $receivedTotal = array_sum(
                        array_column($record['items'], 'receivedQuantity')
                    );
                    $remainingTotal += $deltaTotal;
                    if ($deltaTotal > 0) {
                        $receivedDate = $record['receivedAt'] ?: $record['date'] ?: date('Y-m-d');
                    }
                } elseif ($isNew && $record['items'] === []) {
                    $receivedTotal = $record['stock'];
                    $remainingTotal = $record['stock'];
                    $receivedDate = $record['date'] ?: null;
                }

                $baleStatus = $statusForStock(
                    $receivedTotal,
                    $initialQuantity,
                    $remainingTotal
                );
                $purchaseDate = $record['orderDate'] ?: $record['date'] ?: null;
                $updateBale->execute([
                    'supplier_id' => $record['supplierId'],
                    'total_cost' => $record['cost'],
                    'initial_quantity' => $initialQuantity,
                    'received_quantity' => $receivedTotal,
                    'remaining_quantity' => $remainingTotal,
                    'bale_status' => $baleStatus,
                    'purchase_date' => $purchaseDate,
                    'received_date' => $receivedDate,
                    'bale_id' => $baleId,
                ]);
            }

            $pdo->commit();
        } catch (DomainException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $respond(409, ['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        $respond(200, ['ok' => true]);
    }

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
        $bales[$baleId]['profit'] += ($sellingPrice - $unitCost) * $quantity;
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