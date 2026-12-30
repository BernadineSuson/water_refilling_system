<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('Delivery Rider');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/refill-predictions.php';
require_once __DIR__ . '/../includes/audit-log.php';

$user = current_user();
$riderId = (int) ($user['user_id'] ?? 0);
$actorName = (string) ($user['display_name'] ?? $user['username'] ?? 'Rider');
$errors = [];
$flashMessage = $_SESSION['rider_delivery_flash'] ?? '';
unset($_SESSION['rider_delivery_flash']);

function rider_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function rider_set_flash(string $message): void
{
    $_SESSION['rider_delivery_flash'] = $message;
}

function rider_valid_money(string $amount): bool
{
    return preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amount) === 1
        && (float) $amount <= 9999999999.99;
}

function rider_rollback(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

function rider_balance_for_asset(PDO $pdo, int $customerId, int $containerId): int
{
    $statement = $pdo->prepare(
        "SELECT COALESCE(SUM(
            CASE
                WHEN transaction_type = 'Borrowed' THEN quantity
                WHEN transaction_type IN ('Returned', 'Lost', 'Damaged') THEN -quantity
                ELSE 0
            END
         ), 0)
         FROM gallon_ledgers
         WHERE customer_id = :customer_id AND container_id = :container_id"
    );
    $statement->execute([
        'customer_id' => $customerId,
        'container_id' => $containerId,
    ]);

    return (int) $statement->fetchColumn();
}

