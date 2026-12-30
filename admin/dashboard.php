<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/refill-predictions.php';

$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);
$tomorrow = $today->modify('+1 day');
$dayAfterTomorrow = $today->modify('+2 days');
$weekStart = $today->modify('monday this week');
$monthStart = $today->modify('first day of this month');
$yearStart = $today->setDate((int) $today->format('Y'), 1, 1);
$todayStart = $today->format('Y-m-d H:i:s');
$tomorrowStart = $tomorrow->format('Y-m-d H:i:s');
$todayDate = $today->format('Y-m-d');
$tomorrowDate = $tomorrow->format('Y-m-d');

$salesStatement = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN o.order_date >= :day_start AND o.order_date < :day_end THEN o.total_amount ELSE 0 END), 0) AS daily_sales,
        COALESCE(SUM(CASE WHEN o.order_date >= :week_start AND o.order_date < :week_end THEN o.total_amount ELSE 0 END), 0) AS weekly_sales,
        COALESCE(SUM(CASE WHEN o.order_date >= :month_start AND o.order_date < :month_end THEN o.total_amount ELSE 0 END), 0) AS monthly_sales,
        COALESCE(SUM(CASE WHEN o.order_date >= :year_start AND o.order_date < :year_end THEN o.total_amount ELSE 0 END), 0) AS annual_sales
     FROM orders o
     WHERE (o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
        OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed')"
);
$salesStatement->execute([
    'day_start' => $todayStart,
    'day_end' => $tomorrowStart,
    'week_start' => $weekStart->format('Y-m-d H:i:s'),
    'week_end' => $tomorrowStart,
    'month_start' => $monthStart->format('Y-m-d H:i:s'),
    'month_end' => $tomorrowStart,
    'year_start' => $yearStart->format('Y-m-d H:i:s'),
    'year_end' => $tomorrowStart,
]);
$salesTotals = $salesStatement->fetch() ?: [];

