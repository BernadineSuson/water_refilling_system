<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/audit-log.php';

$errors = [];
$flashMessage = $_SESSION['consumables_flash'] ?? '';
unset($_SESSION['consumables_flash']);
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$today = date('Y-m-d');

$consumableForm = [
    'consumable_id' => '',
    'consumable_name' => '',
    'unit' => 'piece',
    'minimum_stock_level' => '0.00',
];
$purchaseForm = [
    'consumable_id' => '',
    'supplier_id' => '',
    'purchase_date' => $today,
    'quantity' => '',
    'unit_cost' => '0.00',
    'batch_number' => '',
    'remarks' => '',
];
$usageForm = [
    'consumable_id' => '',
    'usage_date' => $today,
    'expected_usage' => '0',
    'actual_usage' => '',
    'remarks' => '',
];

function consumables_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function consumables_set_flash(string $message): void
{
    $_SESSION['consumables_flash'] = $message;
}

function consumables_valid_decimal(string $value, int $wholeDigits, bool $allowZero = true): bool
{
    if (preg_match('/^\d{1,' . $wholeDigits . '}(?:\.\d{1,2})?$/', $value) !== 1) {
        return false;
    }

    $number = (float) $value;
    return $number <= 9999999999.99 && ($allowZero || $number > 0);
}

function consumables_valid_date(string $value, string $latestDate): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false
        && $date->format('Y-m-d') === $value
        && $value <= $latestDate;
}

