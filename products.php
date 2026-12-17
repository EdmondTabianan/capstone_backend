<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
$config = @parse_ini_file(__DIR__ . DIRECTORY_SEPARATOR . '.env', false, INI_SCANNER_RAW) ?: [];
$isProduction = in_array(
    strtolower(getenv('APP_ENV') ?: ($config['APP_ENV'] ?? 'development')),
    ['prod', 'production'],
    true
);
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');
error_reporting($isProduction ? 0 : E_ALL);

require __DIR__ . DIRECTORY_SEPARATOR . 'API' . DIRECTORY_SEPARATOR . 'cors.php';
configureApiCors($config);
header('Access-Control-Allow-Methods: GET, PUT, OPTIONS');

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

    $auth = $pdo->prepare(
        'SELECT u.account_status, r.role_name
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         WHERE u.user_id = :user_id'
    );
    $auth->execute(['user_id' => $_SESSION['user_id']]);
    $user = $auth->fetch();
    if (!$user || $user['account_status'] !== 'Active') {
        $_SESSION = [];
        session_destroy();
        $respond(401, ['error' => 'Authentication required.']);
    }
    $isAdmin = $user['role_name'] === 'Admin';

    if ($requestMethod === 'PUT') {
        try {
            $input = json_decode(
                file_get_contents('php://input'),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            $respond(400, ['error' => 'Request body must be valid JSON.']);
        }

        if (!is_array($input)) {
            $respond(400, ['error' => 'Request body must be a JSON object.']);
        }
        $productId = filter_var($input['productId'] ?? null, FILTER_VALIDATE_INT);
        $price = $input['price'] ?? null;
        $batchIdValue = $input['inventoryBatchId'] ?? null;
        $batchId = $batchIdValue === null || $batchIdValue === ''
            ? null
            : filter_var($batchIdValue, FILTER_VALIDATE_INT);
        $sold = array_key_exists('sold', $input)
            ? filter_var($input['sold'], FILTER_VALIDATE_INT)
            : null;

        if (
            $productId === false ||
            $productId < 1 ||
            !is_numeric($price) ||
            !is_finite((float) $price) ||
            (float) $price < 0 ||
            ($batchId !== null && ($batchId === false || $batchId < 1)) ||
            ($sold !== null && ($sold === false || $sold < 0)) ||
            ($sold !== null && $batchId === null)
        ) {
            $respond(400, ['error' => 'Product, price, or batch quantity is invalid.']);
        }

        $pdo->beginTransaction();
        try {
            $findProduct = $pdo->prepare(
                'SELECT stock_quantity, sold_quantity
                 FROM products
                 WHERE product_id = :product_id
                 FOR UPDATE'
            );
            $findProduct->execute(['product_id' => $productId]);
            $product = $findProduct->fetch();
            if (!$product) {
                throw new DomainException('The selected product no longer exists.');
            }

            $batch = null;
            $currentBatchSold = 0;
            if ($batchId !== null) {
                $findBatch = $pdo->prepare(
                    'SELECT bi.bale_id, b.bale_code
                     FROM bale_items bi
                     INNER JOIN bales b ON b.bale_id = bi.bale_id
                     WHERE bi.bale_item_id = :batch_id AND bi.product_id = :product_id
                     FOR UPDATE'
                );
                $findBatch->execute([
                    'batch_id' => $batchId,
                    'product_id' => $productId,
                ]);
                $batch = $findBatch->fetch();
                if (!$batch) {
                    throw new DomainException('The selected inventory batch no longer exists.');
                }

                $findBatchTotals = $pdo->prepare(
                    'SELECT
                         COALESCE(SUM(CASE WHEN movement_type = \'Stock In\'
                             THEN quantity ELSE 0 END), 0) AS received_quantity,
                         COALESCE(SUM(CASE
                             WHEN movement_type IN (\'Sale\', \'Stock Out\') THEN quantity
                             WHEN movement_type = \'Return\' THEN -quantity
                             ELSE 0 END), 0) AS sold_quantity
                     FROM stock_movements
                     WHERE product_id = :product_id AND bale_id = :bale_id'
                );
                $findBatchTotals->execute([
                    'product_id' => $productId,
                    'bale_id' => $batch['bale_id'],
                ]);
                $batchTotals = $findBatchTotals->fetch();
                $currentBatchSold = max(0, (int) $batchTotals['sold_quantity']);
                $newBatchSold = $sold === null ? $currentBatchSold : $sold;
                if ($newBatchSold > (int) $batchTotals['received_quantity']) {
                    throw new DomainException(
                        'Quantity sold cannot exceed the stock received for this bale.'
                    );
                }

                $soldDelta = $newBatchSold - $currentBatchSold;
                if ($soldDelta !== 0) {
                    $previousStock = (int) $product['stock_quantity'];
                    $newStock = $previousStock - $soldDelta;
                    if (
                        $newStock < 0 ||
                        (int) $product['sold_quantity'] + $soldDelta < 0
                    ) {
                        throw new DomainException(
                            'The product totals are inconsistent with this batch change.'
                        );
                    }

                    $updateProduct = $pdo->prepare(
                        'UPDATE products
                         SET selling_price = :selling_price,
                             stock_quantity = :stock_quantity,
                             sold_quantity = sold_quantity + :sold_delta,
                             product_status = :product_status
                         WHERE product_id = :product_id'
                    );
                    $updateProduct->execute([
                        'selling_price' => (float) $price,
                        'stock_quantity' => $newStock,
                        'sold_delta' => $soldDelta,
                        'product_status' => $newStock <= 0
                            ? 'Out of Stock'
                            : ($newStock <= 5 ? 'Low Stock' : 'In Stock'),
                        'product_id' => $productId,
                    ]);

                    $insertMovement = $pdo->prepare(
                        'INSERT INTO stock_movements
                            (product_id, user_id, bale_id, movement_type, quantity,
                             previous_stock, new_stock, remarks)
                         VALUES
                            (:product_id, :user_id, :bale_id, :movement_type, :quantity,
                             :previous_stock, :new_stock, :remarks)'
                    );
                    $insertMovement->execute([
                        'product_id' => $productId,
                        'user_id' => $_SESSION['user_id'],
                        'bale_id' => $batch['bale_id'],
                        'movement_type' => $soldDelta > 0 ? 'Sale' : 'Return',
                        'quantity' => abs($soldDelta),
                        'previous_stock' => $previousStock,
                        'new_stock' => $newStock,
                        'remarks' => 'Product management batch quantity update',
                    ]);

                    $updateBale = $pdo->prepare(
                        'UPDATE bales
                         SET remaining_quantity = remaining_quantity - :sold_delta,
                             bale_status = CASE
                                 WHEN received_quantity < initial_quantity THEN \'Pending\'
                                 WHEN remaining_quantity - :status_delta <= 0 THEN \'Sold Out\'
                                 WHEN remaining_quantity - :status_delta <= 5 THEN \'Nearly Sold\'
                                 ELSE \'Available\'
                             END
                         WHERE bale_id = :bale_id
                           AND remaining_quantity - :remaining_delta >= 0'
                    );
                    $updateBale->execute([
                        'sold_delta' => $soldDelta,
                        'status_delta' => $soldDelta,
                        'remaining_delta' => $soldDelta,
                        'bale_id' => $batch['bale_id'],
                    ]);
                    if ($updateBale->rowCount() !== 1) {
                        throw new DomainException('The bale stock could not be updated safely.');
                    }
                } else {
                    $updatePrice = $pdo->prepare(
                        'UPDATE products SET selling_price = :selling_price
                         WHERE product_id = :product_id'
                    );
                    $updatePrice->execute([
                        'selling_price' => (float) $price,
                        'product_id' => $productId,
                    ]);
                }
            } else {
                if ($sold !== null) {
                    throw new DomainException(
                        'Sold quantities can only be changed for bale-linked inventory.'
                    );
                }
                $updatePrice = $pdo->prepare(
                    'UPDATE products SET selling_price = :selling_price
                     WHERE product_id = :product_id'
                );
                $updatePrice->execute([
                    'selling_price' => (float) $price,
                    'product_id' => $productId,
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
        'SELECT p.product_id, p.product_code, p.product_name,
                p.original_stock, p.sold_quantity, p.selling_price,
                c.category_name, ct.type_name,
                bi.bale_item_id, bi.unit_cost,
                b.bale_code, s.supplier_name,
                COALESCE(m.received_quantity, 0) AS batch_stock,
                COALESCE(m.sold_quantity, 0) AS batch_sold
         FROM products p
         LEFT JOIN categories c ON c.category_id = p.category_id
         LEFT JOIN category_types ct ON ct.category_type_id = p.category_type_id
         LEFT JOIN bale_items bi ON bi.product_id = p.product_id
         LEFT JOIN bales b ON b.bale_id = bi.bale_id
         LEFT JOIN suppliers s ON s.supplier_id = b.supplier_id
         LEFT JOIN (
             SELECT product_id, bale_id,
                    SUM(CASE WHEN movement_type = \'Stock In\'
                        THEN quantity ELSE 0 END) AS received_quantity,
                    SUM(CASE
                        WHEN movement_type IN (\'Sale\', \'Stock Out\') THEN quantity
                        WHEN movement_type = \'Return\' THEN -quantity
                        ELSE 0 END) AS sold_quantity
             FROM stock_movements
             WHERE bale_id IS NOT NULL
             GROUP BY product_id, bale_id
         ) m ON m.product_id = bi.product_id AND m.bale_id = bi.bale_id
         ORDER BY p.product_id, bi.bale_item_id'
    )->fetchAll();

    $productRecords = [];
    foreach ($rows as $row) {
        $productId = (int) $row['product_id'];
        if (!isset($productRecords[$productId])) {
            $productRecords[$productId] = [
                'productId' => $productId,
                'productCode' => $row['product_code'],
                'type' => $row['product_name'],
                'category' => strtoupper($row['category_name'] ?? 'UNCATEGORIZED'),
                'categoryType' => $row['type_name'] ?? '',
                'price' => (float) $row['selling_price'],
                'totalStock' => (int) $row['original_stock'],
                'totalSold' => (int) $row['sold_quantity'],
                'batches' => [],
                'batchStock' => 0,
                'batchSold' => 0,
            ];
        }

        if ($row['bale_item_id'] === null) {
            continue;
        }

        $stock = (int) $row['batch_stock'];
        $sold = max(0, (int) $row['batch_sold']);
        $batch = [
            'id' => 'batch-' . (int) $row['bale_item_id'],
            'inventoryBatchId' => (int) $row['bale_item_id'],
            'baleId' => $row['bale_code'],
            'supplier' => $row['supplier_name'] ?? '',
            'stocks' => $stock,
            'sold' => $sold,
            'remaining' => max(0, $stock - $sold),
        ];
        if ($isAdmin) {
            $batch['acquisitionCost'] = (float) $row['unit_cost'];
        }
        $productRecords[$productId]['batches'][] = $batch;
        $productRecords[$productId]['batchStock'] += $stock;
        $productRecords[$productId]['batchSold'] += $sold;
    }

    $products = [];
    foreach ($productRecords as $product) {
        foreach ($product['batches'] as $batch) {
            $products[] = [
                'id' => $batch['id'],
                'productId' => $product['productId'],
                'productCode' => $product['productCode'],
                'type' => $product['type'],
                'category' => $product['category'],
                'categoryType' => $product['categoryType'],
                'price' => $product['price'],
                'inventoryBatchId' => $batch['inventoryBatchId'],
                'baleId' => $batch['baleId'],
                'supplier' => $batch['supplier'],
                'stocks' => $batch['stocks'],
                'sold' => $batch['sold'],
                'remaining' => $batch['remaining'],
            ] + (isset($batch['acquisitionCost'])
                ? ['acquisitionCost' => $batch['acquisitionCost']]
                : []);
        }

        $legacyStock = max(0, $product['totalStock'] - $product['batchStock']);
        $legacySold = min(
            $legacyStock,
            max(0, $product['totalSold'] - $product['batchSold'])
        );
        if ($product['batches'] === [] || $legacyStock > 0) {
            $legacy = [
                'id' => 'legacy-' . $product['productId'],
                'productId' => $product['productId'],
                'productCode' => $product['productCode'],
                'type' => $product['type'],
                'category' => $product['category'],
                'categoryType' => $product['categoryType'],
                'price' => $product['price'],
                'inventoryBatchId' => null,
                'baleId' => '',
                'supplier' => '',
                'stocks' => $legacyStock,
                'sold' => $legacySold,
                'remaining' => max(0, $legacyStock - $legacySold),
            ];
            $products[] = $legacy;
        }
    }

    $respond(200, $products);
} catch (Throwable $exception) {
    error_log((string) $exception);
    $respond(500, [
        'error' => $isProduction ? 'Unable to process products right now.' : $exception->getMessage(),
    ]);
}
