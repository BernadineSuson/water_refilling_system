<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/audit-log.php';

$waterTypes = ['Purified', 'Mineral', 'Alkaline', 'Other'];
$containerTypes = ['Round', 'Slim', 'None', 'Other'];
$productStatuses = ['Active', 'Inactive'];
$errors = [];
$flashMessage = $_SESSION['product_management_flash'] ?? '';
unset($_SESSION['product_management_flash']);

$productForm = [
    'product_id' => '',
    'product_code' => '',
    'product_name' => '',
    'water_type' => 'Purified',
    'container_type' => 'Round',
    'unit' => 'gallon',
    'walk_in_price' => '0.00',
    'delivery_price' => '0.00',
    'product_description' => '',
    'product_status' => 'Active',
];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function product_management_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function product_management_set_flash(string $message): void
{
    $_SESSION['product_management_flash'] = $message;
}

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = product_management_input($_POST, 'action');

        if ($action === 'save_product') {
            foreach (array_keys($productForm) as $field) {
                $productForm[$field] = product_management_input($_POST, $field);
            }

            $productId = null;
            if ($productForm['product_id'] !== '') {
                $validId = filter_var(
                    $productForm['product_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validId === false) {
                    $errors[] = 'The selected product is invalid.';
                } else {
                    $productId = (int) $validId;
                }
            }

            if ($productForm['product_name'] === '' || strlen($productForm['product_name']) > 150) {
                $errors[] = 'Product name is required and must be 150 characters or fewer.';
            }
            if ($productForm['product_code'] !== '' && strlen($productForm['product_code']) > 40) {
                $errors[] = 'Product code must be 40 characters or fewer.';
            }
            if (!in_array($productForm['water_type'], $waterTypes, true)) {
                $errors[] = 'Select a valid water type.';
            }
            if (!in_array($productForm['container_type'], $containerTypes, true)) {
                $errors[] = 'Select a valid container type.';
            }
            if ($productForm['unit'] === '' || strlen($productForm['unit']) > 30) {
                $errors[] = 'Unit is required and must be 30 characters or fewer.';
            }
            if (!in_array($productForm['product_status'], $productStatuses, true)) {
                $errors[] = 'Select a valid product status.';
            }

            $validPrice = static function (string $price): bool {
                return preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $price) === 1
                    && (float) $price <= 99999999.99;
            };
            if (!$validPrice($productForm['walk_in_price'])) {
                $errors[] = 'Walk-in price must be non-negative with up to 8 whole digits and 2 decimals.';
            }
            if (!$validPrice($productForm['delivery_price'])) {
                $errors[] = 'Delivery price must be non-negative with up to 8 whole digits and 2 decimals.';
            }

            $existingProduct = null;
            if ($productId !== null) {
                $existingStatement = $pdo->prepare(
                    'SELECT product_id FROM products WHERE product_id = :product_id LIMIT 1'
                );
                $existingStatement->execute(['product_id' => $productId]);
                $existingProduct = $existingStatement->fetchColumn();
                if ($existingProduct === false) {
                    $errors[] = 'The selected product no longer exists.';
                }
            }

            if ($productForm['product_code'] !== '') {
                $codeSql = 'SELECT product_id FROM products WHERE product_code = :product_code';
                $codeParameters = ['product_code' => $productForm['product_code']];
                if ($productId !== null) {
                    $codeSql .= ' AND product_id <> :product_id';
                    $codeParameters['product_id'] = $productId;
                }
                $codeSql .= ' LIMIT 1';
                $codeStatement = $pdo->prepare($codeSql);
                $codeStatement->execute($codeParameters);
                if ($codeStatement->fetchColumn() !== false) {
                    $errors[] = 'That product code is already in use.';
                }
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $values = [
                        'product_code' => $productForm['product_code'] !== '' ? $productForm['product_code'] : null,
                        'product_name' => $productForm['product_name'],
                        'water_type' => $productForm['water_type'],
                        'container_type' => $productForm['container_type'],
                        'unit' => $productForm['unit'],
                        'walk_in_price' => $productForm['walk_in_price'],
                        'delivery_price' => $productForm['delivery_price'],
                        'product_description' => $productForm['product_description'] !== ''
                            ? $productForm['product_description']
                            : null,
                        'product_status' => $productForm['product_status'],
                    ];

                    if ($productId === null) {
                        $saveStatement = $pdo->prepare(
                            'INSERT INTO products
                                (product_code, product_name, water_type, container_type, unit,
                                 walk_in_price, delivery_price, product_description, product_status)
                             VALUES
                                (:product_code, :product_name, :water_type, :container_type, :unit,
                                 :walk_in_price, :delivery_price, :product_description, :product_status)'
                        );
                        $saveStatement->execute($values);
                        $savedProductId = (int) $pdo->lastInsertId();
                        audit_log_record(
                            $pdo,
                            'Product Created',
                            'Created product ' . $productForm['product_name'] . '.',
                            'products',
                            $savedProductId,
                            null,
                            $values
                        );
                    } else {
                        $previousStatement = $pdo->prepare(
                            'SELECT product_code, product_name, water_type, container_type, unit,
                                    walk_in_price, delivery_price, product_status
                             FROM products
                             WHERE product_id = :product_id
                             FOR UPDATE'
                        );
                        $previousStatement->execute(['product_id' => $productId]);
                        $previousProduct = $previousStatement->fetch(PDO::FETCH_ASSOC);
                        if ($previousProduct === false) {
                            throw new DomainException('The selected product no longer exists.');
                        }
                        $values['product_id'] = $productId;
                        $saveStatement = $pdo->prepare(
                            'UPDATE products
                             SET product_code = :product_code,
                                 product_name = :product_name,
                                 water_type = :water_type,
                                 container_type = :container_type,
                                 unit = :unit,
                                 walk_in_price = :walk_in_price,
                                 delivery_price = :delivery_price,
                                 product_description = :product_description,
                                 product_status = :product_status
                             WHERE product_id = :product_id'
                        );
                        $saveStatement->execute($values);
                        $savedProductId = $productId;
                        $newAuditValues = $values;
                        unset($newAuditValues['product_id']);
                        audit_log_record(
                            $pdo,
                            'Product Updated',
                            'Updated product ' . $productForm['product_name'] . ', including its sale prices.',
                            'products',
                            $savedProductId,
                            $previousProduct,
                            $newAuditValues
                        );
                    }

                    $pdo->commit();
                    product_management_set_flash(
                        $productId === null ? 'Product added successfully.' : 'Product information updated.'
                    );
                    header('Location: ' . app_base_url('modules/products/index.php?edit=' . $savedProductId));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Product record save failed: ' . $exception->getMessage());
                    $errors[] = 'The product could not be saved because of a database constraint or storage error.';
                }
            }
        } elseif ($action === 'toggle_status') {
            $productId = filter_var(
                $_POST['product_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($productId === false) {
                $errors[] = 'The selected product is invalid.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $statusStatement = $pdo->prepare(
                        'SELECT product_status, product_name
                         FROM products
                         WHERE product_id = :product_id
                         FOR UPDATE'
                    );
                    $statusStatement->execute(['product_id' => (int) $productId]);
                    $product = $statusStatement->fetch(PDO::FETCH_ASSOC);
                    if ($product === false) {
                        throw new DomainException('The selected product no longer exists.');
                    }
                    $newStatus = $product['product_status'] === 'Active' ? 'Inactive' : 'Active';
                    $pdo->prepare(
                        'UPDATE products SET product_status = :status WHERE product_id = :product_id'
                    )->execute([
                        'status' => $newStatus,
                        'product_id' => (int) $productId,
                    ]);
                    audit_log_record(
                        $pdo,
                        'Product Status Changed',
                        'Changed product ' . $product['product_name'] . ' status.',
                        'products',
                        (int) $productId,
                        ['product_status' => $product['product_status']],
                        ['product_status' => $newStatus]
                    );
                    $pdo->commit();
                    product_management_set_flash('Product status updated.');
                    header('Location: ' . app_base_url('modules/products/index.php'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Product status update failed: ' . $exception->getMessage());
                    $errors[] = 'The product status could not be updated.';
                }
            }
        } else {
            http_response_code(400);
            $errors[] = 'The requested product action is not valid.';
        }
    }
}

