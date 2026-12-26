<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = current_user();
if ($user !== null) {
    redirect_to_role_dashboard((string) ($user['role_name'] ?? ''));
}

header('Location: ' . app_base_url('auth/login.php'));
exit;