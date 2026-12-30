<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';

function audit_logs_input(array $source, string $key, string $default = ''): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : $default;
}

function audit_logs_parse_date(string $value, DateTimeZone $timezone): ?DateTimeImmutable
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

function audit_logs_pretty_value(?string $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $decoded = json_decode($value, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        $formatted = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($formatted)) {
            return $formatted;
        }
    }

    return $value;
}

$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);
$defaultFrom = $today->modify('-29 days');
$errors = [];
$from = audit_logs_parse_date(audit_logs_input($_GET, 'from', $defaultFrom->format('Y-m-d')), $timezone);
$to = audit_logs_parse_date(audit_logs_input($_GET, 'to', $today->format('Y-m-d')), $timezone);
if ($from === null || $to === null) {
    $errors[] = 'Enter valid dates to filter audit activity.';
    $from = $defaultFrom;
    $to = $today;
} elseif ($from > $to) {
    $errors[] = 'The start date must be on or before the end date.';
    $from = $defaultFrom;
    $to = $today;
}

$activityTypes = $pdo->query(
    'SELECT DISTINCT activity_type FROM audit_logs ORDER BY activity_type'
)->fetchAll(PDO::FETCH_COLUMN);
$affectedTables = $pdo->query(
    'SELECT DISTINCT affected_table
     FROM audit_logs
     WHERE affected_table IS NOT NULL AND affected_table <> \'\'
     ORDER BY affected_table'
)->fetchAll(PDO::FETCH_COLUMN);
$users = $pdo->query(
    "SELECT u.user_id, u.username,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', e.first_name, e.last_name)), ''), u.username) AS display_name
     FROM users u
     LEFT JOIN employees e ON e.employee_id = u.employee_id
     ORDER BY display_name, u.username"
)->fetchAll(PDO::FETCH_ASSOC);

$selectedType = audit_logs_input($_GET, 'type');
if ($selectedType !== '' && !in_array($selectedType, $activityTypes, true)) {
    $selectedType = '';
}
$selectedTable = audit_logs_input($_GET, 'table');
if ($selectedTable !== '' && !in_array($selectedTable, $affectedTables, true)) {
    $selectedTable = '';
}
$selectedUser = audit_logs_input($_GET, 'user_id');
if ($selectedUser !== '' && filter_var($selectedUser, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
    $selectedUser = '';
}
$search = audit_logs_input($_GET, 'q');
$conditions = [
    'log.activity_datetime >= :start_date',
    'log.activity_datetime < :end_date',
];
$parameters = [
    'start_date' => $from->format('Y-m-d') . ' 00:00:00',
    'end_date' => $to->modify('+1 day')->format('Y-m-d') . ' 00:00:00',
];
if ($selectedType !== '') {
    $conditions[] = 'log.activity_type = :activity_type';
    $parameters['activity_type'] = $selectedType;
}
if ($selectedTable !== '') {
    $conditions[] = 'log.affected_table = :affected_table';
    $parameters['affected_table'] = $selectedTable;
}
if ($selectedUser !== '') {
    $conditions[] = 'log.user_id = :user_id';
    $parameters['user_id'] = (int) $selectedUser;
}
if ($search !== '') {
    $conditions[] = '(log.activity_description LIKE :description_search
                      OR log.activity_type LIKE :type_search
                      OR log.affected_table LIKE :table_search
                      OR log.previous_value LIKE :previous_search
                      OR log.new_value LIKE :new_search)';
    $searchPattern = '%' . $search . '%';
    $parameters['description_search'] = $searchPattern;
    $parameters['type_search'] = $searchPattern;
    $parameters['table_search'] = $searchPattern;
    $parameters['previous_search'] = $searchPattern;
    $parameters['new_search'] = $searchPattern;
}

