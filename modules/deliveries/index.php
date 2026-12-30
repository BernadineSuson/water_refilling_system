<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_any_role(['Owner/Admin', 'Station Cashier']);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/audit-log.php';

$user = current_user();
$isRider = ($user['role_name'] ?? '') === 'Delivery Rider';
$actorId = (int) ($user['user_id'] ?? 0);
$stationTimezone = new DateTimeZone('Asia/Manila');
$today = (new DateTimeImmutable('now', $stationTimezone))->format('Y-m-d');
$errors = [];
$flashMessage = $_SESSION['delivery_management_flash'] ?? '';
unset($_SESSION['delivery_management_flash']);

function delivery_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function delivery_set_flash(string $message): void
{
    $_SESSION['delivery_management_flash'] = $message;
}

function delivery_rollback(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

function delivery_trip_number(DateTimeZone $timezone): string
{
    return 'DT-' . (new DateTimeImmutable('now', $timezone))->format('Ymd-His')
        . '-' . strtoupper(bin2hex(random_bytes(3)));
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = delivery_input($_POST, 'action');

        if ($action === 'batch_route') {
            if ($isRider) {
                http_response_code(403);
                $errors[] = 'Riders cannot create or assign delivery trips.';
            } else {
                $groupType = delivery_input($_POST, 'group_type');
                $groupValue = delivery_input($_POST, 'group_value');
                $riderId = filter_var(
                    $_POST['rider_id'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if (!in_array($groupType, ['zone', 'barangay'], true)) {
                    $errors[] = 'Select a valid delivery grouping.';
                }
                if ($groupType === 'zone'
                    && filter_var($groupValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
                ) {
                    $errors[] = 'Select a valid delivery zone.';
                }
                if ($groupType === 'barangay' && ($groupValue === '' || strlen($groupValue) > 120)) {
                    $errors[] = 'The selected barangay is invalid.';
                }
                if ($riderId === false) {
                    $errors[] = 'Select an available rider and vehicle.';
                }

                if ($errors === []) {
                    try {
                        $pdo->beginTransaction();

                        $riderStatement = $pdo->prepare(
                            "SELECT u.user_id, u.account_status, u.vehicle_plate_number, r.role_name,
                                    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', e.first_name, e.last_name)), ''),
                                             u.username) AS rider_name
                             FROM users u
                             INNER JOIN roles r ON r.role_id = u.role_id
                             LEFT JOIN employees e ON e.employee_id = u.employee_id
                             WHERE u.user_id = :rider_id
                             FOR UPDATE"
                        );
                        $riderStatement->execute(['rider_id' => $riderId]);
                        $rider = $riderStatement->fetch();
                        if ($rider === false
                            || $rider['account_status'] !== 'Active'
                            || $rider['role_name'] !== 'Delivery Rider'
                            || trim((string) ($rider['vehicle_plate_number'] ?? '')) === ''
                        ) {
                            throw new DomainException('The selected rider or assigned vehicle is unavailable.');
                        }

                        $activeTripStatement = $pdo->prepare(
                            "SELECT trip_id
                             FROM delivery_trips
                             WHERE rider_id = :rider_id
                               AND trip_status IN ('Pending', 'Assigned', 'In Transit')
                             LIMIT 1
                             FOR UPDATE"
                        );
                        $activeTripStatement->execute(['rider_id' => $riderId]);
                        if ($activeTripStatement->fetchColumn() !== false) {
                            throw new DomainException('The selected rider already has an active trip.');
                        }

                        if ($groupType === 'zone') {
                            $zoneStatement = $pdo->prepare(
                                "SELECT zone_id, zone_name, barangay, status
                                 FROM delivery_zones
                                 WHERE zone_id = :zone_id
                                 FOR UPDATE"
                            );
                            $zoneStatement->execute(['zone_id' => (int) $groupValue]);
                            $zone = $zoneStatement->fetch();
                            if ($zone === false || $zone['status'] !== 'Active') {
                                throw new DomainException('The selected delivery zone is no longer active.');
                            }
                            $ordersStatement = $pdo->prepare(
                                "SELECT o.order_id
                                 FROM orders o
                                 LEFT JOIN customers c ON c.customer_id = o.customer_id
                                 WHERE o.order_type = 'Delivery'
                                   AND o.delivery_status = 'Pending'
                                   AND o.trip_id IS NULL
                                   AND COALESCE(o.zone_id, c.zone_id) = :zone_id
                                 ORDER BY o.order_date, o.order_id
                                 FOR UPDATE"
                            );
                            $ordersStatement->execute(['zone_id' => (int) $groupValue]);
                            $zoneId = (int) $zone['zone_id'];
                            $tripRemarks = 'Auto-batched for ' . $zone['zone_name'] . ' (' . $zone['barangay'] . ').';
                        } else {
                            $ordersStatement = $pdo->prepare(
                                "SELECT o.order_id
                                 FROM orders o
                                 LEFT JOIN customers c ON c.customer_id = o.customer_id
                                 LEFT JOIN delivery_zones z ON z.zone_id = COALESCE(o.zone_id, c.zone_id)
                                 WHERE o.order_type = 'Delivery'
                                   AND o.delivery_status = 'Pending'
                                   AND o.trip_id IS NULL
                                   AND COALESCE(z.barangay, c.barangay, '') = :barangay
                                   AND COALESCE(o.zone_id, c.zone_id) IS NULL
                                 ORDER BY o.order_date, o.order_id
                                 FOR UPDATE"
                            );
                            $ordersStatement->execute(['barangay' => $groupValue]);
                            $zoneId = null;
                            $tripRemarks = 'Auto-batched for barangay ' . $groupValue . '.';
                        }

                        $pendingOrderIds = array_map('intval', $ordersStatement->fetchAll(PDO::FETCH_COLUMN));
                        if ($pendingOrderIds === []) {
                            throw new DomainException('There are no unassigned pending delivery orders in this group.');
                        }

                        $tripNumber = delivery_trip_number($stationTimezone);
                        $tripStatement = $pdo->prepare(
                            "INSERT INTO delivery_trips
                                (trip_number, rider_id, zone_id, trip_date, trip_status, remarks)
                             VALUES
                                (:trip_number, :rider_id, :zone_id, :trip_date, 'Assigned', :remarks)"
                        );
                        $tripStatement->execute([
                            'trip_number' => $tripNumber,
                            'rider_id' => (int) $rider['user_id'],
                            'zone_id' => $zoneId,
                            'trip_date' => (new DateTimeImmutable('now', $stationTimezone))->format('Y-m-d H:i:s'),
                            'remarks' => $tripRemarks,
                        ]);
                        $tripId = (int) $pdo->lastInsertId();

                        $placeholders = implode(',', array_fill(0, count($pendingOrderIds), '?'));
                        $batchStatement = $pdo->prepare(
                            "UPDATE orders
                             SET trip_id = ?, delivery_status = 'Batched'
                             WHERE order_type = 'Delivery'
                               AND delivery_status = 'Pending'
                               AND trip_id IS NULL
                               AND order_id IN ({$placeholders})"
                        );
                        $batchStatement->execute(array_merge([$tripId], $pendingOrderIds));
                        if ($batchStatement->rowCount() !== count($pendingOrderIds)) {
                            throw new DomainException(
                                'One or more pending orders were assigned elsewhere. No trip was created; refresh and retry.'
                            );
                        }
                        audit_log_record(
                            $pdo,
                            'Delivery Trip Created',
                            'Created delivery trip ' . $tripNumber . '.',
                            'delivery_trips',
                            $tripId,
                            null,
                            [
                                'trip_id' => $tripId,
                                'rider_id' => (int) $rider['user_id'],
                                'zone_id' => $zoneId,
                                'trip_status' => 'Assigned',
                                'order_ids' => $pendingOrderIds,
                            ]
                        );
                        foreach ($pendingOrderIds as $pendingOrderId) {
                            audit_log_record(
                                $pdo,
                                'Delivery Order Batched',
                                'Assigned order ' . $pendingOrderId . ' to delivery trip ' . $tripId . '.',
                                'orders',
                                $pendingOrderId,
                                ['trip_id' => null, 'delivery_status' => 'Pending'],
                                ['trip_id' => $tripId, 'delivery_status' => 'Batched']
                            );
                        }

                        $pdo->commit();
                        header('Location: ' . app_base_url('modules/deliveries/index.php?manifest=' . $tripId));
                        exit;
                    } catch (DomainException $exception) {
                        delivery_rollback($pdo);
                        $errors[] = $exception->getMessage();
                    } catch (PDOException $exception) {
                        delivery_rollback($pdo);
                        error_log('Delivery route batching failed: ' . $exception->getMessage());
                        $errors[] = 'Route batching failed. No trip or order assignments were saved.';
                    } catch (Throwable $exception) {
                        delivery_rollback($pdo);
                        error_log('Delivery route batching failed unexpectedly: ' . $exception->getMessage());
                        $errors[] = 'Route batching failed. No trip or order assignments were saved.';
                    }
                }
            }
        } elseif ($action === 'start_trip') {
            $tripId = filter_var(
                $_POST['trip_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($tripId === false) {
                $errors[] = 'Select a valid trip.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $tripStatement = $pdo->prepare(
                        'SELECT trip_id, rider_id, trip_status
                         FROM delivery_trips
                         WHERE trip_id = :trip_id
                         FOR UPDATE'
                    );
                    $tripStatement->execute(['trip_id' => $tripId]);
                    $trip = $tripStatement->fetch();
                    if ($trip === false) {
                        throw new DomainException('The selected trip no longer exists.');
                    }
                    if ($isRider && (int) $trip['rider_id'] !== $actorId) {
                        throw new DomainException('You can only update your own assigned trips.');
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

                    $startTrip = $pdo->prepare(
                        "UPDATE delivery_trips
                         SET trip_status = 'In Transit',
                             full_gallons_loaded = :full_gallons_loaded
                         WHERE trip_id = :trip_id"
                    );
                    $startTrip->execute([
                        'full_gallons_loaded' => $fullGallonsLoaded,
                        'trip_id' => $tripId,
                    ]);
                    $startOrders = $pdo->prepare(
                        "UPDATE orders
                         SET delivery_status = 'In Transit'
                         WHERE trip_id = :trip_id AND delivery_status = 'Batched'"
                    );
                    $startOrders->execute(['trip_id' => $tripId]);
                    if ($startOrders->rowCount() < 1) {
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
                            'Started trip ' . (int) $tripId . ' and moved its order in transit.',
                            'orders',
                            (int) $startedOrderId,
                            ['delivery_status' => 'Batched'],
                            ['delivery_status' => 'In Transit']
                        );
                    }
                    audit_log_record(
                        $pdo,
                        'Delivery Trip Status Changed',
                        'Started delivery trip ' . (int) $tripId . '.',
                        'delivery_trips',
                        (int) $tripId,
                        ['trip_status' => $trip['trip_status']],
                        ['trip_status' => 'In Transit']
                    );
                    $pdo->commit();
                    delivery_set_flash('Trip is now in transit.');
                    header('Location: ' . app_base_url('modules/deliveries/index.php?manifest=' . (int) $tripId));
                    exit;
                } catch (DomainException $exception) {
                    delivery_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    delivery_rollback($pdo);
                    error_log('Delivery trip start failed: ' . $exception->getMessage());
                    $errors[] = 'The trip could not be started.';
                }
            }
        } elseif ($action === 'update_order_status') {
            if (!$isRider) {
                http_response_code(403);
                $errors[] = 'Delivery outcomes must be recorded by the assigned rider from Rider Deliveries.';
            } else {
            $orderId = filter_var(
                $_POST['order_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $newStatus = delivery_input($_POST, 'delivery_status');
            if ($orderId === false) {
                $errors[] = 'Select a valid delivery order.';
            }
            if (!in_array($newStatus, ['Completed', 'Failed'], true)) {
                $errors[] = 'Select Completed or Failed for this delivery.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $orderStatement = $pdo->prepare(
                        'SELECT o.order_id, o.trip_id, o.delivery_status, t.rider_id, t.trip_status
                         FROM orders o
                         INNER JOIN delivery_trips t ON t.trip_id = o.trip_id
                         WHERE o.order_id = :order_id AND o.order_type = \'Delivery\'
                         FOR UPDATE'
                    );
                    $orderStatement->execute(['order_id' => $orderId]);
                    $order = $orderStatement->fetch();
                    if ($order === false) {
                        throw new DomainException('The selected delivery order is not assigned to a trip.');
                    }
                    if ($isRider && (int) $order['rider_id'] !== $actorId) {
                        throw new DomainException('You can only update deliveries on your own trips.');
                    }
                    if (!in_array($order['delivery_status'], ['Batched', 'In Transit'], true)
                        || !in_array($order['trip_status'], ['Assigned', 'In Transit'], true)
                    ) {
                        throw new DomainException('This delivery is no longer active.');
                    }
                    $statusUpdate = $pdo->prepare(
                        'UPDATE orders
                         SET delivery_status = :delivery_status
                         WHERE order_id = :order_id
                           AND delivery_status IN (\'Batched\', \'In Transit\')'
                    );
                    $statusUpdate->execute([
                        'delivery_status' => $newStatus,
                        'order_id' => $orderId,
                    ]);
                    if ($statusUpdate->rowCount() !== 1) {
                        throw new DomainException('Delivery status changed. Refresh and try again.');
                    }
                    audit_log_record(
                        $pdo,
                        'Delivery Order Status Changed',
                        'Updated delivery order ' . (int) $orderId . ' to ' . strtolower($newStatus) . '.',
                        'orders',
                        (int) $orderId,
                        ['delivery_status' => $order['delivery_status']],
                        ['delivery_status' => $newStatus]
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
                             WHERE trip_id = :trip_id
                               AND trip_status IN ('Assigned', 'In Transit')"
                        );
                        $completeTrip->execute(['trip_id' => (int) $order['trip_id']]);
                        audit_log_record(
                            $pdo,
                            'Delivery Trip Status Changed',
                            'Completed delivery trip ' . (int) $order['trip_id'] . '.',
                            'delivery_trips',
                            (int) $order['trip_id'],
                            ['trip_status' => $order['trip_status']],
                            ['trip_status' => 'Completed']
                        );
                    } elseif ($order['trip_status'] === 'Assigned') {
                        $startTrip = $pdo->prepare(
                            "UPDATE delivery_trips SET trip_status = 'In Transit' WHERE trip_id = :trip_id"
                        );
                        $startTrip->execute(['trip_id' => (int) $order['trip_id']]);
                        $startRemaining = $pdo->prepare(
                            "UPDATE orders SET delivery_status = 'In Transit'
                             WHERE trip_id = :trip_id AND delivery_status = 'Batched'"
                        );
                        $startRemaining->execute(['trip_id' => (int) $order['trip_id']]);
                    }

                    $pdo->commit();
                    delivery_set_flash('Delivery marked ' . strtolower($newStatus) . '.');
                    header('Location: ' . app_base_url('modules/deliveries/index.php?manifest=' . (int) $order['trip_id']));
                    exit;
                } catch (DomainException $exception) {
                    delivery_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    delivery_rollback($pdo);
                    error_log('Delivery status update failed: ' . $exception->getMessage());
                    $errors[] = 'Delivery status could not be updated.';
                }
            }
            }
        } else {
            $errors[] = 'Select a valid delivery action.';
        }
    }
}

$pendingSql =
    "SELECT o.order_id, o.order_number, o.order_date, o.total_amount, o.payment_status,
            o.delivery_address, o.zone_id AS order_zone_id,
            c.customer_name, c.contact_number, c.address AS customer_address,
            c.barangay AS customer_barangay, c.zone_id AS customer_zone_id,
            COALESCE(o.zone_id, c.zone_id) AS effective_zone_id,
            z.zone_name, z.barangay AS zone_barangay, z.default_rider_id,
            COALESCE(NULLIF(TRIM(o.delivery_address), ''), c.address) AS full_address,
            COALESCE(NULLIF(TRIM(c.barangay), ''), z.barangay, 'Unspecified barangay') AS display_barangay,
            COUNT(oi.order_item_id) AS item_lines,
            COALESCE(SUM(oi.quantity), 0) AS item_quantity
     FROM orders o
     LEFT JOIN customers c ON c.customer_id = o.customer_id
     LEFT JOIN delivery_zones z ON z.zone_id = COALESCE(o.zone_id, c.zone_id)
     LEFT JOIN order_items oi ON oi.order_id = o.order_id
     WHERE o.order_type = 'Delivery'
       AND o.delivery_status = 'Pending'
       AND o.trip_id IS NULL";
if ($isRider) {
    $pendingSql .= ' AND 1 = 0';
}
$pendingSql .=
    ' GROUP BY o.order_id, o.order_number, o.order_date, o.total_amount, o.payment_status,
               o.delivery_address, o.zone_id, c.customer_name, c.contact_number,
               c.address, c.barangay, c.zone_id, z.zone_name, z.barangay, z.default_rider_id
      ORDER BY COALESCE(z.barangay, c.barangay), z.zone_name, o.order_date, o.order_id';
$pendingOrders = $pdo->query($pendingSql)->fetchAll();

$pendingGroups = [];
foreach ($pendingOrders as $pendingOrder) {
    if ($pendingOrder['effective_zone_id'] !== null) {
        $groupType = 'zone';
        $groupValue = (string) $pendingOrder['effective_zone_id'];
        $groupKey = 'zone:' . $groupValue;
        $groupLabel = $pendingOrder['zone_name'] ?: 'Zone ' . $groupValue;
        $barangayLabel = $pendingOrder['zone_barangay'] ?: $pendingOrder['display_barangay'];
    } else {
        $groupType = 'barangay';
        $groupValue = (string) $pendingOrder['display_barangay'];
        $groupKey = 'barangay:' . $groupValue;
        $groupLabel = $groupValue;
        $barangayLabel = $groupValue;
    }
    if (!isset($pendingGroups[$groupKey])) {
        $pendingGroups[$groupKey] = [
            'group_type' => $groupType,
            'group_value' => $groupValue,
            'group_label' => $groupLabel,
            'barangay' => $barangayLabel,
            'zone_id' => $pendingOrder['effective_zone_id'],
            'default_rider_id' => $pendingOrder['default_rider_id'],
            'orders' => [],
            'total_amount' => 0.0,
            'item_quantity' => 0,
        ];
    }
    $pendingGroups[$groupKey]['orders'][] = $pendingOrder;
    $pendingGroups[$groupKey]['total_amount'] += (float) $pendingOrder['total_amount'];
    $pendingGroups[$groupKey]['item_quantity'] += (int) $pendingOrder['item_quantity'];
}

$riders = [];
if (!$isRider) {
    $riders = $pdo->query(
        "SELECT u.user_id, u.username, u.vehicle_plate_number,
                COALESCE(NULLIF(TRIM(CONCAT_WS(' ', e.first_name, e.last_name)), ''), u.username) AS rider_name
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         LEFT JOIN employees e ON e.employee_id = u.employee_id
         WHERE r.role_name = 'Delivery Rider'
           AND u.account_status = 'Active'
           AND u.vehicle_plate_number IS NOT NULL
           AND TRIM(u.vehicle_plate_number) <> ''
           AND NOT EXISTS (
               SELECT 1
               FROM delivery_trips t
               WHERE t.rider_id = u.user_id
                 AND t.trip_status IN ('Pending', 'Assigned', 'In Transit')
           )
         ORDER BY rider_name, u.user_id"
    )->fetchAll();
}

$tripSql =
    'SELECT t.trip_id, t.trip_number, t.rider_id, t.zone_id, t.trip_date,
            t.trip_status, t.remarks, u.vehicle_plate_number,
            COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', e.first_name, e.last_name)), \'\'), u.username) AS rider_name,
            z.zone_name, z.barangay AS zone_barangay,
            COUNT(o.order_id) AS order_count,
            SUM(CASE WHEN o.delivery_status = \'Completed\' THEN 1 ELSE 0 END) AS completed_count,
            SUM(CASE WHEN o.delivery_status = \'Failed\' THEN 1 ELSE 0 END) AS failed_count,
            SUM(CASE WHEN o.delivery_status IN (\'Batched\', \'In Transit\') THEN 1 ELSE 0 END) AS active_count
     FROM delivery_trips t
     INNER JOIN users u ON u.user_id = t.rider_id
     LEFT JOIN employees e ON e.employee_id = u.employee_id
     LEFT JOIN delivery_zones z ON z.zone_id = t.zone_id
     LEFT JOIN orders o ON o.trip_id = t.trip_id
     WHERE 1 = 1';
$tripParameters = [];
if ($isRider) {
    $tripSql .= ' AND t.rider_id = :rider_id';
    $tripParameters['rider_id'] = $actorId;
}
$tripSql .=
    ' GROUP BY t.trip_id, t.trip_number, t.rider_id, t.zone_id, t.trip_date,
               t.trip_status, t.remarks, u.vehicle_plate_number, u.username,
               e.first_name, e.last_name, z.zone_name, z.barangay
      ORDER BY CASE WHEN t.trip_status IN (\'Assigned\', \'In Transit\', \'Pending\') THEN 0 ELSE 1 END,
               t.trip_date DESC, t.trip_id DESC
      LIMIT 60';
$tripStatement = $pdo->prepare($tripSql);
$tripStatement->execute($tripParameters);
$tripRows = $tripStatement->fetchAll();

$manifest = null;
$manifestOrders = [];
if (isset($_GET['manifest'])) {
    $manifestId = filter_var($_GET['manifest'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($manifestId !== false) {
        $manifestSql =
            'SELECT t.trip_id, t.trip_number, t.rider_id, t.trip_date, t.trip_status, t.remarks,
                    u.vehicle_plate_number,
                    COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', e.first_name, e.last_name)), \'\'), u.username) AS rider_name,
                    z.zone_name, z.barangay AS zone_barangay
             FROM delivery_trips t
             INNER JOIN users u ON u.user_id = t.rider_id
             LEFT JOIN employees e ON e.employee_id = u.employee_id
             LEFT JOIN delivery_zones z ON z.zone_id = t.zone_id
             WHERE t.trip_id = :trip_id';
        $manifestParameters = ['trip_id' => $manifestId];
        if ($isRider) {
            $manifestSql .= ' AND t.rider_id = :rider_id';
            $manifestParameters['rider_id'] = $actorId;
        }
        $manifestStatement = $pdo->prepare($manifestSql . ' LIMIT 1');
        $manifestStatement->execute($manifestParameters);
        $manifest = $manifestStatement->fetch();
        if ($manifest !== false) {
            $manifestOrderStatement = $pdo->prepare(
                'SELECT o.order_id, o.order_number, o.order_date, o.delivery_status,
                        o.total_amount, o.payment_status,
                        COALESCE(c.customer_name, \'Customer unavailable\') AS customer_name,
                        c.contact_number,
                        COALESCE(NULLIF(TRIM(o.delivery_address), \'\'), c.address) AS delivery_address,
                        COALESCE(NULLIF(TRIM(c.barangay), \'\'), z.barangay, \'Unspecified\') AS barangay,
                        c.purok_street, c.landmark
                 FROM orders o
                 LEFT JOIN customers c ON c.customer_id = o.customer_id
                 LEFT JOIN delivery_zones z ON z.zone_id = COALESCE(o.zone_id, c.zone_id)
                 WHERE o.trip_id = :trip_id
                 ORDER BY COALESCE(z.barangay, c.barangay), o.order_date, o.order_id'
            );
            $manifestOrderStatement->execute(['trip_id' => $manifestId]);
            $manifestOrders = $manifestOrderStatement->fetchAll();
            $manifestItemStatement = $pdo->prepare(
                'SELECT oi.quantity, p.product_name, oi.container_type
                 FROM order_items oi
                 INNER JOIN products p ON p.product_id = oi.product_id
                 WHERE oi.order_id = :order_id
                 ORDER BY oi.order_item_id'
            );
            foreach ($manifestOrders as &$manifestOrder) {
                $manifestItemStatement->execute(['order_id' => (int) $manifestOrder['order_id']]);
                $manifestOrder['items'] = $manifestItemStatement->fetchAll();
            }
            unset($manifestOrder);
        } else {
            $manifest = null;
        }
    }
}

$pageTitle = 'Delivery Management & Route Batching';
$activeMenu = 'deliveries';
require __DIR__ . '/../../includes/header.php';
?>
<?php if ($manifest !== null): ?>
    <script src="<?= escape_html(app_base_url('assets/js/deliveries.js')) ?>" defer></script>
    <section class="delivery-page" aria-labelledby="manifest-title">
        <div class="delivery-page-heading">
            <div>
                <h1 class="page-heading" id="manifest-title">Delivery Manifest</h1>
                <p class="page-description"><?= escape_html($manifest['trip_number']) ?> · <?= escape_html(date('M j, Y g:i A', strtotime((string) $manifest['trip_date']))) ?></p>
            </div>
            <div class="delivery-heading-actions no-print">
                <button class="delivery-button" id="delivery-print-manifest" type="button">Print manifest</button>
                <a class="delivery-button delivery-button-secondary" href="<?= escape_html(app_base_url('modules/deliveries/index.php')) ?>">Back to trips</a>
            </div>
        </div>
        <?php if ($flashMessage !== ''): ?><div class="delivery-notice delivery-notice-success" role="status"><?= escape_html($flashMessage) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?><div class="delivery-notice delivery-notice-error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

        <article class="delivery-manifest">
            <header class="delivery-manifest-header">
                <div><p class="delivery-eyebrow">Water Refilling Station</p><h2>Delivery Manifest</h2><strong><?= escape_html($manifest['trip_number']) ?></strong></div>
                <span class="delivery-status"><?= escape_html($manifest['trip_status']) ?></span>
            </header>
            <div class="delivery-manifest-meta">
                <div><span>Rider</span><strong><?= escape_html($manifest['rider_name']) ?></strong></div>
                <div><span>Vehicle / tricycle</span><strong><?= escape_html((string) $manifest['vehicle_plate_number']) ?></strong></div>
                <div><span>Zone / barangay</span><strong><?= escape_html((string) ($manifest['zone_name'] ?: $manifest['zone_barangay'] ?: 'Unassigned')) ?></strong></div>
                <div><span>Stops</span><strong><?= count($manifestOrders) ?></strong></div>
            </div>
            <div class="delivery-manifest-stops">
                <?php if ($manifestOrders === []): ?>
                    <p class="delivery-empty">No orders are assigned to this trip.</p>
                <?php else: ?>
                    <?php foreach ($manifestOrders as $stopIndex => $order): ?>
                        <article class="delivery-stop">
                            <div class="delivery-stop-number"><?= $stopIndex + 1 ?></div>
                            <div class="delivery-stop-content">
                                <div class="delivery-stop-heading">
                                    <div><h3><?= escape_html($order['customer_name']) ?></h3><span><?= escape_html($order['order_number']) ?> · <?= escape_html($order['barangay']) ?></span></div>
                                    <span class="delivery-status <?= strtolower(str_replace(' ', '-', $order['delivery_status'])) ?>"><?= escape_html($order['delivery_status']) ?></span>
                                </div>
                                <p><?= escape_html((string) ($order['delivery_address'] ?: 'Address unavailable')) ?></p>
                                <?php if ($order['purok_street'] || $order['landmark']): ?><p class="delivery-stop-extra"><?= escape_html(trim(($order['purok_street'] ?: '') . ($order['landmark'] ? ' · ' . $order['landmark'] : ''))) ?></p><?php endif; ?>
                                <?php if ($order['contact_number']): ?><p class="delivery-stop-extra">Contact: <?= escape_html($order['contact_number']) ?></p><?php endif; ?>
                                <ul class="delivery-item-list">
                                    <?php foreach ($order['items'] as $item): ?><li><?= (int) $item['quantity'] ?> × <?= escape_html($item['product_name']) ?> (<?= escape_html($item['container_type']) ?>)</li><?php endforeach; ?>
                                </ul>
                                <div class="delivery-stop-bottom">
                                    <span><?= escape_html($order['payment_status']) ?> · ₱<?= number_format((float) $order['total_amount'], 2) ?></span>
                                    <?php if (in_array($order['delivery_status'], ['Batched', 'In Transit'], true)): ?>
                                        <span class="delivery-rider-update-note">Delivery outcome, cash, and returned gallons are recorded by the assigned rider.</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <?php if (in_array($manifest['trip_status'], ['Assigned', 'Pending'], true)
                && (!$isRider || (int) $manifest['rider_id'] === $actorId)
            ): ?>
                <form method="post" class="delivery-start-form no-print" action="<?= escape_html(app_base_url('modules/deliveries/index.php?manifest=' . (int) $manifest['trip_id'])) ?>" data-confirm="Start this trip and set its batched orders to in transit?">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <input type="hidden" name="action" value="start_trip">
                    <input type="hidden" name="trip_id" value="<?= (int) $manifest['trip_id'] ?>">
                    <button class="delivery-button" type="submit">Start trip</button>
                </form>
            <?php endif; ?>
        </article>
    </section>
<?php else: ?>
    <script src="<?= escape_html(app_base_url('assets/js/deliveries.js')) ?>" defer></script>
    <section class="delivery-page" aria-labelledby="delivery-title">
        <div class="delivery-page-heading">
            <div>
                <h1 class="page-heading" id="delivery-title">Delivery Management &amp; Route Batching</h1>
                <p class="page-description">Group pending orders by delivery zone or barangay, assign an available rider and vehicle, and print route manifests.</p>
            </div>
        </div>
        <?php if ($flashMessage !== ''): ?><div class="delivery-notice delivery-notice-success" role="status"><?= escape_html($flashMessage) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?><div class="delivery-notice delivery-notice-error" role="alert"><strong>Delivery action needs attention</strong><ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

        <?php if (!$isRider): ?>
            <section class="delivery-panel" id="pending-deliveries" aria-labelledby="pending-deliveries-title">
                <div class="delivery-panel-heading">
                    <div><h2 id="pending-deliveries-title">Pending delivery orders</h2><p>Only Pending orders without an assigned trip appear here. Orders are batched once per group in a single transaction.</p></div>
                    <span class="delivery-count"><?= count($pendingOrders) ?> pending</span>
                </div>
                <?php if ($riders === [] && $pendingOrders !== []): ?><div class="delivery-notice delivery-notice-warning">No available rider with a vehicle plate is ready. Set a vehicle/tricycle plate on an active rider account, or complete their current trip.</div><?php endif; ?>
                <?php if ($pendingGroups === []): ?>
                    <p class="delivery-empty">No unassigned pending delivery orders.</p>
                <?php else: ?>
                    <div class="delivery-groups">
                        <?php foreach ($pendingGroups as $group): ?>
                            <?php
                            $groupDefaultRider = null;
                            foreach ($riders as $rider) {
                                if ((string) $rider['user_id'] === (string) $group['default_rider_id']) {
                                    $groupDefaultRider = (string) $rider['user_id'];
                                    break;
                                }
                            }
                            if ($groupDefaultRider === null && $riders !== []) {
                                $groupDefaultRider = (string) $riders[0]['user_id'];
                            }
                            ?>
                            <article class="delivery-group">
                                <header class="delivery-group-heading">
                                    <div><span class="delivery-group-kicker"><?= $group['zone_id'] !== null ? 'Delivery zone' : 'Barangay' ?></span><h3><?= escape_html($group['group_label']) ?></h3><p><?= escape_html($group['barangay']) ?> · <?= count($group['orders']) ?> orders · <?= (int) $group['item_quantity'] ?> items</p></div>
                                    <strong>₱<?= number_format($group['total_amount'], 2) ?></strong>
                                </header>
                                <div class="delivery-pending-table-wrap">
                                    <table class="delivery-table">
                                        <thead><tr><th>Order</th><th>Customer / contact</th><th>Address</th><th>Total</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($group['orders'] as $order): ?>
                                                <tr>
                                                    <td><strong><?= escape_html($order['order_number']) ?></strong><small><?= escape_html(date('M j, Y g:i A', strtotime((string) $order['order_date']))) ?></small></td>
                                                    <td><?= escape_html((string) ($order['customer_name'] ?? 'Customer unavailable')) ?><small><?= escape_html((string) ($order['contact_number'] ?? 'No contact number')) ?></small></td>
                                                    <td><?= escape_html((string) ($order['full_address'] ?: 'Address unavailable')) ?><small><?= escape_html($order['display_barangay']) ?></small></td>
                                                    <td>₱<?= number_format((float) $order['total_amount'], 2) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <form class="delivery-batch-form" method="post" action="<?= escape_html(app_base_url('modules/deliveries/index.php#pending-deliveries')) ?>" data-confirm="Create a trip and batch all currently pending orders in this group?">
                                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="batch_route">
                                    <input type="hidden" name="group_type" value="<?= escape_html($group['group_type']) ?>">
                                    <input type="hidden" name="group_value" value="<?= escape_html($group['group_value']) ?>">
                                    <label><span>Available rider and vehicle</span><select name="rider_id" required <?= $riders === [] ? 'disabled' : '' ?>>
                                        <?php foreach ($riders as $rider): ?>
                                            <option value="<?= (int) $rider['user_id'] ?>"<?= (string) $rider['user_id'] === $groupDefaultRider ? ' selected' : '' ?>><?= escape_html($rider['rider_name'] . ' · ' . $rider['vehicle_plate_number']) ?></option>
                                        <?php endforeach; ?>
                                    </select></label>
                                    <button class="delivery-button" type="submit" <?= $riders === [] ? 'disabled' : '' ?>>1-Click batch route</button>
                                </form>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="delivery-panel" id="trip-history" aria-labelledby="trip-history-title">
            <div class="delivery-panel-heading"><div><h2 id="trip-history-title"><?= $isRider ? 'My delivery history' : 'Delivery trips and rider history' ?></h2><p><?= $isRider ? 'Assigned trips and completed route history.' : 'Active and completed trips with rider, vehicle, and stop progress.' ?></p></div></div>
            <div class="delivery-table-wrap">
                <table class="delivery-table">
                    <thead><tr><th>Trip</th><th>Date</th><th>Route / zone</th><th>Rider</th><th>Vehicle</th><th>Stops</th><th>Status</th><th>Manifest</th></tr></thead>
                    <tbody>
                        <?php if ($tripRows === []): ?>
                            <tr><td class="delivery-empty" colspan="8">No delivery trips have been created.</td></tr>
                        <?php else: ?>
                            <?php foreach ($tripRows as $trip): ?>
                                <tr>
                                    <td><strong><?= escape_html($trip['trip_number']) ?></strong></td>
                                    <td><?= escape_html(date('M j, Y g:i A', strtotime((string) $trip['trip_date']))) ?></td>
                                    <td><?= escape_html((string) ($trip['zone_name'] ?: $trip['zone_barangay'] ?: 'Unassigned')) ?><small><?= (int) $trip['completed_count'] ?> completed · <?= (int) $trip['failed_count'] ?> failed · <?= (int) $trip['active_count'] ?> active</small></td>
                                    <td><?= escape_html($trip['rider_name']) ?></td>
                                    <td><?= escape_html((string) ($trip['vehicle_plate_number'] ?: 'Not assigned')) ?></td>
                                    <td><?= (int) $trip['order_count'] ?></td>
                                    <td><span class="delivery-status <?= strtolower(str_replace(' ', '-', $trip['trip_status'])) ?>"><?= escape_html($trip['trip_status']) ?></span></td>
                                    <td><a class="delivery-link" href="<?= escape_html(app_base_url('modules/deliveries/index.php?manifest=' . (int) $trip['trip_id'])) ?>">Manifest</a></td>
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
