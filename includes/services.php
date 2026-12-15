<?php
/**
 * Business rules for stock, orders and payments. Every function that changes
 * more than one row runs in a transaction and locks the rows it reads
 * (SELECT ... FOR UPDATE), so two staff members acting at once cannot deduct
 * or restore stock twice. Errors meant for the user are thrown as ServiceError.
 */

class ServiceError extends RuntimeException
{
}

/* ---------- Inventory ---------- */

function product_threshold(array $product): int
{
    return $product['low_stock_threshold'] !== null
        ? (int) $product['low_stock_threshold']
        : (int) setting('low_stock_threshold', '5');
}

/** Write one movement row and update the product's stock (call inside a transaction, product row locked). */
function apply_stock_change(array $product, int $change, string $type, ?string $reason, ?int $orderId, ?int $userId): int
{
    $before = (int) $product['stock_qty'];
    $after = $before + $change;
    if ($after < 0) {
        throw new ServiceError('Not enough stock for "' . $product['name'] . '" (' . $before . ' available).');
    }
    db_exec('UPDATE products SET stock_qty = ? WHERE id = ?', [$after, (int) $product['id']]);
    db_exec(
        'INSERT INTO inventory_movements (product_id, movement_type, quantity_change, quantity_before, quantity_after, reason, order_id, performed_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [(int) $product['id'], $type, $change, $before, $after, $reason, $orderId, $userId]
    );
    $threshold = product_threshold($product);
    if ($before > $threshold && $after <= $threshold) {
        notify(
            'low_stock',
            ($after === 0 ? 'Out of stock: ' : 'Low stock: ') . $product['name'],
            $after . ' left (alert level ' . $threshold . ').',
            'admin/inventory.php?q=' . rawurlencode($product['sku']),
            'inventory.view'
        );
    }
    return $after;
}

/**
 * Manual stock movement.
 *  stock_in   adds $qty, stock_out removes $qty, adjustment sets the count to $qty.
 */
function inventory_adjust(int $productId, string $type, int $qty, string $reason, int $userId): int
{
    if (!in_array($type, ['stock_in', 'stock_out', 'adjustment'], true)) {
        throw new ServiceError('Choose a valid movement type.');
    }
    if ($qty < 0 || ($type !== 'adjustment' && $qty === 0) || $qty > 100000) {
        throw new ServiceError('Enter a quantity between 1 and 100,000.');
    }
    if (trim($reason) === '') {
        throw new ServiceError('Enter a reason for this stock change.');
    }
    return db_transaction(function () use ($productId, $type, $qty, $reason, $userId) {
        $product = db_one('SELECT * FROM products WHERE id = ? FOR UPDATE', [$productId]);
        if (!$product) {
            throw new ServiceError('Product not found.');
        }
        $change = match ($type) {
            'stock_in' => $qty,
            'stock_out' => -$qty,
            'adjustment' => $qty - (int) $product['stock_qty'],
        };
        if ($change === 0) {
            throw new ServiceError('The counted quantity matches the current stock; nothing to change.');
        }
        $after = apply_stock_change($product, $change, $type, mb_substr($reason, 0, 255), null, $userId);
        log_activity('inventory.' . $type, 'product', $productId,
            $product['name'] . ': ' . $product['stock_qty'] . ' → ' . $after . ' (' . $reason . ')', $userId);
        return $after;
    });
}

/* ---------- Orders ---------- */

/** Allowed status changes. Stock is deducted on → confirmed and restored on → cancelled. */
const ORDER_TRANSITIONS = [
    'pending'          => ['confirmed', 'rejected', 'cancelled'],
    'confirmed'        => ['preparing', 'cancelled'],
    'preparing'        => ['ready_for_pickup', 'out_for_delivery', 'cancelled'],
    'ready_for_pickup' => ['delivered', 'cancelled'],
    'out_for_delivery' => ['delivered', 'cancelled'],
    'delivered'        => [],
    'cancelled'        => [],
    'rejected'         => [],
];

function order_next_statuses(array $order): array
{
    $next = ORDER_TRANSITIONS[$order['status']] ?? [];
    return array_values(array_filter($next, function ($s) use ($order) {
        if ($s === 'ready_for_pickup') return $order['fulfillment'] === 'pickup';
        if ($s === 'out_for_delivery') return $order['fulfillment'] === 'delivery';
        return true;
    }));
}

