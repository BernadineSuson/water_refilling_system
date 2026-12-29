<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';

$maintenanceTypes = [
    'Filter Replacement',
    'UV Lamp Inspection',
    'UV Lamp Replacement',
    'Backwash',
    'TDS Reading',
    'Other',
];
$maintenanceStatuses = ['Scheduled', 'Completed'];
$stationTimezone = new DateTimeZone('Asia/Manila');
$today = (new DateTimeImmutable('now', $stationTimezone))->format('Y-m-d');
$errors = [];
$flashMessage = $_SESSION['maintenance_flash'] ?? '';
unset($_SESSION['maintenance_flash']);
$maintenanceForm = [
    'maintenance_id' => '',
    'maintenance_type' => 'Filter Replacement',
    'maintenance_date' => $today,
    'filter_details' => '',
    'uv_lamp_hours' => '',
    'tds_reading' => '',
    'next_maintenance_date' => '',
    'maintenance_status' => 'Completed',
    'remarks' => '',
];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function maintenance_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function maintenance_set_flash(string $message): void
{
    $_SESSION['maintenance_flash'] = $message;
}

function maintenance_valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function maintenance_rollback(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = maintenance_input($_POST, 'action');

        if ($action === 'save_maintenance') {
            foreach (array_keys($maintenanceForm) as $field) {
                $maintenanceForm[$field] = maintenance_input($_POST, $field);
            }

            $maintenanceId = null;
            if ($maintenanceForm['maintenance_id'] !== '') {
                $validId = filter_var(
                    $maintenanceForm['maintenance_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validId === false) {
                    $errors[] = 'The selected maintenance record is invalid.';
                } else {
                    $maintenanceId = (int) $validId;
                }
            }

            if (!in_array($maintenanceForm['maintenance_type'], $maintenanceTypes, true)) {
                $errors[] = 'Select a valid maintenance type.';
            }
            if (!in_array($maintenanceForm['maintenance_status'], $maintenanceStatuses, true)) {
                $errors[] = 'Select Scheduled or Completed status.';
            }
            if (!maintenance_valid_date($maintenanceForm['maintenance_date'])) {
                $errors[] = 'Enter a valid maintenance date.';
            } elseif ($maintenanceForm['maintenance_status'] === 'Completed'
                && $maintenanceForm['maintenance_date'] > $today
            ) {
                $errors[] = 'Completed maintenance cannot have a future date.';
            }
            if (strlen($maintenanceForm['filter_details']) > 255) {
                $errors[] = 'Filter details must be 255 characters or fewer.';
            }
            if ($maintenanceForm['uv_lamp_hours'] !== ''
                && filter_var(
                    $maintenanceForm['uv_lamp_hours'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0, 'max_range' => 2147483647]]
                ) === false
            ) {
                $errors[] = 'UV lamp hours must be a whole number between 0 and 2,147,483,647.';
            }

            $tdsReading = null;
            if ($maintenanceForm['tds_reading'] !== '') {
                if (preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $maintenanceForm['tds_reading']) !== 1
                    || (float) $maintenanceForm['tds_reading'] > 999999.99
                ) {
                    $errors[] = 'TDS reading must be a non-negative number with up to 6 whole digits and 2 decimals.';
                } else {
                    $tdsReading = $maintenanceForm['tds_reading'];
                }
            }
            if ($maintenanceForm['maintenance_type'] === 'TDS Reading'
                && $maintenanceForm['maintenance_status'] === 'Completed'
                && $tdsReading === null
            ) {
                $errors[] = 'Enter a TDS reading for a completed water quality check.';
            }
            if ($maintenanceForm['next_maintenance_date'] !== '') {
                if (!maintenance_valid_date($maintenanceForm['next_maintenance_date'])) {
                    $errors[] = 'Enter a valid next maintenance date.';
                } elseif (maintenance_valid_date($maintenanceForm['maintenance_date'])
                    && $maintenanceForm['next_maintenance_date'] <= $maintenanceForm['maintenance_date']
                ) {
                    $errors[] = 'Next maintenance date must be later than the maintenance date.';
                }
            }
            if (strlen($maintenanceForm['remarks']) > 5000) {
                $errors[] = 'Remarks must be 5,000 characters or fewer.';
            }

            $existingRecord = null;
            if ($maintenanceId !== null) {
                $existingStatement = $pdo->prepare(
                    'SELECT maintenance_id
                     FROM maintenance_logs
                     WHERE maintenance_id = :maintenance_id
                     LIMIT 1'
                );
                $existingStatement->execute(['maintenance_id' => $maintenanceId]);
                $existingRecord = $existingStatement->fetchColumn();
                if ($existingRecord === false) {
                    $errors[] = 'The selected maintenance record no longer exists.';
                }
            }

            if ($errors === []) {
                $maintenanceStatus = $maintenanceForm['maintenance_status'];
                if ($maintenanceStatus === 'Scheduled' && $maintenanceForm['maintenance_date'] < $today) {
                    $maintenanceStatus = 'Overdue';
                }
                $maintenanceDate = $maintenanceForm['maintenance_date'] . ' 00:00:00';

                try {
                    $pdo->beginTransaction();
                    if ($maintenanceId === null) {
                        $saveStatement = $pdo->prepare(
                            'INSERT INTO maintenance_logs
                                (maintenance_type, maintenance_date, filter_details, uv_lamp_hours,
                                 tds_reading, next_maintenance_date, maintenance_status, performed_by, remarks)
                             VALUES
                                (:maintenance_type, :maintenance_date, :filter_details, :uv_lamp_hours,
                                 :tds_reading, :next_maintenance_date, :maintenance_status, :performed_by, :remarks)'
                        );
                        $saveStatement->execute([
                            'maintenance_type' => $maintenanceForm['maintenance_type'],
                            'maintenance_date' => $maintenanceDate,
                            'filter_details' => $maintenanceForm['filter_details'] !== ''
                                ? $maintenanceForm['filter_details']
                                : null,
                            'uv_lamp_hours' => $maintenanceForm['uv_lamp_hours'] !== ''
                                ? (int) $maintenanceForm['uv_lamp_hours']
                                : null,
                            'tds_reading' => $tdsReading,
                            'next_maintenance_date' => $maintenanceForm['next_maintenance_date'] !== ''
                                ? $maintenanceForm['next_maintenance_date']
                                : null,
                            'maintenance_status' => $maintenanceStatus,
                            'performed_by' => (int) current_user()['user_id'],
                            'remarks' => $maintenanceForm['remarks'] !== ''
                                ? $maintenanceForm['remarks']
                                : null,
                        ]);
                        $message = 'Maintenance record added.';
                    } else {
                        $saveStatement = $pdo->prepare(
                            'UPDATE maintenance_logs
                             SET maintenance_type = :maintenance_type,
                                 maintenance_date = :maintenance_date,
                                 filter_details = :filter_details,
                                 uv_lamp_hours = :uv_lamp_hours,
                                 tds_reading = :tds_reading,
                                 next_maintenance_date = :next_maintenance_date,
                                 maintenance_status = :maintenance_status,
                                 remarks = :remarks
                             WHERE maintenance_id = :maintenance_id'
                        );
                        $saveStatement->execute([
                            'maintenance_type' => $maintenanceForm['maintenance_type'],
                            'maintenance_date' => $maintenanceDate,
                            'filter_details' => $maintenanceForm['filter_details'] !== ''
                                ? $maintenanceForm['filter_details']
                                : null,
                            'uv_lamp_hours' => $maintenanceForm['uv_lamp_hours'] !== ''
                                ? (int) $maintenanceForm['uv_lamp_hours']
                                : null,
                            'tds_reading' => $tdsReading,
                            'next_maintenance_date' => $maintenanceForm['next_maintenance_date'] !== ''
                                ? $maintenanceForm['next_maintenance_date']
                                : null,
                            'maintenance_status' => $maintenanceStatus,
                            'remarks' => $maintenanceForm['remarks'] !== ''
                                ? $maintenanceForm['remarks']
                                : null,
                            'maintenance_id' => $maintenanceId,
                        ]);
                        $message = 'Maintenance record updated.';
                    }

                    $pdo->commit();
                    maintenance_set_flash($message);
                    header('Location: ' . app_base_url('modules/maintenance/index.php#maintenance-history'));
                    exit;
                } catch (PDOException $exception) {
                    maintenance_rollback($pdo);
                    error_log('Maintenance record save failed: ' . $exception->getMessage());
                    $errors[] = 'Maintenance record could not be saved. Please try again.';
                }
            }
        } elseif ($action === 'complete_schedule') {
            $scheduleId = filter_var(
                $_POST['maintenance_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($scheduleId === false) {
                $errors[] = 'The selected maintenance schedule is invalid.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $scheduleStatement = $pdo->prepare(
                        'SELECT maintenance_type, maintenance_date, maintenance_status,
                                tds_reading, remarks
                         FROM maintenance_logs
                         WHERE maintenance_id = :maintenance_id
                         FOR UPDATE'
                    );
                    $scheduleStatement->execute(['maintenance_id' => $scheduleId]);
                    $schedule = $scheduleStatement->fetch();
                    if ($schedule === false) {
                        throw new DomainException('The maintenance schedule no longer exists.');
                    }
                    if (!in_array($schedule['maintenance_status'], ['Scheduled', 'Overdue'], true)) {
                        throw new DomainException('Only a scheduled or overdue record can be marked complete.');
                    }
                    if ($schedule['maintenance_type'] === 'TDS Reading' && $schedule['tds_reading'] === null) {
                        throw new DomainException('Edit this TDS schedule to enter its reading before marking it complete.');
                    }

                    $scheduledDate = date('Y-m-d', strtotime((string) $schedule['maintenance_date']));
                    $completionNote = 'Originally scheduled for ' . $scheduledDate
                        . '; marked complete on ' . $today . '.';
                    $remarks = trim((string) ($schedule['remarks'] ?? ''));
                    $remarks = $remarks === '' ? $completionNote : $remarks . PHP_EOL . $completionNote;
                    $completedAt = (new DateTimeImmutable('now', $stationTimezone))->format('Y-m-d H:i:s');

                    $completeStatement = $pdo->prepare(
                        'UPDATE maintenance_logs
                         SET maintenance_status = :maintenance_status,
                             maintenance_date = :maintenance_date,
                             remarks = :remarks
                         WHERE maintenance_id = :maintenance_id'
                    );
                    $completeStatement->execute([
                        'maintenance_status' => 'Completed',
                        'maintenance_date' => $completedAt,
                        'remarks' => $remarks,
                        'maintenance_id' => $scheduleId,
                    ]);
                    $pdo->commit();
                    maintenance_set_flash('Scheduled maintenance marked complete.');
                    header('Location: ' . app_base_url('modules/maintenance/index.php#maintenance-history'));
                    exit;
                } catch (DomainException $exception) {
                    maintenance_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    maintenance_rollback($pdo);
                    error_log('Maintenance completion failed: ' . $exception->getMessage());
                    $errors[] = 'The maintenance schedule could not be updated. Please try again.';
                }
            }
        } else {
            $errors[] = 'Select a valid maintenance action.';
        }
    }
}

