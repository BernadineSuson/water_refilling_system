<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$user = current_user();
if ($user !== null) {
    redirect_to_role_dashboard((string) ($user['role_name'] ?? ''));
}

require_once __DIR__ . '/../config/database.php';

$errorMessage = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = $_POST['password'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? null;

    if (!valid_csrf_token($submittedToken)) {
        http_response_code(400);
        $errorMessage = 'Your session expired. Refresh the page and try again.';
    } elseif ($username === '' || !is_string($password) || $password === '') {
        $errorMessage = 'Enter your username and password.';
    } else {
        try {
            $statement = $pdo->prepare(
                'SELECT users.user_id, users.username, users.password_hash, users.role_id, roles.role_name,
                        COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', employees.first_name, employees.last_name)), \'\'), users.username) AS display_name
                 FROM users
                 INNER JOIN roles ON roles.role_id = users.role_id
                 LEFT JOIN employees ON employees.employee_id = users.employee_id
                 WHERE users.username = :username
                   AND users.account_status = :account_status
                 LIMIT 1'
            );
            $statement->execute([
                'username' => $username,
                'account_status' => 'Active',
            ]);
            $account = $statement->fetch();
        } catch (PDOException $exception) {
            error_log('Login database query failed: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Login is temporarily unavailable. Please try again later.';
            $account = false;
        }

        if ($account !== false && password_verify($password, $account['password_hash'])) {
            $dashboard = role_dashboard($account['role_name']);

            if ($dashboard === null) {
                error_log('Login denied for user with unmapped role ID ' . $account['role_id']);
                $errorMessage = 'This account is not configured for system access.';
            } else {
                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'user_id' => (int) $account['user_id'],
                    'username' => $account['username'],
                    'display_name' => $account['display_name'],
                    'role_id' => (int) $account['role_id'],
                    'role_name' => $account['role_name'],
                ];
                unset($_SESSION['csrf_token']);
                csrf_token();
                redirect_to_role_dashboard($account['role_name']);
            }
        } elseif ($account !== false) {
            $errorMessage = 'Invalid username or password.';
        } elseif ($errorMessage === '') {
            $errorMessage = 'Invalid username or password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In | Water Refilling System</title>
    <link rel="stylesheet" href="<?= escape_html(app_base_url('assets/css/auth.css')) ?>">
    <script src="<?= escape_html(app_base_url('assets/js/app.js')) ?>" defer></script>
</head>
<body>
    <main class="login-card">
        <div class="brand-mark" aria-hidden="true">W</div>
        <p class="eyebrow">Water Refilling Station</p>
        <h1>Sign in to your account</h1>
        <p class="intro">Use your assigned username and password to continue.</p>

        <?php if (isset($_GET['logged_out'])): ?>
            <p class="notice notice-success" role="status">You have been signed out.</p>
        <?php endif; ?>

        <?php if ($errorMessage !== ''): ?>
            <p class="notice notice-error" role="alert"><?= escape_html($errorMessage) ?></p>
        <?php endif; ?>

        <form method="post" action="<?= escape_html(app_base_url('auth/login.php')) ?>" autocomplete="on">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">

            <label for="username">Username</label>
            <input
                id="username"
                name="username"
                type="text"
                value="<?= escape_html($username) ?>"
                maxlength="80"
                autocomplete="username"
                required
                autofocus
            >

            <label for="password">Password</label>
            <div class="password-field">
                <input
                    id="password"
                    name="password"
                    type="password"
                    autocomplete="current-password"
                    required
                >
                <button class="password-toggle" type="button" data-password-toggle aria-label="Show password">
                    Show
                </button>
            </div>

            <button class="submit-button" type="submit">Sign in</button>
        </form>
    </main>
</body>
</html>