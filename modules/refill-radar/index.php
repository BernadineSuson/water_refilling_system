<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_any_role(['Owner/Admin', 'Station Cashier']);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/refill-predictions.php';

$user = current_user();
$userId = (int) ($user['user_id'] ?? 0);
$userName = (string) ($user['display_name'] ?? $user['username'] ?? 'Staff');
$stationTimezone = new DateTimeZone('Asia/Manila');
$today = (new DateTimeImmutable('now', $stationTimezone))->format('Y-m-d');
$tomorrow = (new DateTimeImmutable('tomorrow', $stationTimezone))->format('Y-m-d');
$errors = [];
$flashMessage = $_SESSION['refill_radar_flash'] ?? '';
unset($_SESSION['refill_radar_flash']);

function refill_radar_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function refill_radar_status(?string $predictedDate, string $today, string $tomorrow): string
{
    if ($predictedDate === null || $predictedDate === '') {
        return 'unpredicted';
    }
    if ($predictedDate < $today) {
        return 'overdue';
    }
    if ($predictedDate === $today) {
        return 'today';
    }
    if ($predictedDate === $tomorrow) {
        return 'tomorrow';
    }

    return 'upcoming';
}

function refill_radar_redirect(string $filter, string $search): void
{
    $query = http_build_query(['filter' => $filter, 'q' => $search]);
    header('Location: ' . app_base_url('modules/refill-radar/index.php') . '?' . $query);
    exit;
}

$filterValues = ['all', 'overdue', 'today', 'tomorrow', 'upcoming', 'unpredicted'];
$filter = refill_radar_input($_GET, 'filter');
if (!in_array($filter, $filterValues, true)) {
    $filter = 'all';
}
$search = refill_radar_input($_GET, 'q');
if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $filter = refill_radar_input($_POST, 'return_filter');
    if (!in_array($filter, $filterValues, true)) {
        $filter = 'all';
    }
    $search = refill_radar_input($_POST, 'return_search');
    if (strlen($search) > 100) {
        $search = substr($search, 0, 100);
    }

    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } elseif (refill_radar_input($_POST, 'action') !== 'record_reminder') {
        http_response_code(400);
        $errors[] = 'The requested refill reminder action is not valid.';
    } else {
        $customerId = filter_var(
            $_POST['customer_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($customerId === false) {
            $errors[] = 'Select a valid customer.';
        } else {
            try {
                $pdo->beginTransaction();
                $customerStatement = $pdo->prepare(
                    'SELECT customer_id, customer_name, contact_number, customer_status,
                            average_refill_days
                     FROM customers
                     WHERE customer_id = :customer_id
                     FOR UPDATE'
                );
                $customerStatement->execute(['customer_id' => (int) $customerId]);
                $customer = $customerStatement->fetch(PDO::FETCH_ASSOC);
                if ($customer === false || $customer['customer_status'] !== 'Active') {
                    throw new DomainException('Only active customers can receive a refill reminder.');
                }

                $summary = refill_prediction_summary(
                    refill_prediction_dates_by_customer($pdo, (int) $customerId),
                    $customer['average_refill_days'] === null
                        ? null
                        : (float) $customer['average_refill_days']
                );
                $reminderStatus = refill_radar_status(
                    $summary['next_predicted_refill_date'],
                    $today,
                    $tomorrow
                );
                if (!in_array($reminderStatus, ['overdue', 'today', 'tomorrow'], true)) {
                    throw new DomainException('Reminders can be recorded only for customers due today, tomorrow, or overdue.');
                }

                $existingReminder = $pdo->prepare(
                    "SELECT notification_id
                     FROM notifications
                     WHERE notification_type = 'Refill Reminder'
                       AND related_table = 'customers'
                       AND related_id = :customer_id
                       AND created_at >= :day_start
                       AND created_at < :day_end
                     LIMIT 1
                     FOR UPDATE"
                );
                $existingReminder->execute([
                    'customer_id' => (int) $customerId,
                    'day_start' => $today . ' 00:00:00',
                    'day_end' => $tomorrow . ' 00:00:00',
                ]);
                if ($existingReminder->fetchColumn() !== false) {
                    throw new DomainException('A refill reminder has already been recorded for this customer today.');
                }

                $contact = trim((string) ($customer['contact_number'] ?? ''));
                $message = 'Staff reminder recorded for '
                    . $customer['customer_name']
                    . ($contact !== '' ? ' (' . $contact . ')' : '')
                    . '. Predicted refill date: '
                    . $summary['next_predicted_refill_date']
                    . '. Contact the customer using the station-approved method.';
                $notificationInsert = $pdo->prepare(
                    "INSERT INTO notifications
                        (user_id, notification_type, title, message, related_table, related_id)
                     VALUES
                        (:user_id, 'Refill Reminder', :title, :message, 'customers', :related_id)"
                );
                $notificationInsert->execute([
                    'user_id' => $userId,
                    'title' => 'Refill reminder recorded',
                    'message' => $message,
                    'related_id' => (int) $customerId,
                ]);
                $pdo->commit();
                $_SESSION['refill_radar_flash'] = 'Refill reminder recorded in notifications.';
                refill_radar_redirect($filter, $search);
            } catch (DomainException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = $exception->getMessage();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Refill reminder recording failed: ' . $exception->getMessage());
                $errors[] = 'The refill reminder could not be recorded.';
            }
        }
    }
}

