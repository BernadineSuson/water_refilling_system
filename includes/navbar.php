<?php

declare(strict_types=1);

$displayName = (string) ($user['display_name'] ?? $user['username'] ?? 'User');
$roleName = (string) ($user['role_name'] ?? '');
?>
<header class="topbar">
    <div class="topbar-left">
        <button
            class="sidebar-toggle"
            type="button"
            data-sidebar-toggle
            aria-controls="app-sidebar"
            aria-expanded="false"
            aria-label="Toggle navigation"
        >
            <span></span><span></span><span></span>
        </button>
        <div class="topbar-heading">
            <span class="topbar-overline">Water station</span>
            <strong><?= escape_html($pageTitle) ?></strong>
        </div>
    </div>

    <div class="topbar-user">
        <span class="user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($displayName, 0, 1))) ?></span>
        <span class="user-copy">
            <strong><?= escape_html($displayName) ?></strong>
            <small><?= escape_html($roleName) ?></small>
        </span>
        <form class="logout-form" method="post" action="<?= escape_html(app_base_url('auth/logout.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <button class="logout-button" type="submit" title="Sign out">Sign out</button>
        </form>
    </div>
</header>