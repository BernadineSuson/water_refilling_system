<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid or expired request. Sign out from the application page.');
}

$_SESSION = [];
$cookieParameters = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires' => time() - 42000,
    'path' => $cookieParameters['path'],
    'domain' => $cookieParameters['domain'],
    'secure' => $cookieParameters['secure'],
    'httponly' => $cookieParameters['httponly'],
    'samesite' => $cookieParameters['samesite'] ?? 'Lax',
]);
session_destroy();

header('Location: ' . app_base_url('auth/login.php?logged_out=1'));
exit;