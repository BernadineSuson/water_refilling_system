<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/audit-log.php';

$containerTypes = ['Round', 'Slim'];
$transactionTypes = ['Borrowed', 'Swapped', 'Returned', 'Lost', 'Damaged'];
$errors = [];
$flashMessage = $_SESSION['container_management_flash'] ?? '';
unset($_SESSION['container_management_flash']);

function container_management_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function container_management_set_flash(string $message): void
{
    $_SESSION['container_management_flash'] = $message;
}

function container_management_datestring_is_valid(string $value): bool
{
    if ($value === '') {
        return false;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function container_management_balance(PDO $pdo, int $customerId, int $containerId): int
{
    $statement = $pdo->prepare(
        "SELECT COALESCE(SUM(
            CASE
                WHEN transaction_type = 'Borrowed' THEN quantity
                WHEN transaction_type IN ('Returned', 'Lost', 'Damaged') THEN -quantity
                ELSE 0
            END
         ), 0)
         FROM gallon_ledgers
         WHERE customer_id = :customer_id AND container_id = :container_id"
    );
    $statement->execute([
        'customer_id' => $customerId,
        'container_id' => $containerId,
    ]);

    return (int) $statement->fetchColumn();
}

function container_management_record_ledger(
    PDO $pdo,
    int $customerId,
    int $containerId,
    string $type,
    int $quantity,
    ?string $dueDate,
    string $returnStatus,
    string $remarks,
    int $recordedBy
): void {
    $statement = $pdo->prepare(
        'INSERT INTO gallon_ledgers
            (customer_id, container_id, transaction_type, quantity, due_return_date,
             return_status, remarks, recorded_by)
         VALUES
            (:customer_id, :container_id, :transaction_type, :quantity, :due_return_date,
             :return_status, :remarks, :recorded_by)'
    );
    $statement->execute([
        'customer_id' => $customerId,
        'container_id' => $containerId,
        'transaction_type' => $type,
        'quantity' => $quantity,
        'due_return_date' => $dueDate,
        'return_status' => $returnStatus,
        'remarks' => $remarks !== '' ? $remarks : null,
        'recorded_by' => $recordedBy,
    ]);
    $ledgerId = (int) $pdo->lastInsertId();
    audit_log_record(
        $pdo,
        'Gallon Ledger Recorded',
        $type . ' container movement recorded for customer ' . $customerId . '.',
        'gallon_ledgers',
        $ledgerId,
        null,
        [
            'customer_id' => $customerId,
            'container_id' => $containerId,
            'transaction_type' => $type,
            'quantity' => $quantity,
            'due_return_date' => $dueDate,
            'return_status' => $returnStatus,
        ]
    );
}