function rider_record_ledger(
    PDO $pdo,
    int $customerId,
    int $containerId,
    int $orderId,
    string $type,
    int $quantity,
    int $riderId,
    string $remarks
): void {
    $status = $type === 'Borrowed' ? 'Pending' : ($type === 'Returned' ? 'Returned' : 'Not Applicable');
    $statement = $pdo->prepare(
        'INSERT INTO gallon_ledgers
            (customer_id, container_id, order_id, transaction_type, quantity,
             return_status, remarks, recorded_by)
         VALUES
            (:customer_id, :container_id, :order_id, :transaction_type, :quantity,
             :return_status, :remarks, :recorded_by)'
    );
    $statement->execute([
        'customer_id' => $customerId,
        'container_id' => $containerId,
        'order_id' => $orderId,
        'transaction_type' => $type,
        'quantity' => $quantity,
        'return_status' => $status,
        'remarks' => $remarks,
        'recorded_by' => $riderId,
    ]);
    audit_log_record(
        $pdo,
        'Gallon Ledger Recorded',
        $type . ' container movement recorded for delivery order ' . $orderId . '.',
        'gallon_ledgers',
        (int) $pdo->lastInsertId(),
        null,
        [
            'order_id' => $orderId,
            'customer_id' => $customerId,
            'container_id' => $containerId,
            'transaction_type' => $type,
            'quantity' => $quantity,
        ]
    );
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = rider_input($_POST, 'action');

        if ($action === 'start_trip') {
            $tripId = filter_var(
                $_POST['trip_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($tripId === false) {
                $errors[] = 'The selected trip is invalid.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $tripStatement = $pdo->prepare(
                        'SELECT trip_id, trip_status
                         FROM delivery_trips
                         WHERE trip_id = :trip_id AND rider_id = :rider_id
                         FOR UPDATE'
                    );
                    $tripStatement->execute([
                        'trip_id' => $tripId,
                        'rider_id' => $riderId,
                    ]);
                    $trip = $tripStatement->fetch();
                    if ($trip === false) {
                        throw new DomainException('This trip is not assigned to your rider account.');
                    }
                    if (!in_array($trip['trip_status'], ['Assigned', 'Pending'], true)) {
                        throw new DomainException('Only an assigned trip can be started.');
                    }

                    $loadStatement = $pdo->prepare(
                        "SELECT COALESCE(SUM(oi.quantity), 0)
                         FROM orders o
                         INNER JOIN order_items oi ON oi.order_id = o.order_id
                         INNER JOIN products p ON p.product_id = oi.product_id
                         WHERE o.trip_id = :trip_id
                           AND o.delivery_status = 'Batched'
                           AND p.water_type <> 'Other'
                           AND p.container_type IN ('Round', 'Slim')"
                    );
                    $loadStatement->execute(['trip_id' => $tripId]);
                    $fullGallonsLoaded = (int) $loadStatement->fetchColumn();

                    $tripUpdate = $pdo->prepare(
                        "UPDATE delivery_trips
                         SET trip_status = 'In Transit',
                             full_gallons_loaded = :full_gallons_loaded
                         WHERE trip_id = :trip_id AND rider_id = :rider_id"
                    );
                    $tripUpdate->execute([
                        'full_gallons_loaded' => $fullGallonsLoaded,
                        'trip_id' => $tripId,
                        'rider_id' => $riderId,
                    ]);
                    $ordersUpdate = $pdo->prepare(
                        "UPDATE orders
                         SET delivery_status = 'In Transit'
                         WHERE trip_id = :trip_id AND delivery_status = 'Batched'"
                    );
                    $ordersUpdate->execute(['trip_id' => $tripId]);
                    if ($ordersUpdate->rowCount() < 1) {
                        throw new DomainException('This trip has no batched orders to start.');
                    }
                    $startedOrdersStatement = $pdo->prepare(
                        "SELECT order_id
                         FROM orders
                         WHERE trip_id = :trip_id AND delivery_status = 'In Transit'"
                    );
                    $startedOrdersStatement->execute(['trip_id' => (int) $tripId]);
                    foreach ($startedOrdersStatement->fetchAll(PDO::FETCH_COLUMN) as $startedOrderId) {
                        audit_log_record(
                            $pdo,
                            'Delivery Order Status Changed',
                            'Rider started trip ' . (int) $tripId . ' and moved its order in transit.',
                            'orders',
                            (int) $startedOrderId,
                            ['delivery_status' => 'Batched'],
                            ['delivery_status' => 'In Transit']
                        );
                    }
                    audit_log_record(
                        $pdo,
                        'Delivery Trip Status Changed',
                        'Rider started trip ' . (int) $tripId . '.',
                        'delivery_trips',
                        (int) $tripId,
                        ['trip_status' => $trip['trip_status']],
                        ['trip_status' => 'In Transit']
                    );
                    $pdo->commit();
                    rider_set_flash('Trip started. Your orders are now in transit.');
                    header('Location: ' . app_base_url('rider/dashboard.php?trip=' . (int) $tripId));
                    exit;
                } catch (DomainException $exception) {
                    rider_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    rider_rollback($pdo);
                    error_log('Rider trip start failed: ' . $exception->getMessage());
                    $errors[] = 'The trip could not be started.';
                }
            }
        } elseif ($action === 'update_delivery') {
            $orderId = filter_var(
                $_POST['order_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $deliveryStatus = rider_input($_POST, 'delivery_status');
            $cashCollected = rider_input($_POST, 'cash_collected');
            $emptyRound = filter_var(
                $_POST['empty_round'] ?? '0',
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 1000]]
            );
            $emptySlim = filter_var(
                $_POST['empty_slim'] ?? '0',
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 1000]]
            );

            if ($orderId === false) {
                $errors[] = 'The selected delivery order is invalid.';
            }
            if (!in_array($deliveryStatus, ['Completed', 'Failed'], true)) {
                $errors[] = 'Choose Completed or Failed for this delivery stop.';
            }
            if ($cashCollected === '') {
                $cashCollected = '0.00';
            }
            if (!rider_valid_money($cashCollected)) {
                $errors[] = 'Cash collected must be a non-negative amount.';
            }
            if ($emptyRound === false || $emptySlim === false) {
                $errors[] = 'Empty gallons returned must be a whole number between 0 and 1,000.';
            }
            if ($deliveryStatus === 'Failed'
                && ((float) $cashCollected > 0 || (int) $emptyRound > 0 || (int) $emptySlim > 0)
            ) {
                $errors[] = 'Failed deliveries cannot record payment or returned gallons.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $orderStatement = $pdo->prepare(
                        'SELECT o.order_id, o.order_number, o.trip_id, o.customer_id, o.container_mode,
                                o.delivery_status, o.payment_status, o.total_amount,
                                t.trip_status, t.rider_id, t.cash_collected,
                                t.empty_gallons_returned
                         FROM orders o
                         INNER JOIN delivery_trips t ON t.trip_id = o.trip_id
                         WHERE o.order_id = :order_id
                           AND o.order_type = \'Delivery\'
                           AND t.rider_id = :rider_id
                         FOR UPDATE'
                    );
                    $orderStatement->execute([
                        'order_id' => $orderId,
                        'rider_id' => $riderId,
                    ]);
                    $order = $orderStatement->fetch();
                    if ($order === false) {
                        throw new DomainException('This delivery is not assigned to your rider account.');
                    }
                    if ($order['trip_status'] !== 'In Transit'
                        || !in_array($order['delivery_status'], ['Batched', 'In Transit'], true)
                    ) {
                        throw new DomainException('This delivery stop is not active or was already updated.');
                    }
                    if ($order['customer_id'] === null
                        && ((int) $emptyRound > 0 || (int) $emptySlim > 0)
                    ) {
                        throw new DomainException('Returned gallons can only be recorded for an identified customer.');
                    }

                    $amountCents = (int) round((float) $cashCollected * 100);
                    $paidStatement = $pdo->prepare(
                        "SELECT COALESCE(SUM(payment_amount), 0)
                         FROM payments
                         WHERE order_id = :order_id AND payment_status = 'Completed'"
                    );
                    $paidStatement->execute(['order_id' => $orderId]);
                    $paidCents = (int) round((float) $paidStatement->fetchColumn() * 100);
                    $totalCents = (int) round((float) $order['total_amount'] * 100);
                    if ($amountCents > max(0, $totalCents - $paidCents)) {
                        throw new DomainException('Cash collected cannot exceed the remaining order balance.');
                    }

                    $orderItemsStatement = $pdo->prepare(
                        'SELECT oi.quantity, oi.container_type, p.water_type, p.product_name
                         FROM order_items oi
                         INNER JOIN products p ON p.product_id = oi.product_id
                         WHERE oi.order_id = :order_id
                         ORDER BY oi.order_item_id'
                    );
                    $orderItemsStatement->execute(['order_id' => $orderId]);
                    $orderItems = $orderItemsStatement->fetchAll();
                    $borrowQuantityByType = ['Round' => 0, 'Slim' => 0];
                    foreach ($orderItems as $item) {
                        if ($item['water_type'] !== 'Other'
                            && isset($borrowQuantityByType[$item['container_type']])
                        ) {
                            $borrowQuantityByType[$item['container_type']] += (int) $item['quantity'];
                        }
                    }

                    $emptyReturns = [
                        'Round' => (int) $emptyRound,
                        'Slim' => (int) $emptySlim,
                    ];
                    $customer = null;
                    if ($order['customer_id'] !== null) {
                        $customerStatement = $pdo->prepare(
                            'SELECT customer_id, customer_status
                             FROM customers
                             WHERE customer_id = :customer_id
                             FOR UPDATE'
                        );
                        $customerStatement->execute(['customer_id' => (int) $order['customer_id']]);
                        $customer = $customerStatement->fetch();
                        if ($customer === false) {
                            throw new DomainException('The customer for this delivery no longer exists.');
                        }
                    }

                    $containerRows = [];
                    if (in_array($order['container_mode'], ['Borrow', 'Swap'], true)
                        || $emptyReturns['Round'] > 0
                        || $emptyReturns['Slim'] > 0
                    ) {
                        $containerStatement = $pdo->query(
                            "SELECT container_id, container_type, total_quantity,
                                    in_station_quantity, with_customers_quantity
                             FROM container_assets
                             WHERE container_type IN ('Round', 'Slim')
                             ORDER BY container_id
                             FOR UPDATE"
                        );
                        foreach ($containerStatement->fetchAll() as $containerRow) {
                            $containerRows[(string) $containerRow['container_type']][] = $containerRow;
                        }
                    }

                    if ($deliveryStatus === 'Completed' && $customer !== null) {
                        foreach ($emptyReturns as $containerType => $returnQuantity) {
                            if ($returnQuantity < 1) {
                                continue;
                            }
                            $assetsForType = $containerRows[$containerType] ?? [];
                            if ($assetsForType === []) {
                                throw new DomainException('No ' . $containerType . ' container inventory record exists for returned gallons.');
                            }
                            $allocations = [];
                            $availableBalance = 0;
                            foreach ($assetsForType as $asset) {
                                $balance = rider_balance_for_asset(
                                    $pdo,
                                    (int) $order['customer_id'],
                                    (int) $asset['container_id']
                                );
                                $available = min($balance, (int) $asset['with_customers_quantity']);
                                if ($available > 0) {
                                    $allocations[] = ['asset' => $asset, 'available' => $available];
                                    $availableBalance += $available;
                                }
                            }
                            if ($availableBalance < $returnQuantity) {
                                throw new DomainException(
                                    'This customer has only ' . $availableBalance . ' outstanding ' . $containerType
                                    . ' borrowed gallons to return.'
                                );
                            }

                            $remainingReturn = $returnQuantity;
                            foreach ($allocations as $allocation) {
                                $portion = min($remainingReturn, $allocation['available']);
                                $assetId = (int) $allocation['asset']['container_id'];
                                $movement = $pdo->prepare(
                                    'UPDATE container_assets
                                     SET in_station_quantity = in_station_quantity + :station_in,
                                         with_customers_quantity = with_customers_quantity - :customer_out
                                     WHERE container_id = :container_id
                                       AND with_customers_quantity >= :minimum_customer'
                                );
                                $movement->execute([
                                    'station_in' => $portion,
                                    'customer_out' => $portion,
                                    'container_id' => $assetId,
                                    'minimum_customer' => $portion,
                                ]);
                                if ($movement->rowCount() !== 1) {
                                    throw new DomainException('Container inventory changed. Refresh and retry.');
                                }
                                audit_log_record(
                                    $pdo,
                                    'Container Balance Changed',
                                    'Returned ' . $portion . ' ' . $containerType
                                        . ' empty gallon(s) for delivery order ' . $order['order_number'] . '.',
                                    'container_assets',
                                    $assetId,
                                    [
                                        'in_station_quantity' => (int) $allocation['asset']['in_station_quantity'],
                                        'with_customers_quantity' => (int) $allocation['asset']['with_customers_quantity'],
                                    ],
                                    [
                                        'in_station_quantity' => (int) $allocation['asset']['in_station_quantity'] + $portion,
                                        'with_customers_quantity' => (int) $allocation['asset']['with_customers_quantity'] - $portion,
                                    ]
                                );
                                rider_record_ledger(
                                    $pdo,
                                    (int) $order['customer_id'],
                                    $assetId,
                                    (int) $orderId,
                                    'Returned',
                                    $portion,
                                    $riderId,
                                    'Empty gallons returned with delivery ' . $orderId
                                );
                                $remainingReturn -= $portion;
                                if ($remainingReturn === 0) {
                                    break;
                                }
                            }
                        }

                        if ($order['container_mode'] === 'Borrow') {
                            if ($customer['customer_status'] !== 'Active') {
                                throw new DomainException('Borrowed containers require an active customer account.');
                            }
                            $containerRows = [];
                            $containerStatement = $pdo->query(
                                "SELECT container_id, container_type, total_quantity,
                                        in_station_quantity, with_customers_quantity
                                 FROM container_assets
                                 WHERE container_type IN ('Round', 'Slim')
                                 ORDER BY container_id
                                 FOR UPDATE"
                            );
                            foreach ($containerStatement->fetchAll() as $containerRow) {
                                $containerRows[(string) $containerRow['container_type']][] = $containerRow;
                            }
                            $borrowTypes = array_filter(
                                $borrowQuantityByType,
                                static function (int $quantity): bool {
                                    return $quantity > 0;
                                }
                            );
                            if ($borrowTypes === []) {
                                throw new DomainException('This Borrow order has no Round or Slim water product quantities.');
                            }
                            foreach ($borrowTypes as $containerType => $borrowQuantity) {
                                $assetsForType = $containerRows[$containerType] ?? [];
                                $availableStation = array_sum(array_map(
                                    static function (array $asset): int {
                                        return (int) $asset['in_station_quantity'];
                                    },
                                    $assetsForType
                                ));
                                if ($availableStation < $borrowQuantity) {
                                    throw new DomainException(
                                        'Insufficient ' . $containerType . ' station inventory to deliver the borrowed containers.'
                                    );
                                }
                                $remainingBorrow = $borrowQuantity;
                                foreach ($assetsForType as $asset) {
                                    $portion = min($remainingBorrow, (int) $asset['in_station_quantity']);
                                    if ($portion < 1) {
                                        continue;
                                    }
                                    $assetId = (int) $asset['container_id'];
                                    $movement = $pdo->prepare(
                                        'UPDATE container_assets
                                         SET in_station_quantity = in_station_quantity - :station_out,
                                             with_customers_quantity = with_customers_quantity + :customer_in
                                         WHERE container_id = :container_id
                                           AND in_station_quantity >= :minimum_station'
                                    );
                                    $movement->execute([
                                        'station_out' => $portion,
                                        'customer_in' => $portion,
                                        'container_id' => $assetId,
                                        'minimum_station' => $portion,
                                    ]);
                                    if ($movement->rowCount() !== 1) {
                                        throw new DomainException('Container inventory changed. Refresh and retry.');
                                    }
                                    audit_log_record(
                                        $pdo,
                                        'Container Balance Changed',
                                        'Borrowed ' . $portion . ' ' . $containerType
                                            . ' container(s) for delivery order ' . $order['order_number'] . '.',
                                        'container_assets',
                                        $assetId,
                                        [
                                            'in_station_quantity' => (int) $asset['in_station_quantity'],
                                            'with_customers_quantity' => (int) $asset['with_customers_quantity'],
                                        ],
                                        [
                                            'in_station_quantity' => (int) $asset['in_station_quantity'] - $portion,
                                            'with_customers_quantity' => (int) $asset['with_customers_quantity'] + $portion,
                                        ]
                                    );
                                    rider_record_ledger(
                                        $pdo,
                                        (int) $order['customer_id'],
                                        $assetId,
                                        (int) $orderId,
                                        'Borrowed',
                                        $portion,
                                        $riderId,
                                        'Borrowed with delivery order ' . $orderId
                                    );
                                    $remainingBorrow -= $portion;
                                    if ($remainingBorrow === 0) {
                                        break;
                                    }
                                }
                                if ($remainingBorrow !== 0) {
                                    throw new DomainException('Container inventory changed. Refresh and retry.');
                                }
                            }
                        } elseif ($order['container_mode'] === 'Swap') {
                            foreach ($borrowQuantityByType as $containerType => $quantity) {
                                if ($quantity < 1) {
                                    continue;
                                }
                                $assetsForType = $containerRows[$containerType] ?? [];
                                if ($assetsForType === []) {
                                    throw new DomainException('No ' . $containerType . ' container record exists for this swap.');
                                }
                                rider_record_ledger(
                                    $pdo,
                                    (int) $order['customer_id'],
                                    (int) $assetsForType[0]['container_id'],
                                    (int) $orderId,
                                    'Swapped',
                                    $quantity,
                                    $riderId,
                                    'Full-for-empty swap with delivery order ' . $orderId
                                );
                            }
                        }
                    } elseif ($deliveryStatus === 'Completed'
                        && $order['container_mode'] === 'Borrow'
                    ) {
                        throw new DomainException('Borrowed container deliveries require an identified customer.');
                    }

                    if ($deliveryStatus === 'Completed' && $amountCents > 0) {
                        $paymentStatement = $pdo->prepare(
                            "INSERT INTO payments
                                (order_id, payment_method, payment_amount, payment_status, received_by)
                             VALUES
                                (:order_id, 'Cash', :payment_amount, 'Completed', :received_by)"
                        );
                        $paymentStatement->execute([
                            'order_id' => (int) $orderId,
                            'payment_amount' => number_format($amountCents / 100, 2, '.', ''),
                            'received_by' => $riderId,
                        ]);
                        audit_log_record(
                            $pdo,
                            'Payment Recorded',
                            'Rider recorded cash payment for delivery order ' . $order['order_number'] . '.',
                            'payments',
                            (int) $pdo->lastInsertId(),
                            null,
                            [
                                'order_id' => (int) $orderId,
                                'payment_method' => 'Cash',
                                'payment_amount' => number_format($amountCents / 100, 2, '.', ''),
                                'payment_status' => 'Completed',
                            ]
                        );
                        $paymentStatus = ($paidCents + $amountCents >= $totalCents)
                            ? 'Paid'
                            : 'Partially Paid';
                        $paymentStatusStatement = $pdo->prepare(
                            'UPDATE orders SET payment_status = :payment_status WHERE order_id = :order_id'
                        );
                        $paymentStatusStatement->execute([
                            'payment_status' => $paymentStatus,
                            'order_id' => (int) $orderId,
                        ]);
                        if ($paymentStatus !== $order['payment_status']) {
                            audit_log_record(
                                $pdo,
                                'Order Payment Status Changed',
                                'Updated payment status for delivery order ' . $order['order_number'] . '.',
                                'orders',
                                (int) $orderId,
                                ['payment_status' => $order['payment_status']],
                                ['payment_status' => $paymentStatus]
                            );
                        }
                    }

                    if ($deliveryStatus === 'Completed' && $order['trip_status'] === 'In Transit') {
                        $tripTotals = $pdo->prepare(
                            'UPDATE delivery_trips
                             SET cash_collected = cash_collected + :cash_collected,
                                 empty_gallons_returned = empty_gallons_returned + :empty_gallons
                             WHERE trip_id = :trip_id AND rider_id = :rider_id'
                        );
                        $tripTotals->execute([
                            'cash_collected' => number_format($amountCents / 100, 2, '.', ''),
                            'empty_gallons' => (int) $emptyRound + (int) $emptySlim,
                            'trip_id' => (int) $order['trip_id'],
                            'rider_id' => $riderId,
                        ]);
                        audit_log_record(
                            $pdo,
                            'Delivery Trip Totals Updated',
                            'Recorded delivery cash and returned gallons for trip ' . (int) $order['trip_id'] . '.',
                            'delivery_trips',
                            (int) $order['trip_id'],
                            [
                                'cash_collected' => $order['cash_collected'],
                                'empty_gallons_returned' => (int) $order['empty_gallons_returned'],
                            ],
                            [
                                'cash_collected' => number_format(
                                    (float) $order['cash_collected'] + ($amountCents / 100),
                                    2,
                                    '.',
                                    ''
                                ),
                                'empty_gallons_returned' => (int) $order['empty_gallons_returned']
                                    + (int) $emptyRound + (int) $emptySlim,
                            ]
                        );
                    }

                    $deliveryUpdate = $pdo->prepare(
                        'UPDATE orders
                         SET delivery_status = :delivery_status
                         WHERE order_id = :order_id
                           AND trip_id = :trip_id
                           AND delivery_status IN (\'Batched\', \'In Transit\')'
                    );
                    $deliveryUpdate->execute([
                        'delivery_status' => $deliveryStatus,
                        'order_id' => (int) $orderId,
                        'trip_id' => (int) $order['trip_id'],
                    ]);
                    if ($deliveryUpdate->rowCount() !== 1) {
                        throw new DomainException('Delivery status changed. Refresh and try again.');
                    }

                    if ($deliveryStatus === 'Completed' && $order['customer_id'] !== null) {
                        refresh_customer_refill_prediction($pdo, (int) $order['customer_id']);
                    }

                    audit_log_record(
                        $pdo,
                        'Delivery Order Status Changed',
                        'Rider marked delivery order ' . $order['order_number'] . ' ' . strtolower($deliveryStatus) . '.',
                        'orders',
                        (int) $orderId,
                        ['delivery_status' => $order['delivery_status']],
                        ['delivery_status' => $deliveryStatus]
                    );
                    $remainingStatement = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM orders
                         WHERE trip_id = :trip_id
                           AND delivery_status IN ('Batched', 'In Transit')"
                    );
                    $remainingStatement->execute(['trip_id' => (int) $order['trip_id']]);
                    if ((int) $remainingStatement->fetchColumn() === 0) {
                        $completeTrip = $pdo->prepare(
                            "UPDATE delivery_trips
                             SET trip_status = 'Completed'
                             WHERE trip_id = :trip_id AND rider_id = :rider_id"
                        );
                        $completeTrip->execute([
                            'trip_id' => (int) $order['trip_id'],
                            'rider_id' => $riderId,
                        ]);
                        audit_log_record(
                            $pdo,
                            'Delivery Trip Status Changed',
                            'Completed delivery trip ' . (int) $order['trip_id'] . '.',
                            'delivery_trips',
                            (int) $order['trip_id'],
                            ['trip_status' => $order['trip_status']],
                            ['trip_status' => 'Completed']
                        );
                    }

                    $pdo->commit();
                    rider_set_flash(
                        $deliveryStatus === 'Completed'
                            ? 'Delivery completed. Cash and returned gallons were recorded.'
                            : 'Delivery marked failed.'
                    );
                    header('Location: ' . app_base_url('rider/dashboard.php?trip=' . (int) $order['trip_id']));
                    exit;
                } catch (DomainException $exception) {
                    rider_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    rider_rollback($pdo);
                    error_log('Rider delivery update failed: ' . $exception->getMessage());
                    $errors[] = 'Delivery status and related payment/container changes could not be saved.';
                } catch (Throwable $exception) {
                    rider_rollback($pdo);
                    error_log('Rider delivery update failed unexpectedly: ' . $exception->getMessage());
                    $errors[] = 'Delivery could not be updated. No transaction changes were saved.';
                }
            }
        } else {
            $errors[] = 'Select a valid rider action.';
        }
    }
}

