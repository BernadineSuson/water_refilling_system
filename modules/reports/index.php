<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';

function reports_parse_date(string $value, DateTimeZone $timezone): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($date === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value
    ) {
        return null;
    }

    return $date;
}

function reports_input(array $source, string $key, string $default = ''): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : $default;
}

function reports_format_value($value, string $type): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    if ($type === 'money') {
        return '₱' . number_format((float) $value, 2);
    }
    if ($type === 'integer') {
        return number_format((int) $value);
    }
    if ($type === 'number') {
        return number_format((float) $value, 2);
    }
    if ($type === 'date') {
        $timestamp = strtotime((string) $value);
        return $timestamp === false ? '—' : date('M j, Y', $timestamp);
    }
    if ($type === 'month') {
        $timestamp = strtotime((string) $value . '-01');
        return $timestamp === false ? '—' : date('M Y', $timestamp);
    }

    return (string) $value;
}

$reportTypes = [
    'summary' => 'Sales Summary',
    'water' => 'Sales by Water Type',
    'channels' => 'Walk-in & Delivery Sales',
    'customers' => 'Customer Purchases',
    'riders' => 'Rider Performance',
    'containers' => 'Container Inventory',
    'consumables' => 'Consumables Usage',
    'financial' => 'Financial Report',
    'maintenance' => 'Maintenance Report',
];
$periods = ['daily', 'weekly', 'monthly', 'annual', 'custom'];
$periodLabels = [
    'daily' => 'Daily',
    'weekly' => 'Weekly',
    'monthly' => 'Monthly',
    'annual' => 'Annual',
    'custom' => 'Custom range',
];
$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);
$errors = [];
$reportKey = reports_input($_GET, 'report', 'summary');
if (!isset($reportTypes[$reportKey])) {
    $reportKey = 'summary';
}
$period = reports_input($_GET, 'period', 'monthly');
if (!in_array($period, $periods, true)) {
    $period = 'monthly';
}

switch ($period) {
    case 'daily':
        $rangeStart = $today;
        $rangeEnd = $today;
        break;
    case 'weekly':
        $rangeStart = $today->modify('monday this week');
        $rangeEnd = $rangeStart->modify('+6 days');
        break;
    case 'annual':
        $rangeStart = $today->setDate((int) $today->format('Y'), 1, 1);
        $rangeEnd = $today->setDate((int) $today->format('Y'), 12, 31);
        break;
    case 'monthly':
        $rangeStart = $today->modify('first day of this month');
        $rangeEnd = $today->modify('last day of this month');
        break;
    default:
        $requestedStart = reports_parse_date(reports_input($_GET, 'from'), $timezone);
        $requestedEnd = reports_parse_date(reports_input($_GET, 'to'), $timezone);
        if ($requestedStart === null || $requestedEnd === null) {
            $errors[] = 'Enter a valid start date and end date for the custom range.';
            $rangeStart = $today;
            $rangeEnd = $today;
        } elseif ($requestedStart > $requestedEnd) {
            $errors[] = 'The start date must be on or before the end date.';
            $rangeStart = $today;
            $rangeEnd = $today;
        } else {
            $rangeStart = $requestedStart;
            $rangeEnd = $requestedEnd;
        }
        break;
}

$startDate = $rangeStart->format('Y-m-d');
$endDate = $rangeEnd->format('Y-m-d');
$endExclusive = $rangeEnd->modify('+1 day')->format('Y-m-d');
$dateParams = [
    'start_date' => $startDate . ' 00:00:00',
    'end_date' => $endExclusive . ' 00:00:00',
];
$dateOnlyParams = [
    'start_date' => $startDate,
    'end_date' => $endExclusive,
];
$rangeLabel = $startDate === $endDate
    ? $rangeStart->format('F j, Y')
    : $rangeStart->format('M j, Y') . ' – ' . $rangeEnd->format('M j, Y');
$reportTitle = $reportTypes[$reportKey];
$reportDescription = 'Report period: ' . $rangeLabel . '.';
$summaryCards = [];
$columns = [];
$rows = [];
$emptyMessage = 'No records were found for the selected date range.';
$reportNote = '';