$customerStatement = $pdo->query(
    "SELECT customer_id, customer_code, customer_name, customer_type,
            contact_number, address, barangay, average_refill_days,
            last_refill_date, next_predicted_refill_date
     FROM customers
     WHERE customer_status = 'Active'
     ORDER BY customer_name, customer_id"
);
$customers = $customerStatement->fetchAll(PDO::FETCH_ASSOC);
$refillDatesByCustomer = refill_prediction_dates_by_customer($pdo);
$counts = [
    'overdue' => 0,
    'today' => 0,
    'tomorrow' => 0,
    'upcoming' => 0,
    'unpredicted' => 0,
];
$radarCustomers = [];
foreach ($customers as $customer) {
    $customerId = (int) $customer['customer_id'];
    $summary = refill_prediction_summary(
        $refillDatesByCustomer[$customerId] ?? [],
        $customer['average_refill_days'] === null
            ? null
            : (float) $customer['average_refill_days']
    );
    $status = refill_radar_status($summary['next_predicted_refill_date'], $today, $tomorrow);
    $counts[$status]++;
    $customer['calculated_last_refill_date'] = $summary['last_refill_date'];
    $customer['calculated_average_refill_days'] = $summary['average_refill_days'];
    $customer['calculated_predicted_refill_date'] = $summary['next_predicted_refill_date'];
    $customer['refill_status'] = $status;
    $radarCustomers[] = $customer;
}

if ($search !== '') {
    $radarCustomers = array_values(array_filter(
        $radarCustomers,
        static function (array $customer) use ($search): bool {
            $searchable = implode(' ', [
                (string) $customer['customer_name'],
                (string) ($customer['contact_number'] ?? ''),
                (string) ($customer['barangay'] ?? ''),
                (string) $customer['address'],
            ]);
            return stripos($searchable, $search) !== false;
        }
    ));
}
if ($filter !== 'all') {
    $radarCustomers = array_values(array_filter(
        $radarCustomers,
        static function (array $customer) use ($filter): bool {
            return $customer['refill_status'] === $filter;
        }
    ));
}
usort(
    $radarCustomers,
    static function (array $left, array $right): int {
        $leftDate = $left['calculated_predicted_refill_date'] ?? '9999-12-31';
        $rightDate = $right['calculated_predicted_refill_date'] ?? '9999-12-31';
        return [$leftDate, $left['customer_name']] <=> [$rightDate, $right['customer_name']];
    }
);

$reminderStatement = $pdo->prepare(
    "SELECT n.notification_id, n.title, n.message, n.created_at,
            c.customer_name, c.customer_id
     FROM notifications n
     LEFT JOIN customers c
       ON n.related_table = 'customers' AND c.customer_id = n.related_id
     WHERE n.user_id = :user_id
       AND n.notification_type = 'Refill Reminder'
     ORDER BY n.created_at DESC, n.notification_id DESC
     LIMIT 20"
);
$reminderStatement->execute(['user_id' => $userId]);
$recentReminders = $reminderStatement->fetchAll(PDO::FETCH_ASSOC);
$todayReminderStatement = $pdo->prepare(
    "SELECT related_id
     FROM notifications
     WHERE notification_type = 'Refill Reminder'
       AND related_table = 'customers'
       AND created_at >= :day_start
       AND created_at < :day_end"
);
$todayReminderStatement->execute([
    'day_start' => $today . ' 00:00:00',
    'day_end' => $tomorrow . ' 00:00:00',
]);
$remindedCustomerIds = array_fill_keys(
    array_map('intval', $todayReminderStatement->fetchAll(PDO::FETCH_COLUMN)),
    true
);