$editingMaintenance = null;
if (isset($_GET['edit'])) {
    $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($editId !== false) {
        $editStatement = $pdo->prepare(
            'SELECT maintenance_id, maintenance_type, maintenance_date, filter_details,
                    uv_lamp_hours, tds_reading, next_maintenance_date,
                    maintenance_status, remarks
             FROM maintenance_logs
             WHERE maintenance_id = :maintenance_id
             LIMIT 1'
        );
        $editStatement->execute(['maintenance_id' => $editId]);
        $editingMaintenance = $editStatement->fetch();
        if ($editingMaintenance !== false) {
            $maintenanceForm = [
                'maintenance_id' => (string) $editingMaintenance['maintenance_id'],
                'maintenance_type' => (string) $editingMaintenance['maintenance_type'],
                'maintenance_date' => date('Y-m-d', strtotime((string) $editingMaintenance['maintenance_date'])),
                'filter_details' => (string) ($editingMaintenance['filter_details'] ?? ''),
                'uv_lamp_hours' => $editingMaintenance['uv_lamp_hours'] === null
                    ? ''
                    : (string) $editingMaintenance['uv_lamp_hours'],
                'tds_reading' => $editingMaintenance['tds_reading'] === null
                    ? ''
                    : (string) $editingMaintenance['tds_reading'],
                'next_maintenance_date' => (string) ($editingMaintenance['next_maintenance_date'] ?? ''),
                'maintenance_status' => $editingMaintenance['maintenance_status'] === 'Completed'
                    ? 'Completed'
                    : 'Scheduled',
                'remarks' => (string) ($editingMaintenance['remarks'] ?? ''),
            ];
        } else {
            $editingMaintenance = null;
        }
    }
}

