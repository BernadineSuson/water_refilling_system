<?php

declare(strict_types=1);

require_once __DIR__ . '/refill-predictions.php';

function system_notification_alerts(PDO $pdo, DateTimeImmutable $today): array
{
    $alerts = [];
    $lowStockStatement = $pdo->query(
        "SELECT consumable_id, consumable_name, unit, current_stock, minimum_stock_level
         FROM consumables_inventory
         WHERE current_stock = 0
            OR (minimum_stock_level > 0 AND current_stock <= minimum_stock_level)
         ORDER BY consumable_name"
    );
    foreach ($lowStockStatement->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $alerts[] = [
            'type' => 'Low Stock',
            'title' => 'Consumables stock is low',
            'message' => (string) $item['consumable_name'] . ': '
                . number_format((float) $item['current_stock'], 2) . ' '
                . (string) $item['unit'] . ' available; minimum is '
                . number_format((float) $item['minimum_stock_level'], 2) . '.',
            'table' => 'consumables_inventory',
            'id' => (int) $item['consumable_id'],
        ];
    }

    $ledgerStatement = $pdo->query(
        "SELECT gl.customer_id, c.customer_name, gl.container_id, ca.container_type,
                gl.transaction_type, gl.quantity, gl.due_return_date, gl.ledger_id
         FROM gallon_ledgers gl
         INNER JOIN customers c ON c.customer_id = gl.customer_id
         INNER JOIN container_assets ca ON ca.container_id = gl.container_id
         WHERE gl.transaction_type IN ('Borrowed', 'Returned', 'Lost', 'Damaged')
         ORDER BY gl.customer_id, gl.container_id, gl.transaction_date, gl.ledger_id"
    );
    $borrowQueues = [];
    foreach ($ledgerStatement->fetchAll(PDO::FETCH_ASSOC) as $ledger) {
        $customerId = (int) $ledger['customer_id'];
        $containerId = (int) $ledger['container_id'];
        $queueKey = $customerId . ':' . $containerId;
        $quantity = max(0, (int) $ledger['quantity']);
        if ($ledger['transaction_type'] === 'Borrowed') {
            if ($quantity > 0) {
                $borrowQueues[$queueKey][] = [
                    'customer_id' => $customerId,
                    'customer_name' => (string) $ledger['customer_name'],
                    'container_type' => (string) $ledger['container_type'],
                    'due_date' => $ledger['due_return_date'],
                    'remaining' => $quantity,
                ];
            }
            continue;
        }

        while ($quantity > 0 && !empty($borrowQueues[$queueKey])) {
            $firstBatch = &$borrowQueues[$queueKey][0];
            $applied = min($quantity, $firstBatch['remaining']);
            $quantity -= $applied;
            $firstBatch['remaining'] -= $applied;
            if ($firstBatch['remaining'] === 0) {
                array_shift($borrowQueues[$queueKey]);
            }
            unset($firstBatch);
        }
    }
    $overdueByCustomer = [];
    $todayString = $today->format('Y-m-d');
    foreach ($borrowQueues as $batches) {
        foreach ($batches as $batch) {
            if ($batch['remaining'] < 1
                || !is_string($batch['due_date'])
                || $batch['due_date'] >= $todayString
            ) {
                continue;
            }
            $customerId = $batch['customer_id'];
            if (!isset($overdueByCustomer[$customerId])) {
                $overdueByCustomer[$customerId] = [
                    'name' => $batch['customer_name'],
                    'quantity' => 0,
                    'container_type' => $batch['container_type'],
                    'oldest_due_date' => $batch['due_date'],
                ];
            } elseif ($overdueByCustomer[$customerId]['container_type'] !== $batch['container_type']) {
                $overdueByCustomer[$customerId]['container_type'] = 'mixed';
            }
            $overdueByCustomer[$customerId]['quantity'] += $batch['remaining'];
            if ($batch['due_date'] < $overdueByCustomer[$customerId]['oldest_due_date']) {
                $overdueByCustomer[$customerId]['oldest_due_date'] = $batch['due_date'];
            }
        }
    }
    foreach ($overdueByCustomer as $customerId => $overdue) {
        $alerts[] = [
            'type' => 'Overdue Gallons',
            'title' => 'Borrowed gallons are overdue',
            'message' => $overdue['quantity'] . ' ' . $overdue['container_type']
                . ' gallon(s) remain outstanding. Earliest due date: ' . $overdue['oldest_due_date'] . '.',
            'table' => 'customers',
            'id' => (int) $customerId,
        ];
    }

    $horizonEnd = $today->modify('+8 days')->format('Y-m-d');
    $maintenanceStatement = $pdo->prepare(
        "SELECT maintenance_id, maintenance_type, due_date
         FROM (
             SELECT m.maintenance_id, m.maintenance_type,
                    m.maintenance_date AS due_date
             FROM maintenance_logs m
             WHERE m.maintenance_status = 'Scheduled'
               AND m.maintenance_date >= :today_start
               AND m.maintenance_date < :horizon_end
             UNION ALL
             SELECT m.maintenance_id, m.maintenance_type,
                    m.next_maintenance_date AS due_date
             FROM maintenance_logs m
             WHERE m.maintenance_status = 'Completed'
               AND m.next_maintenance_date >= :today_date
               AND m.next_maintenance_date < :horizon_date_end
               AND NOT EXISTS (
                   SELECT 1
                   FROM maintenance_logs newer
                   WHERE newer.maintenance_status = 'Completed'
                     AND newer.maintenance_type = m.maintenance_type
                     AND (newer.maintenance_date > m.maintenance_date
                          OR (newer.maintenance_date = m.maintenance_date
                              AND newer.maintenance_id > m.maintenance_id))
               )
         ) upcoming
         ORDER BY due_date, maintenance_id"
    );
    $maintenanceStatement->execute([
        'today_start' => $todayString . ' 00:00:00',
        'horizon_end' => $horizonEnd . ' 00:00:00',
        'today_date' => $todayString,
        'horizon_date_end' => $horizonEnd,
    ]);
    foreach ($maintenanceStatement->fetchAll(PDO::FETCH_ASSOC) as $schedule) {
        $dueDate = (string) $schedule['due_date'];
        $alerts[] = [
            'type' => 'Upcoming Maintenance',
            'title' => 'Upcoming maintenance',
            'message' => (string) $schedule['maintenance_type'] . ' is scheduled or due on '
                . substr($dueDate, 0, 10) . '.',
            'table' => 'maintenance_logs',
            'id' => (int) $schedule['maintenance_id'],
        ];
    }

    $customerStatement = $pdo->query(
        "SELECT customer_id, customer_name, average_refill_days,
                last_refill_date, next_predicted_refill_date
         FROM customers
         WHERE customer_status = 'Active'
         ORDER BY customer_id"
    );
    $datesByCustomer = refill_prediction_dates_by_customer($pdo);
    $tomorrow = $today->modify('+1 day');
    foreach ($customerStatement->fetchAll(PDO::FETCH_ASSOC) as $customer) {
        $customerId = (int) $customer['customer_id'];
        $summary = refill_prediction_summary(
            $datesByCustomer[$customerId] ?? [],
            $customer['average_refill_days'] === null
                ? null
                : (float) $customer['average_refill_days'],
            $customer['last_refill_date'] === null
                ? null
                : (string) $customer['last_refill_date'],
            $customer['next_predicted_refill_date'] === null
                ? null
                : (string) $customer['next_predicted_refill_date']
        );
        $predictedDate = $summary['next_predicted_refill_date'];
        if (!is_string($predictedDate) || $predictedDate === '') {
            continue;
        }
        $prediction = DateTimeImmutable::createFromFormat('!Y-m-d', $predictedDate, $today->getTimezone());
        if ($prediction === false || $prediction > $tomorrow) {
            continue;
        }
        $dueLabel = $prediction < $today
            ? 'overdue'
            : ($prediction == $today ? 'due today' : 'due tomorrow');
        $alerts[] = [
            'type' => 'Customer Refill Due',
            'title' => 'Customer refill ' . $dueLabel,
            'message' => (string) $customer['customer_name'] . ' is predicted to refill on ' . $predictedDate . '.',
            'table' => 'customers',
            'id' => $customerId,
        ];
    }

    return $alerts;
}

