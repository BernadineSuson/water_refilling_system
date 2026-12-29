<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';

$customerTypes = ['Household', 'Sari-Sari Store', 'Corporate/Office', 'Other'];
$customerStatuses = ['Active', 'Inactive'];
$errors = [];
$flashMessage = $_SESSION['customer_management_flash'] ?? '';
unset($_SESSION['customer_management_flash']);

$customerForm = [
    'customer_id' => '',
    'customer_code' => '',
    'customer_name' => '',
    'customer_type' => 'Household',
    'contact_number' => '',
    'email' => '',
    'address' => '',
    'barangay' => '',
    'purok_street' => '',
    'landmark' => '',
    'zone_id' => '',
    'credit_limit' => '0.00',
    'average_refill_days' => '',
    'recurring_schedule' => '',
    'customer_status' => 'Active',
];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function customer_management_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function customer_refill_dates(PDO $pdo, int $customerId): array
{
    $statement = $pdo->prepare(
        "SELECT DATE(order_date) AS order_day
         FROM orders
         WHERE customer_id = :customer_id
           AND (
               delivery_status = 'Completed'
               OR (order_type = 'Walk-in' AND delivery_status = 'Not Applicable')
           )
         GROUP BY DATE(order_date)
         ORDER BY order_day"
    );
    $statement->execute(['customer_id' => $customerId]);

    return array_column($statement->fetchAll(), 'order_day');
}

function customer_refill_summary(
    array $completedOrderDates,
    ?string $fallbackLastDate = null,
    ?float $fallbackAverageDays = null,
    ?string $fallbackPredictedDate = null,
    ?float $manualAverageDays = null,
    bool $useManualAverage = false
): array {
    $lastDate = $completedOrderDates !== []
        ? (string) end($completedOrderDates)
        : $fallbackLastDate;

    $averageDays = null;
    if (count($completedOrderDates) >= 2) {
        $intervalTotal = 0;
        for ($index = 1; $index < count($completedOrderDates); $index++) {
            $previous = new DateTimeImmutable((string) $completedOrderDates[$index - 1]);
            $current = new DateTimeImmutable((string) $completedOrderDates[$index]);
            $intervalTotal += (int) $previous->diff($current)->days;
        }
        $averageDays = round($intervalTotal / (count($completedOrderDates) - 1), 2);
    } elseif ($useManualAverage) {
        $averageDays = $manualAverageDays;
    } else {
        $averageDays = $fallbackAverageDays;
    }

    $predictedDate = $fallbackPredictedDate;
    if ($lastDate !== null && $averageDays !== null && $averageDays > 0) {
        $daysUntilRefill = max(1, (int) ceil($averageDays));
        $predictedDate = (new DateTimeImmutable($lastDate))
            ->modify('+' . $daysUntilRefill . ' days')
            ->format('Y-m-d');
    }

    return [
        'last_refill_date' => $lastDate,
        'average_refill_days' => $averageDays,
        'next_predicted_refill_date' => $predictedDate,
    ];
}