$newType = isset($_GET['new_type']) && is_string($_GET['new_type'])
    ? $_GET['new_type']
    : '';
if ($editingMaintenance === null && in_array($newType, $maintenanceTypes, true)) {
    $maintenanceForm['maintenance_type'] = $newType;
    $maintenanceForm['maintenance_status'] = 'Completed';
}

$upcomingStatement = $pdo->prepare(
    "SELECT m.maintenance_id, m.maintenance_type, m.maintenance_date,
            m.maintenance_date AS due_date, 'Scheduled' AS schedule_source,
            m.filter_details,
            m.uv_lamp_hours, m.tds_reading, m.next_maintenance_date,
            m.maintenance_status, m.remarks, u.username AS performed_by_name
     FROM maintenance_logs m
     LEFT JOIN users u ON u.user_id = m.performed_by
     WHERE m.maintenance_status = 'Scheduled'
       AND m.maintenance_date >= :today_start
     UNION ALL
     SELECT m.maintenance_id, m.maintenance_type, m.maintenance_date,
            m.next_maintenance_date AS due_date, 'Next due' AS schedule_source,
            m.filter_details,
            m.uv_lamp_hours, m.tds_reading, m.next_maintenance_date,
            m.maintenance_status, m.remarks, u.username AS performed_by_name
     FROM maintenance_logs m
     LEFT JOIN users u ON u.user_id = m.performed_by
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
     ORDER BY due_date, maintenance_id
     LIMIT 30"
);
$upcomingStatement->execute([
    'today_start' => $today . ' 00:00:00',
    'today_date' => $today,
]);
$upcomingSchedules = $upcomingStatement->fetchAll();