function consumables_rollback(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = consumables_input($_POST, 'action');

        if ($action === 'save_consumable') {
            foreach (array_keys($consumableForm) as $field) {
                $consumableForm[$field] = consumables_input($_POST, $field);
            }

            $consumableId = null;
            if ($consumableForm['consumable_id'] !== '') {
                $validId = filter_var(
                    $consumableForm['consumable_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validId === false) {
                    $errors[] = 'The selected consumable is invalid.';
                } else {
                    $consumableId = (int) $validId;
                }
            }

            if ($consumableForm['consumable_name'] === ''
                || strlen($consumableForm['consumable_name']) > 150
            ) {
                $errors[] = 'Consumable name is required and must be 150 characters or fewer.';
            }
            if ($consumableForm['unit'] === '' || strlen($consumableForm['unit']) > 30) {
                $errors[] = 'Unit is required and must be 30 characters or fewer.';
            }
            if (!consumables_valid_decimal($consumableForm['minimum_stock_level'], 10)) {
                $errors[] = 'Minimum stock must be a non-negative quantity with up to 10 whole digits and 2 decimals.';
            }

            $existingConsumable = null;
            if ($consumableId !== null) {
                $existingStatement = $pdo->prepare(
                    'SELECT consumable_id
                     FROM consumables_inventory
                     WHERE consumable_id = :consumable_id
                     LIMIT 1'
                );
                $existingStatement->execute(['consumable_id' => $consumableId]);
                $existingConsumable = $existingStatement->fetchColumn();
                if ($existingConsumable === false) {
                    $errors[] = 'The selected consumable no longer exists.';
                }
            }

            if ($consumableForm['consumable_name'] !== '') {
                $duplicateSql = 'SELECT consumable_id FROM consumables_inventory WHERE consumable_name = :name';
                $duplicateParameters = ['name' => $consumableForm['consumable_name']];
                if ($consumableId !== null) {
                    $duplicateSql .= ' AND consumable_id <> :consumable_id';
                    $duplicateParameters['consumable_id'] = $consumableId;
                }
                $duplicateStatement = $pdo->prepare($duplicateSql . ' LIMIT 1');
                $duplicateStatement->execute($duplicateParameters);
                if ($duplicateStatement->fetchColumn() !== false) {
                    $errors[] = 'A consumable with that name already exists.';
                }
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    if ($consumableId === null) {
                        $saveStatement = $pdo->prepare(
                            'INSERT INTO consumables_inventory
                                (consumable_name, unit, current_stock, minimum_stock_level)
                             VALUES
                                (:consumable_name, :unit, 0, :minimum_stock_level)'
                        );
                        $saveStatement->execute([
                            'consumable_name' => $consumableForm['consumable_name'],
                            'unit' => $consumableForm['unit'],
                            'minimum_stock_level' => $consumableForm['minimum_stock_level'],
                        ]);
                        $savedConsumableId = (int) $pdo->lastInsertId();
                        audit_log_record(
                            $pdo,
                            'Consumable Created',
                            'Created consumable record ' . $consumableForm['consumable_name'] . '.',
                            'consumables_inventory',
                            $savedConsumableId,
                            null,
                            [
                                'consumable_name' => $consumableForm['consumable_name'],
                                'unit' => $consumableForm['unit'],
                                'current_stock' => 0,
                                'minimum_stock_level' => $consumableForm['minimum_stock_level'],
                            ]
                        );
                        $message = 'Consumable added. Record a purchase to add stock.';
                    } else {
                        $previousStatement = $pdo->prepare(
                            'SELECT consumable_name, unit, current_stock, minimum_stock_level
                             FROM consumables_inventory
                             WHERE consumable_id = :consumable_id
                             FOR UPDATE'
                        );
                        $previousStatement->execute(['consumable_id' => $consumableId]);
                        $previousConsumable = $previousStatement->fetch(PDO::FETCH_ASSOC);
                        if ($previousConsumable === false) {
                            throw new DomainException('The selected consumable no longer exists.');
                        }
                        $saveStatement = $pdo->prepare(
                            'UPDATE consumables_inventory
                             SET consumable_name = :consumable_name,
                                 unit = :unit,
                                 minimum_stock_level = :minimum_stock_level
                             WHERE consumable_id = :consumable_id'
                        );
                        $saveStatement->execute([
                            'consumable_name' => $consumableForm['consumable_name'],
                            'unit' => $consumableForm['unit'],
                            'minimum_stock_level' => $consumableForm['minimum_stock_level'],
                            'consumable_id' => $consumableId,
                        ]);
                        audit_log_record(
                            $pdo,
                            'Consumable Updated',
                            'Updated consumable information for ' . $consumableForm['consumable_name'] . '.',
                            'consumables_inventory',
                            $consumableId,
                            $previousConsumable,
                            [
                                'consumable_name' => $consumableForm['consumable_name'],
                                'unit' => $consumableForm['unit'],
                                'current_stock' => $previousConsumable['current_stock'],
                                'minimum_stock_level' => $consumableForm['minimum_stock_level'],
                            ]
                        );
                        $message = 'Consumable details updated.';
                    }

                    $pdo->commit();
                    consumables_set_flash($message);
                    header('Location: ' . app_base_url('modules/inventory/index.php#inventory-list'));
                    exit;
                } catch (DomainException $exception) {
                    consumables_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    consumables_rollback($pdo);
                    error_log('Consumables save failed: ' . $exception->getMessage());
                    $errors[] = 'The consumable could not be saved. Check that its name is unique and try again.';
                }
            }
        } elseif ($action === 'record_purchase') {
            foreach (array_keys($purchaseForm) as $field) {
                $purchaseForm[$field] = consumables_input($_POST, $field);
            }

            $consumableId = filter_var(
                $purchaseForm['consumable_id'],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $supplierId = null;
            if ($purchaseForm['supplier_id'] !== '') {
                $supplierId = filter_var(
                    $purchaseForm['supplier_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
            }

            if ($consumableId === false) {
                $errors[] = 'Select a consumable for the purchase.';
            }
            if ($supplierId === false) {
                $errors[] = 'Select a valid supplier.';
            }
            if (!consumables_valid_date($purchaseForm['purchase_date'], $today)) {
                $errors[] = 'Purchase date must be a valid date no later than today.';
            }
            if (!consumables_valid_decimal($purchaseForm['quantity'], 10, false)) {
                $errors[] = 'Purchase quantity must be greater than zero with up to 10 whole digits and 2 decimals.';
            }
            if (!consumables_valid_decimal($purchaseForm['unit_cost'], 8)) {
                $errors[] = 'Unit cost must be non-negative with up to 8 whole digits and 2 decimals.';
            }
            if (strlen($purchaseForm['batch_number']) > 80 || strlen($purchaseForm['remarks']) > 255) {
                $errors[] = 'Batch number or remarks exceed the maximum allowed length.';
            }

            $totalCost = 0.0;
            if (consumables_valid_decimal($purchaseForm['quantity'], 10, false)
                && consumables_valid_decimal($purchaseForm['unit_cost'], 8)
            ) {
                $totalCost = round((float) $purchaseForm['quantity'] * (float) $purchaseForm['unit_cost'], 2);
                if ($totalCost > 9999999999.99) {
                    $errors[] = 'The calculated purchase total is too large to record.';
                }
            }

            if ($supplierId !== null && $supplierId !== false) {
                $supplierStatement = $pdo->prepare(
                    "SELECT supplier_id
                     FROM suppliers
                     WHERE supplier_id = :supplier_id AND status = 'Active'
                     LIMIT 1"
                );
                $supplierStatement->execute(['supplier_id' => $supplierId]);
                if ($supplierStatement->fetchColumn() === false) {
                    $errors[] = 'The selected supplier is unavailable.';
                }
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $stockStatement = $pdo->prepare(
                        'SELECT current_stock
                         FROM consumables_inventory
                         WHERE consumable_id = :consumable_id
                         FOR UPDATE'
                    );
                    $stockStatement->execute(['consumable_id' => $consumableId]);
                    $currentStock = $stockStatement->fetchColumn();
                    if ($currentStock === false) {
                        throw new DomainException('The selected consumable no longer exists.');
                    }
                    if ((float) $currentStock + (float) $purchaseForm['quantity'] > 9999999999.99) {
                        throw new DomainException('This purchase would exceed the maximum supported stock quantity.');
                    }

                    $purchaseStatement = $pdo->prepare(
                        'INSERT INTO consumables_purchases
                            (consumable_id, supplier_id, purchase_date, quantity, unit_cost,
                             total_cost, received_by, batch_number, remarks)
                         VALUES
                            (:consumable_id, :supplier_id, :purchase_date, :quantity, :unit_cost,
                             :total_cost, :received_by, :batch_number, :remarks)'
                    );
                    $purchaseStatement->execute([
                        'consumable_id' => $consumableId,
                        'supplier_id' => $supplierId,
                        'purchase_date' => $purchaseForm['purchase_date'],
                        'quantity' => $purchaseForm['quantity'],
                        'unit_cost' => $purchaseForm['unit_cost'],
                        'total_cost' => number_format($totalCost, 2, '.', ''),
                        'received_by' => (int) current_user()['user_id'],
                        'batch_number' => $purchaseForm['batch_number'] !== ''
                            ? $purchaseForm['batch_number']
                            : null,
                        'remarks' => $purchaseForm['remarks'] !== '' ? $purchaseForm['remarks'] : null,
                    ]);

                    $stockUpdate = $pdo->prepare(
                        'UPDATE consumables_inventory
                         SET current_stock = current_stock + :quantity
                         WHERE consumable_id = :consumable_id'
                    );
                    $stockUpdate->execute([
                        'quantity' => $purchaseForm['quantity'],
                        'consumable_id' => $consumableId,
                    ]);
                    $purchaseId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Consumables Restocked',
                        'Recorded purchase ' . $purchaseId . ' and increased stock of consumable '
                            . $consumableId . '.',
                        'consumables_inventory',
                        (int) $consumableId,
                        ['current_stock' => $currentStock],
                        [
                            'current_stock' => number_format(
                                (float) $currentStock + (float) $purchaseForm['quantity'],
                                2,
                                '.',
                                ''
                            ),
                            'purchase_id' => $purchaseId,
                            'quantity_added' => $purchaseForm['quantity'],
                        ]
                    );
                    $pdo->commit();
                    consumables_set_flash('Purchase recorded and stock increased.');
                    header('Location: ' . app_base_url('modules/inventory/index.php#purchase-history'));
                    exit;
                } catch (DomainException $exception) {
                    consumables_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    consumables_rollback($pdo);
                    error_log('Consumables purchase failed: ' . $exception->getMessage());
                    $errors[] = 'The purchase could not be recorded. Please review the details and try again.';
                }
            }
        } elseif ($action === 'record_usage') {
            foreach (array_keys($usageForm) as $field) {
                $usageForm[$field] = consumables_input($_POST, $field);
            }

            $consumableId = filter_var(
                $usageForm['consumable_id'],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($consumableId === false) {
                $errors[] = 'Select a consumable for the usage record.';
            }
            if (!consumables_valid_date($usageForm['usage_date'], $today)) {
                $errors[] = 'Usage date must be a valid date no later than today.';
            }
            if (!consumables_valid_decimal($usageForm['expected_usage'], 10)) {
                $errors[] = 'Expected usage must be a non-negative quantity with up to 10 whole digits and 2 decimals.';
            }
            if (!consumables_valid_decimal($usageForm['actual_usage'], 10)) {
                $errors[] = 'Actual usage must be a non-negative quantity with up to 10 whole digits and 2 decimals.';
            }
            if (strlen($usageForm['remarks']) > 255) {
                $errors[] = 'Usage remarks must be 255 characters or fewer.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $stockStatement = $pdo->prepare(
                        'SELECT current_stock
                         FROM consumables_inventory
                         WHERE consumable_id = :consumable_id
                         FOR UPDATE'
                    );
                    $stockStatement->execute(['consumable_id' => $consumableId]);
                    $currentStock = $stockStatement->fetchColumn();
                    if ($currentStock === false) {
                        throw new DomainException('The selected consumable no longer exists.');
                    }
                    if ((float) $usageForm['actual_usage'] > (float) $currentStock) {
                        throw new DomainException('Actual usage cannot be greater than the available stock.');
                    }

                    if ((float) $usageForm['actual_usage'] > 0) {
                        $stockUpdate = $pdo->prepare(
                            'UPDATE consumables_inventory
                             SET current_stock = current_stock - :actual_usage
                             WHERE consumable_id = :consumable_id
                               AND current_stock >= :required_stock'
                        );
                        $stockUpdate->execute([
                            'actual_usage' => $usageForm['actual_usage'],
                            'consumable_id' => $consumableId,
                            'required_stock' => $usageForm['actual_usage'],
                        ]);
                        if ($stockUpdate->rowCount() !== 1) {
                            throw new DomainException('Available stock changed. Refresh the page and try again.');
                        }
                    }

                    $usageStatement = $pdo->prepare(
                        'INSERT INTO consumables_usage_logs
                            (consumable_id, user_id, usage_date, expected_usage, actual_usage, remarks)
                         VALUES
                            (:consumable_id, :user_id, :usage_date, :expected_usage, :actual_usage, :remarks)'
                    );
                    $usageStatement->execute([
                        'consumable_id' => $consumableId,
                        'user_id' => (int) current_user()['user_id'],
                        'usage_date' => $usageForm['usage_date'],
                        'expected_usage' => $usageForm['expected_usage'],
                        'actual_usage' => $usageForm['actual_usage'],
                        'remarks' => $usageForm['remarks'] !== '' ? $usageForm['remarks'] : null,
                    ]);
                    $usageId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Consumables Usage Recorded',
                        'Recorded actual usage for consumable ' . $consumableId . '.',
                        'consumables_inventory',
                        (int) $consumableId,
                        ['current_stock' => $currentStock],
                        [
                            'current_stock' => number_format(
                                (float) $currentStock - (float) $usageForm['actual_usage'],
                                2,
                                '.',
                                ''
                            ),
                            'usage_id' => $usageId,
                            'expected_usage' => $usageForm['expected_usage'],
                            'actual_usage' => $usageForm['actual_usage'],
                        ]
                    );
                    $pdo->commit();
                    consumables_set_flash('Daily usage recorded and actual consumption deducted from stock.');
                    header('Location: ' . app_base_url('modules/inventory/index.php#usage-history'));
                    exit;
                } catch (DomainException $exception) {
                    consumables_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    consumables_rollback($pdo);
                    error_log('Consumables usage log failed: ' . $exception->getMessage());
                    $errors[] = 'Usage could not be recorded. Please review the details and try again.';
                }
            }
        } else {
            $errors[] = 'Select a valid inventory action.';
        }
    }
}