function customer_management_set_flash(string $message): void
{
    $_SESSION['customer_management_flash'] = $message;
}

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = customer_management_input($_POST, 'action');

        if ($action === 'save_customer') {
            foreach (array_keys($customerForm) as $field) {
                $customerForm[$field] = customer_management_input($_POST, $field);
            }

            $customerId = null;
            if ($customerForm['customer_id'] !== '') {
                $validId = filter_var(
                    $customerForm['customer_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validId === false) {
                    $errors[] = 'The selected customer is invalid.';
                } else {
                    $customerId = (int) $validId;
                }
            }

            if ($customerForm['customer_name'] === '' || strlen($customerForm['customer_name']) > 150) {
                $errors[] = 'Customer name is required and must be 150 characters or fewer.';
            }
            if (!in_array($customerForm['customer_type'], $customerTypes, true)) {
                $errors[] = 'Select a valid customer type.';
            }
            if (!in_array($customerForm['customer_status'], $customerStatuses, true)) {
                $errors[] = 'Select a valid customer status.';
            }
            if ($customerForm['contact_number'] !== '' && strlen($customerForm['contact_number']) > 30) {
                $errors[] = 'Contact number must be 30 characters or fewer.';
            }
            if ($customerForm['email'] !== ''
                && (strlen($customerForm['email']) > 150 || !filter_var($customerForm['email'], FILTER_VALIDATE_EMAIL))
            ) {
                $errors[] = 'Enter a valid email address of 150 characters or fewer.';
            }
            if ($customerForm['address'] === '') {
                $errors[] = 'A complete street or delivery address is required.';
            }
            if ($customerForm['barangay'] === '' || strlen($customerForm['barangay']) > 120) {
                $errors[] = 'Barangay is required and must be 120 characters or fewer.';
            }
            if (strlen($customerForm['customer_code']) > 30
                || strlen($customerForm['purok_street']) > 150
                || strlen($customerForm['landmark']) > 255
                || strlen($customerForm['recurring_schedule']) > 150
            ) {
                $errors[] = 'One or more customer fields exceed the maximum allowed length.';
            }

            $creditLimit = $customerForm['credit_limit'];
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $creditLimit)
                || (float) $creditLimit > 99999999.99
            ) {
                $errors[] = 'Credit limit must be a non-negative amount with up to 8 whole digits and 2 decimals.';
            }

            $manualAverageDays = null;
            if ($customerForm['average_refill_days'] !== '') {
                if (!preg_match('/^\d{1,4}(?:\.\d{1,2})?$/', $customerForm['average_refill_days'])
                    || (float) $customerForm['average_refill_days'] <= 0
                    || (float) $customerForm['average_refill_days'] > 9999.99
                ) {
                    $errors[] = 'Average refill interval must be greater than 0 and no more than 9999.99 days.';
                } else {
                    $manualAverageDays = (float) $customerForm['average_refill_days'];
                }
            }

            $zoneId = null;
            if ($customerForm['zone_id'] !== '') {
                $validZoneId = filter_var(
                    $customerForm['zone_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validZoneId === false) {
                    $errors[] = 'Select a valid delivery zone.';
                } else {
                    $zoneId = (int) $validZoneId;
                }
            }

            $existingCustomer = null;
            if ($customerId !== null) {
                $existingStatement = $pdo->prepare(
                    'SELECT customer_id, customer_code, zone_id, last_refill_date,
                            average_refill_days, next_predicted_refill_date
                     FROM customers
                     WHERE customer_id = :customer_id
                     LIMIT 1'
                );
                $existingStatement->execute(['customer_id' => $customerId]);
                $existingCustomer = $existingStatement->fetch();
                if ($existingCustomer === false) {
                    $errors[] = 'The selected customer no longer exists.';
                    $existingCustomer = null;
                }
            }

            if ($zoneId !== null) {
                $zoneStatement = $pdo->prepare('SELECT status FROM delivery_zones WHERE zone_id = :zone_id LIMIT 1');
                $zoneStatement->execute(['zone_id' => $zoneId]);
                $zoneStatus = $zoneStatement->fetchColumn();
                if ($zoneStatus === false) {
                    $errors[] = 'The selected delivery zone does not exist.';
                } elseif ($zoneStatus !== 'Active'
                    && ($existingCustomer === null || (int) ($existingCustomer['zone_id'] ?? 0) !== $zoneId)
                ) {
                    $errors[] = 'New assignments must use an active delivery zone.';
                }
            }

            if ($customerForm['customer_code'] !== '') {
                $codeSql = 'SELECT customer_id FROM customers WHERE customer_code = :customer_code';
                $codeParameters = ['customer_code' => $customerForm['customer_code']];
                if ($customerId !== null) {
                    $codeSql .= ' AND customer_id <> :customer_id';
                    $codeParameters['customer_id'] = $customerId;
                }
                $codeSql .= ' LIMIT 1';
                $codeStatement = $pdo->prepare($codeSql);
                $codeStatement->execute($codeParameters);
                if ($codeStatement->fetchColumn() !== false) {
                    $errors[] = 'That customer code is already in use.';
                }
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $completedDates = $customerId === null ? [] : customer_refill_dates($pdo, $customerId);
                    $refillSummary = customer_refill_summary(
                        $completedDates,
                        $existingCustomer['last_refill_date'] ?? null,
                        isset($existingCustomer['average_refill_days'])
                            ? (float) $existingCustomer['average_refill_days']
                            : null,
                        $existingCustomer['next_predicted_refill_date'] ?? null,
                        $manualAverageDays,
                        true
                    );

                    $customerValues = [
                        'customer_code' => $customerForm['customer_code'] !== '' ? $customerForm['customer_code'] : null,
                        'customer_name' => $customerForm['customer_name'],
                        'customer_type' => $customerForm['customer_type'],
                        'contact_number' => $customerForm['contact_number'] !== '' ? $customerForm['contact_number'] : null,
                        'email' => $customerForm['email'] !== '' ? $customerForm['email'] : null,
                        'address' => $customerForm['address'],
                        'barangay' => $customerForm['barangay'],
                        'purok_street' => $customerForm['purok_street'] !== '' ? $customerForm['purok_street'] : null,
                        'landmark' => $customerForm['landmark'] !== '' ? $customerForm['landmark'] : null,
                        'zone_id' => $zoneId,
                        'credit_limit' => $creditLimit,
                        'average_refill_days' => $refillSummary['average_refill_days'],
                        'last_refill_date' => $refillSummary['last_refill_date'],
                        'next_predicted_refill_date' => $refillSummary['next_predicted_refill_date'],
                        'recurring_schedule' => $customerForm['recurring_schedule'] !== '' ? $customerForm['recurring_schedule'] : null,
                        'customer_status' => $customerForm['customer_status'],
                    ];

                    if ($customerId === null) {
                        $insertStatement = $pdo->prepare(
                            'INSERT INTO customers
                                (customer_code, customer_name, customer_type, contact_number, email, address,
                                 barangay, purok_street, landmark, zone_id, credit_limit, average_refill_days,
                                 last_refill_date, next_predicted_refill_date, recurring_schedule, customer_status)
                             VALUES
                                (:customer_code, :customer_name, :customer_type, :contact_number, :email, :address,
                                 :barangay, :purok_street, :landmark, :zone_id, :credit_limit, :average_refill_days,
                                 :last_refill_date, :next_predicted_refill_date, :recurring_schedule, :customer_status)'
                        );
                        $insertStatement->execute($customerValues);
                        $savedCustomerId = (int) $pdo->lastInsertId();
                    } else {
                        $customerValues['customer_id'] = $customerId;
                        $updateStatement = $pdo->prepare(
                            'UPDATE customers
                             SET customer_code = :customer_code,
                                 customer_name = :customer_name,
                                 customer_type = :customer_type,
                                 contact_number = :contact_number,
                                 email = :email,
                                 address = :address,
                                 barangay = :barangay,
                                 purok_street = :purok_street,
                                 landmark = :landmark,
                                 zone_id = :zone_id,
                                 credit_limit = :credit_limit,
                                 average_refill_days = :average_refill_days,
                                 last_refill_date = :last_refill_date,
                                 next_predicted_refill_date = :next_predicted_refill_date,
                                 recurring_schedule = :recurring_schedule,
                                 customer_status = :customer_status
                             WHERE customer_id = :customer_id'
                        );
                        $updateStatement->execute($customerValues);
                        $savedCustomerId = $customerId;
                    }

                    $pdo->commit();
                    customer_management_set_flash(
                        $customerId === null ? 'Customer added successfully.' : 'Customer information updated.'
                    );
                    header('Location: ' . app_base_url('modules/customers/index.php?view=' . $savedCustomerId));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Customer record save failed: ' . $exception->getMessage());
                    $errors[] = 'The customer record could not be saved because of a database constraint or storage error.';
                }
            }
        } elseif ($action === 'toggle_status') {
            $customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($customerId === false) {
                $errors[] = 'The selected customer is invalid.';
            } else {
                try {
                    $statusStatement = $pdo->prepare(
                        'SELECT customer_status FROM customers WHERE customer_id = :customer_id LIMIT 1'
                    );
                    $statusStatement->execute(['customer_id' => (int) $customerId]);
                    $currentStatus = $statusStatement->fetchColumn();
                    if ($currentStatus === false) {
                        $errors[] = 'The selected customer no longer exists.';
                    } else {
                        $newStatus = $currentStatus === 'Active' ? 'Inactive' : 'Active';
                        $pdo->beginTransaction();
                        $pdo->prepare(
                            'UPDATE customers SET customer_status = :status WHERE customer_id = :customer_id'
                        )->execute([
                            'status' => $newStatus,
                            'customer_id' => (int) $customerId,
                        ]);
                        $pdo->commit();
                        customer_management_set_flash('Customer status updated.');
                        header('Location: ' . app_base_url('modules/customers/index.php'));
                        exit;
                    }
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Customer status update failed: ' . $exception->getMessage());
                    $errors[] = 'The customer status could not be updated.';
                }
            }
        } else {
            http_response_code(400);
            $errors[] = 'The requested customer action is not valid.';
        }
    }
}

