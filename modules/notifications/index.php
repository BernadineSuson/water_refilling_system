<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_any_role(['Owner/Admin', 'Station Cashier', 'Delivery Rider', 'Station Helper']);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/system-notifications.php';

function notifications_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function notifications_format_datetime(string $value): string
{
    return (new DateTimeImmutable($value, new DateTimeZone('Asia/Manila')))->format('M j, Y g:i A');
}

$userId = (int) (current_user()['user_id'] ?? 0);
$errors = [];
$flashMessage = isset($_SESSION['notifications_flash']) && is_string($_SESSION['notifications_flash'])
    ? $_SESSION['notifications_flash']
    : '';
unset($_SESSION['notifications_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = notifications_input($_POST, 'action');
        if ($action === 'generate_alerts') {
            try {
                $generatedCount = system_notifications_generate(
                    $pdo,
                    new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'))
                );
                $_SESSION['notifications_flash'] = $generatedCount > 0
                    ? $generatedCount . ' new system notification(s) generated for active accounts.'
                    : 'No new system alerts were found. Existing alerts are generated at most once per event each day.';
                header('Location: ' . app_base_url('modules/notifications/index.php'));
                exit;
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('System notification generation failed: ' . $exception->getMessage());
                $errors[] = 'System alerts could not be generated. Please try again.';
            }
        } elseif ($action === 'mark_read') {
            $notificationId = filter_var(
                $_POST['notification_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($notificationId === false) {
                $errors[] = 'Select a valid notification.';
            } else {
                $updateStatement = $pdo->prepare(
                    'UPDATE notifications
                     SET is_read = 1
                     WHERE notification_id = :notification_id
                       AND user_id = :user_id
                       AND is_read = 0'
                );
                $updateStatement->execute([
                    'notification_id' => (int) $notificationId,
                    'user_id' => $userId,
                ]);
                $_SESSION['notifications_flash'] = $updateStatement->rowCount() === 1
                    ? 'Notification marked as read.'
                    : 'That notification is already read or is not available to your account.';
                header('Location: ' . app_base_url('modules/notifications/index.php'));
                exit;
            }
        } elseif ($action === 'mark_all_read') {
            $updateStatement = $pdo->prepare(
                'UPDATE notifications
                 SET is_read = 1
                 WHERE user_id = :user_id AND is_read = 0'
            );
            $updateStatement->execute(['user_id' => $userId]);
            $_SESSION['notifications_flash'] = $updateStatement->rowCount() . ' notification(s) marked as read.';
            header('Location: ' . app_base_url('modules/notifications/index.php'));
            exit;
        } else {
            http_response_code(400);
            $errors[] = 'Select a valid notification action.';
        }
    }
}

$filter = notifications_input($_GET, 'filter');
if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}
$search = notifications_input($_GET, 'q');
$where = ['n.user_id = :user_id'];
$parameters = ['user_id' => $userId];
if ($filter === 'unread') {
    $where[] = 'n.is_read = 0';
} elseif ($filter === 'read') {
    $where[] = 'n.is_read = 1';
}
if ($search !== '') {
    $where[] = '(n.title LIKE :title_search OR n.message LIKE :message_search OR n.notification_type LIKE :type_search)';
    $parameters['title_search'] = '%' . $search . '%';
    $parameters['message_search'] = '%' . $search . '%';
    $parameters['type_search'] = '%' . $search . '%';
}

$countsStatement = $pdo->prepare(
    'SELECT COUNT(*) AS total_count,
            COALESCE(SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END), 0) AS unread_count
     FROM notifications
     WHERE user_id = :user_id'
);
$countsStatement->execute(['user_id' => $userId]);
$notificationCounts = $countsStatement->fetch(PDO::FETCH_ASSOC) ?: [];
$notificationStatement = $pdo->prepare(
    'SELECT n.notification_id, n.notification_type, n.title, n.message,
            n.related_table, n.related_id, n.is_read, n.created_at
     FROM notifications n
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY n.created_at DESC, n.notification_id DESC
     LIMIT 100'
);
$notificationStatement->execute($parameters);
$notifications = $notificationStatement->fetchAll(PDO::FETCH_ASSOC);