function new_order_number(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $suffix = '';
    for ($i = 0; $i < 5; $i++) {
        $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return 'FB' . date('ymd') . '-' . $suffix;
}

/**
 * Create an order.
 * $data: customer_id, customer_name, customer_email, customer_phone, fulfillment,
 *        delivery_address, preferred_date, notes, payment_method, discount_cents
 * $items: [product_id => quantity]
 * Returns ['id' => int, 'order_number' => string, 'access_token' => string].
 */
function order_create(array $data, array $items, string $source, ?int $userId): array
{
    $items = array_filter(array_map('intval', $items), fn($q) => $q > 0);
    if (!$items) {
        throw new ServiceError('Add at least one product to the order.');
    }
    if (!isset(PAYMENT_METHODS[$data['payment_method'] ?? ''])) {
        throw new ServiceError('Choose a payment method.');
    }

    return db_transaction(function () use ($data, $items, $source, $userId) {
        ksort($items); // lock products in a fixed order to avoid deadlocks
        $lines = [];
        $subtotal = 0;
        foreach ($items as $productId => $qty) {
            $p = db_one('SELECT * FROM products WHERE id = ? LOCK IN SHARE MODE', [(int) $productId]);
            if (!$p || $p['status'] !== 'active') {
                throw new ServiceError('One of the products is no longer available.');
            }
            if ($qty > (int) $p['stock_qty']) {
                throw new ServiceError('Only ' . (int) $p['stock_qty'] . ' of "' . $p['name'] . '" left in stock.');
            }
            $unit = to_cents($p['price']);
            $lines[] = [$p, $qty, $unit, $unit * $qty];
            $subtotal += $unit * $qty;
        }

        $fee = $data['fulfillment'] === 'delivery' ? (to_cents(setting('delivery_fee', '0.00')) ?? 0) : 0;
        $discount = min(max(0, (int) ($data['discount_cents'] ?? 0)), $subtotal + $fee);
        $total = $subtotal + $fee - $discount;
        $token = bin2hex(random_bytes(32));

        $orderId = 0;
        $number = '';
        for ($try = 0; $try < 5 && $orderId === 0; $try++) {
            $number = new_order_number();
            try {
                $orderId = db_exec(
                    'INSERT INTO orders (order_number, access_token, customer_id, customer_name, customer_email, customer_phone,
                        fulfillment, delivery_address, preferred_date, notes, payment_method, subtotal, delivery_fee, discount,
                        total, order_source, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $number, $token, $data['customer_id'] ?? null, $data['customer_name'], $data['customer_email'] ?: null,
                        $data['customer_phone'], $data['fulfillment'],
                        $data['fulfillment'] === 'delivery' ? $data['delivery_address'] : null,
                        $data['preferred_date'] ?: null, $data['notes'] ?: null, $data['payment_method'],
                        from_cents($subtotal), from_cents($fee), from_cents($discount), from_cents($total), $source, $userId,
                    ]
                );
            } catch (mysqli_sql_exception $e) {
                if (!is_duplicate_key($e)) throw $e;
            }
        }
        if ($orderId === 0) {
            throw new ServiceError('Could not create the order. Please try again.');
        }

        foreach ($lines as [$p, $qty, $unit, $lineTotal]) {
            db_exec(
                'INSERT INTO order_items (order_id, product_id, product_name, sku, unit_price, quantity, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$orderId, (int) $p['id'], $p['name'], $p['sku'], from_cents($unit), $qty, from_cents($lineTotal)]
            );
        }
        db_exec(
            'INSERT INTO order_status_history (order_id, from_status, to_status, note, changed_by) VALUES (?, NULL, ?, ?, ?)',
            [$orderId, 'pending', $source === 'admin' ? 'Order created by staff' : 'Order placed online', $userId]
        );
        notify('new_order', 'New order ' . $number, $data['customer_name'] . ' · ' . money($total, true),
            'admin/order.php?id=' . $orderId, 'orders.view');
        if ($source === 'admin') {
            log_activity('order.created', 'order', $orderId, $number, $userId);
        }
        return ['id' => $orderId, 'order_number' => $number, 'access_token' => $token];
    });
}

/**
 * Change an order's status. Deducts stock exactly once on confirmation and
 * restores it exactly once when a confirmed order is cancelled.
 * $userId is null when a customer cancels their own pending order.
 */