if ($reportKey === 'summary') {
    $salesStatement = $pdo->prepare(
        "SELECT COUNT(*) AS order_count,
                COALESCE(SUM(o.total_amount), 0) AS total_sales,
                COALESCE(SUM(CASE WHEN o.order_type = 'Walk-in' THEN o.total_amount ELSE 0 END), 0) AS walk_in_sales,
                COALESCE(SUM(CASE WHEN o.order_type = 'Delivery' THEN o.total_amount ELSE 0 END), 0) AS delivery_sales
         FROM orders o
         WHERE o.order_date >= :start_date
           AND o.order_date < :end_date
           AND ((o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
             OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed'))"
    );
    $salesStatement->execute($dateParams);
    $salesTotals = $salesStatement->fetch() ?: [];

    $paymentsStatement = $pdo->prepare(
        "SELECT COALESCE(SUM(payment_amount), 0) AS paid_total
         FROM payments
         WHERE payment_status = 'Completed'
           AND payment_date >= :start_date
           AND payment_date < :end_date"
    );
    $paymentsStatement->execute($dateParams);

    $expensesStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(amount), 0)
         FROM expenses
         WHERE expense_date >= :start_date
           AND expense_date < :end_date'
    );
    $expensesStatement->execute($dateParams);

    $summaryCards = [
        ['label' => 'Completed orders', 'value' => (int) ($salesTotals['order_count'] ?? 0), 'type' => 'integer'],
        ['label' => 'Completed sales', 'value' => (float) ($salesTotals['total_sales'] ?? 0), 'type' => 'money'],
        ['label' => 'Customer payments', 'value' => (float) $paymentsStatement->fetchColumn(), 'type' => 'money'],
        ['label' => 'Operating expenses', 'value' => (float) $expensesStatement->fetchColumn(), 'type' => 'money'],
    ];

    $bucketExpression = $period === 'annual'
        ? "DATE_FORMAT(o.order_date, '%Y-%m')"
        : 'DATE(o.order_date)';
    $bucketType = $period === 'annual' ? 'month' : 'date';
    $bucketStatement = $pdo->prepare(
        "SELECT {$bucketExpression} AS report_bucket,
                COUNT(*) AS order_count,
                COALESCE(SUM(CASE WHEN o.order_type = 'Walk-in' THEN o.total_amount ELSE 0 END), 0) AS walk_in_sales,
                COALESCE(SUM(CASE WHEN o.order_type = 'Delivery' THEN o.total_amount ELSE 0 END), 0) AS delivery_sales,
                COALESCE(SUM(o.total_amount), 0) AS total_sales
         FROM orders o
         WHERE o.order_date >= :start_date
           AND o.order_date < :end_date
           AND ((o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
             OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed'))
         GROUP BY report_bucket
         ORDER BY report_bucket"
    );
    $bucketStatement->execute($dateParams);
    $rows = $bucketStatement->fetchAll();
    $columns = [
        ['key' => 'report_bucket', 'label' => $period === 'annual' ? 'Month' : 'Date', 'type' => $bucketType],
        ['key' => 'order_count', 'label' => 'Orders', 'type' => 'integer'],
        ['key' => 'walk_in_sales', 'label' => 'Walk-in sales', 'type' => 'money'],
        ['key' => 'delivery_sales', 'label' => 'Delivery sales', 'type' => 'money'],
        ['key' => 'total_sales', 'label' => 'Total sales', 'type' => 'money'],
    ];
    $reportNote = 'Sales include completed walk-in orders and completed deliveries. The annual view groups results by month; other periods group by date. Refundable container deposits are not included.';
} elseif ($reportKey === 'water') {
    $statement = $pdo->prepare(
        "SELECT p.water_type,
                COUNT(DISTINCT o.order_id) AS order_count,
                COALESCE(SUM(oi.quantity), 0) AS gallons_sold,
                COALESCE(SUM(oi.subtotal), 0) AS sales_amount
         FROM orders o
         INNER JOIN order_items oi ON oi.order_id = o.order_id
         INNER JOIN products p ON p.product_id = oi.product_id
         WHERE o.order_date >= :start_date
           AND o.order_date < :end_date
           AND ((o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
             OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed'))
           AND p.water_type IN ('Purified', 'Mineral', 'Alkaline')
           AND p.container_type IN ('Round', 'Slim')
           AND oi.container_type IN ('Round', 'Slim')
         GROUP BY p.water_type
         ORDER BY p.water_type"
    );
    $statement->execute($dateParams);
    $rows = $statement->fetchAll();
    $columns = [
        ['key' => 'water_type', 'label' => 'Water type', 'type' => 'text'],
        ['key' => 'gallons_sold', 'label' => 'Gallons sold', 'type' => 'integer'],
        ['key' => 'order_count', 'label' => 'Orders', 'type' => 'integer'],
        ['key' => 'sales_amount', 'label' => 'Sales', 'type' => 'money'],
    ];
    $reportNote = 'Includes completed sales of purified, mineral, and alkaline water in round or slim gallon containers.';
} elseif ($reportKey === 'channels') {
    $statement = $pdo->prepare(
        "SELECT o.order_type AS channel,
                COUNT(*) AS order_count,
                COALESCE(SUM(o.subtotal), 0) AS item_subtotal,
                COALESCE(SUM(o.delivery_fee), 0) AS delivery_fees,
                COALESCE(SUM(o.discount_amount), 0) AS discounts,
                COALESCE(SUM(o.total_amount), 0) AS sales_amount
         FROM orders o
         WHERE o.order_date >= :start_date
           AND o.order_date < :end_date
           AND ((o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
             OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed'))
         GROUP BY o.order_type
         ORDER BY o.order_type"
    );
    $statement->execute($dateParams);
    $rows = $statement->fetchAll();
    $columns = [
        ['key' => 'channel', 'label' => 'Order channel', 'type' => 'text'],
        ['key' => 'order_count', 'label' => 'Orders', 'type' => 'integer'],
        ['key' => 'item_subtotal', 'label' => 'Items subtotal', 'type' => 'money'],
        ['key' => 'delivery_fees', 'label' => 'Delivery fees', 'type' => 'money'],
        ['key' => 'discounts', 'label' => 'Discounts', 'type' => 'money'],
        ['key' => 'sales_amount', 'label' => 'Net sales', 'type' => 'money'],
    ];
    $reportNote = 'Only completed walk-in orders and completed deliveries are included.';
} elseif ($reportKey === 'customers') {
    $statement = $pdo->prepare(
        "SELECT c.customer_name, c.customer_type,
                COUNT(*) AS order_count,
                COALESCE(SUM(customer_orders.gallons), 0) AS gallons_purchased,
                COALESCE(SUM(customer_orders.total_amount), 0) AS sales_amount,
                MAX(customer_orders.order_day) AS last_order
         FROM (
             SELECT o.order_id, o.customer_id, o.total_amount,
                    DATE(o.order_date) AS order_day,
                    COALESCE(SUM(CASE
                        WHEN p.water_type IN ('Purified', 'Mineral', 'Alkaline')
                         AND p.container_type IN ('Round', 'Slim')
                         AND oi.container_type IN ('Round', 'Slim')
                        THEN oi.quantity ELSE 0 END), 0) AS gallons
             FROM orders o
             LEFT JOIN order_items oi ON oi.order_id = o.order_id
             LEFT JOIN products p ON p.product_id = oi.product_id
             WHERE o.order_date >= :start_date
               AND o.order_date < :end_date
               AND o.customer_id IS NOT NULL
               AND ((o.order_type = 'Walk-in' AND o.delivery_status = 'Not Applicable')
                 OR (o.order_type = 'Delivery' AND o.delivery_status = 'Completed'))
             GROUP BY o.order_id, o.customer_id, o.total_amount, DATE(o.order_date)
         ) customer_orders
         INNER JOIN customers c ON c.customer_id = customer_orders.customer_id
         GROUP BY c.customer_id, c.customer_name, c.customer_type
         ORDER BY sales_amount DESC, c.customer_name"
    );
    $statement->execute($dateParams);
    $rows = $statement->fetchAll();
    $columns = [
        ['key' => 'customer_name', 'label' => 'Customer', 'type' => 'text'],
        ['key' => 'customer_type', 'label' => 'Type', 'type' => 'text'],
        ['key' => 'order_count', 'label' => 'Orders', 'type' => 'integer'],
        ['key' => 'gallons_purchased', 'label' => 'Gallons', 'type' => 'integer'],
        ['key' => 'sales_amount', 'label' => 'Completed sales', 'type' => 'money'],
        ['key' => 'last_order', 'label' => 'Last order', 'type' => 'date'],
    ];
    $reportNote = 'Ranks customers by completed order sales during the selected range. Gallons count qualifying round and slim water refills.';
} elseif ($reportKey === 'riders') {
    $statement = $pdo->prepare(
        "SELECT rider.user_id,
                COALESCE(NULLIF(TRIM(CONCAT_WS(' ', employee.first_name, employee.last_name)), ''),
                         rider.username) AS rider_name,
                COUNT(*) AS trip_count,
                COUNT(CASE WHEN t.trip_status = 'Completed' THEN t.trip_id END) AS completed_trips,
                COALESCE(SUM(COALESCE(trip_orders.delivery_orders, 0)), 0) AS delivery_orders,
                COALESCE(SUM(COALESCE(trip_orders.completed_orders, 0)), 0) AS completed_orders,
                COALESCE(SUM(COALESCE(trip_orders.failed_orders, 0)), 0) AS failed_orders,
                COALESCE(SUM(t.full_gallons_loaded), 0) AS gallons_loaded,
                COALESCE(SUM(t.empty_gallons_returned), 0) AS empty_gallons_returned,
                COALESCE(SUM(t.cash_collected), 0) AS cash_collected,
                COALESCE(SUM(t.cash_remitted), 0) AS cash_remitted
         FROM delivery_trips t
         INNER JOIN users rider ON rider.user_id = t.rider_id
         LEFT JOIN employees employee ON employee.employee_id = rider.employee_id
         LEFT JOIN (
             SELECT trip_id,
                    COUNT(*) AS delivery_orders,
                    COUNT(CASE WHEN delivery_status = 'Completed' THEN order_id END) AS completed_orders,
                    COUNT(CASE WHEN delivery_status = 'Failed' THEN order_id END) AS failed_orders
             FROM orders
             WHERE order_type = 'Delivery'
               AND trip_id IS NOT NULL
             GROUP BY trip_id
         ) trip_orders ON trip_orders.trip_id = t.trip_id
         WHERE t.trip_date >= :start_date
           AND t.trip_date < :end_date
         GROUP BY rider.user_id, rider_name
         ORDER BY completed_orders DESC, trip_count DESC, rider_name"
    );
    $statement->execute($dateParams);
    $rows = $statement->fetchAll();
    $columns = [
        ['key' => 'rider_name', 'label' => 'Rider', 'type' => 'text'],
        ['key' => 'trip_count', 'label' => 'Trips', 'type' => 'integer'],
        ['key' => 'completed_trips', 'label' => 'Completed trips', 'type' => 'integer'],
        ['key' => 'delivery_orders', 'label' => 'Orders assigned', 'type' => 'integer'],
        ['key' => 'completed_orders', 'label' => 'Orders completed', 'type' => 'integer'],
        ['key' => 'failed_orders', 'label' => 'Orders failed', 'type' => 'integer'],
        ['key' => 'gallons_loaded', 'label' => 'Full gallons loaded', 'type' => 'integer'],
        ['key' => 'empty_gallons_returned', 'label' => 'Empty gallons returned', 'type' => 'integer'],
        ['key' => 'cash_collected', 'label' => 'Cash collected', 'type' => 'money'],
        ['key' => 'cash_remitted', 'label' => 'Cash remitted', 'type' => 'money'],
    ];
    $reportNote = 'Trip totals use trip date. Order completion dates are not stored separately in this schema, so delivery order status is reported for trips in the selected range.';
} elseif ($reportKey === 'containers') {
    $assetsStatement = $pdo->query(
        'SELECT container_type,
                COALESCE(SUM(total_quantity), 0) AS total_quantity,
                COALESCE(SUM(in_station_quantity), 0) AS in_station_quantity,
                COALESCE(SUM(with_customers_quantity), 0) AS with_customers_quantity,
                COALESCE(SUM(damaged_quantity), 0) AS damaged_quantity
         FROM container_assets
         GROUP BY container_type
         ORDER BY container_type'
    );
    $containerRows = [];
    foreach ($assetsStatement->fetchAll() as $asset) {
        $containerRows[(string) $asset['container_type']] = [
            'container_type' => (string) $asset['container_type'],
            'total_quantity' => (int) $asset['total_quantity'],
            'in_station_quantity' => (int) $asset['in_station_quantity'],
            'with_customers_quantity' => (int) $asset['with_customers_quantity'],
            'damaged_quantity' => (int) $asset['damaged_quantity'],
            'swapped' => 0,
            'borrowed' => 0,
            'returned' => 0,
            'lost' => 0,
            'ledger_damaged' => 0,
        ];
    }
    $ledgerStatement = $pdo->prepare(
        "SELECT ca.container_type, gl.transaction_type,
                COALESCE(SUM(gl.quantity), 0) AS movement_quantity
         FROM gallon_ledgers gl
         INNER JOIN container_assets ca ON ca.container_id = gl.container_id
         WHERE gl.transaction_date >= :start_date
           AND gl.transaction_date < :end_date
         GROUP BY ca.container_type, gl.transaction_type"
    );
    $ledgerStatement->execute($dateParams);
    foreach ($ledgerStatement->fetchAll() as $movement) {
        $type = (string) $movement['container_type'];
        if (!isset($containerRows[$type])) {
            $containerRows[$type] = [
                'container_type' => $type,
                'total_quantity' => 0,
                'in_station_quantity' => 0,
                'with_customers_quantity' => 0,
                'damaged_quantity' => 0,
                'swapped' => 0,
                'borrowed' => 0,
                'returned' => 0,
                'lost' => 0,
                'ledger_damaged' => 0,
            ];
        }
        $movementKey = [
            'Swapped' => 'swapped',
            'Borrowed' => 'borrowed',
            'Returned' => 'returned',
            'Lost' => 'lost',
            'Damaged' => 'ledger_damaged',
        ][$movement['transaction_type']] ?? null;
        if ($movementKey !== null) {
            $containerRows[$type][$movementKey] = (int) $movement['movement_quantity'];
        }
    }
    $rows = array_values($containerRows);
    $columns = [
        ['key' => 'container_type', 'label' => 'Container type', 'type' => 'text'],
        ['key' => 'total_quantity', 'label' => 'Total assets', 'type' => 'integer'],
        ['key' => 'in_station_quantity', 'label' => 'In station', 'type' => 'integer'],
        ['key' => 'with_customers_quantity', 'label' => 'With customers', 'type' => 'integer'],
        ['key' => 'damaged_quantity', 'label' => 'Current damaged', 'type' => 'integer'],
        ['key' => 'swapped', 'label' => 'Swapped in range', 'type' => 'integer'],
        ['key' => 'borrowed', 'label' => 'Borrowed in range', 'type' => 'integer'],
        ['key' => 'returned', 'label' => 'Returned in range', 'type' => 'integer'],
        ['key' => 'lost', 'label' => 'Lost in range', 'type' => 'integer'],
        ['key' => 'ledger_damaged', 'label' => 'Damaged in range', 'type' => 'integer'],
    ];
    $reportNote = 'Asset quantities are the current inventory snapshot. Borrowed, returned, lost, and damaged columns show ledger activity during the selected dates.';
} elseif ($reportKey === 'consumables') {
    $statement = $pdo->prepare(
        'SELECT inventory.consumable_name, inventory.unit,
                inventory.current_stock,
               COALESCE(SUM(usage_log.expected_usage), 0) AS expected_usage,
               COALESCE(SUM(usage_log.actual_usage), 0) AS actual_usage,
               COALESCE(SUM(usage_log.actual_usage - usage_log.expected_usage), 0) AS usage_variance
         FROM consumables_inventory inventory
        LEFT JOIN consumables_usage_logs usage_log
          ON usage_log.consumable_id = inventory.consumable_id
         AND usage_log.usage_date >= :start_date
         AND usage_log.usage_date < :end_date
         GROUP BY inventory.consumable_id, inventory.consumable_name,
                  inventory.unit, inventory.current_stock
         ORDER BY inventory.consumable_name'
    );
    $statement->execute($dateOnlyParams);
    $rows = $statement->fetchAll();
    $columns = [
        ['key' => 'consumable_name', 'label' => 'Consumable', 'type' => 'text'],
        ['key' => 'unit', 'label' => 'Unit', 'type' => 'text'],
        ['key' => 'expected_usage', 'label' => 'Expected usage', 'type' => 'number'],
        ['key' => 'actual_usage', 'label' => 'Actual usage', 'type' => 'number'],
        ['key' => 'usage_variance', 'label' => 'Variance (actual − expected)', 'type' => 'number'],
        ['key' => 'current_stock', 'label' => 'Current stock', 'type' => 'number'],
    ];
    $reportNote = 'Usage and variance use recorded logs in the selected range. A positive variance means actual usage exceeded expected usage.';
} elseif ($reportKey === 'financial') {
    $salesStatement = $pdo->prepare(
        "SELECT COALESCE(SUM(total_amount), 0)
         FROM orders
         WHERE order_date >= :start_date
           AND order_date < :end_date
           AND ((order_type = 'Walk-in' AND delivery_status = 'Not Applicable')
             OR (order_type = 'Delivery' AND delivery_status = 'Completed'))"
    );
    $salesStatement->execute($dateParams);
    $completedSales = (float) $salesStatement->fetchColumn();

    $paymentStatement = $pdo->prepare(
        "SELECT
             COALESCE(SUM(payment_amount), 0) AS total_payments,
             COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN payment_amount ELSE 0 END), 0) AS cash_payments,
             COALESCE(SUM(CASE WHEN payment_method = 'GCash' THEN payment_amount ELSE 0 END), 0) AS gcash_payments,
             COALESCE(SUM(CASE WHEN payment_method NOT IN ('Cash', 'GCash') THEN payment_amount ELSE 0 END), 0) AS other_payments
         FROM payments
         WHERE payment_status = 'Completed'
           AND payment_date >= :start_date
           AND payment_date < :end_date"
    );
    $paymentStatement->execute($dateParams);
    $paymentTotals = $paymentStatement->fetch() ?: [];

    $directCashStatement = $pdo->prepare(
        "SELECT COALESCE(SUM(p.payment_amount), 0)
         FROM payments p
         LEFT JOIN users u ON u.user_id = p.received_by
         LEFT JOIN roles r ON r.role_id = u.role_id
         WHERE p.payment_status = 'Completed'
           AND p.payment_method = 'Cash'
           AND p.payment_date >= :start_date
           AND p.payment_date < :end_date
           AND COALESCE(r.role_name, '') <> 'Delivery Rider'"
    );
    $directCashStatement->execute($dateParams);
    $directCash = (float) $directCashStatement->fetchColumn();

    $expensesStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(amount), 0)
         FROM expenses
         WHERE expense_date >= :start_date
           AND expense_date < :end_date'
    );
    $expensesStatement->execute($dateParams);
    $expenses = (float) $expensesStatement->fetchColumn();

    $depositsStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(deposit_amount), 0)
         FROM container_deposits
         WHERE deposit_date >= :start_date
           AND deposit_date < :end_date'
    );
    $depositsStatement->execute($dateParams);
    $deposits = (float) $depositsStatement->fetchColumn();

    $refundsStatement = $pdo->prepare(
        "SELECT COALESCE(SUM(refund_amount), 0)
         FROM (
             SELECT ft.amount AS refund_amount
             FROM financial_transactions ft
             WHERE ft.transaction_type = 'Deposit Refund'
               AND ft.transaction_date >= :start_date
               AND ft.transaction_date < :end_date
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
    $refundsStatement->execute([
        'start_date' => $dateParams['start_date'],
        'end_date' => $dateParams['end_date'],
        'fallback_start' => $dateParams['start_date'],
        'fallback_end' => $dateParams['end_date'],
    ]);
    $depositRefunds = (float) $refundsStatement->fetchColumn();

    $remittanceStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(rider_remittance), 0)
         FROM shift_remittances
         WHERE trip_id IS NOT NULL
           AND shift_date >= :start_date
           AND shift_date < :end_date'
    );
    $remittanceStatement->execute($dateOnlyParams);
    $riderRemittances = (float) $remittanceStatement->fetchColumn();
    $netCashMovement = $directCash + $riderRemittances + $deposits - $depositRefunds - $expenses;

    $rows = [
        ['line_item' => 'Completed order sales', 'amount' => $completedSales, 'classification' => 'Revenue; deposits excluded'],
        ['line_item' => 'Completed customer payments', 'amount' => (float) ($paymentTotals['total_payments'] ?? 0), 'classification' => 'Cash and non-cash collections'],
        ['line_item' => 'Cash payments received outside rider accounts', 'amount' => $directCash, 'classification' => 'Included in net cash movement'],
        ['line_item' => 'GCash payments', 'amount' => (float) ($paymentTotals['gcash_payments'] ?? 0), 'classification' => 'Non-cash collection'],
        ['line_item' => 'Other payment methods', 'amount' => (float) ($paymentTotals['other_payments'] ?? 0), 'classification' => 'Non-cash / credit collection'],
        ['line_item' => 'Rider cash remittances', 'amount' => $riderRemittances, 'classification' => 'Included when received at station'],
        ['line_item' => 'Container deposits collected', 'amount' => $deposits, 'classification' => 'Refundable; not sales revenue'],
        ['line_item' => 'Container deposit refunds', 'amount' => $depositRefunds, 'classification' => 'Cash outflow; not sales expense'],
        ['line_item' => 'Operating expenses', 'amount' => $expenses, 'classification' => 'Cash outflow'],
        ['line_item' => 'Net cash movement', 'amount' => $netCashMovement, 'classification' => 'Cash + remittances + deposits − refunds − expenses'],
    ];
    $columns = [
        ['key' => 'line_item', 'label' => 'Financial item', 'type' => 'text'],
        ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
        ['key' => 'classification', 'label' => 'Treatment', 'type' => 'text'],
    ];
    $reportNote = 'Sales are completed order totals. Deposits are reported separately and excluded from sales revenue. GCash and other non-cash collections are excluded from net cash movement; rider payments are counted as cash when remitted.';
} elseif ($reportKey === 'maintenance') {
    $statement = $pdo->prepare(
        'SELECT m.maintenance_date, m.maintenance_type, m.maintenance_status,
                m.tds_reading, m.uv_lamp_hours, m.next_maintenance_date,
                m.filter_details, m.remarks,
                COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', e.first_name, e.last_name)), \'\'),
                         u.username, \'—\') AS performed_by
         FROM maintenance_logs m
         LEFT JOIN users u ON u.user_id = m.performed_by
         LEFT JOIN employees e ON e.employee_id = u.employee_id
         WHERE m.maintenance_date >= :start_date
           AND m.maintenance_date < :end_date
         ORDER BY m.maintenance_date DESC, m.maintenance_id DESC'
    );
    $statement->execute($dateParams);
    $rows = $statement->fetchAll();
    $columns = [
        ['key' => 'maintenance_date', 'label' => 'Recorded date', 'type' => 'date'],
        ['key' => 'maintenance_type', 'label' => 'Maintenance', 'type' => 'text'],
        ['key' => 'maintenance_status', 'label' => 'Status', 'type' => 'text'],
        ['key' => 'tds_reading', 'label' => 'TDS', 'type' => 'number'],
        ['key' => 'uv_lamp_hours', 'label' => 'UV lamp hours', 'type' => 'integer'],
        ['key' => 'next_maintenance_date', 'label' => 'Next due', 'type' => 'date'],
        ['key' => 'filter_details', 'label' => 'Details', 'type' => 'text'],
        ['key' => 'performed_by', 'label' => 'Recorded by', 'type' => 'text'],
    ];
    $reportNote = 'Shows maintenance records by recorded date, including status, water-quality readings, and planned next-maintenance dates.';
}