$filterLabels = ['all' => 'All', 'unread' => 'Unread', 'read' => 'Read'];
$pageTitle = 'Notifications';
$activeMenu = 'notifications';
require __DIR__ . '/../../includes/header.php';
?>
<section class="notice-page" aria-labelledby="notifications-title">
    <div class="page-heading-row notice-heading">
        <div>
            <h1 class="page-heading" id="notifications-title">Notifications</h1>
            <p class="page-description">System alerts and staff reminders for your account.</p>
        </div>
        <div class="notice-heading-actions">
            <form method="post" action="<?= escape_html(app_base_url('modules/notifications/index.php')) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="generate_alerts">
                <button class="notice-button" type="submit">Check for system alerts</button>
            </form>
            <?php if ((int) ($notificationCounts['unread_count'] ?? 0) > 0): ?>
                <form method="post" action="<?= escape_html(app_base_url('modules/notifications/index.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <input type="hidden" name="action" value="mark_all_read">
                    <button class="notice-button notice-button-secondary" type="submit">Mark all read</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="notice-message notice-message-success" role="status"><?= escape_html($flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="notice-message notice-message-error" role="alert">
            <?php foreach ($errors as $error): ?><p><?= escape_html($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="notice-summary">
        <article><span>Total notifications</span><strong><?= number_format((int) ($notificationCounts['total_count'] ?? 0)) ?></strong></article>
        <article><span>Unread</span><strong><?= number_format((int) ($notificationCounts['unread_count'] ?? 0)) ?></strong></article>
    </div>

    <form class="notice-filter" method="get" action="<?= escape_html(app_base_url('modules/notifications/index.php')) ?>">
        <label>
            <span>Search notifications</span>
            <input type="search" name="q" value="<?= escape_html($search) ?>" placeholder="Search title or message">
        </label>
        <label>
            <span>Show</span>
            <select name="filter">
                <?php foreach ($filterLabels as $key => $label): ?>
                    <option value="<?= escape_html($key) ?>"<?= $filter === $key ? ' selected' : '' ?>><?= escape_html($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="notice-button" type="submit">Apply</button>
    </form>

    <?php if ($notifications === []): ?>
        <div class="notice-empty">
            <strong>No notifications found</strong>
            <p>Use “Check for system alerts” to generate current low-stock, overdue-gallon, maintenance, and refill alerts.</p>
        </div>
    <?php else: ?>
        <div class="notice-list">
            <?php foreach ($notifications as $notification): ?>
                <article class="notice-card<?= (int) $notification['is_read'] === 0 ? ' is-unread' : '' ?>">
                    <div class="notice-card-top">
                        <span class="notice-type"><?= escape_html((string) $notification['notification_type']) ?></span>
                        <time datetime="<?= escape_html((string) $notification['created_at']) ?>">
                            <?= escape_html(notifications_format_datetime((string) $notification['created_at'])) ?>
                        </time>
                    </div>
                    <div class="notice-card-content">
                        <h2><?= escape_html((string) $notification['title']) ?></h2>
                        <p><?= nl2br(escape_html((string) $notification['message'])) ?></p>
                        <?php if ($notification['related_table'] !== null): ?>
                            <small class="notice-related">
                                Related record: <?= escape_html((string) $notification['related_table']) ?>
                                <?= $notification['related_id'] === null ? '' : '#' . (int) $notification['related_id'] ?>
                            </small>
                        <?php endif; ?>
                    </div>
                    <?php if ((int) $notification['is_read'] === 0): ?>
                        <form method="post" action="<?= escape_html(app_base_url('modules/notifications/index.php')) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                            <input type="hidden" name="action" value="mark_read">
                            <input type="hidden" name="notification_id" value="<?= (int) $notification['notification_id'] ?>">
                            <button class="notice-read-button" type="submit">Mark as read</button>
                        </form>
                    <?php else: ?>
                        <span class="notice-read-label">Read</span>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="notice-limit-note">Showing the latest <?= number_format(count($notifications)) ?> matching notification(s).</p>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