$tripStatement = $pdo->prepare(
    "SELECT t.trip_id, t.trip_number, t.trip_date, t.trip_status, t.zone_id,
            t.full_gallons_loaded, t.empty_gallons_returned, t.cash_collected,
            u.vehicle_plate_number, t.remarks, z.zone_name, z.barangay AS zone_barangay,
            COUNT(o.order_id) AS order_count,
            SUM(CASE WHEN o.delivery_status = 'Completed' THEN 1 ELSE 0 END) AS completed_count,
            SUM(CASE WHEN o.delivery_status = 'Failed' THEN 1 ELSE 0 END) AS failed_count,
            SUM(CASE WHEN o.delivery_status IN ('Batched', 'In Transit') THEN 1 ELSE 0 END) AS active_count
     FROM delivery_trips t
     INNER JOIN users u ON u.user_id = t.rider_id
     LEFT JOIN delivery_zones z ON z.zone_id = t.zone_id
     LEFT JOIN orders o ON o.trip_id = t.trip_id
     WHERE t.rider_id = :rider_id
       AND t.trip_status IN ('Pending', 'Assigned', 'In Transit')
     GROUP BY t.trip_id, t.trip_number, t.trip_date, t.trip_status, t.zone_id,
              t.full_gallons_loaded, t.empty_gallons_returned, t.cash_collected,
              u.vehicle_plate_number, t.remarks, z.zone_name, z.barangay
     ORDER BY CASE WHEN t.trip_status = 'In Transit' THEN 0 ELSE 1 END,
              t.trip_date, t.trip_id"
);
$tripStatement->execute(['rider_id' => $riderId]);
$activeTrips = $tripStatement->fetchAll();

