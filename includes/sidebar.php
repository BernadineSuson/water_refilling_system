<?php

declare(strict_types=1);

$navigationItems = [
    ['key' => 'dashboard', 'label' => 'Dashboard', 'path' => 'admin/dashboard.php', 'icon' => 'DB'],
    ['key' => 'users', 'label' => 'User Management', 'path' => 'modules/users/index.php', 'icon' => 'US'],
    ['key' => 'customers', 'label' => 'Customers', 'path' => 'modules/customers/index.php', 'icon' => 'CU'],
    ['key' => 'refill-radar', 'label' => 'Refill Due Radar', 'path' => 'modules/refill-radar/index.php', 'icon' => 'RR'],
    ['key' => 'delivery-zones', 'label' => 'Delivery Zones', 'path' => 'modules/delivery-zones/index.php', 'icon' => 'DZ'],
    ['key' => 'products', 'label' => 'Products', 'path' => 'modules/products/index.php', 'icon' => 'PR'],
    ['key' => 'containers', 'label' => 'Containers & Deposits', 'path' => 'modules/containers/index.php', 'icon' => 'CT'],
    ['key' => 'inventory', 'label' => 'Consumables Inventory', 'path' => 'modules/inventory/index.php', 'icon' => 'IN'],
    ['key' => 'maintenance', 'label' => 'Maintenance', 'path' => 'modules/maintenance/index.php', 'icon' => 'MT'],
    ['key' => 'orders', 'label' => 'Orders', 'path' => 'modules/orders/index.php', 'icon' => 'OR'],
    ['key' => 'deliveries', 'label' => 'Delivery Trips', 'path' => 'modules/deliveries/index.php', 'icon' => 'DT'],
    ['key' => 'payments', 'label' => 'Payments', 'path' => 'modules/payments/index.php', 'icon' => 'PY'],
    ['key' => 'expenses', 'label' => 'Expenses', 'path' => 'modules/expenses/index.php', 'icon' => 'EX'],
    ['key' => 'remittances', 'label' => 'Shift Remittances', 'path' => 'modules/remittances/index.php', 'icon' => 'SR'],
    ['key' => 'financials', 'label' => 'Financial Transactions', 'path' => 'modules/financials/index.php', 'icon' => 'FT'],
    ['key' => 'notifications', 'label' => 'Notifications', 'path' => 'modules/notifications/index.php', 'icon' => 'NO'],
    ['key' => 'reports', 'label' => 'Reports', 'path' => 'modules/reports/index.php', 'icon' => 'RE'],
    ['key' => 'audit', 'label' => 'Audit Logs', 'path' => 'modules/audit/index.php', 'icon' => 'AL'],
];

$currentPath = trim(str_replace('\\', '/', (string) (parse_url($_SERVER['PHP_SELF'] ?? '', PHP_URL_PATH) ?? '')), '/');
?>
<aside class="sidebar" id="app-sidebar" aria-label="Main navigation">
    <a class="sidebar-brand" href="<?= escape_html(app_base_url('admin/dashboard.php')) ?>">
        <span class="brand-icon" aria-hidden="true">W</span>
        <span class="brand-copy">
            <strong>ClearFlow</strong>
            <small>Station management</small>
        </span>
    </a>

    <div class="sidebar-section-label">Workspace</div>
    <nav class="sidebar-nav">
        <?php foreach ($navigationItems as $item): ?>
            <?php
            $isActive = $activeMenu !== ''
                ? $activeMenu === $item['key']
                : str_ends_with($currentPath, $item['path']);
            ?>
            <a
                class="nav-link<?= $isActive ? ' is-active' : '' ?>"
                href="<?= escape_html(app_base_url($item['path'])) ?>"
                <?= $isActive ? 'aria-current="page"' : '' ?>
                title="<?= escape_html($item['label']) ?>"
            >
                <span class="nav-icon" aria-hidden="true"><?= escape_html($item['icon']) ?></span>
                <span class="nav-label"><?= escape_html($item['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-bottom">
        <span class="status-dot" aria-hidden="true"></span>
        <span class="nav-label">Station operations</span>
    </div>
</aside>
<button class="sidebar-backdrop" type="button" data-sidebar-close aria-label="Close navigation"></button>