$editIdInput = customer_management_input($_GET, 'edit');
$editId = $editIdInput === ''
    ? null
    : filter_var($editIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($requestMethod === 'GET' && $editIdInput !== '' && $editId === false) {
    $errors[] = 'The requested customer ID is invalid.';
}
if ($requestMethod === 'GET' && $editId !== false && $editId !== null) {
    $editStatement = $pdo->prepare('SELECT * FROM customers WHERE customer_id = :customer_id LIMIT 1');
    $editStatement->execute(['customer_id' => (int) $editId]);
    $record = $editStatement->fetch();
    if ($record === false) {
        $errors[] = 'The requested customer was not found.';
    } else {
        $customerForm = array_merge($customerForm, $record);
        if ($customerForm['average_refill_days'] !== null && (float) $customerForm['average_refill_days'] <= 0) {
            $customerForm['average_refill_days'] = '';
        }
    }
}

$viewIdInput = customer_management_input($_GET, 'view');
$viewId = $viewIdInput === ''
    ? null
    : filter_var($viewIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$viewCustomer = null;
$purchaseHistory = [];
$viewRefillSummary = null;
if ($viewIdInput !== '' && $viewId === false) {
    $errors[] = 'The requested customer ID is invalid.';
}
if ($viewId !== false && $viewId !== null) {
    $viewStatement = $pdo->prepare(
        'SELECT c.*, z.zone_name, z.barangay AS zone_barangay
         FROM customers c
         LEFT JOIN delivery_zones z ON z.zone_id = c.zone_id
         WHERE c.customer_id = :customer_id
         LIMIT 1'
    );
    $viewStatement->execute(['customer_id' => (int) $viewId]);
    $viewCustomer = $viewStatement->fetch();
    if ($viewCustomer === false) {
        $viewCustomer = null;
        $errors[] = 'The requested customer was not found.';
    } else {
        $viewRefillSummary = customer_refill_summary(
            customer_refill_dates($pdo, (int) $viewCustomer['customer_id']),
            $viewCustomer['last_refill_date'],
            $viewCustomer['average_refill_days'] === null ? null : (float) $viewCustomer['average_refill_days'],
            $viewCustomer['next_predicted_refill_date']
        );

        $historyStatement = $pdo->prepare(
            'SELECT o.order_id, o.order_number, o.order_date, o.order_type,
                    o.payment_status, o.delivery_status, o.total_amount,
                    oi.order_item_id, oi.quantity, oi.unit_price, oi.subtotal,
                    oi.container_type, p.product_name
             FROM orders o
             LEFT JOIN order_items oi ON oi.order_id = o.order_id
             LEFT JOIN products p ON p.product_id = oi.product_id
             WHERE o.customer_id = :customer_id
             ORDER BY o.order_date DESC, o.order_id DESC, oi.order_item_id'
        );
        $historyStatement->execute(['customer_id' => (int) $viewCustomer['customer_id']]);
        foreach ($historyStatement->fetchAll() as $historyRow) {
            $orderId = (int) $historyRow['order_id'];
            if (!isset($purchaseHistory[$orderId])) {
                $purchaseHistory[$orderId] = [
                    'order_number' => $historyRow['order_number'],
                    'order_date' => $historyRow['order_date'],
                    'order_type' => $historyRow['order_type'],
                    'payment_status' => $historyRow['payment_status'],
                    'delivery_status' => $historyRow['delivery_status'],
                    'total_amount' => $historyRow['total_amount'],
                    'items' => [],
                ];
            }
            if ($historyRow['order_item_id'] !== null) {
                $purchaseHistory[$orderId]['items'][] = [
                    'product_name' => $historyRow['product_name'],
                    'quantity' => $historyRow['quantity'],
                    'unit_price' => $historyRow['unit_price'],
                    'subtotal' => $historyRow['subtotal'],
                    'container_type' => $historyRow['container_type'],
                ];
            }
        }
    }
}

$searchName = customer_management_input($_GET, 'name');
$searchBarangay = customer_management_input($_GET, 'barangay');
$filterType = customer_management_input($_GET, 'type');
$filterStatus = customer_management_input($_GET, 'status');
$where = [];
$parameters = [];
if ($searchName !== '') {
    $where[] = 'c.customer_name LIKE :customer_name';
    $parameters['customer_name'] = '%' . $searchName . '%';
}
if ($searchBarangay !== '') {
    $where[] = 'c.barangay LIKE :barangay';
    $parameters['barangay'] = '%' . $searchBarangay . '%';
}
if (in_array($filterType, $customerTypes, true)) {
    $where[] = 'c.customer_type = :customer_type';
    $parameters['customer_type'] = $filterType;
}
if (in_array($filterStatus, $customerStatuses, true)) {
    $where[] = 'c.customer_status = :customer_status';
    $parameters['customer_status'] = $filterStatus;
}

$customerSql = 'SELECT c.customer_id, c.customer_code, c.customer_name, c.customer_type,
                       c.contact_number, c.email, c.address, c.barangay, c.purok_street,
                       c.landmark, c.zone_id, c.credit_limit, c.average_refill_days,
                       c.last_refill_date, c.next_predicted_refill_date, c.customer_status,
                       z.zone_name, z.status AS zone_status
                FROM customers c
                LEFT JOIN delivery_zones z ON z.zone_id = c.zone_id';
if ($where !== []) {
    $customerSql .= ' WHERE ' . implode(' AND ', $where);
}
$customerSql .= ' ORDER BY c.customer_name, c.customer_id';
$customerStatement = $pdo->prepare($customerSql);
$customerStatement->execute($parameters);
$customers = $customerStatement->fetchAll();

$zoneStatement = $pdo->query(
    'SELECT zone_id, zone_name, barangay, status
     FROM delivery_zones
     ORDER BY status = \'Active\' DESC, zone_name, barangay'
);
$zones = $zoneStatement->fetchAll();

$refillDatesByCustomer = [];
$completedOrderStatement = $pdo->query(
    "SELECT customer_id, DATE(order_date) AS order_day
     FROM orders
     WHERE customer_id IS NOT NULL
       AND (
           delivery_status = 'Completed'
           OR (order_type = 'Walk-in' AND delivery_status = 'Not Applicable')
       )
     GROUP BY customer_id, DATE(order_date)
     ORDER BY customer_id, order_day"
);
foreach ($completedOrderStatement->fetchAll() as $completedOrder) {
    $refillDatesByCustomer[(int) $completedOrder['customer_id']][] = $completedOrder['order_day'];
}

$activeCustomers = 0;
foreach ($customers as &$customerRow) {
    if ($customerRow['customer_status'] === 'Active') {
        $activeCustomers++;
    }
    $customerMetrics = customer_refill_summary(
        $refillDatesByCustomer[(int) $customerRow['customer_id']] ?? [],
        $customerRow['last_refill_date'],
        $customerRow['average_refill_days'] === null ? null : (float) $customerRow['average_refill_days'],
        $customerRow['next_predicted_refill_date']
    );
    $customerRow['calculated_last_refill_date'] = $customerMetrics['last_refill_date'];
    $customerRow['calculated_average_refill_days'] = $customerMetrics['average_refill_days'];
    $customerRow['calculated_predicted_refill_date'] = $customerMetrics['next_predicted_refill_date'];
}
unset($customerRow);

$pageTitle = 'Customer Management';
$activeMenu = 'customers';
require __DIR__ . '/../../includes/header.php';
?>
<section class="customers-page" aria-labelledby="customers-title">
    <div class="customers-page-heading">
        <div>
            <h1 class="page-heading" id="customers-title">Customer Management</h1>
            <p class="page-description">Maintain customer contacts, delivery addresses, credit limits, and refill history.</p>
        </div>
        <a class="customers-primary-button" href="<?= escape_html(app_base_url('modules/customers/index.php#customer-form')) ?>">Add customer</a>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="customers-alert customers-alert-success" role="status"><?= escape_html((string) $flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="customers-alert customers-alert-error" role="alert">
            <strong>Please review the following:</strong>
            <ul>
                <?php foreach (array_unique($errors) as $error): ?>
                    <li><?= escape_html($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="customers-stat-grid">
        <article class="customers-stat-card"><span>Customers in results</span><strong><?= count($customers) ?></strong></article>
        <article class="customers-stat-card"><span>Active in results</span><strong><?= $activeCustomers ?></strong></article>
        <article class="customers-stat-card"><span>Delivery zones</span><strong><?= count($zones) ?></strong></article>
    </div>

    <?php if ($viewCustomer !== null): ?>
        <section class="customers-panel" aria-labelledby="customer-detail-title">
            <div class="customers-panel-heading">
                <div>
                    <p class="customers-eyebrow">Customer profile<?= $viewCustomer['customer_code'] ? ' · ' . escape_html($viewCustomer['customer_code']) : '' ?></p>
                    <h2 id="customer-detail-title"><?= escape_html($viewCustomer['customer_name']) ?></h2>
                </div>
                <div class="customers-detail-actions">
                    <a class="customers-secondary-button" href="<?= escape_html(app_base_url('modules/customers/index.php?edit=' . (int) $viewCustomer['customer_id'] . '#customer-form')) ?>">Edit customer</a>
                    <a class="customers-clear-link" href="<?= escape_html(app_base_url('modules/customers/index.php')) ?>">Close details</a>
                </div>
            </div>
            <div class="customers-detail-grid">
                <div><span>Type</span><strong><?= escape_html($viewCustomer['customer_type']) ?></strong></div>
                <div><span>Contact</span><strong><?= escape_html((string) ($viewCustomer['contact_number'] ?: 'Not provided')) ?></strong></div>
                <div><span>Email</span><strong><?= escape_html((string) ($viewCustomer['email'] ?: 'Not provided')) ?></strong></div>
                <div><span>Zone</span><strong><?= escape_html((string) ($viewCustomer['zone_name'] ?: 'Unassigned')) ?></strong></div>
                <div><span>Credit limit</span><strong>₱<?= number_format((float) $viewCustomer['credit_limit'], 2) ?></strong></div>
                <div><span>Status</span><strong><?= escape_html($viewCustomer['customer_status']) ?></strong></div>
                <div class="customers-detail-address">
                    <span>Delivery address</span>
                    <strong>
                        <?= escape_html($viewCustomer['address']) ?>
                        <?php if ($viewCustomer['purok_street']): ?>, <?= escape_html($viewCustomer['purok_street']) ?><?php endif; ?>
                        , <?= escape_html((string) ($viewCustomer['barangay'] ?? '')) ?>
                        <?php if ($viewCustomer['landmark']): ?> · Near <?= escape_html($viewCustomer['landmark']) ?><?php endif; ?>
                    </strong>
                </div>
            </div>
            <div class="customers-refill-summary">
                <div><span>Last refill</span><strong><?= escape_html((string) ($viewRefillSummary['last_refill_date'] ?? 'No completed purchase')) ?></strong></div>
                <div><span>Average interval</span><strong><?= $viewRefillSummary['average_refill_days'] === null ? 'Not available' : number_format((float) $viewRefillSummary['average_refill_days'], 2) . ' days' ?></strong></div>
                <div><span>Predicted next refill</span><strong><?= escape_html((string) ($viewRefillSummary['next_predicted_refill_date'] ?? 'Not available')) ?></strong></div>
            </div>

            <div class="customers-history-heading">
                <div><h3>Purchase history</h3><p><?= count($purchaseHistory) ?> recorded order(s)</p></div>
            </div>
            <div class="customers-history-list">
                <?php if ($purchaseHistory === []): ?>
                    <p class="customers-empty">No orders are associated with this customer yet.</p>
                <?php else: ?>
                    <?php foreach ($purchaseHistory as $order): ?>
                        <article class="customers-order">
                            <div class="customers-order-heading">
                                <div><strong><?= escape_html($order['order_number']) ?></strong><small><?= escape_html($order['order_date']) ?> · <?= escape_html($order['order_type']) ?></small></div>
                                <strong>₱<?= number_format((float) $order['total_amount'], 2) ?></strong>
                            </div>
                            <div class="customers-order-tags">
                                <span><?= escape_html($order['payment_status']) ?></span>
                                <span><?= escape_html($order['delivery_status']) ?></span>
                            </div>
                            <?php if ($order['items'] !== []): ?>
                                <ul class="customers-order-items">
                                    <?php foreach ($order['items'] as $item): ?>
                                        <li>
                                            <?= escape_html((string) $item['product_name']) ?>
                                            <?php if ($item['container_type'] && $item['container_type'] !== 'None'): ?>
                                                (<?= escape_html($item['container_type']) ?>)
                                            <?php endif; ?>
                                            <span><?= (int) $item['quantity'] ?> × ₱<?= number_format((float) $item['unit_price'], 2) ?> — ₱<?= number_format((float) $item['subtotal'], 2) ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="customers-empty">No item details recorded.</p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="customers-panel" aria-labelledby="customer-list-title">
        <div class="customers-panel-heading">
            <div><h2 id="customer-list-title">Customers</h2><p>Search and filter the customer directory.</p></div>
        </div>
        <form class="customers-filter-form" method="get" action="<?= escape_html(app_base_url('modules/customers/index.php')) ?>">
            <label><span>Name</span><input type="search" name="name" maxlength="150" value="<?= escape_html($searchName) ?>" placeholder="Customer name"></label>
            <label><span>Barangay</span><input type="search" name="barangay" maxlength="120" value="<?= escape_html($searchBarangay) ?>" placeholder="Barangay"></label>
            <label><span>Customer type</span>
                <select name="type">
                    <option value="">All types</option>
                    <?php foreach ($customerTypes as $type): ?>
                        <option value="<?= escape_html($type) ?>" <?= $filterType === $type ? 'selected' : '' ?>><?= escape_html($type) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><span>Status</span>
                <select name="status"><option value="">All statuses</option>
                    <?php foreach ($customerStatuses as $status): ?>
                        <option value="<?= escape_html($status) ?>" <?= $filterStatus === $status ? 'selected' : '' ?>><?= escape_html($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="customers-secondary-button" type="submit">Apply filters</button>
            <a class="customers-clear-link" href="<?= escape_html(app_base_url('modules/customers/index.php')) ?>">Clear</a>
        </form>

        <div class="customers-table-wrap">
            <table class="customers-table">
                <thead><tr><th>Customer</th><th>Type</th><th>Contact & address</th><th>Zone</th><th>Credit limit</th><th>Refill</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if ($customers === []): ?>
                        <tr><td class="customers-empty-cell" colspan="8">No customers match your filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($customers as $customer): ?>
                            <tr>
                                <td><strong><?= escape_html($customer['customer_name']) ?></strong><small><?= escape_html((string) ($customer['customer_code'] ?: 'No customer code')) ?></small></td>
                                <td><?= escape_html($customer['customer_type']) ?></td>
                                <td><strong><?= escape_html((string) ($customer['contact_number'] ?: 'No contact')) ?></strong><small><?= escape_html($customer['barangay']) ?><?= $customer['purok_street'] ? ' · ' . escape_html($customer['purok_street']) : '' ?></small></td>
                                <td><?= escape_html((string) ($customer['zone_name'] ?: 'Unassigned')) ?></td>
                                <td>₱<?= number_format((float) $customer['credit_limit'], 2) ?></td>
                                <td>
                                    <strong>Last: <?= escape_html((string) ($customer['calculated_last_refill_date'] ?? '—')) ?></strong>
                                    <small>Predicted: <?= escape_html((string) ($customer['calculated_predicted_refill_date'] ?? '—')) ?></small>
                                </td>
                                <td><span class="customers-status customers-status-<?= escape_html(strtolower($customer['customer_status'])) ?>"><?= escape_html($customer['customer_status']) ?></span></td>
                                <td class="customers-actions">
                                    <a href="<?= escape_html(app_base_url('modules/customers/index.php?view=' . (int) $customer['customer_id'])) ?>">View</a>
                                    <a href="<?= escape_html(app_base_url('modules/customers/index.php?edit=' . (int) $customer['customer_id'] . '#customer-form')) ?>">Edit</a>
                                    <form method="post" action="<?= escape_html(app_base_url('modules/customers/index.php')) ?>" data-confirm="<?= $customer['customer_status'] === 'Active' ? 'Deactivate' : 'Reactivate' ?> this customer?">
                                        <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="customer_id" value="<?= (int) $customer['customer_id'] ?>">
                                        <button type="submit"><?= $customer['customer_status'] === 'Active' ? 'Deactivate' : 'Activate' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="customers-panel" id="customer-form" aria-labelledby="customer-form-title">
        <div class="customers-panel-heading">
            <div>
                <h2 id="customer-form-title"><?= $customerForm['customer_id'] !== '' ? 'Edit customer' : 'Add customer' ?></h2>
                <p>Address and barangay are required. Customer records are deactivated rather than deleted to retain history.</p>
            </div>
            <?php if ($customerForm['customer_id'] !== ''): ?>
                <a class="customers-clear-link" href="<?= escape_html(app_base_url('modules/customers/index.php#customer-form')) ?>">New customer</a>
            <?php endif; ?>
        </div>
        <form class="customers-form" method="post" action="<?= escape_html(app_base_url('modules/customers/index.php#customer-form')) ?>">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_customer">
            <input type="hidden" name="customer_id" value="<?= escape_html((string) $customerForm['customer_id']) ?>">
            <div class="customers-form-grid">
                <label><span>Customer name <i>*</i></span><input type="text" name="customer_name" maxlength="150" required value="<?= escape_html((string) $customerForm['customer_name']) ?>"></label>
                <label><span>Customer code</span><input type="text" name="customer_code" maxlength="30" value="<?= escape_html((string) $customerForm['customer_code']) ?>"></label>
                <label><span>Customer type <i>*</i></span><select name="customer_type" required>
                    <?php foreach ($customerTypes as $type): ?><option value="<?= escape_html($type) ?>" <?= $customerForm['customer_type'] === $type ? 'selected' : '' ?>><?= escape_html($type) ?></option><?php endforeach; ?>
                </select></label>
                <label><span>Contact number</span><input type="tel" name="contact_number" maxlength="30" value="<?= escape_html((string) $customerForm['contact_number']) ?>"></label>
                <label><span>Email</span><input type="email" name="email" maxlength="150" value="<?= escape_html((string) $customerForm['email']) ?>"></label>
                <label><span>Delivery zone</span><select name="zone_id"><option value="">Unassigned</option>
                    <?php foreach ($zones as $zone): ?>
                        <?php
                        $zoneSelected = (string) $customerForm['zone_id'] === (string) $zone['zone_id'];
                        $zoneDisabled = $zone['status'] !== 'Active' && !$zoneSelected;
                        ?>
                        <option value="<?= (int) $zone['zone_id'] ?>" <?= $zoneSelected ? 'selected' : '' ?> <?= $zoneDisabled ? 'disabled' : '' ?>>
                            <?= escape_html($zone['zone_name'] . ' — ' . $zone['barangay'] . ($zone['status'] === 'Active' ? '' : ' (Inactive)')) ?>
                        </option>
                    <?php endforeach; ?>
                </select></label>
                <label class="customers-full-width"><span>Street / complete address <i>*</i></span><textarea name="address" rows="2" required><?= escape_html((string) $customerForm['address']) ?></textarea></label>
                <label><span>Barangay <i>*</i></span><input type="text" name="barangay" maxlength="120" required value="<?= escape_html((string) $customerForm['barangay']) ?>"></label>
                <label><span>Purok / street detail</span><input type="text" name="purok_street" maxlength="150" value="<?= escape_html((string) $customerForm['purok_street']) ?>"></label>
                <label class="customers-full-width"><span>Landmark</span><input type="text" name="landmark" maxlength="255" value="<?= escape_html((string) $customerForm['landmark']) ?>"></label>
                <label><span>Credit limit (₱)</span><input type="number" name="credit_limit" min="0" max="99999999.99" step="0.01" required value="<?= escape_html((string) $customerForm['credit_limit']) ?>"></label>
                <label><span>Average refill interval (days)</span><input type="number" name="average_refill_days" min="0.01" max="9999.99" step="0.01" value="<?= escape_html((string) $customerForm['average_refill_days']) ?>"><small>Manual estimate used until there are at least two completed purchase dates.</small></label>
                <label><span>Recurring schedule</span><input type="text" name="recurring_schedule" maxlength="150" placeholder="e.g. Every Monday" value="<?= escape_html((string) $customerForm['recurring_schedule']) ?>"></label>
                <label><span>Customer status</span><select name="customer_status"><?php foreach ($customerStatuses as $status): ?><option value="<?= escape_html($status) ?>" <?= $customerForm['customer_status'] === $status ? 'selected' : '' ?>><?= escape_html($status) ?></option><?php endforeach; ?></select></label>
            </div>
            <div class="customers-form-actions">
                <button class="customers-primary-button" type="submit"><?= $customerForm['customer_id'] !== '' ? 'Save changes' : 'Add customer' ?></button>
                <a class="customers-clear-link" href="<?= escape_html(app_base_url('modules/customers/index.php')) ?>">Cancel</a>
            </div>
        </form>
    </section>
</section>
<?php
require __DIR__ . '/../../includes/footer.php';