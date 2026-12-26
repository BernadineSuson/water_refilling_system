<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('Station Cashier');

$pageTitle = 'Cashier Dashboard';
require __DIR__ . '/../includes/dashboard.php';