$pageTitle = 'Reports & Analytics';
$activeMenu = 'reports';
require __DIR__ . '/../../includes/header.php';
?>
<section class="reports-page" aria-labelledby="reports-title">
    <div class="page-heading-row reports-heading">
        <div>
            <h1 class="page-heading" id="reports-title">Reports &amp; Analytics</h1>
            <p class="page-description">Review station sales, customer, delivery, inventory, financial, and maintenance activity.</p>
        </div>
        <div class="reports-actions">
            <button type="button" class="reports-button reports-print-button" data-report-print>Print report</button>
        </div>
    </div>

    <?php if ($errors !== []): ?>
        <div class="reports-notice" role="alert">
            <?php foreach ($errors as $error): ?><p><?= escape_html($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form class="reports-filter" method="get" action="<?= escape_html(app_base_url('modules/reports/index.php')) ?>">
        <label>
            <span>Report</span>
            <select name="report">
                <?php foreach ($reportTypes as $key => $label): ?>
                    <option value="<?= escape_html($key) ?>"<?= $reportKey === $key ? ' selected' : '' ?>><?= escape_html($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span>Period</span>
            <select name="period" data-report-period>
                <?php foreach ($periodLabels as $key => $label): ?>
                    <option value="<?= escape_html($key) ?>"<?= $period === $key ? ' selected' : '' ?>><?= escape_html($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span>From</span>
            <input type="date" name="from" value="<?= escape_html($startDate) ?>"<?= $period !== 'custom' ? ' readonly' : '' ?>>
        </label>
        <label>
            <span>To</span>
            <input type="date" name="to" value="<?= escape_html($endDate) ?>"<?= $period !== 'custom' ? ' readonly' : '' ?>>
        </label>
        <button type="submit" class="reports-button reports-apply-button">Apply filters</button>
    </form>

    <nav class="reports-tabs" aria-label="Report categories">
        <?php foreach ($reportTypes as $key => $label):
            $tabQuery = http_build_query([
                'report' => $key,
                'period' => $period,
                'from' => $startDate,
                'to' => $endDate,
            ]);
        ?>
            <a class="reports-tab<?= $reportKey === $key ? ' is-active' : '' ?>"
               href="<?= escape_html(app_base_url('modules/reports/index.php?' . $tabQuery)) ?>"
               <?= $reportKey === $key ? 'aria-current="page"' : '' ?>>
                <?= escape_html($label) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <section class="reports-panel" aria-labelledby="selected-report-title">
        <div class="reports-panel-heading">
            <div>
                <h2 id="selected-report-title"><?= escape_html($reportTitle) ?></h2>
                <p><?= escape_html($reportDescription) ?></p>
            </div>
            <span class="reports-period-badge"><?= escape_html($periodLabels[$period]) ?></span>
        </div>

        <?php if ($summaryCards !== []): ?>
            <div class="reports-summary-grid">
                <?php foreach ($summaryCards as $card): ?>
                    <article class="reports-summary-card">
                        <span><?= escape_html($card['label']) ?></span>
                        <strong><?= escape_html(reports_format_value($card['value'], $card['type'])) ?></strong>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($reportNote !== ''): ?>
            <p class="reports-note"><?= escape_html($reportNote) ?></p>
        <?php endif; ?>

        <?php if ($rows === []): ?>
            <p class="reports-empty"><?= escape_html($emptyMessage) ?></p>
        <?php else: ?>
            <div class="reports-table-wrap">
                <table class="reports-table">
                    <thead>
                        <tr><?php foreach ($columns as $column): ?><th scope="col"><?= escape_html($column['label']) ?></th><?php endforeach; ?></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <?php foreach ($columns as $column): ?>
                                    <td><?= escape_html(reports_format_value($row[$column['key']] ?? null, $column['type'])) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="reports-row-count"><?= number_format(count($rows)) ?> <?= count($rows) === 1 ? 'row' : 'rows' ?></p>
        <?php endif; ?>
    </section>
</section>
<script src="<?= escape_html(app_base_url('assets/js/reports.js')) ?>" defer></script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