$overdueStatement = $pdo->prepare(
    "SELECT m.maintenance_id, m.maintenance_type, m.maintenance_date,
            CASE WHEN m.maintenance_status = 'Completed'
                 THEN m.next_maintenance_date ELSE m.maintenance_date END AS due_date,
            CASE WHEN m.maintenance_status = 'Completed'
                 THEN 'Next due' ELSE 'Scheduled' END AS schedule_source,
            m.filter_details,
            m.uv_lamp_hours, m.tds_reading, m.next_maintenance_date,
            m.maintenance_status, m.remarks, u.username AS performed_by_name
     FROM maintenance_logs m
     LEFT JOIN users u ON u.user_id = m.performed_by
     WHERE m.maintenance_status = 'Overdue'
        OR (m.maintenance_status = 'Scheduled' AND m.maintenance_date < :today_start)
        OR (
            m.maintenance_status = 'Completed'
            AND m.next_maintenance_date < :today_date
            AND NOT EXISTS (
                SELECT 1
                FROM maintenance_logs newer
                WHERE newer.maintenance_status = 'Completed'
                  AND newer.maintenance_type = m.maintenance_type
                  AND (newer.maintenance_date > m.maintenance_date
                       OR (newer.maintenance_date = m.maintenance_date
                           AND newer.maintenance_id > m.maintenance_id))
            )
        )
     ORDER BY due_date, m.maintenance_id
     LIMIT 30"
);
$overdueStatement->execute([
    'today_start' => $today . ' 00:00:00',
    'today_date' => $today,
]);
$overdueSchedules = $overdueStatement->fetchAll();

$completedCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM maintenance_logs WHERE maintenance_status = 'Completed'"
)->fetchColumn();
$historyRows = $pdo->query(
    'SELECT m.maintenance_id, m.maintenance_type, m.maintenance_date, m.filter_details,
            m.uv_lamp_hours, m.tds_reading, m.next_maintenance_date,
            m.maintenance_status, m.remarks, u.username AS performed_by_name
     FROM maintenance_logs m
     LEFT JOIN users u ON u.user_id = m.performed_by
     ORDER BY m.maintenance_date DESC, m.maintenance_id DESC
     LIMIT 50'
)->fetchAll();