function system_notifications_generate(PDO $pdo, DateTimeImmutable $today): int
{
    $alerts = system_notification_alerts($pdo, $today);
    if ($alerts === []) {
        return 0;
    }

    $userIds = array_map(
        'intval',
        $pdo->query("SELECT user_id FROM users WHERE account_status = 'Active'")->fetchAll(PDO::FETCH_COLUMN)
    );
    if ($userIds === []) {
        return 0;
    }

    $tomorrow = $today->modify('+1 day');
    $existingStatement = $pdo->prepare(
        "SELECT user_id, notification_type, related_table, related_id
         FROM notifications
         WHERE user_id IS NOT NULL
           AND notification_type IN ('Low Stock', 'Overdue Gallons',
                                     'Upcoming Maintenance', 'Customer Refill Due')
           AND created_at >= :day_start
           AND created_at < :day_end"
    );
    $existingStatement->execute([
        'day_start' => $today->format('Y-m-d') . ' 00:00:00',
        'day_end' => $tomorrow->format('Y-m-d') . ' 00:00:00',
    ]);
    $existingKeys = [];
    foreach ($existingStatement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = implode("\x1f", [
            (string) $row['user_id'],
            (string) $row['notification_type'],
            (string) $row['related_table'],
            (string) $row['related_id'],
        ]);
        $existingKeys[$key] = true;
    }

    $insert = $pdo->prepare(
        'INSERT INTO notifications
            (user_id, notification_type, title, message, related_table, related_id)
         VALUES
            (:user_id, :notification_type, :title, :message, :related_table, :related_id)'
    );
    $generatedCount = 0;
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        foreach ($userIds as $userId) {
            foreach ($alerts as $alert) {
                $key = implode("\x1f", [
                    (string) $userId,
                    $alert['type'],
                    $alert['table'],
                    (string) $alert['id'],
                ]);
                if (isset($existingKeys[$key])) {
                    continue;
                }
                $insert->execute([
                    'user_id' => $userId,
                    'notification_type' => $alert['type'],
                    'title' => $alert['title'],
                    'message' => $alert['message'],
                    'related_table' => $alert['table'],
                    'related_id' => $alert['id'],
                ]);
                $existingKeys[$key] = true;
                $generatedCount++;
            }
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (PDOException $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return $generatedCount;
}