$logsStatement = $pdo->prepare(
    "SELECT log.log_id, log.activity_type, log.activity_description,
            log.affected_table, log.affected_record_id,
            log.previous_value, log.new_value, log.activity_datetime, log.ip_address,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', employee.first_name, employee.last_name)), ''),
                     user_account.username, 'Account unavailable') AS actor_name
     FROM audit_logs log
     LEFT JOIN users user_account ON user_account.user_id = log.user_id
     LEFT JOIN employees employee ON employee.employee_id = user_account.employee_id
     WHERE " . implode(' AND ', $conditions) . '
     ORDER BY log.activity_datetime DESC, log.log_id DESC
     LIMIT 250'
);
$logsStatement->execute($parameters);
$auditRows = $logsStatement->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Audit Logs';
$activeMenu = 'audit';
require __DIR__ . '/../../includes/header.php';
?>
<section class="audit-page" aria-labelledby="audit-title">
    <div class="page-heading-row audit-heading">
        <div>
            <h1 class="page-heading" id="audit-title">Audit Logs</h1>
            <p class="page-description">Review recorded account and station activity. This page is restricted to Owner/Admin accounts.</p>
        </div>
        <button type="button" class="audit-print-button" data-audit-print>Print logs</button>
    </div>

    <?php if ($errors !== []): ?>
        <div class="audit-notice" role="alert">
            <?php foreach ($errors as $error): ?><p><?= escape_html($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form class="audit-filter" method="get" action="<?= escape_html(app_base_url('modules/audit/index.php')) ?>">
        <label>
            <span>From</span>
            <input type="date" name="from" value="<?= escape_html($from->format('Y-m-d')) ?>">
        </label>
        <label>
            <span>To</span>
            <input type="date" name="to" value="<?= escape_html($to->format('Y-m-d')) ?>">
        </label>
        <label>
            <span>Activity</span>
            <select name="type">
                <option value="">All activities</option>
                <?php foreach ($activityTypes as $activityType): ?>
                    <option value="<?= escape_html((string) $activityType) ?>"<?= $selectedType === $activityType ? ' selected' : '' ?>>
                        <?= escape_html((string) $activityType) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span>Affected table</span>
            <select name="table">
                <option value="">All tables</option>
                <?php foreach ($affectedTables as $affectedTable): ?>
                    <option value="<?= escape_html((string) $affectedTable) ?>"<?= $selectedTable === $affectedTable ? ' selected' : '' ?>>
                        <?= escape_html((string) $affectedTable) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span>User</span>
            <select name="user_id">
                <option value="">All users</option>
                <?php foreach ($users as $userRow): ?>
                    <option value="<?= (int) $userRow['user_id'] ?>"<?= (string) $userRow['user_id'] === $selectedUser ? ' selected' : '' ?>>
                        <?= escape_html((string) $userRow['display_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="audit-search-field">
            <span>Search details</span>
            <input type="search" name="q" value="<?= escape_html($search) ?>" placeholder="Description, record, or values">
        </label>
        <button type="submit" class="audit-filter-button">Apply filters</button>
    </form>

    <div class="audit-results-heading">
        <h2>Activity history</h2>
        <span>Latest <?= number_format(count($auditRows)) ?> matching log(s), up to 250</span>
    </div>

    <?php if ($auditRows === []): ?>
        <div class="audit-empty">No audit activity matched these filters.</div>
    <?php else: ?>
        <div class="audit-table-wrap">
            <table class="audit-table">
                <thead>
                    <tr>
                        <th scope="col">Timestamp</th>
                        <th scope="col">User</th>
                        <th scope="col">Activity</th>
                        <th scope="col">Affected record</th>
                        <th scope="col">Changes</th>
                        <th scope="col">IP address</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditRows as $log): ?>
                        <tr>
                            <td><time datetime="<?= escape_html((string) $log['activity_datetime']) ?>"><?= escape_html((new DateTimeImmutable((string) $log['activity_datetime'], $timezone))->format('M j, Y g:i:s A')) ?></time></td>
                            <td><?= escape_html((string) $log['actor_name']) ?></td>
                            <td>
                                <strong><?= escape_html((string) $log['activity_type']) ?></strong>
                                <?php if ($log['activity_description'] !== null && $log['activity_description'] !== ''): ?>
                                    <p class="audit-description"><?= escape_html((string) $log['activity_description']) ?></p>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= escape_html((string) ($log['affected_table'] ?? '—')) ?>
                                <?= $log['affected_record_id'] === null ? '' : '#' . (int) $log['affected_record_id'] ?>
                            </td>
                            <td>
                                <?php if ($log['previous_value'] !== null || $log['new_value'] !== null): ?>
                                    <details class="audit-change-details">
                                        <summary>View changes</summary>
                                        <div class="audit-change-grid">
                                            <?php if ($log['previous_value'] !== null): ?>
                                                <div><strong>Before</strong><pre><?= escape_html(audit_logs_pretty_value((string) $log['previous_value'])) ?></pre></div>
                                            <?php endif; ?>
                                            <?php if ($log['new_value'] !== null): ?>
                                                <div><strong>After</strong><pre><?= escape_html(audit_logs_pretty_value((string) $log['new_value'])) ?></pre></div>
                                            <?php endif; ?>
                                        </div>
                                    </details>
                                <?php else: ?>
                                    <span class="audit-no-change">—</span>
                                <?php endif; ?>
                            </td>
                            <td><?= escape_html((string) ($log['ip_address'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<script src="<?= escape_html(app_base_url('assets/js/audit.js')) ?>" defer></script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