$historyStatement = $pdo->prepare(
    "SELECT t.trip_id, t.trip_number, t.trip_date, t.trip_status,
            t.full_gallons_loaded, t.empty_gallons_returned, t.cash_collected,
            u.vehicle_plate_number, z.zone_name, z.barangay AS zone_barangay,
            COUNT(o.order_id) AS order_count,
            SUM(CASE WHEN o.delivery_status = 'Completed' THEN 1 ELSE 0 END) AS completed_count,
            SUM(CASE WHEN o.delivery_status = 'Failed' THEN 1 ELSE 0 END) AS failed_count
     FROM delivery_trips t
     INNER JOIN users u ON u.user_id = t.rider_id
     LEFT JOIN delivery_zones z ON z.zone_id = t.zone_id
     LEFT JOIN orders o ON o.trip_id = t.trip_id
     WHERE t.rider_id = :rider_id AND t.trip_status = 'Completed'
     GROUP BY t.trip_id, t.trip_number, t.trip_date, t.trip_status,
              t.full_gallons_loaded, t.empty_gallons_returned, t.cash_collected,
              u.vehicle_plate_number, z.zone_name, z.barangay
     ORDER BY t.trip_date DESC, t.trip_id DESC
     LIMIT 30"
);
$historyStatement->execute(['rider_id' => $riderId]);
$completedTrips = $historyStatement->fetchAll();