$pageTitle = 'Station Maintenance';
$activeMenu = 'maintenance';
require __DIR__ . '/../../includes/header.php';
?>
<section class="maintenance-page" aria-labelledby="maintenance-title">
    <div class="page-heading-row">
        <div>
            <h1 class="page-heading" id="maintenance-title">Station Maintenance</h1>
            <p class="page-description">Schedule and track filter service, UV lamp checks, backwash, and daily water quality readings.</p>
        </div>
        <a class="maintenance-button maintenance-button-secondary" href="#maintenance-form">Add maintenance record</a>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="maintenance-notice maintenance-notice-success" role="status"><?= escape_html($flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="maintenance-notice maintenance-notice-error" role="alert">
            <strong>Maintenance action needs attention</strong>
            <ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <div class="maintenance-summary">
        <article class="maintenance-summary-card">
            <span>Upcoming schedules</span>
            <strong><?= count($upcomingSchedules) ?></strong>
        </article>
        <article class="maintenance-summary-card<?= $overdueSchedules !== [] ? ' is-warning' : '' ?>">
            <span>Overdue</span>
            <strong><?= count($overdueSchedules) ?></strong>
        </article>
        <article class="maintenance-summary-card">
            <span>Completed records</span>
            <strong><?= $completedCount ?></strong>
        </article>
        <article class="maintenance-summary-card">
            <span>History shown</span>
            <strong><?= count($historyRows) ?></strong>
        </article>
    </div>

    <section class="maintenance-panel" id="maintenance-form" aria-labelledby="maintenance-form-title">
        <div class="maintenance-panel-heading">
            <div>
                <h2 id="maintenance-form-title"><?= $maintenanceForm['maintenance_id'] !== '' ? 'Edit maintenance record' : 'Record or schedule maintenance' ?></h2>
                <p>Scheduled entries become overdue when their date passes. Record daily TDS readings as completed entries.</p>
            </div>
            <?php if ($maintenanceForm['maintenance_id'] !== ''): ?>
                <a class="maintenance-clear-link" href="<?= escape_html(app_base_url('modules/maintenance/index.php#maintenance-form')) ?>">Cancel edit</a>
            <?php endif; ?>
        </div>
        <form class="maintenance-form" method="post" action="<?= escape_html(app_base_url('modules/maintenance/index.php#maintenance-form')) ?>">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_maintenance">
            <input type="hidden" name="maintenance_id" value="<?= escape_html($maintenanceForm['maintenance_id']) ?>">
            <div class="maintenance-form-grid">
                <label><span>Maintenance type <i>*</i></span><select name="maintenance_type" required>
                    <?php foreach ($maintenanceTypes as $type): ?>
                        <option value="<?= escape_html($type) ?>"<?= $maintenanceForm['maintenance_type'] === $type ? ' selected' : '' ?>><?= escape_html($type) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label><span>Activity / scheduled date <i>*</i></span><input type="date" name="maintenance_date" required value="<?= escape_html($maintenanceForm['maintenance_date']) ?>"></label>
                <label><span>Status <i>*</i></span><select name="maintenance_status" required>
                    <option value="Scheduled"<?= $maintenanceForm['maintenance_status'] === 'Scheduled' ? ' selected' : '' ?>>Scheduled</option>
                    <option value="Completed"<?= $maintenanceForm['maintenance_status'] === 'Completed' ? ' selected' : '' ?>>Completed</option>
                </select></label>
                <label><span>Next maintenance date</span><input type="date" name="next_maintenance_date" value="<?= escape_html($maintenanceForm['next_maintenance_date']) ?>"></label>
                <label><span>Filter details</span><input type="text" name="filter_details" maxlength="255" value="<?= escape_html($maintenanceForm['filter_details']) ?>" placeholder="Filter stage, model, or replacement notes"></label>
                <label><span>UV lamp hours</span><input type="number" name="uv_lamp_hours" min="0" max="2147483647" step="1" value="<?= escape_html($maintenanceForm['uv_lamp_hours']) ?>" placeholder="Optional whole hours"></label>
                <label><span>TDS reading (ppm)</span><input type="number" name="tds_reading" min="0" max="999999.99" step="0.01" value="<?= escape_html($maintenanceForm['tds_reading']) ?>" placeholder="Required for completed TDS readings"></label>
                <label class="maintenance-form-wide"><span>Remarks</span><textarea name="remarks" rows="3" maxlength="5000"><?= escape_html($maintenanceForm['remarks']) ?></textarea></label>
            </div>
            <div class="maintenance-form-actions">
                <button class="maintenance-button" type="submit"><?= $maintenanceForm['maintenance_id'] !== '' ? 'Save maintenance record' : 'Save maintenance record' ?></button>
                <span>Completed TDS readings require a recorded value. Overdue is calculated from scheduled dates.</span>
            </div>
        </form>
    </section>

    <section class="maintenance-panel" id="upcoming-maintenance" aria-labelledby="upcoming-title">
        <div class="maintenance-panel-heading">
            <div><h2 id="upcoming-title">Upcoming maintenance schedules</h2><p>Scheduled work and next-service dates due today or later.</p></div>
        </div>
        <div class="maintenance-table-wrap">
            <table class="maintenance-table">
                <thead><tr><th>Due date</th><th>Maintenance</th><th>Details</th><th>Recorded by</th><th>Action</th></tr></thead>
                <tbody>
                    <?php if ($upcomingSchedules === []): ?>
                        <tr><td class="maintenance-empty" colspan="5">There are no upcoming maintenance schedules.</td></tr>
                    <?php else: ?>
                        <?php foreach ($upcomingSchedules as $schedule): ?>
                            <tr>
                                <td><?= escape_html(date('M j, Y', strtotime((string) $schedule['due_date']))) ?></td>
                                <td><strong><?= escape_html($schedule['maintenance_type']) ?></strong><span class="maintenance-status<?= $schedule['schedule_source'] === 'Next due' ? ' is-next' : ' is-scheduled' ?>"><?= escape_html($schedule['schedule_source']) ?></span></td>
                                <td><?= escape_html((string) ($schedule['filter_details'] ?: $schedule['remarks'] ?: '—')) ?></td>
                                <td><?= escape_html((string) ($schedule['performed_by_name'] ?? 'User unavailable')) ?></td>
                                <td class="maintenance-actions">
                                    <?php if ($schedule['schedule_source'] === 'Scheduled'): ?>
                                        <a class="maintenance-link" href="<?= escape_html(app_base_url('modules/maintenance/index.php?edit=' . (int) $schedule['maintenance_id'] . '#maintenance-form')) ?>">Edit</a>
                                        <form method="post" action="<?= escape_html(app_base_url('modules/maintenance/index.php#upcoming-maintenance')) ?>" data-confirm="Mark this scheduled maintenance as completed?">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="complete_schedule">
                                            <input type="hidden" name="maintenance_id" value="<?= (int) $schedule['maintenance_id'] ?>">
                                            <button class="maintenance-link-button" type="submit">Mark complete</button>
                                        </form>
                                    <?php else: ?>
                                        <a class="maintenance-link" href="<?= escape_html(app_base_url('modules/maintenance/index.php?new_type=' . rawurlencode((string) $schedule['maintenance_type']) . '#maintenance-form')) ?>">Record service</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="maintenance-panel" id="overdue-maintenance" aria-labelledby="overdue-title">
        <div class="maintenance-panel-heading">
            <div><h2 id="overdue-title">Overdue maintenance</h2><p>Scheduled work or next-service dates whose due date has passed.</p></div>
            <?php if ($overdueSchedules !== []): ?><span class="maintenance-alert-count"><?= count($overdueSchedules) ?> overdue</span><?php endif; ?>
        </div>
        <div class="maintenance-table-wrap">
            <table class="maintenance-table">
                <thead><tr><th>Due date</th><th>Maintenance</th><th>Details</th><th>Action</th></tr></thead>
                <tbody>
                    <?php if ($overdueSchedules === []): ?>
                        <tr><td class="maintenance-empty" colspan="4">No overdue maintenance schedules.</td></tr>
                    <?php else: ?>
                        <?php foreach ($overdueSchedules as $schedule): ?>
                            <tr>
                                <td><?= escape_html(date('M j, Y', strtotime((string) $schedule['due_date']))) ?></td>
                                <td><strong><?= escape_html($schedule['maintenance_type']) ?></strong><span class="maintenance-status is-overdue">Overdue - <?= escape_html($schedule['schedule_source']) ?></span></td>
                                <td><?= escape_html((string) ($schedule['filter_details'] ?: $schedule['remarks'] ?: '—')) ?></td>
                                <td class="maintenance-actions">
                                    <?php if ($schedule['schedule_source'] === 'Scheduled'): ?>
                                        <a class="maintenance-link" href="<?= escape_html(app_base_url('modules/maintenance/index.php?edit=' . (int) $schedule['maintenance_id'] . '#maintenance-form')) ?>">Edit</a>
                                        <form method="post" action="<?= escape_html(app_base_url('modules/maintenance/index.php#overdue-maintenance')) ?>" data-confirm="Mark this overdue maintenance as completed?">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="complete_schedule">
                                            <input type="hidden" name="maintenance_id" value="<?= (int) $schedule['maintenance_id'] ?>">
                                            <button class="maintenance-link-button" type="submit">Mark complete</button>
                                        </form>
                                    <?php else: ?>
                                        <a class="maintenance-link" href="<?= escape_html(app_base_url('modules/maintenance/index.php?new_type=' . rawurlencode((string) $schedule['maintenance_type']) . '#maintenance-form')) ?>">Record service</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="maintenance-panel" id="maintenance-history" aria-labelledby="maintenance-history-title">
        <div class="maintenance-panel-heading">
            <div><h2 id="maintenance-history-title">Maintenance history</h2><p>Most recent 50 service, schedule, and water quality records.</p></div>
        </div>
        <div class="maintenance-table-wrap">
            <table class="maintenance-table">
                <thead><tr><th>Date</th><th>Maintenance</th><th>Filter details</th><th>UV hours</th><th>TDS (ppm)</th><th>Next date</th><th>Status</th><th>Performed by / remarks</th><th>Action</th></tr></thead>
                <tbody>
                    <?php if ($historyRows === []): ?>
                        <tr><td class="maintenance-empty" colspan="9">No maintenance history is available.</td></tr>
                    <?php else: ?>
                        <?php foreach ($historyRows as $record): ?>
                            <?php
                            $isOverdue = $record['maintenance_status'] === 'Overdue'
                                || ($record['maintenance_status'] === 'Scheduled'
                                    && strtotime((string) $record['maintenance_date']) < strtotime($today . ' 00:00:00'));
                            $displayStatus = $isOverdue ? 'Overdue' : (string) $record['maintenance_status'];
                            ?>
                            <tr>
                                <td><?= escape_html(date('M j, Y', strtotime((string) $record['maintenance_date']))) ?></td>
                                <td><strong><?= escape_html($record['maintenance_type']) ?></strong></td>
                                <td><?= escape_html((string) ($record['filter_details'] ?? '—')) ?></td>
                                <td><?= $record['uv_lamp_hours'] !== null ? number_format((int) $record['uv_lamp_hours']) : '—' ?></td>
                                <td><?= $record['tds_reading'] !== null ? number_format((float) $record['tds_reading'], 2) : '—' ?></td>
                                <td><?= $record['next_maintenance_date'] !== null ? escape_html(date('M j, Y', strtotime((string) $record['next_maintenance_date']))) : '—' ?></td>
                                <td><span class="maintenance-status<?= $displayStatus === 'Overdue' ? ' is-overdue' : ($displayStatus === 'Completed' ? ' is-completed' : ' is-scheduled') ?>"><?= escape_html($displayStatus) ?></span></td>
                                <td><?= escape_html((string) ($record['performed_by_name'] ?? 'User unavailable')) ?><small><?= escape_html((string) ($record['remarks'] ?? '')) ?></small></td>
                                <td><a class="maintenance-link" href="<?= escape_html(app_base_url('modules/maintenance/index.php?edit=' . (int) $record['maintenance_id'] . '#maintenance-form')) ?>">Edit</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