$filterLabels = [
    'all' => 'All active customers',
    'overdue' => 'Overdue',
    'today' => 'Due today',
    'tomorrow' => 'Due tomorrow',
    'upcoming' => 'Upcoming',
    'unpredicted' => 'No prediction',
];
$pageTitle = 'Predictive Refill-Due Radar';
$activeMenu = 'refill-radar';
require __DIR__ . '/../../includes/header.php';
?>
<script src="<?= escape_html(app_base_url('assets/js/refill-radar.js')) ?>" defer></script>
<section class="refill-radar-page" aria-labelledby="refill-radar-title">
    <div class="refill-radar-heading">
        <div>
            <h1 class="page-heading" id="refill-radar-title">Predictive Refill-Due Radar</h1>
            <p class="page-description">Refill timing is calculated from distinct completed water-order dates. Predictions refresh when a walk-in order is recorded or a delivery is completed. The schema has no delivery-completed timestamp, so completed deliveries use their recorded order date.</p>
        </div>
        <div class="refill-radar-today">Station date <strong><?= escape_html($today) ?></strong></div>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="pos-notice pos-notice-success" role="status"><?= escape_html((string) $flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="pos-notice pos-notice-error" role="alert">
            <strong>Reminder could not be recorded</strong>
            <ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <div class="refill-radar-summary" aria-label="Refill prediction counts">
        <?php foreach (['overdue', 'today', 'tomorrow', 'upcoming', 'unpredicted'] as $statusKey): ?>
            <?php $summaryFilter = $statusKey === 'today' ? 'today' : $statusKey; ?>
            <a class="refill-radar-count refill-radar-count-<?= escape_html($statusKey) ?>"
               href="<?= escape_html(app_base_url('modules/refill-radar/index.php?' . http_build_query(['filter' => $summaryFilter]))) ?>">
                <span><?= escape_html($filterLabels[$summaryFilter]) ?></span>
                <strong><?= (int) $counts[$statusKey] ?></strong>
            </a>
        <?php endforeach; ?>
    </div>

    <section class="refill-radar-panel" aria-labelledby="refill-list-title">
        <div class="refill-radar-panel-heading">
            <div>
                <h2 id="refill-list-title"><?= escape_html($filterLabels[$filter]) ?></h2>
                <p><?= count($radarCustomers) ?> customer<?= count($radarCustomers) === 1 ? '' : 's' ?> shown. Predictions use local calendar days in Asia/Manila.</p>
            </div>
        </div>
        <form class="refill-radar-filters" method="get" action="<?= escape_html(app_base_url('modules/refill-radar/index.php')) ?>">
            <label>
                <span>Due status</span>
                <select name="filter" data-radar-auto-submit>
                    <?php foreach ($filterLabels as $filterKey => $label): ?>
                        <option value="<?= escape_html($filterKey) ?>"<?= $filter === $filterKey ? ' selected' : '' ?>><?= escape_html($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="refill-radar-search">
                <span>Search name, barangay, phone, or address</span>
                <input type="search" name="q" value="<?= escape_html($search) ?>" maxlength="100" placeholder="Search customers" data-radar-search>
            </label>
            <button class="pos-button pos-button-secondary" type="submit">Search</button>
        </form>

        <div class="refill-radar-table-wrap">
            <table class="refill-radar-table">
                <thead>
                    <tr><th>Customer</th><th>Contact &amp; address</th><th>Last refill</th><th>Avg. interval</th><th>Predicted date</th><th>Status</th><th>Reminder</th></tr>
                </thead>
                <tbody data-radar-rows>
                <?php if ($radarCustomers === []): ?>
                    <tr><td colspan="7" class="refill-radar-empty">No customers match this due-status filter.</td></tr>
                <?php else: foreach ($radarCustomers as $customer): ?>
                    <?php
                    $searchable = implode(' ', [
                        (string) $customer['customer_name'],
                        (string) ($customer['contact_number'] ?? ''),
                        (string) ($customer['barangay'] ?? ''),
                        (string) $customer['address'],
                    ]);
                    $location = trim(
                        (string) ($customer['barangay'] ?? '')
                        . ' ' . (string) $customer['address']
                    );
                    $statusLabels = [
                        'overdue' => 'Overdue',
                        'today' => 'Due today',
                        'tomorrow' => 'Due tomorrow',
                        'upcoming' => 'Upcoming',
                        'unpredicted' => 'No prediction',
                    ];
                    $canRemind = in_array($customer['refill_status'], ['overdue', 'today', 'tomorrow'], true);
                    $alreadyReminded = isset($remindedCustomerIds[(int) $customer['customer_id']]);
                    ?>
                    <tr data-radar-row data-search="<?= escape_html($searchable) ?>">
                        <td>
                            <strong><?= escape_html($customer['customer_name']) ?></strong>
                            <small><?= escape_html((string) ($customer['customer_code'] ?? 'No code')) ?> · <?= escape_html($customer['customer_type']) ?></small>
                        </td>
                        <td>
                            <span><?= escape_html((string) ($customer['contact_number'] ?? 'No phone recorded')) ?></span>
                            <small><?= escape_html($location) ?></small>
                        </td>
                        <td><?= escape_html((string) ($customer['calculated_last_refill_date'] ?? '—')) ?></td>
                        <td><?= $customer['calculated_average_refill_days'] === null
                            ? '—'
                            : escape_html(number_format((float) $customer['calculated_average_refill_days'], 2) . ' days') ?></td>
                        <td><?= escape_html((string) ($customer['calculated_predicted_refill_date'] ?? '—')) ?></td>
                        <td><span class="refill-radar-status refill-radar-status-<?= escape_html($customer['refill_status']) ?>"><?= escape_html($statusLabels[$customer['refill_status']]) ?></span></td>
                        <td>
                            <?php if ($alreadyReminded): ?>
                                <span class="refill-radar-reminder-done">Recorded today</span>
                            <?php elseif ($canRemind): ?>
                                <form method="post" action="<?= escape_html(app_base_url('modules/refill-radar/index.php')) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="record_reminder">
                                    <input type="hidden" name="customer_id" value="<?= (int) $customer['customer_id'] ?>">
                                    <input type="hidden" name="return_filter" value="<?= escape_html($filter) ?>">
                                    <input type="hidden" name="return_search" value="<?= escape_html($search) ?>">
                                    <button class="pos-button refill-radar-reminder-button" type="submit" data-confirm="Record an in-app refill reminder for <?= escape_html($customer['customer_name']) ?>?">Record reminder</button>
                                </form>
                            <?php else: ?>
                                <span class="refill-radar-no-reminder">Not due yet</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
            <p class="refill-radar-live-count" aria-live="polite" data-radar-count></p>
        </div>
        <p class="refill-radar-note">Reminder actions create an in-app notification record for the staff member. They do not send SMS, email, or an external message; use the contact details above to follow up through your approved channel.</p>
    </section>

    <section class="refill-radar-panel" aria-labelledby="refill-reminder-history-title">
        <div class="refill-radar-panel-heading">
            <div><h2 id="refill-reminder-history-title">Recent reminders recorded by <?= escape_html($userName) ?></h2><p>Latest 20 refill reminder records stored in notifications.</p></div>
        </div>
        <div class="refill-radar-table-wrap">
            <table class="refill-radar-table refill-radar-reminder-history">
                <thead><tr><th>Date recorded</th><th>Customer</th><th>Reminder record</th></tr></thead>
                <tbody>
                <?php if ($recentReminders === []): ?>
                    <tr><td colspan="3" class="refill-radar-empty">No refill reminders have been recorded by this staff account.</td></tr>
                <?php else: foreach ($recentReminders as $reminder): ?>
                    <tr>
                        <td><?= escape_html(date('M j, Y g:i A', strtotime((string) $reminder['created_at']))) ?></td>
                        <td><?= escape_html((string) ($reminder['customer_name'] ?? 'Customer unavailable')) ?></td>
                        <td><?= escape_html($reminder['message']) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