$channelStatement = $pdo->query(
    "SELECT o.order_type, COUNT(*) AS order_count,
            COALESCE(SUM(o.total_amount), 0) AS sales_amount
     FROM orders o
     WHERE (o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
        OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed')
     GROUP BY o.order_type"
);
$salesByChannel = [];
foreach ($channelStatement->fetchAll() as $row) {
    $salesByChannel[(string) $row['order_type']] = [
        'count' => (int) $row['order_count'],
        'sales' => (float) $row['sales_amount'],
    ];
}

$waterSalesStatement = $pdo->query(
    "SELECT p.water_type,
            COALESCE(SUM(oi.quantity), 0) AS gallons_sold,
            COALESCE(SUM(oi.subtotal), 0) AS sales_amount
     FROM orders o
     INNER JOIN order_items oi ON oi.order_id = o.order_id
     INNER JOIN products p ON p.product_id = oi.product_id
     WHERE ((o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
         OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed'))
       AND p.water_type IN ('Purified', 'Mineral', 'Alkaline')
       AND oi.container_type IN ('Round', 'Slim')
     GROUP BY p.water_type
     ORDER BY p.water_type"
);
$waterSales = [
    'Purified' => ['gallons' => 0, 'sales' => 0.0],
    'Mineral' => ['gallons' => 0, 'sales' => 0.0],
    'Alkaline' => ['gallons' => 0, 'sales' => 0.0],
];
foreach ($waterSalesStatement->fetchAll() as $row) {
    $type = (string) $row['water_type'];
    if (isset($waterSales[$type])) {
        $waterSales[$type] = [
            'gallons' => (int) $row['gallons_sold'],
            'sales' => (float) $row['sales_amount'],
        ];
    }
}
$totalGallonsSold = array_sum(array_column($waterSales, 'gallons'));
$largestWaterTypeTotal = max(1, ...array_column($waterSales, 'gallons'));

$deliveryCountsStatement = $pdo->query(
    "SELECT
        COUNT(CASE WHEN delivery_status IN ('Pending', 'Batched', 'In Transit') THEN order_id END) AS pending_count,
        COUNT(CASE WHEN delivery_status = 'Completed' THEN order_id END) AS completed_count,
        COUNT(CASE WHEN delivery_status = 'Failed' THEN order_id END) AS failed_count
     FROM orders
     WHERE order_type = 'Delivery'"
);
$deliveryCounts = $deliveryCountsStatement->fetch() ?: [];

$activeTripCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM delivery_trips
     WHERE trip_status IN ('Pending', 'Assigned', 'In Transit')"
)->fetchColumn();
$activeTripsStatement = $pdo->query(
    "SELECT dt.trip_id, dt.trip_number, dt.trip_date, dt.trip_status,
            u.username AS rider_name
     FROM delivery_trips dt
     LEFT JOIN users u ON u.user_id = dt.rider_id
     WHERE dt.trip_status IN ('Pending', 'Assigned', 'In Transit')
     ORDER BY dt.trip_date, dt.trip_id
     LIMIT 5"
);
$activeTrips = $activeTripsStatement->fetchAll();

$customersStatement = $pdo->query(
    "SELECT customer_id, customer_name, customer_type, barangay,
            average_refill_days, last_refill_date, next_predicted_refill_date
     FROM customers
     WHERE customer_status = 'Active'
     ORDER BY customer_name"
);
$refillCustomers = [];
$refillCounts = ['overdue' => 0, 'today' => 0, 'tomorrow' => 0];
$predictionDates = refill_prediction_dates_by_customer($pdo);
foreach ($customersStatement->fetchAll() as $customer) {
    $customerId = (int) $customer['customer_id'];
    $prediction = refill_prediction_summary(
        $predictionDates[$customerId] ?? [],
        $customer['average_refill_days'] === null ? null : (float) $customer['average_refill_days'],
        $customer['last_refill_date'] === null ? null : (string) $customer['last_refill_date'],
        $customer['next_predicted_refill_date'] === null ? null : (string) $customer['next_predicted_refill_date']
    );
    $predictedDate = $prediction['next_predicted_refill_date'];
    if (!is_string($predictedDate) || $predictedDate === '') {
        continue;
    }

    $predictedDateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $predictedDate, $timezone);
    if ($predictedDateObject === false) {
        continue;
    }

    if ($predictedDateObject < $today) {
        $bucket = 'overdue';
    } elseif ($predictedDateObject == $today) {
        $bucket = 'today';
    } elseif ($predictedDateObject == $tomorrow) {
        $bucket = 'tomorrow';
    } else {
        continue;
    }

    $refillCounts[$bucket]++;
    $refillCustomers[] = [
        'customer_id' => $customerId,
        'customer_name' => (string) $customer['customer_name'],
        'barangay' => (string) ($customer['barangay'] ?? ''),
        'predicted_date' => $predictedDate,
        'bucket' => $bucket,
    ];
}
usort($refillCustomers, static function (array $first, array $second): int {
    $dateOrder = strcmp($first['predicted_date'], $second['predicted_date']);
    return $dateOrder !== 0 ? $dateOrder : strcmp($first['customer_name'], $second['customer_name']);
});

$ledgerStatement = $pdo->query(
    "SELECT gl.customer_id, c.customer_name, ca.container_type,
            gl.transaction_type, gl.quantity, gl.transaction_date,
            gl.due_return_date, gl.ledger_id
     FROM gallon_ledgers gl
     INNER JOIN customers c ON c.customer_id = gl.customer_id
     INNER JOIN container_assets ca ON ca.container_id = gl.container_id
     WHERE gl.transaction_type IN ('Borrowed', 'Returned', 'Lost', 'Damaged')
     ORDER BY gl.customer_id, ca.container_type, gl.transaction_date, gl.ledger_id"
);
$borrowQueues = [];
foreach ($ledgerStatement->fetchAll() as $ledgerRow) {
    $customerId = (int) $ledgerRow['customer_id'];
    $containerType = (string) $ledgerRow['container_type'];
    $queueKey = $customerId . ':' . $containerType;
    $quantity = max(0, (int) $ledgerRow['quantity']);

    if ($ledgerRow['transaction_type'] === 'Borrowed') {
        if ($quantity > 0) {
            $borrowQueues[$queueKey][] = [
                'customer_id' => $customerId,
                'customer_name' => (string) $ledgerRow['customer_name'],
                'container_type' => $containerType,
                'due_date' => $ledgerRow['due_return_date'],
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
$overdueBorrowers = [];
$overdueGallons = 0;
foreach ($borrowQueues as $batches) {
    foreach ($batches as $batch) {
        if ($batch['remaining'] <= 0 || !is_string($batch['due_date']) || $batch['due_date'] >= $todayDate) {
            continue;
        }
        $overdueGallons += $batch['remaining'];
        $customerId = $batch['customer_id'];
        if (!isset($overdueBorrowers[$customerId])) {
            $overdueBorrowers[$customerId] = [
                'customer_name' => $batch['customer_name'],
                'container_type' => $batch['container_type'],
                'quantity' => 0,
                'oldest_due_date' => $batch['due_date'],
            ];
        } elseif ($overdueBorrowers[$customerId]['container_type'] !== $batch['container_type']) {
            $overdueBorrowers[$customerId]['container_type'] = 'Mixed';
        }
        $overdueBorrowers[$customerId]['quantity'] += $batch['remaining'];
        if ($batch['due_date'] < $overdueBorrowers[$customerId]['oldest_due_date']) {
            $overdueBorrowers[$customerId]['oldest_due_date'] = $batch['due_date'];
        }
    }
}
usort($overdueBorrowers, static function (array $first, array $second): int {
    return strcmp($first['oldest_due_date'], $second['oldest_due_date']);
});

$lowStockStatement = $pdo->query(
    "SELECT consumable_id, consumable_name, unit, current_stock, minimum_stock_level
     FROM consumables_inventory
     WHERE current_stock = 0
        OR (minimum_stock_level > 0 AND current_stock <= minimum_stock_level)
     ORDER BY CASE WHEN current_stock = 0 THEN 0 ELSE 1 END, consumable_name"
);
$lowStockItems = $lowStockStatement->fetchAll();

$maintenanceStatement = $pdo->prepare(
    "SELECT maintenance_id, maintenance_type, due_date, schedule_source
     FROM (
         SELECT m.maintenance_id, m.maintenance_type,
                m.maintenance_date AS due_date, 'Scheduled' AS schedule_source
         FROM maintenance_logs m
         WHERE m.maintenance_status = 'Scheduled'
           AND m.maintenance_date >= :today_start
         UNION ALL
         SELECT m.maintenance_id, m.maintenance_type,
                m.next_maintenance_date AS due_date, 'Next due' AS schedule_source
         FROM maintenance_logs m
         WHERE m.maintenance_status = 'Completed'
           AND m.next_maintenance_date >= :today_date
           AND NOT EXISTS (
               SELECT 1
               FROM maintenance_logs newer
               WHERE newer.maintenance_status = 'Completed'
                 AND newer.maintenance_type = m.maintenance_type
                 AND (newer.maintenance_date > m.maintenance_date
                      OR (newer.maintenance_date = m.maintenance_date
                          AND newer.maintenance_id > m.maintenance_id))
           )
     ) schedules
     ORDER BY due_date, maintenance_id"
);
$maintenanceStatement->execute([
    'today_start' => $todayStart,
    'today_date' => $todayDate,
]);
$maintenanceSchedules = $maintenanceStatement->fetchAll();

$dailyFinanceStatement = $pdo->prepare(
    "SELECT COALESCE(SUM(payment_amount), 0)
     FROM payments
     WHERE payment_status = 'Completed'
       AND payment_date >= :day_start
       AND payment_date < :day_end"
);
$dailyFinanceStatement->execute([
    'day_start' => $todayStart,
    'day_end' => $tomorrowStart,
]);
$dailyRevenue = (float) $dailyFinanceStatement->fetchColumn();

$directCashStatement = $pdo->prepare(
    "SELECT COALESCE(SUM(p.payment_amount), 0)
     FROM payments p
     LEFT JOIN users u ON u.user_id = p.received_by
     LEFT JOIN roles r ON r.role_id = u.role_id
     WHERE p.payment_status = 'Completed'
       AND p.payment_method = 'Cash'
       AND p.payment_date >= :day_start
       AND p.payment_date < :day_end
       AND COALESCE(r.role_name, '') <> 'Delivery Rider'"
);
$directCashStatement->execute([
    'day_start' => $todayStart,
    'day_end' => $tomorrowStart,
]);
$directCashCollections = (float) $directCashStatement->fetchColumn();

$remittanceStatement = $pdo->prepare(
    "SELECT COALESCE(SUM(rider_remittance), 0)
     FROM shift_remittances
     WHERE trip_id IS NOT NULL
       AND shift_date >= :day_start
       AND shift_date < :day_end"
);
$remittanceStatement->execute([
    'day_start' => $todayDate,
    'day_end' => $tomorrowDate,
]);
$riderRemittances = (float) $remittanceStatement->fetchColumn();

$depositStatement = $pdo->prepare(
    "SELECT COALESCE(SUM(deposit_amount), 0)
     FROM container_deposits
     WHERE deposit_date >= :day_start
       AND deposit_date < :day_end"
);
$depositStatement->execute([
    'day_start' => $todayStart,
    'day_end' => $tomorrowStart,
]);
$depositsCollected = (float) $depositStatement->fetchColumn();

$refundStatement = $pdo->prepare(
    "SELECT COALESCE(SUM(refund_amount), 0)
     FROM (
         SELECT ft.amount AS refund_amount
         FROM financial_transactions ft
         WHERE ft.transaction_type = 'Deposit Refund'
           AND ft.transaction_date >= :day_start
           AND ft.transaction_date < :day_end
         UNION ALL
         SELECT d.refunded_amount AS refund_amount
         FROM container_deposits d
         WHERE d.refunded_amount > 0
           AND d.refund_date >= :fallback_start
           AND d.refund_date < :fallback_end
           AND NOT EXISTS (
               SELECT 1
               FROM financial_transactions existing_refund
               WHERE existing_refund.transaction_type = 'Deposit Refund'
                 AND existing_refund.reference_table = 'container_deposits'
                 AND existing_refund.reference_id = d.deposit_id
           )
     ) refunds"
);
$refundStatement->execute([
    'day_start' => $todayStart,
    'day_end' => $tomorrowStart,
    'fallback_start' => $todayStart,
    'fallback_end' => $tomorrowStart,
]);
$depositRefunds = (float) $refundStatement->fetchColumn();

$expenseStatement = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0)
     FROM expenses
     WHERE expense_date >= :day_start
       AND expense_date < :day_end"
);
$expenseStatement->execute([
    'day_start' => $todayDate,
    'day_end' => $tomorrowDate,
]);
$dailyExpenses = (float) $expenseStatement->fetchColumn();
$dailyNetCash = $directCashCollections + $riderRemittances + $depositsCollected - $depositRefunds - $dailyExpenses;

$channelSales = [
    'Walk-in' => $salesByChannel['Walk-in'] ?? ['count' => 0, 'sales' => 0.0],
    'Delivery' => $salesByChannel['Delivery'] ?? ['count' => 0, 'sales' => 0.0],
];
$displayDate = $today->format('l, F j, Y');
$pageTitle = 'Administrator Dashboard';
$activeMenu = 'dashboard';
require __DIR__ . '/../includes/header.php';
?>
<section class="admin-dashboard" aria-labelledby="admin-dashboard-title">
    <div class="page-heading-row admin-dashboard-heading">
        <div>
            <h1 class="page-heading" id="admin-dashboard-title">Administrator Dashboard</h1>
            <p class="page-description">Station operations and financial overview for <?= escape_html($displayDate) ?>.</p>
        </div>
        <button class="dashboard-refresh-button" type="button" data-dashboard-refresh>Refresh data</button>
    </div>

    <section class="dashboard-section" aria-labelledby="sales-period-title">
        <div class="dashboard-section-heading">
            <div>
                <h2 id="sales-period-title">Completed Sales</h2>
                <p>Walk-in orders and completed deliveries; refundable container deposits are excluded.</p>
            </div>
        </div>
        <div class="dashboard-period-grid">
            <?php
            $periodCards = [
                ['label' => 'Today', 'amount' => (float) ($salesTotals['daily_sales'] ?? 0), 'icon' => 'D'],
                ['label' => 'This week', 'amount' => (float) ($salesTotals['weekly_sales'] ?? 0), 'icon' => 'W'],
                ['label' => 'This month', 'amount' => (float) ($salesTotals['monthly_sales'] ?? 0), 'icon' => 'M'],
                ['label' => 'This year', 'amount' => (float) ($salesTotals['annual_sales'] ?? 0), 'icon' => 'Y'],
            ];
            foreach ($periodCards as $periodCard):
            ?>
                <article class="dashboard-period-card">
                    <span class="dashboard-period-icon" aria-hidden="true"><?= escape_html($periodCard['icon']) ?></span>
                    <div>
                        <span class="dashboard-card-label"><?= escape_html($periodCard['label']) ?></span>
                        <strong>₱<?= escape_html(number_format($periodCard['amount'], 2)) ?></strong>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <div class="dashboard-primary-grid">
        <section class="dashboard-panel" aria-labelledby="water-sales-title">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="water-sales-title">Gallons Sold by Water Type</h2>
                    <p><?= number_format($totalGallonsSold) ?> total gallons in completed orders</p>
                </div>
                <span class="dashboard-total-badge"><?= number_format($totalGallonsSold) ?></span>
            </div>
            <div class="dashboard-water-list">
                <?php foreach ($waterSales as $waterType => $waterTotal):
                    $gallons = (int) $waterTotal['gallons'];
                    $barWidth = (int) round(($gallons / $largestWaterTypeTotal) * 100);
                ?>
                    <div class="dashboard-water-row">
                        <div class="dashboard-water-label">
                            <span><?= escape_html($waterType) ?></span>
                            <strong><?= number_format($gallons) ?> gal</strong>
                        </div>
                        <div class="dashboard-water-track" role="img" aria-label="<?= escape_html($waterType . ': ' . $gallons . ' gallons') ?>">
                            <span style="width: <?= $barWidth ?>%"></span>
                        </div>
                        <small>₱<?= escape_html(number_format((float) $waterTotal['sales'], 2)) ?> sales</small>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="dashboard-panel" aria-labelledby="sales-channel-title">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="sales-channel-title">Walk-in &amp; Delivery Sales</h2>
                    <p>Order counts and completed sales by channel</p>
                </div>
            </div>
            <div class="dashboard-channel-list">
                <?php foreach ($channelSales as $channel => $channelTotal): ?>
                    <article class="dashboard-channel-card">
                        <span class="dashboard-channel-name"><?= escape_html($channel) ?></span>
                        <strong>₱<?= escape_html(number_format((float) $channelTotal['sales'], 2)) ?></strong>
                        <small><?= number_format((int) $channelTotal['count']) ?> completed orders</small>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    </div>

    <section class="dashboard-section" aria-labelledby="daily-cash-title">
        <div class="dashboard-section-heading">
            <div>
                <h2 id="daily-cash-title">Today's Revenue, Expenses &amp; Net Cash</h2>
                <p>Revenue is completed customer payments; cash movement excludes GCash and separates refundable deposits from sales.</p>
            </div>
        </div>
        <div class="dashboard-finance-grid">
            <article class="dashboard-finance-card">
                <span>Customer payments</span>
                <strong>₱<?= escape_html(number_format($dailyRevenue, 2)) ?></strong>
                <small>Cash and GCash; deposits excluded</small>
            </article>
            <article class="dashboard-finance-card dashboard-finance-expense">
                <span>Operating expenses</span>
                <strong>₱<?= escape_html(number_format($dailyExpenses, 2)) ?></strong>
                <small>Recorded for today</small>
            </article>
            <article class="dashboard-finance-card dashboard-finance-net">
                <span>Net cash movement</span>
                <strong>₱<?= escape_html(number_format($dailyNetCash, 2)) ?></strong>
                <small>Station cash + rider remittances + deposits − refunds − expenses</small>
            </article>
        </div>
        <p class="dashboard-footnote">GCash is not cash on hand. Rider collections are counted as cash only when remitted; deposit collections and refunds affect cash movement, not water sales revenue.</p>
    </section>

    <div class="dashboard-operations-grid">
        <section class="dashboard-panel" aria-labelledby="delivery-summary-title">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="delivery-summary-title">Delivery Operations</h2>
                    <p>Current delivery order and trip status</p>
                </div>
            </div>
            <div class="dashboard-count-grid">
                <article>
                    <span>Pending / active orders</span>
                    <strong><?= number_format((int) ($deliveryCounts['pending_count'] ?? 0)) ?></strong>
                </article>
                <article>
                    <span>Completed orders</span>
                    <strong><?= number_format((int) ($deliveryCounts['completed_count'] ?? 0)) ?></strong>
                </article>
                <article>
                    <span>Active trips</span>
                    <strong><?= number_format($activeTripCount) ?></strong>
                </article>
                <article>
                    <span>Failed orders</span>
                    <strong><?= number_format((int) ($deliveryCounts['failed_count'] ?? 0)) ?></strong>
                </article>
            </div>
            <?php if ($activeTrips !== []): ?>
                <div class="dashboard-sublist">
                    <h3>Active trips</h3>
                    <ul>
                        <?php foreach ($activeTrips as $trip): ?>
                            <li>
                                <span><?= escape_html((string) ($trip['trip_number'] ?: 'Trip #' . $trip['trip_id'])) ?></span>
                                <small><?= escape_html((string) ($trip['rider_name'] ?: 'Rider not assigned')) ?> · <?= escape_html((string) $trip['trip_status']) ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </section>

        <section class="dashboard-panel" aria-labelledby="refill-summary-title">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="refill-summary-title">Customers Due for Refill</h2>
                    <p>Predicted from completed qualifying water orders</p>
                </div>
                <span class="dashboard-total-badge"><?= number_format($refillCounts['overdue'] + $refillCounts['today']) ?> due now</span>
            </div>
            <div class="dashboard-count-grid dashboard-count-grid-three">
                <article>
                    <span>Overdue</span>
                    <strong><?= number_format($refillCounts['overdue']) ?></strong>
                </article>
                <article>
                    <span>Due today</span>
                    <strong><?= number_format($refillCounts['today']) ?></strong>
                </article>
                <article>
                    <span>Due tomorrow</span>
                    <strong><?= number_format($refillCounts['tomorrow']) ?></strong>
                </article>
            </div>
            <?php if ($refillCustomers !== []): ?>
                <div class="dashboard-table-wrap" id="dashboard-refill-list">
                    <table class="dashboard-table">
                        <thead><tr><th>Customer</th><th>Barangay</th><th>Prediction</th></tr></thead>
                        <tbody>
                            <?php foreach ($refillCustomers as $index => $customer): ?>
                                <tr<?= $index >= 5 ? ' data-dashboard-extra hidden' : '' ?>>
                                    <td><?= escape_html($customer['customer_name']) ?></td>
                                    <td><?= escape_html($customer['barangay'] !== '' ? $customer['barangay'] : '—') ?></td>
                                    <td><span class="dashboard-status-pill dashboard-status-<?= escape_html($customer['bucket']) ?>"><?= escape_html(ucfirst($customer['bucket'])) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($refillCustomers) > 5): ?>
                    <button class="dashboard-more-button" type="button" data-dashboard-toggle data-target="dashboard-refill-list" data-more-label="Show all <?= count($refillCustomers) ?> customers">Show all <?= count($refillCustomers) ?> customers</button>
                <?php endif; ?>
            <?php else: ?>
                <p class="dashboard-empty-state">No customers are predicted due today, tomorrow, or earlier.</p>
            <?php endif; ?>
        </section>

        <section class="dashboard-panel" aria-labelledby="borrowed-gallons-title">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="borrowed-gallons-title">Overdue Borrowed Gallons</h2>
                    <p>Open borrow quantities after FIFO returns and adjustments</p>
                </div>
                <span class="dashboard-total-badge dashboard-badge-warning"><?= number_format($overdueGallons) ?> gal</span>
            </div>
            <?php if ($overdueBorrowers !== []): ?>
                <div class="dashboard-table-wrap" id="dashboard-overdue-list">
                    <table class="dashboard-table">
                        <thead><tr><th>Customer</th><th>Type</th><th>Gallons</th><th>Due</th></tr></thead>
                        <tbody>
                            <?php foreach ($overdueBorrowers as $index => $borrower): ?>
                                <tr<?= $index >= 5 ? ' data-dashboard-extra hidden' : '' ?>>
                                    <td><?= escape_html($borrower['customer_name']) ?></td>
                                    <td><?= escape_html($borrower['container_type']) ?></td>
                                    <td><?= number_format((int) $borrower['quantity']) ?></td>
                                    <td><?= escape_html(date('M j, Y', strtotime($borrower['oldest_due_date']))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($overdueBorrowers) > 5): ?>
                    <button class="dashboard-more-button" type="button" data-dashboard-toggle data-target="dashboard-overdue-list" data-more-label="Show all <?= count($overdueBorrowers) ?> customers">Show all <?= count($overdueBorrowers) ?> customers</button>
                <?php endif; ?>
            <?php else: ?>
                <p class="dashboard-empty-state">There are no overdue borrowed gallons.</p>
            <?php endif; ?>
        </section>

        <section class="dashboard-panel" aria-labelledby="low-stock-title">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="low-stock-title">Low Consumables Stock</h2>
                    <p>Items at or below their configured minimum</p>
                </div>
                <span class="dashboard-total-badge<?= $lowStockItems !== [] ? ' dashboard-badge-warning' : '' ?>"><?= number_format(count($lowStockItems)) ?> items</span>
            </div>
            <?php if ($lowStockItems !== []): ?>
                <div class="dashboard-table-wrap" id="dashboard-stock-list">
                    <table class="dashboard-table">
                        <thead><tr><th>Consumable</th><th>Available</th><th>Minimum</th></tr></thead>
                        <tbody>
                            <?php foreach ($lowStockItems as $index => $item): ?>
                                <tr<?= $index >= 5 ? ' data-dashboard-extra hidden' : '' ?>>
                                    <td><?= escape_html((string) $item['consumable_name']) ?></td>
                                    <td><?= escape_html(number_format((float) $item['current_stock'], 2) . ' ' . (string) $item['unit']) ?></td>
                                    <td><?= escape_html(number_format((float) $item['minimum_stock_level'], 2)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($lowStockItems) > 5): ?>
                    <button class="dashboard-more-button" type="button" data-dashboard-toggle data-target="dashboard-stock-list" data-more-label="Show all <?= count($lowStockItems) ?> items">Show all <?= count($lowStockItems) ?> items</button>
                <?php endif; ?>
            <?php else: ?>
                <p class="dashboard-empty-state">All consumables are above their minimum stock levels.</p>
            <?php endif; ?>
        </section>

        <section class="dashboard-panel" aria-labelledby="maintenance-summary-title">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 id="maintenance-summary-title">Upcoming Maintenance</h2>
                    <p>Scheduled work and next due dates, using the maintenance module's schedule rules</p>
                </div>
                <span class="dashboard-total-badge"><?= number_format(count($maintenanceSchedules)) ?> scheduled</span>
            </div>
            <?php if ($maintenanceSchedules !== []): ?>
                <div class="dashboard-table-wrap" id="dashboard-maintenance-list">
                    <table class="dashboard-table">
                        <thead><tr><th>Maintenance</th><th>Schedule</th><th>Due date</th></tr></thead>
                        <tbody>
                            <?php foreach ($maintenanceSchedules as $index => $schedule): ?>
                                <tr<?= $index >= 5 ? ' data-dashboard-extra hidden' : '' ?>>
                                    <td><?= escape_html((string) $schedule['maintenance_type']) ?></td>
                                    <td><?= escape_html((string) $schedule['schedule_source']) ?></td>
                                    <td><?= escape_html(date('M j, Y', strtotime((string) $schedule['due_date']))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($maintenanceSchedules) > 5): ?>
                    <button class="dashboard-more-button" type="button" data-dashboard-toggle data-target="dashboard-maintenance-list" data-more-label="Show all <?= count($maintenanceSchedules) ?> schedules">Show all <?= count($maintenanceSchedules) ?> schedules</button>
                <?php endif; ?>
            <?php else: ?>
                <p class="dashboard-empty-state">No upcoming maintenance schedules are recorded.</p>
            <?php endif; ?>
        </section>
    </div>
</section>
<script src="<?= escape_html(app_base_url('assets/js/admin-dashboard.js')) ?>" defer></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