$editingConsumable = null;
if (isset($_GET['edit'])) {
    $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($editId !== false) {
        $editStatement = $pdo->prepare(
            'SELECT consumable_id, consumable_name, unit, minimum_stock_level
             FROM consumables_inventory
             WHERE consumable_id = :consumable_id
             LIMIT 1'
        );
        $editStatement->execute(['consumable_id' => $editId]);
        $editingConsumable = $editStatement->fetch();
        if ($editingConsumable !== false) {
            $consumableForm = [
                'consumable_id' => (string) $editingConsumable['consumable_id'],
                'consumable_name' => (string) $editingConsumable['consumable_name'],
                'unit' => (string) ($editingConsumable['unit'] ?? 'piece'),
                'minimum_stock_level' => (string) $editingConsumable['minimum_stock_level'],
            ];
        } else {
            $editingConsumable = null;
        }
    }
}

$search = isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : '';
$stockFilter = isset($_GET['stock']) && is_string($_GET['stock']) ? $_GET['stock'] : 'all';
if (!in_array($stockFilter, ['all', 'low'], true)) {
    $stockFilter = 'all';
}

$inventorySql = 'SELECT consumable_id, consumable_name, unit, current_stock, minimum_stock_level, updated_at
                 FROM consumables_inventory
                 WHERE (:search = \'\'
                        OR consumable_name LIKE :name_search
                        OR unit LIKE :unit_search)';
