<?php

declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function app_base_url(string $path = ''): string
{
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $projectRoot = realpath(dirname(__DIR__));

    if ($documentRoot === false || $projectRoot === false) {
        $basePath = '';
    } else {
        $rootPrefix = rtrim(str_replace('\\', '/', $documentRoot), '/');
        $projectPath = str_replace('\\', '/', $projectRoot);
        $basePath = stripos($projectPath, $rootPrefix) === 0
            ? substr($projectPath, strlen($rootPrefix))
            : '';
        $basePath = '/' . trim($basePath, '/');
        $basePath = $basePath === '/' ? '' : $basePath;
    }

    return $basePath . ($path === '' ? '' : '/' . ltrim($path, '/'));
}

function current_user(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user'])
        ? $_SESSION['user']
        : null;
}

function role_dashboard(string $roleName): ?string
{
    $dashboards = [
        'Owner/Admin' => 'admin/dashboard.php',
        'Station Cashier' => 'cashier/dashboard.php',
        'Delivery Rider' => 'rider/dashboard.php',
        'Station Helper' => 'helper/dashboard.php',
    ];

    return $dashboards[$roleName] ?? null;
}

function redirect_to_role_dashboard(string $roleName): void
{
    $dashboard = role_dashboard($roleName);

    if ($dashboard === null) {
        http_response_code(403);
        exit('Your account does not have an assigned dashboard.');
    }

    header('Location: ' . app_base_url($dashboard));
    exit;
}

function require_any_role(array $roleNames): void
{
    $allowedRoles = array_values(array_unique(array_filter(
        $roleNames,
        static function ($roleName): bool {
            return is_string($roleName) && $roleName !== '';
        }
    )));
    if ($allowedRoles === []) {
        http_response_code(403);
        exit('No roles are authorized for this page.');
    }

    $user = current_user();

    if ($user === null) {
        header('Location: ' . app_base_url('auth/login.php'));
        exit;
    }

    global $pdo;
    require_once __DIR__ . '/../config/database.php';

    $statement = $pdo->prepare(
        'SELECT u.user_id, u.role_id, u.username, u.account_status, r.role_name,
                COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', e.first_name, e.last_name)), \'\'), u.username) AS display_name
         FROM users u
         INNER JOIN roles r ON r.role_id = u.role_id
         LEFT JOIN employees e ON e.employee_id = u.employee_id
         WHERE u.user_id = :user_id
         LIMIT 1'
    );
    $statement->execute(['user_id' => (int) ($user['user_id'] ?? 0)]);
    $account = $statement->fetch();

    if ($account === false || $account['account_status'] !== 'Active') {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: ' . app_base_url('auth/login.php'));
        exit;
    }

    $_SESSION['user'] = [
        'user_id' => (int) $account['user_id'],
        'username' => $account['username'],
        'display_name' => $account['display_name'],
        'role_id' => (int) $account['role_id'],
        'role_name' => $account['role_name'],
    ];

    if (!in_array($account['role_name'], $allowedRoles, true)) {
        redirect_to_role_dashboard($account['role_name']);
    }
}

function require_role(string $roleName): void
{
    require_any_role([$roleName]);
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function valid_csrf_token($submittedToken): bool
{
    return is_string($submittedToken)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submittedToken);
}

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}