$selectedTrip = null;
$selectedTripId = null;
if (isset($_GET['trip'])) {
    $requestedTripId = filter_var($_GET['trip'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestedTripId !== false) {
        $selectedTripId = (int) $requestedTripId;
    }
}
if ($selectedTripId === null && $activeTrips !== []) {
    $selectedTripId = (int) $activeTrips[0]['trip_id'];
}
if ($selectedTripId !== null) {
    $selectedStatement = $pdo->prepare(
        'SELECT t.trip_id, t.trip_number, t.trip_date, t.trip_status,
                t.full_gallons_loaded, t.empty_gallons_returned, t.cash_collected,
                u.vehicle_plate_number, t.remarks, z.zone_name, z.barangay AS zone_barangay
         FROM delivery_trips t
         INNER JOIN users u ON u.user_id = t.rider_id
         LEFT JOIN delivery_zones z ON z.zone_id = t.zone_id
         WHERE t.trip_id = :trip_id AND t.rider_id = :rider_id
         LIMIT 1'
    );
    $selectedStatement->execute([
        'trip_id' => $selectedTripId,
        'rider_id' => $riderId,
    ]);
    $selectedTrip = $selectedStatement->fetch();
    if ($selectedTrip === false) {
        http_response_code(404);
        $selectedTrip = null;
        $selectedTripId = null;
    }
}

$tripOrders = [];
if ($selectedTrip !== null) {
    $orderStatement = $pdo->prepare(
        'SELECT o.order_id, o.order_number, o.order_date, o.delivery_status,
                o.container_mode, o.total_amount, o.payment_status,
                COALESCE(c.customer_name, \'Customer unavailable\') AS customer_name,
                c.contact_number,
                COALESCE(NULLIF(TRIM(o.delivery_address), \'\'), c.address) AS delivery_address,
                COALESCE(NULLIF(TRIM(c.barangay), \'\'), z.barangay, \'Unspecified\') AS barangay,
                c.purok_street, c.landmark,
                COALESCE(paid.total_paid, 0) AS total_paid
         FROM orders o
         LEFT JOIN customers c ON c.customer_id = o.customer_id
         LEFT JOIN delivery_zones z ON z.zone_id = COALESCE(o.zone_id, c.zone_id)
         LEFT JOIN (
             SELECT order_id, SUM(payment_amount) AS total_paid
             FROM payments
             WHERE payment_status = \'Completed\'
             GROUP BY order_id
         ) paid ON paid.order_id = o.order_id
         WHERE o.trip_id = :trip_id
         ORDER BY COALESCE(z.barangay, c.barangay), o.order_date, o.order_id'
    );
    $orderStatement->execute(['trip_id' => $selectedTripId]);
    $tripOrders = $orderStatement->fetchAll();
    $itemStatement = $pdo->prepare(
        'SELECT oi.quantity, oi.container_type, p.product_name, p.water_type
         FROM order_items oi
         INNER JOIN products p ON p.product_id = oi.product_id
         WHERE oi.order_id = :order_id
         ORDER BY oi.order_item_id'
    );
    foreach ($tripOrders as &$tripOrder) {
        $itemStatement->execute(['order_id' => (int) $tripOrder['order_id']]);
        $tripOrder['items'] = $itemStatement->fetchAll();
        $tripOrder['balance'] = max(
            0,
            (float) $tripOrder['total_amount'] - (float) $tripOrder['total_paid']
        );
    }
    unset($tripOrder);
}

$pageTitle = 'Rider Deliveries';
$activeMenu = 'deliveries';
require __DIR__ . '/../includes/header.php';
?>
<script src="<?= escape_html(app_base_url('assets/js/rider.js')) ?>" defer></script>
<section class="rider-page" aria-labelledby="rider-title">
    <div class="rider-page-heading">
        <div>
            <h1 class="page-heading" id="rider-title">My Delivery Trips</h1>
            <p class="page-description">Welcome, <?= escape_html($actorName) ?>. Only trips assigned to your rider account appear here.</p>
        </div>
    </div>
    <?php if ($flashMessage !== ''): ?><div class="rider-notice rider-notice-success" role="status"><?= escape_html($flashMessage) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="rider-notice rider-notice-error" role="alert"><strong>Delivery update needs attention</strong><ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <section class="rider-trip-list" aria-label="Assigned trips">
        <?php if ($activeTrips === []): ?>
            <article class="rider-empty-card"><span class="rider-empty-icon" aria-hidden="true">✓</span><h2>No active trips assigned</h2><p>Your completed delivery history remains available below.</p></article>
        <?php else: ?>
            <?php foreach ($activeTrips as $trip): ?>
                <a class="rider-trip-card<?= (int) $trip['trip_id'] === $selectedTripId ? ' is-selected' : '' ?>" href="<?= escape_html(app_base_url('rider/dashboard.php?trip=' . (int) $trip['trip_id'])) ?>">
                    <span class="rider-trip-card-top"><strong><?= escape_html($trip['trip_number']) ?></strong><span class="rider-status <?= strtolower(str_replace(' ', '-', $trip['trip_status'])) ?>"><?= escape_html($trip['trip_status']) ?></span></span>
                    <span class="rider-trip-route"><?= escape_html((string) ($trip['zone_name'] ?: $trip['zone_barangay'] ?: 'Delivery route')) ?></span>
                    <span class="rider-trip-card-meta"><?= (int) $trip['order_count'] ?> stops · <?= (int) $trip['active_count'] ?> remaining</span>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <?php if ($selectedTrip !== null): ?>
        <section class="rider-panel" id="active-manifest" aria-labelledby="active-manifest-title">
            <div class="rider-panel-heading">
                <div><p class="rider-eyebrow">Delivery manifest</p><h2 id="active-manifest-title"><?= escape_html($selectedTrip['trip_number']) ?></h2><p><?= escape_html((string) ($selectedTrip['zone_name'] ?: $selectedTrip['zone_barangay'] ?: 'Unassigned route')) ?> · <?= escape_html(date('M j, Y g:i A', strtotime((string) $selectedTrip['trip_date']))) ?></p></div>
                <span class="rider-status <?= strtolower(str_replace(' ', '-', $selectedTrip['trip_status'])) ?>"><?= escape_html($selectedTrip['trip_status']) ?></span>
            </div>

            <div class="rider-trip-metrics">
                <div><span>Vehicle / tricycle</span><strong><?= escape_html((string) ($selectedTrip['vehicle_plate_number'] ?: 'Not assigned')) ?></strong></div>
                <div><span>Full gallons loaded</span><strong><?= (int) $selectedTrip['full_gallons_loaded'] ?></strong></div>
                <div><span>Empty gallons returned</span><strong><?= (int) $selectedTrip['empty_gallons_returned'] ?></strong></div>
                <div><span>Cash collected</span><strong>₱<?= number_format((float) $selectedTrip['cash_collected'], 2) ?></strong></div>
            </div>

            <?php if (in_array($selectedTrip['trip_status'], ['Assigned', 'Pending'], true)): ?>
                <form class="rider-start-form" method="post" action="<?= escape_html(app_base_url('rider/dashboard.php?trip=' . (int) $selectedTrip['trip_id'] . '#active-manifest')) ?>" data-confirm="Start this trip? Batched orders will move to In Transit and full gallons loaded will be recorded.">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <input type="hidden" name="action" value="start_trip">
                    <input type="hidden" name="trip_id" value="<?= (int) $selectedTrip['trip_id'] ?>">
                    <button class="rider-button" type="submit">Start trip and load manifest</button>
                </form>
            <?php endif; ?>

            <div class="rider-stops">
                <?php if ($tripOrders === []): ?>
                    <p class="rider-empty">This trip does not currently have assigned orders.</p>
                <?php else: ?>
                    <?php foreach ($tripOrders as $stopIndex => $order): ?>
                        <?php $isActiveStop = in_array($order['delivery_status'], ['Batched', 'In Transit'], true); ?>
                        <article class="rider-stop">
                            <span class="rider-stop-index"><?= $stopIndex + 1 ?></span>
                            <div class="rider-stop-body">
                                <header class="rider-stop-heading">
                                    <div><h3><?= escape_html($order['customer_name']) ?></h3><span><?= escape_html($order['order_number']) ?> · <?= escape_html($order['barangay']) ?></span></div>
                                    <span class="rider-status <?= strtolower(str_replace(' ', '-', $order['delivery_status'])) ?>"><?= escape_html($order['delivery_status']) ?></span>
                                </header>
                                <address><?= escape_html((string) ($order['delivery_address'] ?: 'Delivery address unavailable')) ?></address>
                                <?php if ($order['purok_street'] || $order['landmark']): ?><p class="rider-address-extra"><?= escape_html(trim(($order['purok_street'] ?: '') . ($order['landmark'] ? ' · ' . $order['landmark'] : ''))) ?></p><?php endif; ?>
                                <?php if ($order['contact_number']): ?><a class="rider-contact-link" href="tel:<?= escape_html(preg_replace('/[^0-9+]/', '', (string) $order['contact_number'])) ?>">Call <?= escape_html($order['contact_number']) ?></a><?php endif; ?>

                                <div class="rider-order-items">
                                    <h4>Order items</h4>
                                    <ul>
                                        <?php foreach ($order['items'] as $item): ?>
                                            <li><span><?= (int) $item['quantity'] ?> × <?= escape_html($item['product_name']) ?></span><small><?= escape_html($item['water_type'] . ' · ' . $item['container_type']) ?></small></li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <div class="rider-order-total"><span><?= escape_html($order['payment_status']) ?> · paid ₱<?= number_format((float) $order['total_paid'], 2) ?></span><strong>Balance ₱<?= number_format((float) $order['balance'], 2) ?></strong></div>
                                    <p class="rider-container-mode">Container mode: <strong><?= escape_html($order['container_mode']) ?></strong></p>
                                </div>

                                <?php if ($isActiveStop && $selectedTrip['trip_status'] === 'In Transit'): ?>
                                    <form class="rider-update-form" method="post" action="<?= escape_html(app_base_url('rider/dashboard.php?trip=' . (int) $selectedTrip['trip_id'] . '#active-manifest')) ?>" data-confirm="Save this stop status, cash collection, and empty gallon return details?">
                                        <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="update_delivery">
                                        <input type="hidden" name="order_id" value="<?= (int) $order['order_id'] ?>">
                                        <div class="rider-update-fields">
                                            <label><span>Cash collected (₱)</span><input type="number" name="cash_collected" min="0" max="<?= number_format((float) $order['balance'], 2, '.', '') ?>" step="0.01" value="0.00"></label>
                                            <label><span>Round empty gallons returned</span><input type="number" name="empty_round" min="0" max="1000" step="1" value="0"></label>
                                            <label><span>Slim empty gallons returned</span><input type="number" name="empty_slim" min="0" max="1000" step="1" value="0"></label>
                                        </div>
                                        <div class="rider-update-actions">
                                            <button class="rider-button rider-button-success" type="submit" name="delivery_status" value="Completed">Complete delivery</button>
                                            <button class="rider-button rider-button-failed" type="submit" name="delivery_status" value="Failed">Mark failed</button>
                                        </div>
                                        <?php if ($order['container_mode'] === 'Borrow'): ?><p class="rider-form-hint">Completing this stop records the borrowed container against the customer and updates gallon inventory.</p><?php endif; ?>
                                    </form>
                                <?php elseif ($isActiveStop): ?>
                                    <p class="rider-form-hint">Start the trip before updating delivery stops.</p>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="rider-panel" id="completed-history" aria-labelledby="completed-history-title">
        <div class="rider-panel-heading">
            <div><p class="rider-eyebrow">Trip history</p><h2 id="completed-history-title">Completed deliveries</h2><p>Completed trips assigned to your rider account.</p></div>
        </div>
        <div class="rider-history-table-wrap">
            <table class="rider-history-table">
                <thead><tr><th>Trip</th><th>Date</th><th>Route</th><th>Stops</th><th>Full loaded</th><th>Empty returned</th><th>Cash collected</th><th>Manifest</th></tr></thead>
                <tbody>
                    <?php if ($completedTrips === []): ?>
                        <tr><td class="rider-empty" colspan="8">No completed delivery trips yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($completedTrips as $historyTrip): ?>
                            <tr>
                                <td><strong><?= escape_html($historyTrip['trip_number']) ?></strong></td>
                                <td><?= escape_html(date('M j, Y g:i A', strtotime((string) $historyTrip['trip_date']))) ?></td>
                                <td><?= escape_html((string) ($historyTrip['zone_name'] ?: $historyTrip['zone_barangay'] ?: 'Unassigned')) ?><small><?= (int) $historyTrip['completed_count'] ?> completed · <?= (int) $historyTrip['failed_count'] ?> failed</small></td>
                                <td><?= (int) $historyTrip['order_count'] ?></td>
                                <td><?= (int) $historyTrip['full_gallons_loaded'] ?></td>
                                <td><?= (int) $historyTrip['empty_gallons_returned'] ?></td>
                                <td>₱<?= number_format((float) $historyTrip['cash_collected'], 2) ?></td>
                                <td><a class="rider-history-link" href="<?= escape_html(app_base_url('rider/dashboard.php?trip=' . (int) $historyTrip['trip_id'] . '#active-manifest')) ?>">View</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