if ($stockFilter === 'low') {
    $inventorySql .= ' AND (current_stock = 0
                            OR (minimum_stock_level > 0 AND current_stock <= minimum_stock_level))';
}
$inventorySql .= ' ORDER BY
                    CASE
                        WHEN current_stock = 0 THEN 0
                        WHEN minimum_stock_level > 0 AND current_stock <= minimum_stock_level THEN 1
                        ELSE 2
                    END,
                    consumable_name';
$inventoryStatement = $pdo->prepare($inventorySql);
$inventoryStatement->execute([
    'search' => $search,
    'name_search' => '%' . $search . '%',
    'unit_search' => '%' . $search . '%',
]);
$inventoryRows = $inventoryStatement->fetchAll();

$lowStockCount = (int) $pdo->query(
    'SELECT COUNT(*)
     FROM consumables_inventory
     WHERE current_stock = 0
        OR (minimum_stock_level > 0 AND current_stock <= minimum_stock_level)'
)->fetchColumn();
$inventoryCount = (int) $pdo->query('SELECT COUNT(*) FROM consumables_inventory')->fetchColumn();

$purchaseConsumables = $pdo->query(
    'SELECT consumable_id, consumable_name, unit, current_stock
     FROM consumables_inventory
     ORDER BY consumable_name'
)->fetchAll();
$activeSuppliers = $pdo->query(
    "SELECT supplier_id, supplier_name
     FROM suppliers
     WHERE status = 'Active'
     ORDER BY supplier_name"
)->fetchAll();
$purchaseHistory = $pdo->query(
    'SELECT p.purchase_id, p.purchase_date, p.quantity, p.unit_cost, p.total_cost,
            p.batch_number, p.remarks, i.consumable_name, i.unit,
            s.supplier_name, u.username AS received_by_name
     FROM consumables_purchases p
     INNER JOIN consumables_inventory i ON i.consumable_id = p.consumable_id
     LEFT JOIN suppliers s ON s.supplier_id = p.supplier_id
     LEFT JOIN users u ON u.user_id = p.received_by
     ORDER BY p.purchase_date DESC, p.purchase_id DESC
     LIMIT 30'
)->fetchAll();
$usageHistory = $pdo->query(
    'SELECT l.usage_id, l.usage_date, l.expected_usage, l.actual_usage,
            (l.actual_usage - l.expected_usage) AS variance, l.remarks,
            i.consumable_name, i.unit, u.username AS recorded_by_name
     FROM consumables_usage_logs l
     INNER JOIN consumables_inventory i ON i.consumable_id = l.consumable_id
     LEFT JOIN users u ON u.user_id = l.user_id
     ORDER BY l.usage_date DESC, l.usage_id DESC
     LIMIT 30'
)->fetchAll();