function order_change_status(int $orderId, string $to, string $note, ?int $userId): void
{
    db_transaction(function () use ($orderId, $to, $note, $userId) {
        $order = db_one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if (!$order) {
            throw new ServiceError('Order not found.');
        }
        if (!in_array($to, order_next_statuses($order), true)) {
            throw new ServiceError('An order that is ' . label_of(ORDER_STATUSES, $order['status'])
                . ' cannot be changed to ' . label_of(ORDER_STATUSES, $to) . '.');
        }
        if (in_array($to, ['cancelled', 'rejected'], true) && trim($note) === '') {
            throw new ServiceError('Enter a reason for ' . ($to === 'cancelled' ? 'cancelling' : 'rejecting') . ' the order.');
        }

        $items = db_all('SELECT * FROM order_items WHERE order_id = ? ORDER BY product_id', [$orderId]);

        if ($to === 'confirmed' && $order['stock_deducted_at'] === null) {
            foreach ($items as $item) {
                $product = db_one('SELECT * FROM products WHERE id = ? FOR UPDATE', [(int) $item['product_id']]);
                if ((int) $item['quantity'] > (int) $product['stock_qty']) {
                    throw new ServiceError('Cannot confirm: only ' . (int) $product['stock_qty'] . ' of "'
                        . $product['name'] . '" in stock, the order needs ' . (int) $item['quantity'] . '.');
                }
                // The UNIQUE key (order_id, product_id, movement_type) makes a second deduction impossible.
                apply_stock_change($product, -(int) $item['quantity'], 'order_deduction',
                    'Order ' . $order['order_number'] . ' confirmed', $orderId, $userId);
            }
            db_exec('UPDATE orders SET stock_deducted_at = NOW() WHERE id = ?', [$orderId]);
        }

        if ($to === 'cancelled' && $order['stock_deducted_at'] !== null && $order['stock_restored_at'] === null) {
            foreach ($items as $item) {
                $product = db_one('SELECT * FROM products WHERE id = ? FOR UPDATE', [(int) $item['product_id']]);
                apply_stock_change($product, (int) $item['quantity'], 'order_restoration',
                    'Order ' . $order['order_number'] . ' cancelled', $orderId, $userId);
            }
            db_exec('UPDATE orders SET stock_restored_at = NOW() WHERE id = ?', [$orderId]);
        }

        db_exec('UPDATE orders SET status = ? WHERE id = ?', [$to, $orderId]);
        db_exec(
            'INSERT INTO order_status_history (order_id, from_status, to_status, note, changed_by) VALUES (?, ?, ?, ?, ?)',
            [$orderId, $order['status'], $to, $note !== '' ? mb_substr($note, 0, 500) : null, $userId]
        );
        if ($userId !== null) {
            log_activity('order.status', 'order', $orderId,
                $order['order_number'] . ': ' . label_of(ORDER_STATUSES, $order['status']) . ' → ' . label_of(ORDER_STATUSES, $to)
                . ($note !== '' ? ' (' . $note . ')' : ''), $userId);
        } else {
            notify('order_cancelled', 'Order ' . $order['order_number'] . ' cancelled by customer', $note,
                'admin/order.php?id=' . $orderId, 'orders.view');
        }
    });
}

/* ---------- Payments ---------- */

/** Recalculate orders.payment_status from its payment rows (call inside a transaction). */
function refresh_order_payment_status(int $orderId): void
{
    $order = db_one('SELECT total FROM orders WHERE id = ?', [$orderId]);
    $rows = db_all('SELECT status, amount FROM payments WHERE order_id = ?', [$orderId]);
    $verified = 0;
    $pending = false;
    $refunded = false;
    foreach ($rows as $r) {
        if ($r['status'] === 'verified') $verified += to_cents($r['amount']);
        if ($r['status'] === 'pending') $pending = true;
        if ($r['status'] === 'refunded') $refunded = true;
    }
    $status = match (true) {
        $verified > 0 && $verified >= to_cents($order['total']) => 'paid',
        $pending => 'pending_verification',
        $refunded && $verified === 0 => 'refunded',
        default => 'unpaid',
    };
    db_exec('UPDATE orders SET payment_status = ? WHERE id = ?', [$status, $orderId]);
}

