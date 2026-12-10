<?php
declare(strict_types=1);

$rest = $GLOBALS['__route']['rest'] ?? '';
$method = http_method();
$pdo = db();

function cart_user_id(): int
{
    if (empty($_SESSION['user_id'])) {
        send_error(401, 'AUTH_REQUIRED');
    }
    return (int) $_SESSION['user_id'];
}

function cart_line(int $id, int $productId, int $qty, $price): array
{
    $unit = (float) $price;
    return [
        'id' => $id,
        'product_id' => $productId,
        'qty' => $qty,
        'unit_price' => $unit,
        'subtotal' => round($unit * $qty, 2),
    ];
}

function cart_validate_qty(array $body): int
{
    $qty = isset($body['qty']) ? (int) $body['qty'] : 0;
    if ($qty < 1) {
        send_error(422, 'VALIDATION', ['fields' => ['qty' => 'must be >= 1']]);
    }
    return $qty;
}

// GET /api/cart
if ($method === 'GET' && $rest === '') {
    $userId = cart_user_id();
    $stmt = $pdo->prepare(
        'SELECT c.id, c.product_id, c.qty, p.price
         FROM cart_items c JOIN products p ON p.id = c.product_id
         WHERE c.user_id = ? ORDER BY c.id'
    );
    $stmt->execute([$userId]);
    $lines = [];
    $total = 0.0;
    foreach ($stmt->fetchAll() as $row) {
        $line = cart_line((int) $row['id'], (int) $row['product_id'], (int) $row['qty'], $row['price']);
        $total += $line['subtotal'];
        $lines[] = $line;
    }
    send_json(200, ['data' => $lines, 'total' => round($total, 2)]);
}

// POST /api/cart
if ($method === 'POST' && $rest === '') {
    $userId = cart_user_id();
    $body = json_body();
    $productId = param_id(isset($body['product_id']) ? (string) $body['product_id'] : null);
    if ($productId === null) {
        send_error(422, 'VALIDATION', ['fields' => ['product_id' => 'required']]);
    }
    $qty = cart_validate_qty($body);

    $stmt = $pdo->prepare('SELECT price FROM products WHERE id = ?');
    $stmt->execute([$productId]);
    $product = $stmt->fetch();
    if (!$product) {
        send_error(404, 'PRODUCT_NOT_FOUND');
    }

    $newId = db_insert_and_get_id($pdo, 'cart_items', [
        'user_id' => $userId,
        'product_id' => $productId,
        'qty' => $qty,
    ]);
    send_json(201, cart_line($newId, $productId, $qty, $product['price']));
}

// PATCH /api/cart/{id}  and  DELETE /api/cart/{id}
if (in_array($method, ['PATCH', 'DELETE'], true) && preg_match('#^/(\d+)$#', $rest, $m)) {
    $userId = cart_user_id();
    $lineId = (int) $m[1];

    if ($method === 'PATCH') {
        $qty = cart_validate_qty(json_body());
        $stmt = $pdo->prepare(
            'SELECT c.product_id, p.price
             FROM cart_items c JOIN products p ON p.id = c.product_id
             WHERE c.id = ? AND c.user_id = ?'
        );
        $stmt->execute([$lineId, $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            send_error(404, 'NOT_FOUND');
        }
        $pdo->prepare('UPDATE cart_items SET qty = ? WHERE id = ? AND user_id = ?')
            ->execute([$qty, $lineId, $userId]);
        send_json(200, cart_line($lineId, (int) $row['product_id'], $qty, $row['price']));
    }

    $stmt = $pdo->prepare('DELETE FROM cart_items WHERE id = ? AND user_id = ?');
    $stmt->execute([$lineId, $userId]);
    if ($stmt->rowCount() === 0) {
        send_error(404, 'NOT_FOUND');
    }
    send_json(200, ['deleted' => true]);
}

send_error(404, 'NOT_FOUND');