<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_any_role(['Owner/Admin', 'Station Cashier']);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/refill-predictions.php';
require_once __DIR__ . '/../../includes/audit-log.php';

$containerModes = ['Own Container', 'Swap', 'Borrow', 'Buy New Container', 'Not Applicable'];
$paymentMethods = ['Cash', 'GCash'];
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$errors = [];
$flashMessage = $_SESSION['pos_flash'] ?? '';
unset($_SESSION['pos_flash']);
$orderForm = [
    'customer_id' => '',
    'container_mode' => 'Own Container',
    'container_type' => '',
    'due_return_date' => '',
    'deposit_per_container' => '0.00',
    'payment_method' => 'Cash',
    'payment_amount' => '',
    'reference_number' => '',
    'remarks' => '',
];
$submittedLines = [['product_id' => '', 'quantity' => '1']];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function pos_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function pos_set_flash(string $message): void
{
    $_SESSION['pos_flash'] = $message;
}

function pos_valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function pos_decimal_amount(string $value): bool
{
    return preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $value) === 1
        && (float) $value <= 9999999999.99;
}

function pos_rollback(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

function pos_order_payment_status(float $paidAmount, float $totalAmount): string
{
    if ($paidAmount + 0.00001 >= $totalAmount) {
        return 'Paid';
    }
    return $paidAmount > 0 ? 'Partially Paid' : 'Credit';
}

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = pos_input($_POST, 'action');

        if ($action === 'create_order') {
            foreach (array_keys($orderForm) as $field) {
                $orderForm[$field] = pos_input($_POST, $field);
            }
            $postedProductIds = isset($_POST['product_id']) && is_array($_POST['product_id'])
                ? $_POST['product_id']
                : [];
            $postedQuantities = isset($_POST['quantity']) && is_array($_POST['quantity'])
                ? $_POST['quantity']
                : [];
            $submittedLines = [];
            $lineCount = min(count($postedProductIds), count($postedQuantities), 20);
            for ($index = 0; $index < $lineCount; $index++) {
                $submittedLines[] = [
                    'product_id' => is_string($postedProductIds[$index] ?? null)
                        ? trim($postedProductIds[$index])
                        : '',
                    'quantity' => is_string($postedQuantities[$index] ?? null)
                        ? trim($postedQuantities[$index])
                        : '',
                ];
            }
            if ($submittedLines === []) {
                $submittedLines = [['product_id' => '', 'quantity' => '1']];
            }
            if (count($postedProductIds) > 20 || count($postedQuantities) > 20) {
                $errors[] = 'An order can contain no more than 20 different water products.';
            }

            $customerId = null;
            if ($orderForm['customer_id'] !== '') {
                $customerId = filter_var(
                    $orderForm['customer_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($customerId === false) {
                    $errors[] = 'Select a valid customer.';
                }
            }
            if (!in_array($orderForm['container_mode'], $containerModes, true)
                || $orderForm['container_mode'] === 'Not Applicable'
            ) {
                $errors[] = 'Select a valid container mode.';
            }
            if (!in_array($orderForm['payment_method'], $paymentMethods, true)) {
                $errors[] = 'Select Cash or GCash as the payment method.';
            }
            if ($orderForm['container_mode'] === 'Borrow') {
                if (!pos_valid_date($orderForm['due_return_date'])
                    || $orderForm['due_return_date'] < $today
                ) {
                    $errors[] = 'Borrow orders require a valid return date today or later.';
                }
                if (!pos_decimal_amount($orderForm['deposit_per_container'])) {
                    $errors[] = 'Refundable deposit per container must be a non-negative amount.';
                }
            } elseif ($orderForm['deposit_per_container'] !== ''
                && !pos_decimal_amount($orderForm['deposit_per_container'])
            ) {
                $errors[] = 'Deposit per container must be a non-negative amount.';
            }
            if (strlen($orderForm['reference_number']) > 100 || strlen($orderForm['remarks']) > 255) {
                $errors[] = 'Payment reference or order remarks exceed the maximum allowed length.';
            }

            $normalizedLines = [];
            foreach ($submittedLines as $line) {
                $productId = filter_var($line['product_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $quantity = filter_var(
                    $line['quantity'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1, 'max_range' => 1000]]
                );
                if ($productId === false || $quantity === false) {
                    $errors[] = 'Each order line needs a water product and a whole-number quantity from 1 to 1,000.';
                    continue;
                }
                if (isset($normalizedLines[$productId])) {
                    $normalizedLines[$productId] += $quantity;
                } else {
                    $normalizedLines[$productId] = $quantity;
                }
                if ($normalizedLines[$productId] > 1000) {
                    $errors[] = 'The total quantity of a product cannot exceed 1,000.';
                }
            }
            if ($normalizedLines === []) {
                $errors[] = 'Add at least one water product to the order.';
            }

            $productsById = [];
            $subtotalCents = 0;
            $containerTypesInOrder = [];
            if ($errors === [] && $normalizedLines !== []) {
                $productIds = array_keys($normalizedLines);
                sort($productIds, SORT_NUMERIC);
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                $productStatement = $pdo->prepare(
                    "SELECT product_id, product_name, water_type, container_type, unit,
                            walk_in_price, product_status
                     FROM products
                     WHERE product_id IN ({$placeholders})
                     ORDER BY product_id"
                );
                $productStatement->execute($productIds);
                foreach ($productStatement->fetchAll() as $product) {
                    $productsById[(int) $product['product_id']] = $product;
                    $containerTypesInOrder[$product['container_type']] = true;
                }

                foreach ($normalizedLines as $productId => $quantity) {
                    if (!isset($productsById[$productId])
                        || $productsById[$productId]['product_status'] !== 'Active'
                        || $productsById[$productId]['water_type'] === 'Other'
                    ) {
                        $errors[] = 'One or more selected water products are unavailable.';
                        continue;
                    }
                    $priceCents = (int) round((float) $productsById[$productId]['walk_in_price'] * 100);
                    $subtotalCents += $priceCents * $quantity;
                }
                if (count($containerTypesInOrder) > 1) {
                    $errors[] = 'A single order can use only one container type. Split Round and Slim orders.';
                }
            }

            $containerType = $orderForm['container_type'];
            if ($containerTypesInOrder !== []) {
                $containerType = (string) array_key_first($containerTypesInOrder);
                $orderForm['container_type'] = $containerType;
            }
            $containerQuantity = array_sum($normalizedLines);
            if ($subtotalCents > 999999999999) {
                $errors[] = 'Order subtotal exceeds the supported total.';
            }

            $containerProduct = null;
            if ($orderForm['container_mode'] === 'Buy New Container' && $containerType !== '') {
                $emptyProductStatement = $pdo->prepare(
                    "SELECT product_id, product_name, water_type, container_type, unit, walk_in_price
                     FROM products
                     WHERE product_status = 'Active'
                       AND container_type = :container_type
                       AND product_name LIKE 'New Empty%'
                     ORDER BY product_id
                     LIMIT 1"
                );
                $emptyProductStatement->execute(['container_type' => $containerType]);
                $containerProduct = $emptyProductStatement->fetch();
                if ($containerProduct === false) {
                    $errors[] = 'No active New Empty ' . $containerType . ' Container product is configured.';
                    $containerProduct = null;
                } else {
                    $containerProductId = (int) $containerProduct['product_id'];
                    if (isset($normalizedLines[$containerProductId])) {
                        $errors[] = 'Select water products only; the matching empty container is added automatically.';
                    } else {
                        $containerProductPrice = (int) round((float) $containerProduct['walk_in_price'] * 100);
                        $subtotalCents += $containerProductPrice * $containerQuantity;
                        if ($subtotalCents > 999999999999) {
                            $errors[] = 'Order subtotal exceeds the supported total.';
                        }
                    }
                }
            }

            $depositCents = 0;
            if ($orderForm['container_mode'] === 'Borrow'
                && pos_decimal_amount($orderForm['deposit_per_container'])
            ) {
                $depositCents = (int) round((float) $orderForm['deposit_per_container'] * 100)
                    * $containerQuantity;
                if ($depositCents > 9999999999) {
                    $errors[] = 'Container deposit total exceeds the supported deposit amount.';
                }
            }
            $totalCents = $subtotalCents + $depositCents;
            if ($totalCents > 999999999999) {
                $errors[] = 'Order total exceeds the supported amount.';
            }
            $totalAmount = $totalCents / 100;
            $paymentAmount = $orderForm['payment_amount'];
            if ($paymentAmount === '') {
                $paymentAmount = number_format($totalAmount, 2, '.', '');
                $orderForm['payment_amount'] = $paymentAmount;
            }
            if (!pos_decimal_amount($paymentAmount)) {
                $errors[] = 'Payment amount must be a non-negative amount with up to 2 decimals.';
            } elseif ((int) round((float) $paymentAmount * 100) > $totalCents) {
                $errors[] = 'Payment cannot exceed the order total. Record exact change separately at the register.';
            }
            if ($customerId === null
                && pos_decimal_amount($paymentAmount)
                && (int) round((float) $paymentAmount * 100) < $totalCents
            ) {
                $errors[] = 'A walk-in without a selected customer must pay the full order total.';
            }
            if ($orderForm['container_mode'] === 'Borrow'
                && ($customerId === null || $containerType === '')
            ) {
                $errors[] = 'Borrow orders require a registered customer and a Round or Slim water product.';
            }
            if ($orderForm['container_mode'] === 'Swap'
                && ($customerId === null || $containerType === '')
            ) {
                $errors[] = 'Swap orders require a registered customer and a Round or Slim water product.';
            }
            if ($orderForm['container_mode'] === 'Buy New Container' && $containerType === '') {
                $errors[] = 'Buy New Container orders require a Round or Slim water product.';
            }

            if ($errors === []) {
                $paidCents = (int) round((float) $paymentAmount * 100);
                try {
                    $pdo->beginTransaction();

                    if ($customerId !== null) {
                        $customerStatement = $pdo->prepare(
                            'SELECT customer_id, customer_status, credit_limit
                             FROM customers
                             WHERE customer_id = :customer_id
                             FOR UPDATE'
                        );
                        $customerStatement->execute(['customer_id' => $customerId]);
                        $customer = $customerStatement->fetch();
                        if ($customer === false || $customer['customer_status'] !== 'Active') {
                            throw new DomainException('Select an existing active customer for this order.');
                        }
                        $unpaidStatement = $pdo->prepare(
                            "SELECT COALESCE(SUM(
                                GREATEST(
                                    o.total_amount - COALESCE(paid.total_paid, 0),
                                    0
                                )
                             ), 0)
                             FROM orders o
                             LEFT JOIN (
                                 SELECT order_id, SUM(payment_amount) AS total_paid
                                 FROM payments
                                 WHERE payment_status = 'Completed'
                                 GROUP BY order_id
                             ) paid ON paid.order_id = o.order_id
                             WHERE o.customer_id = :customer_id
                               AND o.payment_status IN ('Unpaid', 'Partially Paid', 'Credit')"
                        );
                        $unpaidStatement->execute(['customer_id' => $customerId]);
                        $existingCredit = (int) round((float) $unpaidStatement->fetchColumn() * 100);
                        $creditLimitCents = (int) round((float) $customer['credit_limit'] * 100);
                        $newBalanceCents = $totalCents - $paidCents;
                        if ($newBalanceCents > 0
                            && $existingCredit + $newBalanceCents > $creditLimitCents
                        ) {
                            throw new DomainException(
                                'Remaining balance exceeds this customer’s available credit limit.'
                            );
                        }
                    }

                    $productIds = array_keys($productsById);
                    if ($containerProduct !== null) {
                        $productIds[] = (int) $containerProduct['product_id'];
                    }
                    $productIds = array_values(array_unique($productIds));
                    sort($productIds, SORT_NUMERIC);
                    if ($productIds !== []) {
                        $productPlaceholders = implode(',', array_fill(0, count($productIds), '?'));
                        $lockProducts = $pdo->prepare(
                            "SELECT product_id, walk_in_price, product_status
                             FROM products
                             WHERE product_id IN ({$productPlaceholders})
                             ORDER BY product_id
                             FOR UPDATE"
                        );
                        $lockProducts->execute($productIds);
                        $lockedProducts = [];
                        foreach ($lockProducts->fetchAll() as $lockedProduct) {
                            $lockedProducts[(int) $lockedProduct['product_id']] = $lockedProduct;
                        }
                        foreach ($productsById as $productId => $product) {
                            if (!isset($lockedProducts[$productId])
                                || $lockedProducts[$productId]['product_status'] !== 'Active'
                                || (int) round((float) $lockedProducts[$productId]['walk_in_price'] * 100)
                                    !== (int) round((float) $product['walk_in_price'] * 100)
                            ) {
                                throw new DomainException('A product or price changed while creating the order. Refresh and retry.');
                            }
                        }
                    }

                    $assetRows = [];
                    if (in_array($orderForm['container_mode'], ['Borrow', 'Buy New Container', 'Swap'], true)) {
                        $assetStatement = $pdo->prepare(
                            'SELECT container_id, total_quantity, in_station_quantity,
                                    with_customers_quantity
                             FROM container_assets
                             WHERE container_type = :container_type
                             ORDER BY container_id
                             FOR UPDATE'
                        );
                        $assetStatement->execute(['container_type' => $containerType]);
                        $assetRows = $assetStatement->fetchAll();
                        $availableQuantity = array_sum(array_map(
                            static function (array $asset): int {
                                return (int) $asset['in_station_quantity'];
                            },
                            $assetRows
                        ));
                        if ($assetRows === []
                            || (in_array($orderForm['container_mode'], ['Borrow', 'Buy New Container'], true)
                                && $availableQuantity < $containerQuantity)
                        ) {
                            throw new DomainException(
                                $assetRows === []
                                    ? 'Add the selected container type in the container inventory before checkout.'
                                    : 'Insufficient ' . $containerType . ' container inventory for this order.'
                            );
                        }
                    }

                    $orderNumber = 'WI-' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))
                        ->format('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $orderStatus = pos_order_payment_status($paidCents / 100, $totalAmount);
                    $orderStatement = $pdo->prepare(
                        "INSERT INTO orders
                            (order_number, customer_id, order_type, container_mode, order_date,
                             subtotal, discount_amount, total_amount, payment_status,
                             delivery_status, created_by, remarks)
                         VALUES
                            (:order_number, :customer_id, 'Walk-in', :container_mode,
                             :order_date, :subtotal, 0.00, :total_amount, :payment_status,
                             'Not Applicable', :created_by, :remarks)"
                    );
                    $orderStatement->execute([
                        'order_number' => $orderNumber,
                        'customer_id' => $customerId,
                        'container_mode' => $orderForm['container_mode'],
                        'order_date' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))
                            ->format('Y-m-d H:i:s'),
                        'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
                        'total_amount' => number_format($totalAmount, 2, '.', ''),
                        'payment_status' => $orderStatus,
                        'created_by' => (int) current_user()['user_id'],
                        'remarks' => $orderForm['remarks'] !== '' ? $orderForm['remarks'] : null,
                    ]);
                    $orderId = (int) $pdo->lastInsertId();

                    $itemStatement = $pdo->prepare(
                        'INSERT INTO order_items
                            (order_id, product_id, quantity, unit_price, subtotal, container_type)
                         VALUES
                            (:order_id, :product_id, :quantity, :unit_price, :subtotal, :container_type)'
                    );
                    foreach ($normalizedLines as $productId => $quantity) {
                        $product = $productsById[$productId];
                        $priceCents = (int) round((float) $product['walk_in_price'] * 100);
                        $itemStatement->execute([
                            'order_id' => $orderId,
                            'product_id' => $productId,
                            'quantity' => $quantity,
                            'unit_price' => number_format($priceCents / 100, 2, '.', ''),
                            'subtotal' => number_format(($priceCents * $quantity) / 100, 2, '.', ''),
                            'container_type' => $product['container_type'],
                        ]);
                    }
                    if ($containerProduct !== null) {
                        if (!isset($lockedProducts[(int) $containerProduct['product_id']])
                            || $lockedProducts[(int) $containerProduct['product_id']]['product_status'] !== 'Active'
                            || (int) round(
                                (float) $lockedProducts[(int) $containerProduct['product_id']]['walk_in_price'] * 100
                            ) !== (int) round((float) $containerProduct['walk_in_price'] * 100)
                        ) {
                            throw new DomainException('The empty-container product changed while creating the order. Refresh and retry.');
                        }
                    }

                    if ($containerProduct !== null) {
                        $productId = (int) $containerProduct['product_id'];
                        $priceCents = (int) round((float) $containerProduct['walk_in_price'] * 100);
                        $itemStatement->execute([
                            'order_id' => $orderId,
                            'product_id' => $productId,
                            'quantity' => $containerQuantity,
                            'unit_price' => number_format($priceCents / 100, 2, '.', ''),
                            'subtotal' => number_format(($priceCents * $containerQuantity) / 100, 2, '.', ''),
                            'container_type' => $containerType,
                        ]);
                    }

                    $ledgerEntries = [];
                    if (in_array($orderForm['container_mode'], ['Borrow', 'Buy New Container'], true)) {
                        $remaining = $containerQuantity;
                        foreach ($assetRows as $asset) {
                            $portion = min($remaining, (int) $asset['in_station_quantity']);
                            if ($portion < 1) {
                                continue;
                            }
                            if ($orderForm['container_mode'] === 'Borrow') {
                                $movement = $pdo->prepare(
                                    'UPDATE container_assets
                                     SET in_station_quantity = in_station_quantity - :station_out,
                                         with_customers_quantity = with_customers_quantity + :customer_in
                                     WHERE container_id = :container_id
                                       AND in_station_quantity >= :required'
                                );
                                $movement->execute([
                                    'station_out' => $portion,
                                    'customer_in' => $portion,
                                    'container_id' => (int) $asset['container_id'],
                                    'required' => $portion,
                                ]);
                            } else {
                                $movement = $pdo->prepare(
                                    'UPDATE container_assets
                                     SET total_quantity = total_quantity - :total_out,
                                         in_station_quantity = in_station_quantity - :station_out
                                     WHERE container_id = :container_id
                                       AND total_quantity >= :required_total
                                       AND in_station_quantity >= :required_station'
                                );
                                $movement->execute([
                                    'total_out' => $portion,
                                    'station_out' => $portion,
                                    'container_id' => (int) $asset['container_id'],
                                    'required_total' => $portion,
                                    'required_station' => $portion,
                                ]);
                            }
                            if ($movement->rowCount() !== 1) {
                                throw new DomainException('Container inventory changed. Refresh and try again.');
                            }
                            $oldContainerBalance = [
                                'total_quantity' => (int) $asset['total_quantity'],
                                'in_station_quantity' => (int) $asset['in_station_quantity'],
                                'with_customers_quantity' => (int) $asset['with_customers_quantity'],
                            ];
                            $newContainerBalance = $oldContainerBalance;
                            if ($orderForm['container_mode'] === 'Borrow') {
                                $newContainerBalance['in_station_quantity'] -= $portion;
                                $newContainerBalance['with_customers_quantity'] += $portion;
                            } else {
                                $newContainerBalance['total_quantity'] -= $portion;
                                $newContainerBalance['in_station_quantity'] -= $portion;
                            }
                            audit_log_record(
                                $pdo,
                                'Container Balance Changed',
                                $orderForm['container_mode'] . ' ' . $portion . ' ' . $containerType
                                    . ' container(s) for walk-in order ' . $orderNumber . '.',
                                'container_assets',
                                (int) $asset['container_id'],
                                $oldContainerBalance,
                                $newContainerBalance
                            );

                            if ($orderForm['container_mode'] === 'Borrow') {
                                $ledgerStatement = $pdo->prepare(
                                    "INSERT INTO gallon_ledgers
                                        (customer_id, container_id, order_id, transaction_type, quantity,
                                         due_return_date, return_status, remarks, recorded_by)
                                     VALUES
                                        (:customer_id, :container_id, :order_id, 'Borrowed', :quantity,
                                         :due_return_date, 'Pending', :remarks, :recorded_by)"
                                );
                                $ledgerStatement->execute([
                                    'customer_id' => $customerId,
                                    'container_id' => (int) $asset['container_id'],
                                    'order_id' => $orderId,
                                    'quantity' => $portion,
                                    'due_return_date' => $orderForm['due_return_date'],
                                    'remarks' => 'Borrowed with walk-in order ' . $orderNumber,
                                    'recorded_by' => (int) current_user()['user_id'],
                                ]);
                                $ledgerId = (int) $pdo->lastInsertId();
                                audit_log_record(
                                    $pdo,
                                    'Gallon Ledger Recorded',
                                    'Borrowed containers for walk-in order ' . $orderNumber . '.',
                                    'gallon_ledgers',
                                    $ledgerId,
                                    null,
                                    [
                                        'customer_id' => $customerId,
                                        'container_id' => (int) $asset['container_id'],
                                        'transaction_type' => 'Borrowed',
                                        'quantity' => $portion,
                                        'due_return_date' => $orderForm['due_return_date'],
                                    ]
                                );
                                $ledgerEntries[] = [
                                    'ledger_id' => $ledgerId,
                                    'quantity' => $portion,
                                ];
                            }
                            $remaining -= $portion;
                            if ($remaining === 0) {
                                break;
                            }
                        }
                        if ($remaining !== 0) {
                            throw new DomainException('Container inventory changed. Refresh and try again.');
                        }
                    }

                    if ($orderForm['container_mode'] === 'Swap') {
                        if ($customerId === null) {
                            throw new DomainException('Swap orders require a registered customer.');
                        }
                        $assetId = (int) $assetRows[0]['container_id'];
                        $swapStatement = $pdo->prepare(
                            "INSERT INTO gallon_ledgers
                                (customer_id, container_id, order_id, transaction_type, quantity,
                                 return_status, remarks, recorded_by)
                             VALUES
                                (:customer_id, :container_id, :order_id, 'Swapped', :quantity,
                                 'Not Applicable', :remarks, :recorded_by)"
                        );
                        $swapStatement->execute([
                            'customer_id' => $customerId,
                            'container_id' => $assetId,
                            'order_id' => $orderId,
                            'quantity' => $containerQuantity,
                            'remarks' => 'Full-for-empty swap with walk-in order ' . $orderNumber,
                            'recorded_by' => (int) current_user()['user_id'],
                        ]);
                        audit_log_record(
                            $pdo,
                            'Gallon Ledger Recorded',
                            'Recorded a full-for-empty container swap for walk-in order ' . $orderNumber . '.',
                            'gallon_ledgers',
                            (int) $pdo->lastInsertId(),
                            null,
                            [
                                'customer_id' => $customerId,
                                'container_id' => $assetId,
                                'transaction_type' => 'Swapped',
                                'quantity' => $containerQuantity,
                            ]
                        );
                    }

                    if ($depositCents > 0) {
                        $depositStatement = $pdo->prepare(
                            'INSERT INTO container_deposits
                                (customer_id, order_id, ledger_id, deposit_amount, refunded_amount,
                                 deposit_status, remarks)
                             VALUES
                                (:customer_id, :order_id, :ledger_id, :deposit_amount, 0.00,
                                 \'Held\', :remarks)'
                        );
                        $remainingDepositCents = $depositCents;
                        foreach ($ledgerEntries as $ledgerIndex => $ledgerEntry) {
                            $portionDepositCents = $ledgerIndex === count($ledgerEntries) - 1
                                ? $remainingDepositCents
                                : (int) round(
                                    $depositCents * $ledgerEntry['quantity'] / max($containerQuantity, 1)
                                );
                            $remainingDepositCents -= $portionDepositCents;
                            $depositStatement->execute([
                                'customer_id' => $customerId,
                                'order_id' => $orderId,
                                'ledger_id' => $ledgerEntry['ledger_id'],
                                'deposit_amount' => number_format($portionDepositCents / 100, 2, '.', ''),
                                'remarks' => 'Refundable deposit: ' . $orderNumber,
                            ]);
                            $depositId = (int) $pdo->lastInsertId();
                            audit_log_record(
                                $pdo,
                                'Container Deposit Recorded',
                                'Recorded a refundable deposit with walk-in order ' . $orderNumber . '.',
                                'container_deposits',
                                $depositId,
                                null,
                                [
                                    'customer_id' => $customerId,
                                    'order_id' => $orderId,
                                    'ledger_id' => $ledgerEntry['ledger_id'],
                                    'deposit_amount' => number_format($portionDepositCents / 100, 2, '.', ''),
                                    'deposit_status' => 'Held',
                                ]
                            );
                        }
                    }

                    if ($paidCents > 0) {
                        $paymentStatement = $pdo->prepare(
                            "INSERT INTO payments
                                (order_id, payment_method, payment_amount, payment_status,
                                 received_by, reference_number)
                             VALUES
                                (:order_id, :payment_method, :payment_amount, 'Completed',
                                 :received_by, :reference_number)"
                        );
                        $paymentStatement->execute([
                            'order_id' => $orderId,
                            'payment_method' => $orderForm['payment_method'],
                            'payment_amount' => number_format($paidCents / 100, 2, '.', ''),
                            'received_by' => (int) current_user()['user_id'],
                            'reference_number' => $orderForm['reference_number'] !== ''
                                ? $orderForm['reference_number']
                                : null,
                        ]);
                        audit_log_record(
                            $pdo,
                            'Payment Recorded',
                            'Recorded an initial payment for walk-in order ' . $orderNumber . '.',
                            'payments',
                            (int) $pdo->lastInsertId(),
                            null,
                            [
                                'order_id' => $orderId,
                                'payment_method' => $orderForm['payment_method'],
                                'payment_amount' => number_format($paidCents / 100, 2, '.', ''),
                                'payment_status' => 'Completed',
                            ]
                        );
                    }

                    audit_log_record(
                        $pdo,
                        'Order Created',
                        'Created walk-in order ' . $orderNumber . '.',
                        'orders',
                        $orderId,
                        null,
                        [
                            'order_number' => $orderNumber,
                            'customer_id' => $customerId,
                            'order_type' => 'Walk-in',
                            'container_mode' => $orderForm['container_mode'],
                            'total_amount' => number_format($totalAmount, 2, '.', ''),
                            'payment_status' => $orderStatus,
                            'delivery_status' => 'Not Applicable',
                        ]
                    );

                    if ($customerId !== null) {
                        refresh_customer_refill_prediction($pdo, $customerId);
                    }

                    $pdo->commit();
                    header('Location: ' . app_base_url('modules/orders/index.php?receipt=' . $orderId));
                    exit;
                } catch (DomainException $exception) {
                    pos_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    pos_rollback($pdo);
                    error_log('Walk-in order transaction failed: ' . $exception->getMessage());
                    $errors[] = 'The order could not be completed. No order, payment, deposit, or container changes were saved.';
                } catch (Throwable $exception) {
                    pos_rollback($pdo);
                    error_log('Walk-in order processing failed: ' . $exception->getMessage());
                    $errors[] = 'The order could not be completed. No transaction changes were saved.';
                }
            }
        } elseif ($action === 'record_payment') {
            $orderId = filter_var(
                $_POST['order_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $paymentMethod = pos_input($_POST, 'payment_method');
            $paymentAmount = pos_input($_POST, 'payment_amount');
            $referenceNumber = pos_input($_POST, 'reference_number');
            if ($orderId === false) {
                $errors[] = 'The selected order is invalid.';
            }
            if (!in_array($paymentMethod, $paymentMethods, true)) {
                $errors[] = 'Select Cash or GCash as the payment method.';
            }
            if (!pos_decimal_amount($paymentAmount) || (float) $paymentAmount <= 0) {
                $errors[] = 'Additional payment must be greater than zero.';
            }
            if (strlen($referenceNumber) > 100) {
                $errors[] = 'Payment reference must be 100 characters or fewer.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $orderLock = $pdo->prepare(
                        'SELECT order_id, order_number, customer_id, total_amount, payment_status
                         FROM orders
                         WHERE order_id = :order_id AND order_type = \'Walk-in\'
                         FOR UPDATE'
                    );
                    $orderLock->execute(['order_id' => $orderId]);
                    $order = $orderLock->fetch();
                    if ($order === false) {
                        throw new DomainException('The walk-in order no longer exists.');
                    }
                    if ($order['payment_status'] === 'Paid') {
                        throw new DomainException('This order is already paid.');
                    }

                    $paidStatement = $pdo->prepare(
                        "SELECT COALESCE(SUM(payment_amount), 0)
                         FROM payments
                         WHERE order_id = :order_id AND payment_status = 'Completed'"
                    );
                    $paidStatement->execute(['order_id' => $orderId]);
                    $paidCents = (int) round((float) $paidStatement->fetchColumn() * 100);
                    $amountCents = (int) round((float) $paymentAmount * 100);
                    $totalCents = (int) round((float) $order['total_amount'] * 100);
                    if ($amountCents > $totalCents - $paidCents) {
                        throw new DomainException('Additional payment cannot exceed the remaining balance.');
                    }
                    if ($order['customer_id'] !== null) {
                        $customerLock = $pdo->prepare(
                            'SELECT customer_id FROM customers WHERE customer_id = :customer_id FOR UPDATE'
                        );
                        $customerLock->execute(['customer_id' => (int) $order['customer_id']]);
                    }

                    $paymentInsert = $pdo->prepare(
                        "INSERT INTO payments
                            (order_id, payment_method, payment_amount, payment_status,
                             received_by, reference_number)
                         VALUES
                            (:order_id, :payment_method, :payment_amount, 'Completed',
                             :received_by, :reference_number)"
                    );
                    $paymentInsert->execute([
                        'order_id' => $orderId,
                        'payment_method' => $paymentMethod,
                        'payment_amount' => number_format($amountCents / 100, 2, '.', ''),
                        'received_by' => (int) current_user()['user_id'],
                        'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
                    ]);
                    $paymentId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Payment Recorded',
                        'Recorded an additional payment for order ' . $order['order_number'] . '.',
                        'payments',
                        $paymentId,
                        null,
                        [
                            'order_id' => (int) $orderId,
                            'payment_method' => $paymentMethod,
                            'payment_amount' => number_format($amountCents / 100, 2, '.', ''),
                            'payment_status' => 'Completed',
                        ]
                    );
                    $newStatus = pos_order_payment_status(($paidCents + $amountCents) / 100, $totalCents / 100);
                    $statusUpdate = $pdo->prepare(
                        'UPDATE orders SET payment_status = :payment_status WHERE order_id = :order_id'
                    );
                    $statusUpdate->execute([
                        'payment_status' => $newStatus,
                        'order_id' => $orderId,
                    ]);
                    if ($newStatus !== $order['payment_status']) {
                        audit_log_record(
                            $pdo,
                            'Order Payment Status Changed',
                            'Updated payment status for order ' . $order['order_number'] . '.',
                            'orders',
                            (int) $orderId,
                            ['payment_status' => $order['payment_status']],
                            ['payment_status' => $newStatus]
                        );
                    }
                    $pdo->commit();
                    header('Location: ' . app_base_url('modules/orders/index.php?receipt=' . $orderId));
                    exit;
                } catch (DomainException $exception) {
                    pos_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    pos_rollback($pdo);
                    error_log('Additional POS payment failed: ' . $exception->getMessage());
                    $errors[] = 'Payment could not be recorded. Please retry.';
                }
            }
        } else {
            $errors[] = 'Select a valid order action.';
        }
    }
}