$pageTitle = 'Consumables Inventory';
$activeMenu = 'inventory';
require __DIR__ . '/../../includes/header.php';
?>
<section class="consumables-page" aria-labelledby="consumables-title">
    <div class="page-heading-row">
        <div>
            <h1 class="page-heading" id="consumables-title">Consumables Inventory</h1>
            <p class="page-description">Manage consumable stock, supplier purchases, and daily seal or cap usage.</p>
        </div>
        <a class="consumables-button consumables-button-secondary" href="#consumable-form">Add consumable</a>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="consumables-notice consumables-notice-success" role="status"><?= escape_html($flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="consumables-notice consumables-notice-error" role="alert">
            <strong>Inventory action needs attention</strong>
            <ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <div class="consumables-summary" aria-label="Inventory summary">
        <article class="consumables-summary-card">
            <span>Tracked items</span>
            <strong><?= $inventoryCount ?></strong>
        </article>
        <article class="consumables-summary-card<?= $lowStockCount > 0 ? ' is-warning' : '' ?>">
            <span>Low or out of stock</span>
            <strong><?= $lowStockCount ?></strong>
        </article>
        <article class="consumables-summary-card">
            <span>Recent purchases</span>
            <strong><?= count($purchaseHistory) ?></strong>
        </article>
        <article class="consumables-summary-card">
            <span>Recent usage logs</span>
            <strong><?= count($usageHistory) ?></strong>
        </article>
    </div>

    <section class="consumables-panel" id="inventory-list" aria-labelledby="inventory-list-title">
        <div class="consumables-panel-heading">
            <div>
                <h2 id="inventory-list-title">Available consumables</h2>
                <p>Stock increases from recorded purchases and decreases by actual usage.</p>
            </div>
            <?php if ($lowStockCount > 0): ?>
                <span class="consumables-alert-count"><?= $lowStockCount ?> low or out of stock</span>
            <?php endif; ?>
        </div>

        <form class="consumables-filter" method="get" action="<?= escape_html(app_base_url('modules/inventory/index.php#inventory-list')) ?>">
            <label>
                <span>Search</span>
                <input type="search" name="search" value="<?= escape_html($search) ?>" placeholder="Consumable name or unit">
            </label>
            <label>
                <span>Stock level</span>
                <select name="stock">
                    <option value="all"<?= $stockFilter === 'all' ? ' selected' : '' ?>>All stock</option>
                    <option value="low"<?= $stockFilter === 'low' ? ' selected' : '' ?>>Low or out of stock</option>
                </select>
            </label>
            <button class="consumables-button" type="submit">Apply filters</button>
            <?php if ($search !== '' || $stockFilter !== 'all'): ?>
                <a class="consumables-clear-link" href="<?= escape_html(app_base_url('modules/inventory/index.php#inventory-list')) ?>">Clear</a>
            <?php endif; ?>
        </form>

        <div class="consumables-table-wrap">
            <table class="consumables-table">
                <thead>
                    <tr><th>Consumable</th><th>Available stock</th><th>Minimum level</th><th>Stock status</th><th>Updated</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php if ($inventoryRows === []): ?>
                        <tr><td class="consumables-empty" colspan="6">No consumables match the selected filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($inventoryRows as $item): ?>
                            <?php
                            $isOutOfStock = (float) $item['current_stock'] <= 0;
                            $isLowStock = !$isOutOfStock
                                && (float) $item['minimum_stock_level'] > 0
                                && (float) $item['current_stock'] <= (float) $item['minimum_stock_level'];
                            ?>
                            <tr>
                                <td><strong><?= escape_html($item['consumable_name']) ?></strong><small><?= escape_html((string) ($item['unit'] ?? 'piece')) ?></small></td>
                                <td class="<?= $isOutOfStock || $isLowStock ? 'consumables-stock-warning' : '' ?>">
                                    <?= number_format((float) $item['current_stock'], 2) ?> <?= escape_html((string) ($item['unit'] ?? 'piece')) ?>
                                </td>
                                <td><?= number_format((float) $item['minimum_stock_level'], 2) ?> <?= escape_html((string) ($item['unit'] ?? 'piece')) ?></td>
                                <td>
                                    <?php if ($isOutOfStock): ?>
                                        <span class="consumables-badge is-out">Out of stock</span>
                                    <?php elseif ($isLowStock): ?>
                                        <span class="consumables-badge is-low">Low stock</span>
                                    <?php else: ?>
                                        <span class="consumables-badge is-ok">In stock</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= escape_html(date('M j, Y', strtotime((string) $item['updated_at']))) ?></td>
                                <td><a class="consumables-row-link" href="<?= escape_html(app_base_url('modules/inventory/index.php?edit=' . (int) $item['consumable_id'] . '#consumable-form')) ?>">Edit</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="consumables-work-grid">
        <section class="consumables-panel" id="consumable-form" aria-labelledby="consumable-form-title">
            <div class="consumables-panel-heading">
                <div>
                    <h2 id="consumable-form-title"><?= $consumableForm['consumable_id'] !== '' ? 'Edit consumable' : 'Add consumable' ?></h2>
                    <p>Stock quantity is changed by purchases and usage records, not by editing item details.</p>
                </div>
                <?php if ($consumableForm['consumable_id'] !== ''): ?>
                    <a class="consumables-clear-link" href="<?= escape_html(app_base_url('modules/inventory/index.php#consumable-form')) ?>">Cancel edit</a>
                <?php endif; ?>
            </div>
            <form class="consumables-form" method="post" action="<?= escape_html(app_base_url('modules/inventory/index.php#consumable-form')) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="save_consumable">
                <input type="hidden" name="consumable_id" value="<?= escape_html($consumableForm['consumable_id']) ?>">
                <label><span>Consumable name <i>*</i></span><input type="text" name="consumable_name" maxlength="150" required value="<?= escape_html($consumableForm['consumable_name']) ?>"></label>
                <div class="consumables-form-row">
                    <label><span>Unit <i>*</i></span><input type="text" name="unit" maxlength="30" required value="<?= escape_html($consumableForm['unit']) ?>" placeholder="piece, liter, box"></label>
                    <label><span>Minimum stock alert <i>*</i></span><input type="number" name="minimum_stock_level" min="0" max="9999999999.99" step="0.01" required value="<?= escape_html($consumableForm['minimum_stock_level']) ?>"></label>
                </div>
                <button class="consumables-button" type="submit"><?= $consumableForm['consumable_id'] !== '' ? 'Save changes' : 'Add consumable' ?></button>
            </form>
        </section>

        <section class="consumables-panel" id="record-purchase" aria-labelledby="purchase-form-title">
            <div class="consumables-panel-heading">
                <div>
                    <h2 id="purchase-form-title">Record supplier purchase</h2>
                    <p>Received quantities are added to stock atomically with the purchase record.</p>
                </div>
            </div>
            <form class="consumables-form" method="post" action="<?= escape_html(app_base_url('modules/inventory/index.php#record-purchase')) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="record_purchase">
                <div class="consumables-form-row">
                    <label><span>Consumable <i>*</i></span><select name="consumable_id" required><option value="">Choose consumable</option>
                        <?php foreach ($purchaseConsumables as $item): ?>
                            <option value="<?= (int) $item['consumable_id'] ?>"<?= $purchaseForm['consumable_id'] === (string) $item['consumable_id'] ? ' selected' : '' ?>>
                                <?= escape_html($item['consumable_name'] . ' (' . number_format((float) $item['current_stock'], 2) . ' ' . ($item['unit'] ?? 'piece') . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><span>Supplier</span><select name="supplier_id"><option value="">No supplier selected</option>
                        <?php foreach ($activeSuppliers as $supplier): ?>
                            <option value="<?= (int) $supplier['supplier_id'] ?>"<?= $purchaseForm['supplier_id'] === (string) $supplier['supplier_id'] ? ' selected' : '' ?>><?= escape_html($supplier['supplier_name']) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                </div>
                <div class="consumables-form-row consumables-form-row-three">
                    <label><span>Purchase date <i>*</i></span><input type="date" name="purchase_date" max="<?= escape_html($today) ?>" required value="<?= escape_html($purchaseForm['purchase_date']) ?>"></label>
                    <label><span>Quantity received <i>*</i></span><input type="number" name="quantity" min="0.01" max="9999999999.99" step="0.01" required value="<?= escape_html($purchaseForm['quantity']) ?>"></label>
                    <label><span>Unit cost (₱) <i>*</i></span><input type="number" name="unit_cost" min="0" max="99999999.99" step="0.01" required value="<?= escape_html($purchaseForm['unit_cost']) ?>"></label>
                </div>
                <label><span>Batch number</span><input type="text" name="batch_number" maxlength="80" value="<?= escape_html($purchaseForm['batch_number']) ?>"></label>
                <label><span>Remarks</span><input type="text" name="remarks" maxlength="255" value="<?= escape_html($purchaseForm['remarks']) ?>"></label>
                <?php if ($activeSuppliers === []): ?><p class="consumables-help">No active suppliers are available. The purchase can still be recorded without a supplier.</p><?php endif; ?>
                <button class="consumables-button" type="submit">Record purchase and restock</button>
            </form>
        </section>

        <section class="consumables-panel" id="record-usage" aria-labelledby="usage-form-title">
            <div class="consumables-panel-heading">
                <div>
                    <h2 id="usage-form-title">Record daily seals and caps usage</h2>
                    <p>Enter expected and actual usage; only actual usage is deducted from stock.</p>
                </div>
            </div>
            <form class="consumables-form" method="post" action="<?= escape_html(app_base_url('modules/inventory/index.php#record-usage')) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="record_usage">
                <div class="consumables-form-row">
                    <label><span>Consumable <i>*</i></span><select name="consumable_id" required><option value="">Choose consumable</option>
                        <?php foreach ($purchaseConsumables as $item): ?>
                            <option value="<?= (int) $item['consumable_id'] ?>"<?= $usageForm['consumable_id'] === (string) $item['consumable_id'] ? ' selected' : '' ?>><?= escape_html($item['consumable_name'] . ' (' . ($item['unit'] ?? 'piece') . ')') ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><span>Usage date <i>*</i></span><input type="date" name="usage_date" max="<?= escape_html($today) ?>" required value="<?= escape_html($usageForm['usage_date']) ?>"></label>
                </div>
                <div class="consumables-form-row">
                    <label><span>Expected usage <i>*</i></span><input type="number" name="expected_usage" min="0" max="9999999999.99" step="0.01" required value="<?= escape_html($usageForm['expected_usage']) ?>"></label>
                    <label><span>Actual usage <i>*</i></span><input type="number" name="actual_usage" min="0" max="9999999999.99" step="0.01" required value="<?= escape_html($usageForm['actual_usage']) ?>"></label>
                </div>
                <label><span>Remarks</span><input type="text" name="remarks" maxlength="255" value="<?= escape_html($usageForm['remarks']) ?>"></label>
                <button class="consumables-button" type="submit">Record actual usage</button>
            </form>
        </section>
    </div>

    <section class="consumables-panel" id="purchase-history" aria-labelledby="purchase-history-title">
        <div class="consumables-panel-heading">
            <div><h2 id="purchase-history-title">Purchase history</h2><p>Most recent 30 supplier purchases.</p></div>
        </div>
        <div class="consumables-table-wrap">
            <table class="consumables-table">
                <thead><tr><th>Date</th><th>Consumable</th><th>Supplier</th><th>Quantity</th><th>Unit cost</th><th>Total</th><th>Batch / received by</th></tr></thead>
                <tbody>
                    <?php if ($purchaseHistory === []): ?>
                        <tr><td class="consumables-empty" colspan="7">No purchases have been recorded.</td></tr>
                    <?php else: ?>
                        <?php foreach ($purchaseHistory as $purchase): ?>
                            <tr>
                                <td><?= escape_html(date('M j, Y', strtotime((string) $purchase['purchase_date']))) ?></td>
                                <td><strong><?= escape_html($purchase['consumable_name']) ?></strong></td>
                                <td><?= escape_html((string) ($purchase['supplier_name'] ?? '—')) ?></td>
                                <td><?= number_format((float) $purchase['quantity'], 2) ?> <?= escape_html((string) ($purchase['unit'] ?? 'piece')) ?></td>
                                <td>₱<?= number_format((float) $purchase['unit_cost'], 2) ?></td>
                                <td>₱<?= number_format((float) $purchase['total_cost'], 2) ?></td>
                                <td><?= escape_html((string) ($purchase['batch_number'] ?: '—')) ?><small><?= escape_html((string) ($purchase['received_by_name'] ?? 'User unavailable')) ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="consumables-panel" id="usage-history" aria-labelledby="usage-history-title">
        <div class="consumables-panel-heading">
            <div><h2 id="usage-history-title">Daily usage comparison</h2><p>Positive variance means actual usage exceeded expected usage.</p></div>
        </div>
        <div class="consumables-table-wrap">
            <table class="consumables-table">
                <thead><tr><th>Date</th><th>Consumable</th><th>Expected</th><th>Actual</th><th>Variance</th><th>Recorded by</th></tr></thead>
                <tbody>
                    <?php if ($usageHistory === []): ?>
                        <tr><td class="consumables-empty" colspan="6">No daily usage has been recorded.</td></tr>
                    <?php else: ?>
                        <?php foreach ($usageHistory as $usage): ?>
                            <?php $variance = (float) $usage['variance']; ?>
                            <tr>
                                <td><?= escape_html(date('M j, Y', strtotime((string) $usage['usage_date']))) ?></td>
                                <td><strong><?= escape_html($usage['consumable_name']) ?></strong><small><?= escape_html((string) ($usage['remarks'] ?: '')) ?></small></td>
                                <td><?= number_format((float) $usage['expected_usage'], 2) ?> <?= escape_html((string) ($usage['unit'] ?? 'piece')) ?></td>
                                <td><?= number_format((float) $usage['actual_usage'], 2) ?> <?= escape_html((string) ($usage['unit'] ?? 'piece')) ?></td>
                                <td class="<?= $variance > 0 ? 'consumables-stock-warning' : ($variance < 0 ? 'consumables-variance-under' : '') ?>">
                                    <?= $variance > 0 ? '+' : '' ?><?= number_format($variance, 2) ?> <?= escape_html((string) ($usage['unit'] ?? 'piece')) ?>
                                </td>
                                <td><?= escape_html((string) ($usage['recorded_by_name'] ?? 'User unavailable')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
