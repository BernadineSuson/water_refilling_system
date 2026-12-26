<?php

declare(strict_types=1);

$user = current_user();
$pageTitle = isset($pageTitle) ? (string) $pageTitle : 'Dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= escape_html($pageTitle) ?> | Water Refilling System</title>
    <link rel="stylesheet" href="<?= escape_html(app_base_url('assets/css/auth.css')) ?>">
</head>
<body>
    <main class="login-card">
        <p class="eyebrow"><?= escape_html((string) ($user['role_name'] ?? '')) ?></p>
        <h1><?= escape_html($pageTitle) ?></h1>
        <p class="intro">Signed in as <?= escape_html((string) ($user['username'] ?? '')) ?>.</p>
        <form method="post" action="<?= escape_html(app_base_url('auth/logout.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <button class="submit-button" type="submit">Sign out</button>
        </form>
    </main>
</body>
</html>
