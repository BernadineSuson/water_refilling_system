<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('Owner/Admin');

$pageTitle = 'Admin Dashboard';
$activeMenu = 'dashboard';
require __DIR__ . '/../includes/header.php';
?>
<section aria-labelledby="dashboard-title">
    <h1 class="page-heading" id="dashboard-title">Welcome to your dashboard</h1>
    <p class="page-description">Manage station operations, customers, deliveries, and records from one place.</p>
    <div class="welcome-card">
        <p>Your management workspace is ready. Choose a section from the navigation menu to continue.</p>
    </div>
</section>
<?php
require __DIR__ . '/../includes/footer.php';