$editIdInput = product_management_input($_GET, 'edit');
$editId = $editIdInput === ''
    ? null
    : filter_var($editIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($requestMethod === 'GET' && $editIdInput !== '' && $editId === false) {
    $errors[] = 'The requested product ID is invalid.';
}
if ($requestMethod === 'GET' && $editId !== false && $editId !== null) {
    $editStatement = $pdo->prepare('SELECT * FROM products WHERE product_id = :product_id LIMIT 1');
    $editStatement->execute(['product_id' => (int) $editId]);
    $record = $editStatement->fetch();
    if ($record === false) {
        $errors[] = 'The requested product was not found.';
    } else {
        $productForm = array_merge($productForm, $record);
    }
}

$search = product_management_input($_GET, 'q');
$filterWaterType = product_management_input($_GET, 'water_type');
$filterContainerType = product_management_input($_GET, 'container_type');
$filterStatus = product_management_input($_GET, 'status');
$where = [];
$parameters = [];
if ($search !== '') {
    $where[] = '(p.product_name LIKE :name_search OR p.product_code LIKE :code_search)';
    $parameters['name_search'] = '%' . $search . '%';
    $parameters['code_search'] = '%' . $search . '%';
}
if (in_array($filterWaterType, $waterTypes, true)) {
    $where[] = 'p.water_type = :water_type';
    $parameters['water_type'] = $filterWaterType;
}
if (in_array($filterContainerType, $containerTypes, true)) {
    $where[] = 'p.container_type = :container_type';
    $parameters['container_type'] = $filterContainerType;
}
if (in_array($filterStatus, $productStatuses, true)) {
    $where[] = 'p.product_status = :product_status';
    $parameters['product_status'] = $filterStatus;
}

$productSql = 'SELECT p.product_id, p.product_code, p.product_name, p.water_type,
                      p.container_type, p.unit, p.walk_in_price, p.delivery_price,
                      p.product_description, p.product_status, p.created_at
               FROM products p';
if ($where !== []) {
    $productSql .= ' WHERE ' . implode(' AND ', $where);
}
$productSql .= ' ORDER BY p.product_name, p.product_id';
$productStatement = $pdo->prepare($productSql);
$productStatement->execute($parameters);
$products = $productStatement->fetchAll();

$activeCount = 0;
foreach ($products as $productRow) {
    if ($productRow['product_status'] === 'Active') {
        $activeCount++;
    }
}

$pageTitle = 'Product Management';
$activeMenu = 'products';
require __DIR__ . '/../../includes/header.php';
?>
<section class="products-page" aria-labelledby="products-title">
    <div class="products-page-heading">
        <div>
            <h1 class="page-heading" id="products-title">Product Management</h1>
            <p class="page-description">Maintain water products and container items with separate walk-in and delivery pricing.</p>
        </div>
        <a class="products-primary-button" href="<?= escape_html(app_base_url('modules/products/index.php#product-form')) ?>">Add product</a>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="products-alert products-alert-success" role="status"><?= escape_html((string) $flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="products-alert products-alert-error" role="alert">
            <strong>Please review the following:</strong>
            <ul><?php foreach (array_unique($errors) as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <div class="products-stat-grid">
        <article class="products-stat-card"><span>Products in results</span><strong><?= count($products) ?></strong></article>
        <article class="products-stat-card"><span>Active in results</span><strong><?= $activeCount ?></strong></article>
        <article class="products-stat-card"><span>Water categories</span><strong><?= count($waterTypes) - 1 ?></strong></article>
    </div>

    <section class="products-panel" aria-labelledby="product-list-title">
        <div class="products-panel-heading">
            <div><h2 id="product-list-title">Product catalog</h2><p>Search products and narrow results by water type, container, or status.</p></div>
        </div>
        <form class="products-filter-form" method="get" action="<?= escape_html(app_base_url('modules/products/index.php')) ?>">
            <label class="products-search-field"><span>Search product</span><input type="search" name="q" maxlength="150" value="<?= escape_html($search) ?>" placeholder="Product name or code"></label>
            <label><span>Water type</span><select name="water_type"><option value="">All water types</option>
                <?php foreach ($waterTypes as $type): ?><option value="<?= escape_html($type) ?>" <?= $filterWaterType === $type ? 'selected' : '' ?>><?= escape_html($type) ?></option><?php endforeach; ?>
            </select></label>
            <label><span>Container</span><select name="container_type"><option value="">All containers</option>
                <?php foreach ($containerTypes as $type): ?><option value="<?= escape_html($type) ?>" <?= $filterContainerType === $type ? 'selected' : '' ?>><?= escape_html($type) ?></option><?php endforeach; ?>
            </select></label>
            <label><span>Status</span><select name="status"><option value="">All statuses</option>
                <?php foreach ($productStatuses as $status): ?><option value="<?= escape_html($status) ?>" <?= $filterStatus === $status ? 'selected' : '' ?>><?= escape_html($status) ?></option><?php endforeach; ?>
            </select></label>
            <button class="products-secondary-button" type="submit">Apply filters</button>
            <a class="products-clear-link" href="<?= escape_html(app_base_url('modules/products/index.php')) ?>">Clear</a>
        </form>

        <div class="products-table-wrap">
            <table class="products-table">
                <thead><tr><th>Product</th><th>Water type</th><th>Container</th><th>Unit</th><th>Walk-in price</th><th>Delivery price</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if ($products === []): ?>
                        <tr><td class="products-empty" colspan="8">No products match your filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($products as $product): ?>
                            <tr>
                                <td><strong><?= escape_html($product['product_name']) ?></strong><small><?= escape_html((string) ($product['product_code'] ?: 'No product code')) ?></small></td>
                                <td><?= escape_html($product['water_type']) ?></td>
                                <td><?= escape_html($product['container_type']) ?></td>
                                <td><?= escape_html($product['unit']) ?></td>
                                <td>₱<?= number_format((float) $product['walk_in_price'], 2) ?></td>
                                <td>₱<?= number_format((float) $product['delivery_price'], 2) ?></td>
                                <td><span class="products-status products-status-<?= escape_html(strtolower($product['product_status'])) ?>"><?= $product['product_status'] === 'Active' ? 'Available' : 'Unavailable' ?></span></td>
                                <td class="products-actions">
                                    <a href="<?= escape_html(app_base_url('modules/products/index.php?edit=' . (int) $product['product_id'] . '#product-form')) ?>">Edit</a>
                                    <form method="post" action="<?= escape_html(app_base_url('modules/products/index.php')) ?>" data-confirm="<?= $product['product_status'] === 'Active' ? 'Mark as unavailable' : 'Make this product available' ?>?"
                                        <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="product_id" value="<?= (int) $product['product_id'] ?>">
                                        <button type="submit"><?= $product['product_status'] === 'Active' ? 'Mark as unavailable' : 'Mark as available' ?></button>
                                    </form>
                                </td>
                            </tr>
                            <?php if ($product['product_description']): ?>
                                <tr class="products-description-row"><td colspan="8"><?= escape_html($product['product_description']) ?></td></tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="products-panel" id="product-form" aria-labelledby="product-form-title">
        <div class="products-panel-heading">
            <div>
                <h2 id="product-form-title"><?= $productForm['product_id'] !== '' ? 'Edit product' : 'Add product' ?></h2>
                <p>Products linked to order history are deactivated rather than deleted.</p>
            </div>
            <?php if ($productForm['product_id'] !== ''): ?>
                <a class="products-clear-link" href="<?= escape_html(app_base_url('modules/products/index.php#product-form')) ?>">New product</a>
            <?php endif; ?>
        </div>
        <form class="products-form" method="post" action="<?= escape_html(app_base_url('modules/products/index.php#product-form')) ?>">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_product">
            <input type="hidden" name="product_id" value="<?= escape_html((string) $productForm['product_id']) ?>">
            <div class="products-form-grid">
                <label><span>Product name <i>*</i></span><input type="text" name="product_name" maxlength="150" required value="<?= escape_html((string) $productForm['product_name']) ?>"></label>
                <label><span>Product code</span><input type="text" name="product_code" maxlength="40" value="<?= escape_html((string) $productForm['product_code']) ?>"></label>
                <label><span>Water type <i>*</i></span><select name="water_type" required>
                    <?php foreach ($waterTypes as $type): ?><option value="<?= escape_html($type) ?>" <?= $productForm['water_type'] === $type ? 'selected' : '' ?>><?= escape_html($type) ?></option><?php endforeach; ?>
                </select></label>
                <label><span>Container type <i>*</i></span><select name="container_type" required>
                    <?php foreach ($containerTypes as $type): ?><option value="<?= escape_html($type) ?>" <?= $productForm['container_type'] === $type ? 'selected' : '' ?>><?= escape_html($type) ?></option><?php endforeach; ?>
                </select></label>
                <label><span>Unit <i>*</i></span><input type="text" name="unit" maxlength="30" required value="<?= escape_html((string) $productForm['unit']) ?>" placeholder="gallon or piece"></label>
                <label><span>Product status</span><select name="product_status"><?php foreach ($productStatuses as $status): ?><option value="<?= escape_html($status) ?>" <?= $productForm['product_status'] === $status ? 'selected' : '' ?>><?= escape_html($status) ?></option><?php endforeach; ?></select></label>
                <label><span>Walk-in price (₱) <i>*</i></span><input type="number" name="walk_in_price" min="0" max="99999999.99" step="0.01" required value="<?= escape_html((string) $productForm['walk_in_price']) ?>"></label>
                <label><span>Delivery price (₱) <i>*</i></span><input type="number" name="delivery_price" min="0" max="99999999.99" step="0.01" required value="<?= escape_html((string) $productForm['delivery_price']) ?>"></label>
                <label class="products-full-width"><span>Description</span><textarea name="product_description" rows="3"><?= escape_html((string) $productForm['product_description']) ?></textarea></label>
            </div>
            <div class="products-form-actions">
                <button class="products-primary-button" type="submit"><?= $productForm['product_id'] !== '' ? 'Save changes' : 'Add product' ?></button>
                <a class="products-clear-link" href="<?= escape_html(app_base_url('modules/products/index.php')) ?>">Cancel</a>
            </div>
        </form>
    </section>
</section>
<?php
require __DIR__ . '/../../includes/footer.php';