function container_management_audit_balance(
    PDO $pdo,
    array $asset,
    string $transactionType,
    string $containerType,
    int $quantity,
    int $customerId
): void {
    $previous = [
        'total_quantity' => (int) $asset['total_quantity'],
        'in_station_quantity' => (int) $asset['in_station_quantity'],
        'with_customers_quantity' => (int) $asset['with_customers_quantity'],
        'damaged_quantity' => (int) $asset['damaged_quantity'],
    ];
    $new = $previous;
    if ($transactionType === 'Borrowed') {
        $new['in_station_quantity'] -= $quantity;
        $new['with_customers_quantity'] += $quantity;
    } elseif ($transactionType === 'Returned') {
        $new['in_station_quantity'] += $quantity;
        $new['with_customers_quantity'] -= $quantity;
    } elseif ($transactionType === 'Lost') {
        $new['total_quantity'] -= $quantity;
        $new['with_customers_quantity'] -= $quantity;
    } elseif ($transactionType === 'Damaged') {
        $new['with_customers_quantity'] -= $quantity;
        $new['damaged_quantity'] += $quantity;
    } else {
        return;
    }

    audit_log_record(
        $pdo,
        'Container Balance Changed',
        $transactionType . ' ' . $quantity . ' ' . $containerType
            . ' container(s) for customer ' . $customerId . '.',
        'container_assets',
        (int) $asset['container_id'],
        $previous,
        $new
    );
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = container_management_input($_POST, 'action');

        if ($action === 'add_stock') {
            $containerType = container_management_input($_POST, 'container_type');
            $quantityValue = filter_var(
                $_POST['quantity'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 1000000]]
            );
            if (!in_array($containerType, $containerTypes, true)) {
                $errors[] = 'Select Round or Slim gallon inventory.';
            }
            if ($quantityValue === false) {
                $errors[] = 'Stock quantity must be a whole number between 1 and 1,000,000.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $assetStatement = $pdo->prepare(
                        'SELECT container_id, total_quantity, in_station_quantity
                         FROM container_assets
                         WHERE container_type = :container_type
                         ORDER BY container_id
                         FOR UPDATE'
                    );
                    $assetStatement->execute(['container_type' => $containerType]);
                    $assetRows = $assetStatement->fetchAll();

                    if ($assetRows === []) {
                        $insertAsset = $pdo->prepare(
                            'INSERT INTO container_assets
                                (container_type, total_quantity, in_station_quantity, with_customers_quantity, damaged_quantity)
                             VALUES
                                (:container_type, :total_quantity, :in_station_quantity, 0, 0)'
                        );
                        $insertAsset->execute([
                            'container_type' => $containerType,
                            'total_quantity' => (int) $quantityValue,
                            'in_station_quantity' => (int) $quantityValue,
                        ]);
                        $containerId = (int) $pdo->lastInsertId();
                        audit_log_record(
                            $pdo,
                            'Container Stock Added',
                            'Added ' . $quantityValue . ' ' . $containerType . ' container(s) to station inventory.',
                            'container_assets',
                            $containerId,
                            null,
                            [
                                'container_type' => $containerType,
                                'total_quantity' => (int) $quantityValue,
                                'in_station_quantity' => (int) $quantityValue,
                            ]
                        );
                    } else {
                        $asset = $assetRows[0];
                        $newTotal = (int) $asset['total_quantity'] + (int) $quantityValue;
                        $newStation = (int) $asset['in_station_quantity'] + (int) $quantityValue;
                        if ($newTotal > 2147483647 || $newStation > 2147483647) {
                            throw new DomainException('The resulting inventory exceeds the supported quantity.');
                        }
                        $pdo->prepare(
                            'UPDATE container_assets
                             SET total_quantity = :total_quantity,
                                 in_station_quantity = :in_station_quantity
                             WHERE container_id = :container_id'
                        )->execute([
                            'total_quantity' => $newTotal,
                            'in_station_quantity' => $newStation,
                            'container_id' => (int) $asset['container_id'],
                        ]);
                        audit_log_record(
                            $pdo,
                            'Container Stock Added',
                            'Added ' . $quantityValue . ' ' . $containerType . ' container(s) to station inventory.',
                            'container_assets',
                            (int) $asset['container_id'],
                            [
                                'total_quantity' => (int) $asset['total_quantity'],
                                'in_station_quantity' => (int) $asset['in_station_quantity'],
                            ],
                            [
                                'total_quantity' => $newTotal,
                                'in_station_quantity' => $newStation,
                            ]
                        );
                    }

                    $pdo->commit();
                    container_management_set_flash($quantityValue . ' ' . strtolower($containerType) . ' gallon(s) added to station stock.');
                    header('Location: ' . app_base_url('modules/containers/index.php#inventory'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Container stock update failed: ' . $exception->getMessage());
                    $errors[] = $exception instanceof DomainException
                        ? $exception->getMessage()
                        : 'Container stock could not be updated.';
                }
            }
        } elseif ($action === 'record_gallon_transaction') {
            $customerId = filter_var(
                $_POST['customer_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $containerType = container_management_input($_POST, 'container_type');
            $transactionType = container_management_input($_POST, 'transaction_type');
            $quantityValue = filter_var(
                $_POST['quantity'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 1000000]]
            );
            $dueDate = container_management_input($_POST, 'due_return_date');
            $remarks = container_management_input($_POST, 'remarks');

            if ($customerId === false) {
                $errors[] = 'Select a valid customer.';
            }
            if (!in_array($containerType, $containerTypes, true)) {
                $errors[] = 'Select Round or Slim gallon inventory.';
            }
            if (!in_array($transactionType, $transactionTypes, true)) {
                $errors[] = 'Select a valid gallon transaction type.';
            }
            if ($quantityValue === false) {
                $errors[] = 'Quantity must be a whole number between 1 and 1,000,000.';
            }
            if ($transactionType === 'Borrowed' && !container_management_datestring_is_valid($dueDate)) {
                $errors[] = 'A valid due-return date is required for borrowed gallons.';
            }
            if ($transactionType !== 'Borrowed') {
                $dueDate = '';
            }
            if (strlen($remarks) > 255) {
                $errors[] = 'Remarks must be 255 characters or fewer.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $customerStatement = $pdo->prepare(
                        'SELECT customer_id, customer_status
                         FROM customers
                         WHERE customer_id = :customer_id
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $customerStatement->execute(['customer_id' => (int) $customerId]);
                    $customer = $customerStatement->fetch();
                    if ($customer === false) {
                        throw new DomainException('The selected customer does not exist.');
                    }
                    if (in_array($transactionType, ['Borrowed', 'Swapped'], true)
                        && $customer['customer_status'] !== 'Active'
                    ) {
                        throw new DomainException('Borrow and swap transactions require an active customer.');
                    }

                    $assetStatement = $pdo->prepare(
                        'SELECT container_id, total_quantity, in_station_quantity,
                                with_customers_quantity, damaged_quantity
                         FROM container_assets
                         WHERE container_type = :container_type
                         ORDER BY container_id
                         FOR UPDATE'
                    );
                    $assetStatement->execute(['container_type' => $containerType]);
                    $assetRows = $assetStatement->fetchAll();
                    if ($assetRows === []) {
                        throw new DomainException('No inventory record exists for this gallon type. Add stock first.');
                    }

                    $quantity = (int) $quantityValue;
                    $recordedBy = (int) (current_user()['user_id'] ?? 0);

                    if ($transactionType === 'Borrowed') {
                        $available = array_sum(array_map(
                            static function (array $asset): int {
                                return (int) $asset['in_station_quantity'];
                            },
                            $assetRows
                        ));
                        if ($available < $quantity) {
                            throw new DomainException('Insufficient gallons in station inventory.');
                        }

                        $remaining = $quantity;
                        $returnStatus = $dueDate < date('Y-m-d') ? 'Overdue' : 'Pending';
                        foreach ($assetRows as $asset) {
                            $portion = min($remaining, (int) $asset['in_station_quantity']);
                            if ($portion < 1) {
                                continue;
                            }
                            $movement = $pdo->prepare(
                                'UPDATE container_assets
                                 SET in_station_quantity = in_station_quantity - :station_out,
                                     with_customers_quantity = with_customers_quantity + :customer_in
                                 WHERE container_id = :container_id
                                   AND in_station_quantity >= :minimum_station'
                            );
                            $movement->execute([
                                'station_out' => $portion,
                                'customer_in' => $portion,
                                'container_id' => (int) $asset['container_id'],
                                'minimum_station' => $portion,
                            ]);
                            if ($movement->rowCount() !== 1) {
                                throw new DomainException('Inventory changed during this transaction. Please retry.');
                            }
                            container_management_audit_balance(
                                $pdo,
                                $asset,
                                $transactionType,
                                $containerType,
                                $portion,
                                (int) $customerId
                            );
                            container_management_record_ledger(
                                $pdo,
                                (int) $customerId,
                                (int) $asset['container_id'],
                                $transactionType,
                                $portion,
                                $dueDate,
                                $returnStatus,
                                $remarks,
                                $recordedBy
                            );
                            $remaining -= $portion;
                            if ($remaining === 0) {
                                break;
                            }
                        }
                    } elseif ($transactionType === 'Swapped') {
                        container_management_record_ledger(
                            $pdo,
                            (int) $customerId,
                            (int) $assetRows[0]['container_id'],
                            $transactionType,
                            $quantity,
                            null,
                            'Not Applicable',
                            $remarks,
                            $recordedBy
                        );
                    } else {
                        $allocations = [];
                        $outstanding = 0;
                        foreach ($assetRows as $asset) {
                            $balance = container_management_balance(
                                $pdo,
                                (int) $customerId,
                                (int) $asset['container_id']
                            );
                            $availableForCustomer = min($balance, (int) $asset['with_customers_quantity']);
                            if ($availableForCustomer > 0) {
                                $allocations[] = [
                                    'asset' => $asset,
                                    'available' => $availableForCustomer,
                                ];
                                $outstanding += $availableForCustomer;
                            }
                        }
                        if ($outstanding < $quantity) {
                            throw new DomainException('The customer does not have enough outstanding gallons of this type.');
                        }

                        $remaining = $quantity;
                        $returnStatuses = [
                            'Returned' => 'Returned',
                            'Lost' => 'Lost',
                            'Damaged' => 'Damaged',
                        ];
                        foreach ($allocations as $allocation) {
                            $asset = $allocation['asset'];
                            $portion = min($remaining, $allocation['available']);
                            if ($transactionType === 'Returned') {
                                $movement = $pdo->prepare(
                                    'UPDATE container_assets
                                     SET in_station_quantity = in_station_quantity + :station_in,
                                         with_customers_quantity = with_customers_quantity - :customer_out
                                     WHERE container_id = :container_id
                                       AND with_customers_quantity >= :minimum_customer'
                                );
                                $movement->execute([
                                    'station_in' => $portion,
                                    'customer_out' => $portion,
                                    'container_id' => (int) $asset['container_id'],
                                    'minimum_customer' => $portion,
                                ]);
                            } elseif ($transactionType === 'Lost') {
                                $movement = $pdo->prepare(
                                    'UPDATE container_assets
                                     SET total_quantity = total_quantity - :total_out,
                                         with_customers_quantity = with_customers_quantity - :customer_out
                                     WHERE container_id = :container_id
                                       AND total_quantity >= :minimum_total
                                       AND with_customers_quantity >= :minimum_customer'
                                );
                                $movement->execute([
                                    'total_out' => $portion,
                                    'customer_out' => $portion,
                                    'container_id' => (int) $asset['container_id'],
                                    'minimum_total' => $portion,
                                    'minimum_customer' => $portion,
                                ]);
                            } else {
                                $movement = $pdo->prepare(
                                    'UPDATE container_assets
                                     SET with_customers_quantity = with_customers_quantity - :customer_out,
                                         damaged_quantity = damaged_quantity + :damaged_in
                                     WHERE container_id = :container_id
                                       AND with_customers_quantity >= :minimum_customer'
                                );
                                $movement->execute([
                                    'customer_out' => $portion,
                                    'damaged_in' => $portion,
                                    'container_id' => (int) $asset['container_id'],
                                    'minimum_customer' => $portion,
                                ]);
                            }
                            if ($movement->rowCount() !== 1) {
                                throw new DomainException('Inventory changed during this transaction. Please retry.');
                            }
                            container_management_audit_balance(
                                $pdo,
                                $asset,
                                $transactionType,
                                $containerType,
                                $portion,
                                (int) $customerId
                            );
                            container_management_record_ledger(
                                $pdo,
                                (int) $customerId,
                                (int) $asset['container_id'],
                                $transactionType,
                                $portion,
                                null,
                                $returnStatuses[$transactionType],
                                $remarks,
                                $recordedBy
                            );
                            $remaining -= $portion;
                            if ($remaining === 0) {
                                break;
                            }
                        }
                    }

                    $pdo->commit();
                    container_management_set_flash($transactionType . ' gallon transaction recorded.');
                    header('Location: ' . app_base_url('modules/containers/index.php#gallon-ledger'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Gallon transaction failed: ' . $exception->getMessage());
                    $errors[] = $exception instanceof DomainException
                        ? $exception->getMessage()
                        : 'The gallon transaction could not be completed.';
                }
            }
        } elseif ($action === 'create_deposit') {
            $customerId = filter_var(
                $_POST['customer_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $ledgerIdInput = container_management_input($_POST, 'ledger_id');
            $ledgerId = null;
            if ($ledgerIdInput !== '') {
                $validLedgerId = filter_var(
                    $ledgerIdInput,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validLedgerId === false) {
                    $errors[] = 'Select a valid gallon ledger entry.';
                } else {
                    $ledgerId = (int) $validLedgerId;
                }
            }
            $depositAmount = container_management_input($_POST, 'deposit_amount');
            $depositRemarks = container_management_input($_POST, 'remarks');
            if ($customerId === false) {
                $errors[] = 'Select a valid customer for the deposit.';
            }
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $depositAmount)
                || (float) $depositAmount <= 0
                || (float) $depositAmount > 99999999.99
            ) {
                $errors[] = 'Deposit amount must be greater than zero and have no more than 2 decimal places.';
            }
            if (strlen($depositRemarks) > 255) {
                $errors[] = 'Deposit remarks must be 255 characters or fewer.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $customerCheck = $pdo->prepare(
                        'SELECT customer_id FROM customers WHERE customer_id = :customer_id LIMIT 1 FOR UPDATE'
                    );
                    $customerCheck->execute(['customer_id' => (int) $customerId]);
                    if ($customerCheck->fetchColumn() === false) {
                        throw new DomainException('The selected customer does not exist.');
                    }

                    if ($ledgerId !== null) {
                        $ledgerCheck = $pdo->prepare(
                            'SELECT customer_id, container_id, transaction_type, return_status
                             FROM gallon_ledgers
                             WHERE ledger_id = :ledger_id
                             LIMIT 1
                             FOR UPDATE'
                        );
                        $ledgerCheck->execute(['ledger_id' => $ledgerId]);
                        $ledger = $ledgerCheck->fetch();
                        if ($ledger === false
                            || (int) $ledger['customer_id'] !== (int) $customerId
                            || $ledger['transaction_type'] !== 'Borrowed'
                        ) {
                            throw new DomainException('The linked ledger entry must be a borrow recorded for this customer.');
                        }
                    }

                    $depositInsert = $pdo->prepare(
                        'INSERT INTO container_deposits
                            (customer_id, ledger_id, deposit_amount, refunded_amount, deposit_status, remarks)
                         VALUES
                            (:customer_id, :ledger_id, :deposit_amount, 0.00, \'Held\', :remarks)'
                    );
                    $depositInsert->execute([
                        'customer_id' => (int) $customerId,
                        'ledger_id' => $ledgerId,
                        'deposit_amount' => $depositAmount,
                        'remarks' => $depositRemarks !== '' ? $depositRemarks : null,
                    ]);
                    $depositId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Container Deposit Recorded',
                        'Recorded a refundable container deposit for customer ' . (int) $customerId . '.',
                        'container_deposits',
                        $depositId,
                        null,
                        [
                            'customer_id' => (int) $customerId,
                            'ledger_id' => $ledgerId,
                            'deposit_amount' => $depositAmount,
                            'refunded_amount' => '0.00',
                            'deposit_status' => 'Held',
                        ]
                    );
                    $pdo->commit();
                    container_management_set_flash('Container deposit recorded.');
                    header('Location: ' . app_base_url('modules/containers/index.php#deposits'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Container deposit creation failed: ' . $exception->getMessage());
                    $errors[] = $exception instanceof DomainException
                        ? $exception->getMessage()
                        : 'The container deposit could not be recorded.';
                }
            }
        } elseif ($action === 'refund_deposit') {
            $depositId = filter_var(
                $_POST['deposit_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $refundAmount = container_management_input($_POST, 'refund_amount');
            if ($depositId === false) {
                $errors[] = 'Select a valid deposit record.';
            }
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $refundAmount)
                || (float) $refundAmount <= 0
                || (float) $refundAmount > 99999999.99
            ) {
                $errors[] = 'Refund amount must be greater than zero and have no more than 2 decimal places.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $depositStatement = $pdo->prepare(
                        'SELECT deposit_amount, refunded_amount, deposit_status
                         FROM container_deposits
                         WHERE deposit_id = :deposit_id
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $depositStatement->execute(['deposit_id' => (int) $depositId]);
                    $deposit = $depositStatement->fetch();
                    if ($deposit === false) {
                        throw new DomainException('The selected deposit no longer exists.');
                    }
                    if (!in_array($deposit['deposit_status'], ['Held', 'Partially Refunded'], true)) {
                        throw new DomainException('This deposit is not eligible for a refund.');
                    }

                    $remainingDeposit = round(
                        (float) $deposit['deposit_amount'] - (float) $deposit['refunded_amount'],
                        2
                    );
                    if ((float) $refundAmount > $remainingDeposit) {
                        throw new DomainException('Refund cannot exceed the remaining refundable deposit.');
                    }
                    $newRefundedAmount = round((float) $deposit['refunded_amount'] + (float) $refundAmount, 2);
                    $newStatus = $newRefundedAmount >= (float) $deposit['deposit_amount']
                        ? 'Refunded'
                        : 'Partially Refunded';
                    $pdo->prepare(
                        'UPDATE container_deposits
                         SET refunded_amount = :refunded_amount,
                             deposit_status = :deposit_status,
                             refund_date = CURRENT_TIMESTAMP
                         WHERE deposit_id = :deposit_id'
                    )->execute([
                        'refunded_amount' => number_format($newRefundedAmount, 2, '.', ''),
                        'deposit_status' => $newStatus,
                        'deposit_id' => (int) $depositId,
                    ]);
                    audit_log_record(
                       $pdo,
                       'Container Deposit Refunded',
                       'Refunded ₱' . number_format((float) $refundAmount, 2)
                           . ' from container deposit ' . (int) $depositId . '.',
                       'container_deposits',
                       (int) $depositId,
                       [
                           'refunded_amount' => $deposit['refunded_amount'],
                           'deposit_status' => $deposit['deposit_status'],
                       ],
                       [
                           'refunded_amount' => number_format($newRefundedAmount, 2, '.', ''),
                           'deposit_status' => $newStatus,
                           'refund_amount' => number_format((float) $refundAmount, 2, '.', ''),
                       ]
                    );
                    $pdo->prepare(
                        "INSERT INTO financial_transactions
                            (transaction_type, reference_table, reference_id, amount,
                             recorded_by, description)
                         VALUES
                            ('Deposit Refund', 'container_deposits', :reference_id, :amount,
                             :recorded_by, :description)"
                    )->execute([
                        'reference_id' => (int) $depositId,
                        'amount' => number_format((float) $refundAmount, 2, '.', ''),
                        'recorded_by' => (int) current_user()['user_id'],
                        'description' => 'Refundable container deposit #' . (int) $depositId,
                    ]);
                    $pdo->commit();
                    container_management_set_flash('Deposit refund recorded.');
                    header('Location: ' . app_base_url('modules/containers/index.php#deposits'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Container deposit refund failed: ' . $exception->getMessage());
                    $errors[] = $exception instanceof DomainException
                        ? $exception->getMessage()
                        : 'The deposit refund could not be processed.';
                }
            }
        } elseif ($action === 'forfeit_deposit') {
            $depositId = filter_var(
                $_POST['deposit_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($depositId === false) {
                $errors[] = 'Select a valid deposit record.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $depositStatement = $pdo->prepare(
                        'SELECT deposit_amount, refunded_amount, deposit_status
                         FROM container_deposits
                         WHERE deposit_id = :deposit_id
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $depositStatement->execute(['deposit_id' => (int) $depositId]);
                    $deposit = $depositStatement->fetch();
                    if ($deposit === false) {
                        throw new DomainException('The selected deposit no longer exists.');
                    }
                    if (!in_array($deposit['deposit_status'], ['Held', 'Partially Refunded'], true)
                        || (float) $deposit['refunded_amount'] >= (float) $deposit['deposit_amount']
                    ) {
                        throw new DomainException('This deposit cannot be forfeited.');
                    }
                    $remainingDeposit = round(
                        (float) $deposit['deposit_amount'] - (float) $deposit['refunded_amount'],
                        2
                    );
                    $pdo->prepare(
                        'UPDATE container_deposits SET deposit_status = \'Forfeited\' WHERE deposit_id = :deposit_id'
                    )->execute(['deposit_id' => (int) $depositId]);
                    audit_log_record(
                        $pdo,
                        'Container Deposit Forfeited',
                        'Forfeited the remaining balance of container deposit ' . (int) $depositId . '.',
                        'container_deposits',
                        (int) $depositId,
                        ['deposit_status' => $deposit['deposit_status']],
                        [
                            'deposit_status' => 'Forfeited',
                            'forfeited_amount' => number_format($remainingDeposit, 2, '.', ''),
                        ]
                    );
                    $pdo->prepare(
                        "INSERT INTO financial_transactions
                            (transaction_type, reference_table, reference_id, amount,
                             recorded_by, description)
                         VALUES
                            ('Other', 'container_deposits', :reference_id, :amount,
                             :recorded_by, :description)"
                    )->execute([
                        'reference_id' => (int) $depositId,
                        'amount' => number_format($remainingDeposit, 2, '.', ''),
                        'recorded_by' => (int) current_user()['user_id'],
                        'description' => 'Forfeited refundable deposit #' . (int) $depositId,
                    ]);
                    $pdo->commit();
                    container_management_set_flash('Remaining deposit balance forfeited.');
                    header('Location: ' . app_base_url('modules/containers/index.php#deposits'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Container deposit forfeiture failed: ' . $exception->getMessage());
                    $errors[] = $exception instanceof DomainException
                        ? $exception->getMessage()
                        : 'The deposit could not be forfeited.';
                }
            }
        } else {
            http_response_code(400);
            $errors[] = 'The requested container management action is not valid.';
        }
    }
}

$customerStatement = $pdo->query(
    'SELECT customer_id, customer_name, customer_code, customer_status
     FROM customers
     ORDER BY customer_status = \'Active\' DESC, customer_name'
);
$customers = $customerStatement->fetchAll();
$customersById = [];
foreach ($customers as $customer) {
    $customersById[(int) $customer['customer_id']] = $customer;
}

$assetStatement = $pdo->query(
    "SELECT container_id, container_type, total_quantity, in_station_quantity,
            with_customers_quantity, damaged_quantity, updated_at
     FROM container_assets
     WHERE container_type IN ('Round', 'Slim')
     ORDER BY container_id"
);
$assetRows = $assetStatement->fetchAll();
$assetsByType = ['Round' => [], 'Slim' => []];
$inventoryByType = [
    'Round' => ['total_quantity' => 0, 'in_station_quantity' => 0, 'with_customers_quantity' => 0, 'damaged_quantity' => 0],
    'Slim' => ['total_quantity' => 0, 'in_station_quantity' => 0, 'with_customers_quantity' => 0, 'damaged_quantity' => 0],
];
foreach ($assetRows as $asset) {
    $type = $asset['container_type'];
    $assetsByType[$type][] = $asset;
    foreach ($inventoryByType[$type] as $quantityField => $quantity) {
        $inventoryByType[$type][$quantityField] += (int) $asset[$quantityField];
    }
}

$ledgerStatement = $pdo->query(
    'SELECT gl.ledger_id, gl.customer_id, c.customer_name, gl.container_id,
            ca.container_type, gl.transaction_type, gl.quantity, gl.transaction_date,
            gl.due_return_date, gl.return_status, gl.remarks
     FROM gallon_ledgers gl
     INNER JOIN customers c ON c.customer_id = gl.customer_id
     INNER JOIN container_assets ca ON ca.container_id = gl.container_id
     WHERE ca.container_type IN (\'Round\', \'Slim\')
     ORDER BY gl.customer_id, gl.container_id, gl.transaction_date, gl.ledger_id'
);
$ledgerEvents = $ledgerStatement->fetchAll();
$balancesByCustomer = [];
$borrowQueues = [];
$today = date('Y-m-d');
foreach ($ledgerEvents as $event) {
    $customerId = (int) $event['customer_id'];
    $containerId = (int) $event['container_id'];
    $type = $event['container_type'];
    $quantity = (int) $event['quantity'];
    $key = $customerId . ':' . $containerId;
    $balancesByCustomer[$customerId][$type] = $balancesByCustomer[$customerId][$type] ?? 0;

    if ($event['transaction_type'] === 'Borrowed') {
        $balancesByCustomer[$customerId][$type] += $quantity;
        $borrowQueues[$key][] = [
            'ledger_id' => (int) $event['ledger_id'],
            'customer_id' => $customerId,
            'customer_name' => $event['customer_name'],
            'container_type' => $type,
            'due_return_date' => $event['due_return_date'],
            'remaining' => $quantity,
        ];
    } elseif (in_array($event['transaction_type'], ['Returned', 'Lost', 'Damaged'], true)) {
        $balancesByCustomer[$customerId][$type] -= $quantity;
        $remainingToApply = $quantity;
        if (isset($borrowQueues[$key])) {
            foreach ($borrowQueues[$key] as &$borrowBatch) {
                $portion = min($remainingToApply, $borrowBatch['remaining']);
                $borrowBatch['remaining'] -= $portion;
                $remainingToApply -= $portion;
                if ($remainingToApply === 0) {
                    break;
                }
            }
            unset($borrowBatch);
        }
    }
}

$overdueBatches = [];
$openBorrowLedgerIds = [];
foreach ($borrowQueues as $batches) {
    foreach ($batches as $batch) {
        if ($batch['remaining'] > 0) {
            $openBorrowLedgerIds[$batch['ledger_id']] = true;
        }
        if ($batch['remaining'] > 0
            && $batch['due_return_date'] !== null
            && $batch['due_return_date'] < $today
        ) {
            $overdueBatches[] = $batch;
        }
    }
}
usort($overdueBatches, static function (array $left, array $right): int {
    return [$left['due_return_date'], $left['customer_name']] <=> [$right['due_return_date'], $right['customer_name']];
});

$borrowLedgerChoices = [];
foreach ($ledgerEvents as $event) {
    if ($event['transaction_type'] === 'Borrowed'
        && in_array($event['return_status'], ['Pending', 'Overdue'], true)
        && isset($openBorrowLedgerIds[(int) $event['ledger_id']])
    ) {
        $borrowLedgerChoices[] = $event;
    }
}

$balanceRows = [];
foreach ($customers as $customer) {
    $customerId = (int) $customer['customer_id'];
    $roundBalance = (int) ($balancesByCustomer[$customerId]['Round'] ?? 0);
    $slimBalance = (int) ($balancesByCustomer[$customerId]['Slim'] ?? 0);
    $balanceRows[] = [
        'customer' => $customer,
        'round_balance' => $roundBalance,
        'slim_balance' => $slimBalance,
        'total_balance' => $roundBalance + $slimBalance,
    ];
}

$depositStatement = $pdo->query(
    'SELECT d.deposit_id, d.customer_id, c.customer_name, d.ledger_id,
            d.deposit_amount, d.refunded_amount, d.deposit_date, d.refund_date,
            d.deposit_status, d.remarks
     FROM container_deposits d
     INNER JOIN customers c ON c.customer_id = d.customer_id
     ORDER BY d.deposit_date DESC, d.deposit_id DESC'
);
$deposits = $depositStatement->fetchAll();

$recentLedger = array_reverse($ledgerEvents);
$recentLedger = array_slice($recentLedger, 0, 100);
$pageTitle = 'Container & Gallon Management';
$activeMenu = 'containers';
require __DIR__ . '/../../includes/header.php';
?>
<section class="containers-page" aria-labelledby="containers-title">
    <div class="containers-page-heading">
        <div>
            <h1 class="page-heading" id="containers-title">Container & Gallon Management</h1>
            <p class="page-description">Track round and slim gallons, customer balances, overdue returns, and refundable deposits.</p>
        </div>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="containers-alert containers-alert-success" role="status"><?= escape_html((string) $flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="containers-alert containers-alert-error" role="alert">
            <strong>Action could not be completed:</strong>
            <ul><?php foreach (array_unique($errors) as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <section class="containers-panel" id="inventory" aria-labelledby="inventory-title">
        <div class="containers-panel-heading">
            <div><h2 id="inventory-title">Gallon inventory</h2><p>Counts are updated in the same transaction as each gallon ledger entry.</p></div>
        </div>
        <div class="containers-inventory-grid">
            <?php foreach ($containerTypes as $type): ?>
                <article class="containers-inventory-card">
                    <div class="containers-inventory-title"><span class="containers-gallon-icon" aria-hidden="true">G</span><h3><?= escape_html($type) ?> gallons</h3></div>
                    <dl>
                        <div><dt>Total tracked</dt><dd><?= (int) $inventoryByType[$type]['total_quantity'] ?></dd></div>
                        <div><dt>Inside station</dt><dd><?= (int) $inventoryByType[$type]['in_station_quantity'] ?></dd></div>
                        <div><dt>With customers</dt><dd><?= (int) $inventoryByType[$type]['with_customers_quantity'] ?></dd></div>
                        <div><dt>Damaged</dt><dd><?= (int) $inventoryByType[$type]['damaged_quantity'] ?></dd></div>
                    </dl>
                    <?php if (count($assetsByType[$type]) > 1): ?>
                        <p class="containers-warning">Multiple asset rows exist for this type; transactions allocate across them.</p>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <form class="containers-inline-form" method="post" action="<?= escape_html(app_base_url('modules/containers/index.php#inventory')) ?>">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_stock">
            <label><span>Type</span><select name="container_type" required><option value="Round">Round</option><option value="Slim">Slim</option></select></label>
            <label><span>Gallons received</span><input type="number" name="quantity" min="1" max="1000000" step="1" required></label>
            <button class="containers-primary-button" type="submit">Add station stock</button>
        </form>
    </section>

    <section class="containers-panel" id="gallon-ledger" aria-labelledby="transaction-title">
        <div class="containers-panel-heading">
            <div><h2 id="transaction-title">Record gallon transaction</h2><p>Borrowed gallons leave station stock; returns, losses, and damage update customer balance and inventory atomically. Full-for-empty swaps are recorded without changing net stock or customer balance.</p></div>
        </div>
        <?php if ($customers === []): ?>
            <p class="containers-empty">Add a customer before recording gallon transactions.</p>
        <?php elseif ($assetRows === []): ?>
            <p class="containers-empty">Add round or slim station stock before recording gallon transactions.</p>
        <?php else: ?>
            <form class="containers-form" method="post" action="<?= escape_html(app_base_url('modules/containers/index.php#gallon-ledger')) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="record_gallon_transaction">
                <div class="containers-form-grid">
                    <label><span>Customer <i>*</i></span><select name="customer_id" required><option value="">Choose customer</option>
                        <?php foreach ($customers as $customer): ?>
                            <option value="<?= (int) $customer['customer_id'] ?>"><?= escape_html($customer['customer_name'] . ($customer['customer_status'] === 'Active' ? '' : ' (Inactive)')) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><span>Gallon type <i>*</i></span><select name="container_type" required><option value="Round">Round</option><option value="Slim">Slim</option></select></label>
                    <label><span>Transaction <i>*</i></span><select name="transaction_type" required>
                        <?php foreach ($transactionTypes as $type): ?><option value="<?= escape_html($type) ?>"><?= escape_html($type) ?></option><?php endforeach; ?>
                    </select></label>
                    <label><span>Quantity <i>*</i></span><input type="number" name="quantity" min="1" max="1000000" step="1" required value="1"></label>
                    <label><span>Due return date (required for Borrowed)</span><input type="date" name="due_return_date"></label>
                    <label><span>Remarks</span><input type="text" name="remarks" maxlength="255"></label>
                </div>
                <button class="containers-primary-button" type="submit">Record transaction</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="containers-panel" aria-labelledby="balance-title">
        <div class="containers-panel-heading">
            <div><h2 id="balance-title">Customer gallon balances</h2><p>Outstanding counts are borrowed less returned, lost, or damaged gallons.</p></div>
        </div>
        <div class="containers-table-wrap">
            <table class="containers-table">
                <thead><tr><th>Customer</th><th>Round borrowed</th><th>Slim borrowed</th><th>Total outstanding</th></tr></thead>
                <tbody>
                    <?php if ($balanceRows === []): ?>
                        <tr><td class="containers-empty-cell" colspan="4">No customers are available.</td></tr>
                    <?php else: ?>
                        <?php foreach ($balanceRows as $balanceRow): ?>
                            <tr>
                                <td><strong><?= escape_html($balanceRow['customer']['customer_name']) ?></strong><small><?= escape_html($balanceRow['customer']['customer_status']) ?></small></td>
                                <td><?= (int) $balanceRow['round_balance'] ?></td>
                                <td><?= (int) $balanceRow['slim_balance'] ?></td>
                                <td><strong><?= (int) $balanceRow['total_balance'] ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="containers-panel" aria-labelledby="overdue-title">
        <div class="containers-panel-heading">
            <div><h2 id="overdue-title">Overdue borrowed gallons</h2><p>Open borrow quantities past their due date, reduced FIFO by later return, loss, and damage transactions.</p></div>
            <span class="containers-count-badge"><?= count($overdueBatches) ?> overdue</span>
        </div>
        <div class="containers-table-wrap">
            <table class="containers-table">
                <thead><tr><th>Customer</th><th>Type</th><th>Still outstanding</th><th>Due date</th><th>Days overdue</th></tr></thead>
                <tbody>
                    <?php if ($overdueBatches === []): ?>
                        <tr><td class="containers-empty-cell" colspan="5">No overdue borrowed gallons.</td></tr>
                    <?php else: ?>
                        <?php foreach ($overdueBatches as $batch): ?>
                            <?php $daysLate = (new DateTimeImmutable($batch['due_return_date']))->diff(new DateTimeImmutable($today))->days; ?>
                            <tr>
                                <td><?= escape_html($batch['customer_name']) ?></td>
                                <td><?= escape_html($batch['container_type']) ?></td>
                                <td><?= (int) $batch['remaining'] ?></td>
                                <td><span class="containers-overdue-date"><?= escape_html($batch['due_return_date']) ?></span></td>
                                <td><?= (int) $daysLate ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="containers-panel" id="deposits" aria-labelledby="deposit-title">
        <div class="containers-panel-heading">
            <div><h2 id="deposit-title">Container deposits</h2><p>Track refundable deposits, partial/full refunds, and forfeitures.</p></div>
        </div>
        <?php if ($customers === []): ?>
            <p class="containers-empty">Add a customer before recording a deposit.</p>
        <?php else: ?>
            <form class="containers-form" method="post" action="<?= escape_html(app_base_url('modules/containers/index.php#deposits')) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="create_deposit">
                <div class="containers-form-grid">
                    <label><span>Customer <i>*</i></span><select name="customer_id" required><option value="">Choose customer</option>
                        <?php foreach ($customers as $customer): ?>
                            <option value="<?= (int) $customer['customer_id'] ?>"><?= escape_html($customer['customer_name']) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><span>Link to borrowed gallon (optional)</span><select name="ledger_id"><option value="">No ledger link</option>
                        <?php foreach ($borrowLedgerChoices as $ledger): ?>
                            <option value="<?= (int) $ledger['ledger_id'] ?>">
                                <?= escape_html($ledger['customer_name'] . ' · ' . $ledger['container_type'] . ' · ' . $ledger['transaction_date'] . ' · ' . $ledger['quantity'] . ' gallon(s)') ?>
                            </option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><span>Deposit amount (₱) <i>*</i></span><input type="number" name="deposit_amount" min="0.01" max="99999999.99" step="0.01" required></label>
                    <label><span>Remarks</span><input type="text" name="remarks" maxlength="255"></label>
                </div>
                <button class="containers-primary-button" type="submit">Record deposit</button>
            </form>
        <?php endif; ?>

        <div class="containers-table-wrap containers-deposit-table-wrap">
            <table class="containers-table">
                <thead><tr><th>Customer</th><th>Deposit date</th><th>Deposit</th><th>Refunded</th><th>Remaining</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if ($deposits === []): ?>
                        <tr><td class="containers-empty-cell" colspan="7">No container deposits recorded.</td></tr>
                    <?php else: ?>
                        <?php foreach ($deposits as $deposit): ?>
                            <?php $remainingDeposit = max(0, round((float) $deposit['deposit_amount'] - (float) $deposit['refunded_amount'], 2)); ?>
                            <tr>
                                <td><strong><?= escape_html($deposit['customer_name']) ?></strong><?php if ($deposit['ledger_id'] !== null): ?><small>Ledger #<?= (int) $deposit['ledger_id'] ?></small><?php endif; ?></td>
                                <td><?= escape_html($deposit['deposit_date']) ?></td>
                                <td>₱<?= number_format((float) $deposit['deposit_amount'], 2) ?></td>
                                <td>₱<?= number_format((float) $deposit['refunded_amount'], 2) ?></td>
                                <td>₱<?= number_format($remainingDeposit, 2) ?></td>
                                <td><span class="containers-deposit-status containers-deposit-<?= escape_html(strtolower(str_replace(' ', '-', $deposit['deposit_status']))) ?>"><?= escape_html($deposit['deposit_status']) ?></span></td>
                                <td class="containers-deposit-actions">
                                    <?php if ($remainingDeposit > 0 && in_array($deposit['deposit_status'], ['Held', 'Partially Refunded'], true)): ?>
                                        <form method="post" action="<?= escape_html(app_base_url('modules/containers/index.php#deposits')) ?>" class="containers-refund-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="refund_deposit">
                                            <input type="hidden" name="deposit_id" value="<?= (int) $deposit['deposit_id'] ?>">
                                            <label class="containers-refund-input"><span class="visually-hidden">Refund amount in pesos</span><input type="number" name="refund_amount" min="0.01" max="<?= number_format($remainingDeposit, 2, '.', '') ?>" step="0.01" required placeholder="₱ amount"></label>
                                            <button type="submit">Refund</button>
                                        </form>
                                        <form method="post" action="<?= escape_html(app_base_url('modules/containers/index.php#deposits')) ?>" data-confirm="Forfeit the remaining deposit balance?">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="forfeit_deposit">
                                            <input type="hidden" name="deposit_id" value="<?= (int) $deposit['deposit_id'] ?>">
                                            <button class="containers-forfeit-button" type="submit">Forfeit</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="containers-muted">No action available</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="containers-panel" aria-labelledby="ledger-title">
        <div class="containers-panel-heading">
            <div><h2 id="ledger-title">Gallon transaction history</h2><p>Most recent 100 transactions.</p></div>
        </div>
        <div class="containers-table-wrap">
            <table class="containers-table">
                <thead><tr><th>Date</th><th>Customer</th><th>Type</th><th>Transaction</th><th>Quantity</th><th>Due date</th><th>Status</th><th>Remarks</th></tr></thead>
                <tbody>
                    <?php if ($recentLedger === []): ?>
                        <tr><td class="containers-empty-cell" colspan="8">No gallon transactions recorded.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentLedger as $ledger): ?>
                            <?php
                            $isOpenBorrow = $ledger['transaction_type'] === 'Borrowed'
                                && isset($openBorrowLedgerIds[(int) $ledger['ledger_id']]);
                            $isOverdue = $isOpenBorrow
                                && $ledger['due_return_date'] !== null
                                && $ledger['due_return_date'] < $today;
                            $displayReturnStatus = $ledger['transaction_type'] === 'Borrowed' && !$isOpenBorrow
                                ? 'Balance closed'
                                : ($isOverdue ? 'Overdue' : $ledger['return_status']);
                            ?>
                            <tr>
                                <td><?= escape_html($ledger['transaction_date']) ?></td>
                                <td><?= escape_html($ledger['customer_name']) ?></td>
                                <td><?= escape_html($ledger['container_type']) ?></td>
                                <td><?= escape_html($ledger['transaction_type']) ?></td>
                                <td><?= (int) $ledger['quantity'] ?></td>
                                <td><?= escape_html((string) ($ledger['due_return_date'] ?? '—')) ?></td>
                                <td><span class="containers-ledger-status<?= $isOverdue ? ' is-overdue' : '' ?>"><?= escape_html($displayReturnStatus) ?></span></td>
                                <td><?= escape_html((string) ($ledger['remarks'] ?? '—')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php
require __DIR__ . '/../../includes/footer.php';