$activeCustomers = $pdo->query(
    "SELECT customer_id, customer_name, contact_number, credit_limit
     FROM customers
     WHERE customer_status = 'Active'
     ORDER BY customer_name"
)->fetchAll();
$activeProducts = $pdo->query(
    "SELECT product_id, product_name, water_type, container_type, unit, walk_in_price
     FROM products
     WHERE product_status = 'Active' AND water_type <> 'Other'
     ORDER BY water_type, container_type, product_name"
)->fetchAll();
$emptyContainerPrices = ['Round' => '0.00', 'Slim' => '0.00', 'Other' => '0.00'];
$emptyContainerPriceRows = $pdo->query(
    "SELECT container_type, walk_in_price
     FROM products
     WHERE product_status = 'Active'
       AND product_name LIKE 'New Empty%'
     ORDER BY product_id"
)->fetchAll();
$emptyContainerPriceSet = [];
foreach ($emptyContainerPriceRows as $emptyProductPrice) {
    $emptyType = (string) $emptyProductPrice['container_type'];
    if (isset($emptyContainerPrices[$emptyType]) && !isset($emptyContainerPriceSet[$emptyType])) {
        $emptyContainerPrices[$emptyType] = (string) $emptyProductPrice['walk_in_price'];
        $emptyContainerPriceSet[$emptyType] = true;
    }
}
$receipt = null;
$receiptItems = [];
$receiptPayments = [];
$receiptDeposit = 0.0;
$receiptPaid = 0.0;
$receiptBalance = 0.0;
if (isset($_GET['receipt'])) {
    $receiptId = filter_var($_GET['receipt'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($receiptId !== false) {
        $receiptStatement = $pdo->prepare(
            'SELECT o.*, c.customer_name, c.contact_number, c.address,
                    u.username AS cashier_name
             FROM orders o
             LEFT JOIN customers c ON c.customer_id = o.customer_id
             LEFT JOIN users u ON u.user_id = o.created_by
             WHERE o.order_id = :order_id AND o.order_type = \'Walk-in\'
             LIMIT 1'
        );
        $receiptStatement->execute(['order_id' => $receiptId]);
        $receipt = $receiptStatement->fetch();
        if ($receipt !== false) {
            $receiptItemStatement = $pdo->prepare(
                'SELECT oi.quantity, oi.unit_price, oi.subtotal, oi.container_type,
                        p.product_name, p.water_type, p.unit
                 FROM order_items oi
                 INNER JOIN products p ON p.product_id = oi.product_id
                 WHERE oi.order_id = :order_id
                 ORDER BY oi.order_item_id'
            );
            $receiptItemStatement->execute(['order_id' => $receiptId]);
            $receiptItems = $receiptItemStatement->fetchAll();
            $receiptPaymentStatement = $pdo->prepare(
                'SELECT payment_method, payment_amount, payment_date, reference_number
                 FROM payments
                 WHERE order_id = :order_id AND payment_status = \'Completed\'
                 ORDER BY payment_id'
            );
            $receiptPaymentStatement->execute(['order_id' => $receiptId]);
            $receiptPayments = $receiptPaymentStatement->fetchAll();
            $receiptDepositStatement = $pdo->prepare(
                'SELECT COALESCE(SUM(deposit_amount), 0)
                 FROM container_deposits
                 WHERE order_id = :order_id'
            );
            $receiptDepositStatement->execute(['order_id' => $receiptId]);
            $receiptDeposit = (float) $receiptDepositStatement->fetchColumn();
            foreach ($receiptPayments as $payment) {
                $receiptPaid += (float) $payment['payment_amount'];
            }
            $receiptBalance = max(0, (float) $receipt['total_amount'] - $receiptPaid);
        } else {
            $receipt = null;
        }
    }
}

$orderHistory = $pdo->query(
    "SELECT o.order_id, o.order_number, o.order_date, o.container_mode,
            o.subtotal, o.total_amount, o.payment_status,
            c.customer_name,
            COALESCE(paid.total_paid, 0) AS total_paid
     FROM orders o
     LEFT JOIN customers c ON c.customer_id = o.customer_id
     LEFT JOIN (
         SELECT order_id, SUM(payment_amount) AS total_paid
         FROM payments
         WHERE payment_status = 'Completed'
         GROUP BY order_id
     ) paid ON paid.order_id = o.order_id
     WHERE o.order_type = 'Walk-in'
     ORDER BY o.order_date DESC, o.order_id DESC
     LIMIT 30"
)->fetchAll();

$pageTitle = $receipt !== null ? 'Walk-in Receipt' : 'Point of Sale & Orders';
$activeMenu = 'orders';
require __DIR__ . '/../../includes/header.php';
?>
<?php if ($receipt !== null): ?>
    <script src="<?= escape_html(app_base_url('assets/js/pos.js')) ?>" defer></script>
    <section class="pos-page pos-receipt-page" aria-labelledby="receipt-title">
        <div class="pos-page-heading no-print">
            <div>
                <h1 class="page-heading" id="receipt-title">Walk-in Receipt</h1>
                <p class="page-description">Order <?= escape_html($receipt['order_number']) ?> · transaction saved successfully.</p>
            </div>
            <div class="pos-heading-actions">
                <button class="pos-button" id="pos-print-receipt" type="button">Print receipt</button>
                <a class="pos-button pos-button-secondary" href="<?= escape_html(app_base_url('modules/orders/index.php')) ?>">New order</a>
            </div>
        </div>

        <article class="pos-receipt">
            <header class="pos-receipt-header">
                <div class="pos-brand-mark" aria-hidden="true">W</div>
                <h2>Water Refilling Station</h2>
                <p>Sales receipt</p>
                <strong><?= escape_html($receipt['order_number']) ?></strong>
            </header>
            <div class="pos-receipt-meta">
                <div><span>Date</span><strong><?= escape_html(date('M j, Y g:i A', strtotime((string) $receipt['order_date']))) ?></strong></div>
                <div><span>Customer</span><strong><?= escape_html((string) ($receipt['customer_name'] ?? 'Walk-in customer')) ?></strong></div>
                <?php if (!empty($receipt['contact_number'])): ?><div><span>Contact</span><strong><?= escape_html($receipt['contact_number']) ?></strong></div><?php endif; ?>
                <div><span>Cashier</span><strong><?= escape_html((string) ($receipt['cashier_name'] ?? 'Staff')) ?></strong></div>
                <div><span>Container mode</span><strong><?= escape_html($receipt['container_mode']) ?></strong></div>
            </div>
            <div class="pos-table-wrap">
                <table class="pos-table pos-receipt-items">
                    <thead><tr><th>Item</th><th>Qty</th><th>Price</th><th>Amount</th></tr></thead>
                    <tbody>
                        <?php foreach ($receiptItems as $item): ?>
                            <tr>
                                <td><?= escape_html($item['product_name']) ?><small><?= escape_html($item['water_type'] . ' · ' . $item['container_type']) ?></small></td>
                                <td><?= (int) $item['quantity'] ?></td>
                                <td>₱<?= number_format((float) $item['unit_price'], 2) ?></td>
                                <td>₱<?= number_format((float) $item['subtotal'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="pos-receipt-totals">
                <div><span>Subtotal</span><strong>₱<?= number_format((float) $receipt['subtotal'], 2) ?></strong></div>
                <?php if ($receiptDeposit > 0): ?><div><span>Refundable container deposit</span><strong>₱<?= number_format($receiptDeposit, 2) ?></strong></div><?php endif; ?>
                <div class="pos-total-line"><span>Total</span><strong>₱<?= number_format((float) $receipt['total_amount'], 2) ?></strong></div>
                <div><span>Paid</span><strong>₱<?= number_format($receiptPaid, 2) ?></strong></div>
                <div class="pos-balance-line"><span>Balance</span><strong>₱<?= number_format($receiptBalance, 2) ?></strong></div>
            </div>
            <section class="pos-receipt-payments" aria-label="Payment history">
                <h3>Payments</h3>
                <?php if ($receiptPayments === []): ?>
                    <p>No payment received yet.</p>
                <?php else: ?>
                    <?php foreach ($receiptPayments as $payment): ?>
                        <div><span><?= escape_html($payment['payment_method']) ?> · <?= escape_html(date('M j, Y g:i A', strtotime((string) $payment['payment_date']))) ?></span><strong>₱<?= number_format((float) $payment['payment_amount'], 2) ?></strong></div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
            <p class="pos-receipt-footer">Thank you for your purchase.</p>
        </article>

        <?php if ($receiptBalance > 0 && $receipt['customer_id'] !== null): ?>
            <section class="pos-panel pos-followup-payment no-print" aria-labelledby="additional-payment-title">
                <div class="pos-panel-heading"><div><h2 id="additional-payment-title">Record an additional payment</h2><p>Remaining balance: ₱<?= number_format($receiptBalance, 2) ?></p></div></div>
                <form class="pos-form pos-payment-followup" method="post" action="<?= escape_html(app_base_url('modules/orders/index.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <input type="hidden" name="action" value="record_payment">
                    <input type="hidden" name="order_id" value="<?= (int) $receipt['order_id'] ?>">
                    <label><span>Method</span><select name="payment_method" required><option>Cash</option><option>GCash</option></select></label>
                    <label><span>Amount (₱)</span><input type="number" name="payment_amount" min="0.01" max="<?= number_format($receiptBalance, 2, '.', '') ?>" step="0.01" required></label>
                    <label><span>Reference (optional)</span><input type="text" name="reference_number" maxlength="100"></label>
                    <button class="pos-button" type="submit">Record payment</button>
                </form>
            </section>
        <?php endif; ?>
    </section>
<?php else: ?>
    <section class="pos-page" aria-labelledby="pos-title">
        <div class="pos-page-heading">
            <div>
                <h1 class="page-heading" id="pos-title">Point of Sale &amp; Order Management</h1>
                <p class="page-description">Create walk-in orders, handle container returns, and record payments.</p>
            </div>
        </div>
        <?php if ($flashMessage !== ''): ?><div class="pos-notice pos-notice-success" role="status"><?= escape_html($flashMessage) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="pos-notice pos-notice-error" role="alert"><strong>Order could not be completed</strong><ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>

        <section class="pos-panel" aria-labelledby="create-order-title">
            <div class="pos-panel-heading">
                <div><h2 id="create-order-title">New walk-in order</h2><p>Prices use each product’s walk-in price. The order and all related payments, deposits, and container updates save together.</p></div>
            </div>
            <form class="pos-form" id="pos-order-form" method="post" action="<?= escape_html(app_base_url('modules/orders/index.php')) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="create_order">
                <input type="hidden" id="pos-empty-round-price" value="<?= escape_html($emptyContainerPrices['Round']) ?>">
                <input type="hidden" id="pos-empty-slim-price" value="<?= escape_html($emptyContainerPrices['Slim']) ?>">
                <input type="hidden" id="pos-empty-other-price" value="<?= escape_html($emptyContainerPrices['Other']) ?>">
                <div class="pos-order-options">
                    <label><span>Customer</span><select name="customer_id" id="pos-customer"><option value="">Walk-in (no account)</option>
                        <?php foreach ($activeCustomers as $customer): ?>
                            <option value="<?= (int) $customer['customer_id'] ?>" data-credit="<?= escape_html((string) $customer['credit_limit']) ?>"<?= $orderForm['customer_id'] === (string) $customer['customer_id'] ? ' selected' : '' ?>><?= escape_html($customer['customer_name'] . ($customer['contact_number'] ? ' · ' . $customer['contact_number'] : '')) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><span>Container mode <i>*</i></span><select name="container_mode" id="pos-container-mode" required>
                        <?php foreach ($containerModes as $mode): if ($mode === 'Not Applicable') { continue; } ?>
                            <option value="<?= escape_html($mode) ?>"<?= $orderForm['container_mode'] === $mode ? ' selected' : '' ?>><?= escape_html($mode) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label class="pos-borrow-field"><span>Borrow due date <i>*</i></span><input type="date" name="due_return_date" id="pos-due-date" min="<?= escape_html($today) ?>" value="<?= escape_html($orderForm['due_return_date']) ?>"></label>
                    <label class="pos-borrow-field"><span>Deposit per borrowed container (₱) <i>*</i></span><input type="number" name="deposit_per_container" id="pos-deposit" min="0" max="99999999.99" step="0.01" value="<?= escape_html($orderForm['deposit_per_container']) ?>"></label>
                </div>

                <div class="pos-lines-heading"><div><h3>Water items</h3><p>Round and Slim products must be checked out as separate orders.</p></div><button class="pos-button pos-button-secondary" type="button" id="pos-add-line">Add item</button></div>
                <div class="pos-lines" id="pos-lines">
                    <?php foreach ($submittedLines as $line): ?>
                        <div class="pos-line">
                            <label><span>Water product <i>*</i></span><select name="product_id[]" class="pos-product-select" required>
                                <option value="" data-price="0" data-container="">Choose product</option>
                                <?php foreach ($activeProducts as $product): ?>
                                    <option value="<?= (int) $product['product_id'] ?>" data-price="<?= escape_html((string) $product['walk_in_price']) ?>" data-container="<?= escape_html($product['container_type']) ?>"<?= $line['product_id'] === (string) $product['product_id'] ? ' selected' : '' ?>>
                                        <?= escape_html($product['water_type'] . ' · ' . $product['container_type'] . ' · ' . $product['product_name'] . ' — ₱' . number_format((float) $product['walk_in_price'], 2)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select></label>
                            <label><span>Quantity <i>*</i></span><input type="number" name="quantity[]" class="pos-quantity" min="1" max="1000" step="1" required value="<?= escape_html($line['quantity']) ?>"></label>
                            <button class="pos-remove-line" type="button" aria-label="Remove item">Remove</button>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="pos-checkout-grid">
                    <div class="pos-checkout-options">
                        <label><span>Payment method <i>*</i></span><select name="payment_method" required>
                            <?php foreach ($paymentMethods as $method): ?><option value="<?= escape_html($method) ?>"<?= $orderForm['payment_method'] === $method ? ' selected' : '' ?>><?= escape_html($method) ?></option><?php endforeach; ?>
                        </select></label>
                        <label><span>Amount paid now (₱) <i>*</i></span><input type="number" id="pos-payment-amount" name="payment_amount" min="0" step="0.01" value="<?= escape_html($orderForm['payment_amount']) ?>" required></label>
                        <label><span>GCash reference (optional)</span><input type="text" name="reference_number" maxlength="100" value="<?= escape_html($orderForm['reference_number']) ?>"></label>
                        <label><span>Order remarks</span><input type="text" name="remarks" maxlength="255" value="<?= escape_html($orderForm['remarks']) ?>"></label>
                    </div>
                    <aside class="pos-totals" aria-live="polite">
                        <div><span>Subtotal</span><strong id="pos-subtotal">₱0.00</strong></div>
                        <div id="pos-deposit-total-row" hidden><span>Refundable deposits</span><strong id="pos-deposit-total">₱0.00</strong></div>
                        <div class="pos-total-line"><span>Order total</span><strong id="pos-total">₱0.00</strong></div>
                        <p id="pos-payment-hint">Remaining balance is allowed only for a selected customer within their credit limit.</p>
                    </aside>
                </div>
                <button class="pos-button pos-submit-button" type="submit">Create order and receive payment</button>
            </form>
        </section>

        <section class="pos-panel" id="order-history" aria-labelledby="order-history-title">
            <div class="pos-panel-heading"><div><h2 id="order-history-title">Walk-in transaction history</h2><p>Most recent 30 walk-in orders. Open a row to print its receipt or record more payment.</p></div></div>
            <div class="pos-table-wrap">
                <table class="pos-table">
                    <thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Container</th><th>Total</th><th>Paid</th><th>Status</th><th>Receipt</th></tr></thead>
                    <tbody>
                        <?php if ($orderHistory === []): ?>
                            <tr><td class="pos-empty" colspan="8">No walk-in orders have been recorded.</td></tr>
                        <?php else: ?>
                            <?php foreach ($orderHistory as $order): ?>
                                <tr>
                                    <td><strong><?= escape_html($order['order_number']) ?></strong></td>
                                    <td><?= escape_html(date('M j, Y g:i A', strtotime((string) $order['order_date']))) ?></td>
                                    <td><?= escape_html((string) ($order['customer_name'] ?? 'Walk-in customer')) ?></td>
                                    <td><?= escape_html($order['container_mode']) ?></td>
                                    <td>₱<?= number_format((float) $order['total_amount'], 2) ?></td>
                                    <td>₱<?= number_format((float) $order['total_paid'], 2) ?></td>
                                    <td><span class="pos-status <?= escape_html(strtolower(str_replace(' ', '-', $order['payment_status']))) ?>"><?= escape_html($order['payment_status']) ?></span></td>
                                    <td><a class="pos-link" href="<?= escape_html(app_base_url('modules/orders/index.php?receipt=' . (int) $order['order_id'])) ?>">Receipt</a></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </section>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>