/** Customer submits a GCash / bank transfer reference and proof screenshot. Stays Pending until staff verify it. */
function payment_submit_proof(int $orderId, string $reference, string $proofPath): int
{
    return db_transaction(function () use ($orderId, $reference, $proofPath) {
        $order = db_one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if (!$order || !in_array($order['payment_method'], ['gcash', 'bank_transfer'], true)) {
            throw new ServiceError('This order does not take online payment.');
        }
        if (in_array($order['status'], ['cancelled', 'rejected', 'delivered'], true)) {
            throw new ServiceError('Payment cannot be submitted for a ' . strtolower(label_of(ORDER_STATUSES, $order['status'])) . ' order.');
        }
        $open = (int) db_value("SELECT COUNT(*) FROM payments WHERE order_id = ? AND status IN ('pending','verified')", [$orderId]);
        if ($open > 0) {
            throw new ServiceError('A payment for this order is already submitted.');
        }
        try {
            $id = db_exec(
                'INSERT INTO payments (order_id, method, amount, reference_number, proof_path, status, submitted_at)
                 VALUES (?, ?, ?, ?, ?, \'pending\', NOW())',
                [$orderId, $order['payment_method'], $order['total'], $reference, $proofPath]
            );
        } catch (mysqli_sql_exception $e) {
            if (is_duplicate_key($e)) {
                throw new ServiceError('That reference number has already been used. Check the number and try again.');
            }
            throw $e;
        }
        refresh_order_payment_status($orderId);
        notify('payment_submitted', 'Payment proof for ' . $order['order_number'],
            label_of(PAYMENT_METHODS, $order['payment_method']) . ' · ref ' . $reference . ' · ' . money($order['total']),
            'admin/payments.php?status=pending', 'payments.view');
        return $id;
    });
}

/** Staff record a cash payment they received in person. */
function payment_record_cash(int $orderId, int $amountCents, string $notes, int $userId): int
{
    if ($amountCents <= 0) {
        throw new ServiceError('Enter the amount received.');
    }
    return db_transaction(function () use ($orderId, $amountCents, $notes, $userId) {
        $order = db_one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if (!$order) throw new ServiceError('Order not found.');
        if (in_array($order['status'], ['cancelled', 'rejected'], true)) {
            throw new ServiceError('Cannot record a payment for a cancelled or rejected order.');
        }
        $paid = 0;
        foreach (db_all("SELECT amount FROM payments WHERE order_id = ? AND status = 'verified'", [$orderId]) as $r) {
            $paid += to_cents($r['amount']);
        }
        if ($paid + $amountCents > to_cents($order['total'])) {
            throw new ServiceError('That is more than the balance due (' . money(to_cents($order['total']) - $paid, true) . ').');
        }
        $id = db_exec(
            "INSERT INTO payments (order_id, method, amount, status, submitted_at, verified_by, verified_at, notes, recorded_by)
             VALUES (?, 'cash', ?, 'verified', NOW(), ?, NOW(), ?, ?)",
            [$orderId, from_cents($amountCents), $userId, $notes !== '' ? mb_substr($notes, 0, 500) : null, $userId]
        );
        refresh_order_payment_status($orderId);
        log_activity('payment.cash_recorded', 'payment', $id, $order['order_number'] . ' · ' . money($amountCents, true), $userId);
        return $id;
    });
}

/** Load and lock a payment, requiring a given current status. */
function lock_payment(int $paymentId, string $expected): array
{
    $p = db_one('SELECT p.*, o.order_number FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.id = ? FOR UPDATE', [$paymentId]);
    if (!$p) throw new ServiceError('Payment not found.');
    if ($p['status'] !== $expected) {
        throw new ServiceError('This payment is already ' . strtolower(label_of(PAYMENT_STATUSES, $p['status'])) . '.');
    }
    return $p;
}

function payment_verify(int $paymentId, int $userId): void
{
    db_transaction(function () use ($paymentId, $userId) {
        $p = lock_payment($paymentId, 'pending');
        db_exec("UPDATE payments SET status = 'verified', verified_by = ?, verified_at = NOW() WHERE id = ?", [$userId, $paymentId]);
        refresh_order_payment_status((int) $p['order_id']);
        log_activity('payment.verified', 'payment', $paymentId,
            $p['order_number'] . ' · ' . label_of(PAYMENT_METHODS, $p['method']) . ' ' . money($p['amount']) . ' · ref ' . ($p['reference_number'] ?? '—'), $userId);
    });
}

function payment_reject(int $paymentId, string $reason, int $userId): void
{
    if (trim($reason) === '') throw new ServiceError('Enter a reason so the customer knows what to fix.');
    db_transaction(function () use ($paymentId, $reason, $userId) {
        $p = lock_payment($paymentId, 'pending');
        db_exec("UPDATE payments SET status = 'rejected', rejection_reason = ?, verified_by = ?, verified_at = NOW() WHERE id = ?",
            [mb_substr($reason, 0, 255), $userId, $paymentId]);
        refresh_order_payment_status((int) $p['order_id']);
        log_activity('payment.rejected', 'payment', $paymentId, $p['order_number'] . ' · ' . $reason, $userId);
    });
}

function payment_refund(int $paymentId, string $reason, int $userId): void
{
    if (trim($reason) === '') throw new ServiceError('Enter a reason for the refund.');
    db_transaction(function () use ($paymentId, $reason, $userId) {
        $p = lock_payment($paymentId, 'verified');
        db_exec("UPDATE payments SET status = 'refunded', refunded_by = ?, refunded_at = NOW(), notes = CONCAT_WS(' | ', notes, ?) WHERE id = ?",
            [$userId, 'Refund: ' . mb_substr($reason, 0, 400), $paymentId]);
        refresh_order_payment_status((int) $p['order_id']);
        log_activity('payment.refunded', 'payment', $paymentId, $p['order_number'] . ' · ' . money($p['amount']) . ' · ' . $reason, $userId);
    });
}
