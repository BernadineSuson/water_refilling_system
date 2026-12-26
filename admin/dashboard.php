<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('Owner/Admin');

$pageTitle = 'Admin Dashboard';
require __DIR__ . '/../includes/dashboard.php';