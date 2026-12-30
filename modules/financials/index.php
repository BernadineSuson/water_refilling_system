<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_any_role(['Owner/Admin', 'Station Cashier']);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/audit-log.php';

$financeViews = [
    'payments' => ['title' => 'Customer Payments', 'menu' => 'payments'],
    'expenses' => ['title' => 'Operating Expenses', 'menu' => 'expenses'],
    'remittances' => ['title' => 'Cashier Remittance & Shift Closing', 'menu' => 'remittances'],
    'financials' => ['title' => 'Financial Transactions', 'menu' => 'financials'],
];
$financeView = isset($financeView) && isset($financeViews[$financeView])
    ? $financeView
    : 'financials';
$financeRoute = isset($financeRoute) && is_string($financeRoute)
    ? $financeRoute
    : 'modules/financials/index.php';
$financeTitle = $financeViews[$financeView]['title'];
$activeMenu = $financeViews[$financeView]['menu'];
$actor = current_user();
$actorId = (int) ($actor['user_id'] ?? 0);
$actorName = (string) ($actor['display_name'] ?? $actor['username'] ?? 'Cashier');
$stationTimezone = new DateTimeZone('Asia/Manila');
$today = (new DateTimeImmutable('now', $stationTimezone))->format('Y-m-d');
$errors = [];
$flashMessage = $_SESSION['finance_flash'] ?? '';
unset($_SESSION['finance_flash']);

function finance_input(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function finance_valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function finance_amount_cents(string $value): ?int
{
    if (preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $value) !== 1) {
        return null;
    }

    $parts = explode('.', $value, 2);
    $whole = (int) $parts[0];
    $fraction = isset($parts[1]) ? (int) str_pad($parts[1], 2, '0') : 0;
    if ($whole > 9999999999 || ($whole === 9999999999 && $fraction > 99)) {
        return null;
    }

    return $whole * 100 + $fraction;
}

function finance_rollback(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

function finance_redirect(string $route, string $date, string $anchor): void
{
    header('Location: ' . app_base_url($route) . '?date=' . rawurlencode($date) . '#' . $anchor);
    exit;
}

function finance_shift_totals(PDO $pdo, int $userId, string $date): array
{
    $nextDate = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    $paymentStatement = $pdo->prepare(
        "SELECT
             COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN payment_amount ELSE 0 END), 0) AS cash_collections,
             COALESCE(SUM(CASE WHEN payment_method = 'GCash' THEN payment_amount ELSE 0 END), 0) AS gcash_collections,
             COALESCE(SUM(CASE WHEN payment_method NOT IN ('Cash', 'GCash') THEN payment_amount ELSE 0 END), 0) AS other_collections
         FROM payments
         WHERE received_by = :user_id
           AND payment_status = 'Completed'
           AND payment_date >= :start_date
           AND payment_date < :end_date"
    );
    $paymentStatement->execute([
        'user_id' => $userId,
        'start_date' => $date . ' 00:00:00',
        'end_date' => $nextDate . ' 00:00:00',
    ]);
    $paymentTotals = $paymentStatement->fetch() ?: [];

    $remittanceStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(rider_remittance), 0)
         FROM shift_remittances
         WHERE user_id = :user_id AND shift_date = :shift_date AND trip_id IS NOT NULL'
    );
    $remittanceStatement->execute(['user_id' => $userId, 'shift_date' => $date]);

    $depositStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(deposit_amount), 0)
         FROM container_deposits
         WHERE deposit_date >= :start_date AND deposit_date < :end_date'
    );
    $depositStatement->execute([
        'start_date' => $date . ' 00:00:00',
        'end_date' => $nextDate . ' 00:00:00',
    ]);

    $refundStatement = $pdo->prepare(
        "SELECT COALESCE(SUM(refund_amount), 0)
         FROM (
             SELECT ft.amount AS refund_amount
             FROM financial_transactions ft
             WHERE ft.transaction_type = 'Deposit Refund'
               AND ft.transaction_date >= :start_date
               AND ft.transaction_date < :end_date
             UNION ALL
             SELECT d.refunded_amount AS refund_amount
             FROM container_deposits d
             WHERE d.refunded_amount > 0
               AND d.refund_date >= :fallback_start
               AND d.refund_date < :fallback_end
               AND NOT EXISTS (
                   SELECT 1
                   FROM financial_transactions existing_refund
                   WHERE existing_refund.transaction_type = 'Deposit Refund'
                     AND existing_refund.reference_table = 'container_deposits'
                     AND existing_refund.reference_id = d.deposit_id
               )
         ) refunds"
    );
    $refundStatement->execute([
        'start_date' => $date . ' 00:00:00',
        'end_date' => $nextDate . ' 00:00:00',
        'fallback_start' => $date . ' 00:00:00',
        'fallback_end' => $nextDate . ' 00:00:00',
    ]);

    $expenseStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(amount), 0)
         FROM expenses
         WHERE paid_by = :user_id
           AND expense_date >= :start_date
           AND expense_date < :end_date'
    );
    $expenseStatement->execute([
        'user_id' => $userId,
        'start_date' => $date . ' 00:00:00',
        'end_date' => $nextDate . ' 00:00:00',
    ]);

    return [
        'cash_collections' => (float) ($paymentTotals['cash_collections'] ?? 0),
        'gcash_collections' => (float) ($paymentTotals['gcash_collections'] ?? 0),
        'other_collections' => (float) ($paymentTotals['other_collections'] ?? 0),
        'rider_remittance' => (float) $remittanceStatement->fetchColumn(),
        'deposits_collected' => (float) $depositStatement->fetchColumn(),
        'deposits_refunded' => (float) $refundStatement->fetchColumn(),
        'total_expenses' => (float) $expenseStatement->fetchColumn(),
    ];
}

$reportDate = finance_input($_GET, 'date');
if (!finance_valid_date($reportDate)) {
    $reportDate = $today;
}

$financeRoutes = [
    'payments' => 'modules/payments/index.php',
    'expenses' => 'modules/expenses/index.php',
    'remittances' => 'modules/remittances/index.php',
    'financials' => 'modules/financials/index.php',
];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = finance_input($_POST, 'action');

        if ($action === 'record_payment') {
            $orderId = filter_var(
                $_POST['order_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $paymentMethod = finance_input($_POST, 'payment_method');
            $paymentAmount = finance_input($_POST, 'payment_amount');
            $referenceNumber = finance_input($_POST, 'reference_number');
            $amountCents = finance_amount_cents($paymentAmount);

            if ($orderId === false) {
                $errors[] = 'Select a valid customer order.';
            }
            if (!in_array($paymentMethod, ['Cash', 'GCash'], true)) {
                $errors[] = 'Select Cash or GCash as the payment method.';
            }
            if ($amountCents === null || $amountCents <= 0) {
                $errors[] = 'Payment must be greater than zero and have no more than 2 decimal places.';
            }
            if (strlen($referenceNumber) > 100) {
                $errors[] = 'Payment reference must be 100 characters or fewer.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $orderStatement = $pdo->prepare(
                        'SELECT order_id, order_number, total_amount, payment_status, delivery_status
                         FROM orders
                         WHERE order_id = :order_id
                         FOR UPDATE'
                    );
                    $orderStatement->execute(['order_id' => (int) $orderId]);
                    $order = $orderStatement->fetch();
                    if ($order === false) {
                        throw new DomainException('The selected order no longer exists.');
                    }
                    if ($order['delivery_status'] === 'Cancelled') {
                        throw new DomainException('A cancelled order cannot receive a payment.');
                    }

                    $paidStatement = $pdo->prepare(
                        "SELECT COALESCE(SUM(payment_amount), 0)
                         FROM payments
                         WHERE order_id = :order_id AND payment_status = 'Completed'"
                    );
                    $paidStatement->execute(['order_id' => (int) $orderId]);
                    $paidCents = (int) round((float) $paidStatement->fetchColumn() * 100);
                    $orderTotalCents = (int) round((float) $order['total_amount'] * 100);
                    if ($amountCents > $orderTotalCents - $paidCents) {
                        throw new DomainException('Payment cannot exceed the remaining order balance.');
                    }

                    $paymentInsert = $pdo->prepare(
                        "INSERT INTO payments
                            (order_id, payment_method, payment_amount, payment_status,
                             received_by, reference_number)
                         VALUES
                            (:order_id, :payment_method, :payment_amount, 'Completed',
                             :received_by, :reference_number)"
                    );
                    $paymentInsert->execute([
                        'order_id' => (int) $orderId,
                        'payment_method' => $paymentMethod,
                        'payment_amount' => number_format($amountCents / 100, 2, '.', ''),
                        'received_by' => $actorId,
                        'reference_number' => $referenceNumber !== '' ? $referenceNumber : null,
                    ]);
                    $paymentId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Payment Recorded',
                        'Recorded a customer payment for order ' . $order['order_number'] . '.',
                        'payments',
                        $paymentId,
                        null,
                        [
                            'order_id' => (int) $orderId,
                            'payment_method' => $paymentMethod,
                            'payment_amount' => number_format($amountCents / 100, 2, '.', ''),
                            'payment_status' => 'Completed',
                        ]
                    );
                    $newPaymentStatus = $paidCents + $amountCents >= $orderTotalCents
                        ? 'Paid'
                        : 'Partially Paid';
                    $pdo->prepare(
                        'UPDATE orders SET payment_status = :payment_status WHERE order_id = :order_id'
                    )->execute([
                        'payment_status' => $newPaymentStatus,
                        'order_id' => (int) $orderId,
                    ]);
                    if ($newPaymentStatus !== $order['payment_status']) {
                        audit_log_record(
                            $pdo,
                            'Order Payment Status Changed',
                            'Updated payment status for order ' . $order['order_number'] . '.',
                            'orders',
                            (int) $orderId,
                            ['payment_status' => $order['payment_status']],
                            ['payment_status' => $newPaymentStatus]
                        );
                    }

                    $transactionInsert = $pdo->prepare(
                        "INSERT INTO financial_transactions
                            (transaction_type, reference_table, reference_id, amount,
                             recorded_by, description)
                         VALUES
                            ('Payment', 'payments', :reference_id, :amount,
                             :recorded_by, :description)"
                    );
                    $transactionInsert->execute([
                        'reference_id' => $paymentId,
                        'amount' => number_format($amountCents / 100, 2, '.', ''),
                        'recorded_by' => $actorId,
                        'description' => 'Order ' . $order['order_number'] . ' · ' . $paymentMethod,
                    ]);

                    $pdo->commit();
                    $_SESSION['finance_flash'] = 'Customer payment recorded.';
                    finance_redirect($financeRoute, $reportDate, 'finance-payment-history');
                } catch (DomainException $exception) {
                    finance_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (Throwable $exception) {
                    finance_rollback($pdo);
                    error_log('Cashier customer payment failed: ' . $exception->getMessage());
                    $errors[] = 'The payment could not be recorded. No payment or financial transaction was saved.';
                }
            }
        } elseif ($action === 'record_expense') {
            $category = finance_input($_POST, 'expense_category');
            $description = finance_input($_POST, 'description');
            $expenseAmount = finance_input($_POST, 'amount');
            $amountCents = finance_amount_cents($expenseAmount);
            if ($category === '' || strlen($category) > 100) {
                $errors[] = 'Enter an expense category of 100 characters or fewer.';
            }
            if (strlen($description) > 255) {
                $errors[] = 'Expense description must be 255 characters or fewer.';
            }
            if ($amountCents === null || $amountCents <= 0) {
                $errors[] = 'Expense amount must be greater than zero and have no more than 2 decimal places.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $expenseInsert = $pdo->prepare(
                        'INSERT INTO expenses
                            (expense_category, description, amount, paid_by)
                         VALUES
                            (:expense_category, :description, :amount, :paid_by)'
                    );
                    $expenseInsert->execute([
                        'expense_category' => $category,
                        'description' => $description !== '' ? $description : null,
                        'amount' => number_format($amountCents / 100, 2, '.', ''),
                        'paid_by' => $actorId,
                    ]);
                    $expenseId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Expense Recorded',
                        'Recorded a ' . $category . ' operating expense.',
                        'expenses',
                        $expenseId,
                        null,
                        [
                            'expense_category' => $category,
                            'description' => $description !== '' ? $description : null,
                            'amount' => number_format($amountCents / 100, 2, '.', ''),
                        ]
                    );
                    $pdo->prepare(
                        "INSERT INTO financial_transactions
                            (transaction_type, reference_table, reference_id, amount,
                             recorded_by, description)
                         VALUES
                            ('Expense', 'expenses', :reference_id, :amount,
                             :recorded_by, :description)"
                    )->execute([
                        'reference_id' => $expenseId,
                        'amount' => number_format($amountCents / 100, 2, '.', ''),
                        'recorded_by' => $actorId,
                        'description' => $category . ($description !== '' ? ' · ' . $description : ''),
                    ]);
                    $pdo->commit();
                    $_SESSION['finance_flash'] = 'Operating expense recorded.';
                    finance_redirect($financeRoute, $reportDate, 'finance-expense-history');
                } catch (Throwable $exception) {
                    finance_rollback($pdo);
                    error_log('Cashier operating expense failed: ' . $exception->getMessage());
                    $errors[] = 'The expense could not be recorded. No expense or financial transaction was saved.';
                }
            }
        } elseif ($action === 'record_rider_remittance') {
            $tripId = filter_var(
                $_POST['trip_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $remittanceAmount = finance_input($_POST, 'rider_remittance');
            $amountCents = finance_amount_cents($remittanceAmount);
            $remittanceDate = finance_input($_POST, 'shift_date');
            if ($tripId === false) {
                $errors[] = 'Select a valid completed delivery trip.';
            }
            if ($amountCents === null || $amountCents <= 0) {
                $errors[] = 'Remittance must be greater than zero and have no more than 2 decimal places.';
            }
            if (!finance_valid_date($remittanceDate) || $remittanceDate > $today) {
                $errors[] = 'Select a valid remittance date that is not in the future.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $tripStatement = $pdo->prepare(
                        'SELECT trip_id, trip_number, rider_id, cash_collected, cash_remitted, trip_status
                         FROM delivery_trips
                         WHERE trip_id = :trip_id
                         FOR UPDATE'
                    );
                    $tripStatement->execute(['trip_id' => (int) $tripId]);
                    $trip = $tripStatement->fetch();
                    if ($trip === false || $trip['trip_status'] !== 'Completed') {
                        throw new DomainException('Only completed trips can be remitted.');
                    }
                    $collectedCents = (int) round((float) $trip['cash_collected'] * 100);
                    $remittedCents = (int) round((float) $trip['cash_remitted'] * 100);
                    if ($amountCents > $collectedCents - $remittedCents) {
                        throw new DomainException('Remittance cannot exceed the trip cash still held by the rider.');
                    }

                    $newRemittedCents = $remittedCents + $amountCents;
                    $pdo->prepare(
                        'UPDATE delivery_trips
                         SET cash_remitted = :cash_remitted
                         WHERE trip_id = :trip_id'
                    )->execute([
                        'cash_remitted' => number_format($newRemittedCents / 100, 2, '.', ''),
                        'trip_id' => (int) $tripId,
                    ]);
                    audit_log_record(
                       $pdo,
                       'Rider Cash Remitted',
                       'Recorded a cash remittance for trip ' . $trip['trip_number'] . '.',
                       'delivery_trips',
                       (int) $tripId,
                       ['cash_remitted' => number_format($remittedCents / 100, 2, '.', '')],
                       ['cash_remitted' => number_format($newRemittedCents / 100, 2, '.', '')]
                    );
                    $remittanceInsert = $pdo->prepare(
                        'INSERT INTO shift_remittances
                            (user_id, trip_id, shift_date, rider_remittance)
                         VALUES
                            (:user_id, :trip_id, :shift_date, :rider_remittance)'
                    );
                    $remittanceInsert->execute([
                        'user_id' => $actorId,
                        'trip_id' => (int) $tripId,
                        'shift_date' => $remittanceDate,
                        'rider_remittance' => number_format($amountCents / 100, 2, '.', ''),
                    ]);
                    $remittanceId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Rider Remittance Recorded',
                        'Received rider cash for trip ' . $trip['trip_number'] . '.',
                        'shift_remittances',
                        $remittanceId,
                        null,
                        [
                            'trip_id' => (int) $tripId,
                            'shift_date' => $remittanceDate,
                            'rider_remittance' => number_format($amountCents / 100, 2, '.', ''),
                        ]
                    );
                    $pdo->prepare(
                        "INSERT INTO financial_transactions
                            (transaction_type, reference_table, reference_id, amount,
                             recorded_by, description)
                         VALUES
                            ('Rider Remittance', 'delivery_trips', :reference_id, :amount,
                             :recorded_by, :description)"
                    )->execute([
                        'reference_id' => (int) $tripId,
                        'amount' => number_format($amountCents / 100, 2, '.', ''),
                        'recorded_by' => $actorId,
                        'description' => 'Cash received for trip ' . $trip['trip_number'],
                    ]);
                    $pdo->commit();
                    $_SESSION['finance_flash'] = 'Rider cash remittance recorded.';
                    finance_redirect($financeRoute, $remittanceDate, 'finance-trip-remittances');
                } catch (DomainException $exception) {
                    finance_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (Throwable $exception) {
                    finance_rollback($pdo);
                    error_log('Rider cash remittance failed: ' . $exception->getMessage());
                    $errors[] = 'The rider remittance could not be saved.';
                }
            }
        } elseif ($action === 'close_shift') {
            $closingDate = finance_input($_POST, 'shift_date');
            $beginningCash = finance_input($_POST, 'beginning_cash');
            $endingCash = finance_input($_POST, 'ending_cash');
            $closingNotes = finance_input($_POST, 'closing_notes');
            $beginningCents = finance_amount_cents($beginningCash);
            $endingCents = finance_amount_cents($endingCash);
            if (!finance_valid_date($closingDate) || $closingDate > $today) {
                $errors[] = 'Select a valid shift date that is not in the future.';
            }
            if ($beginningCents === null || $endingCents === null) {
                $errors[] = 'Beginning and ending cash must be valid amounts with no more than 2 decimal places.';
            }
            if (strlen($closingNotes) > 255) {
                $errors[] = 'Closing notes must be 255 characters or fewer.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $userLock = $pdo->prepare('SELECT user_id FROM users WHERE user_id = :user_id FOR UPDATE');
                    $userLock->execute(['user_id' => $actorId]);
                    if ($userLock->fetchColumn() === false) {
                        throw new DomainException('The cashier account is no longer available.');
                    }
                    $existingClose = $pdo->prepare(
                        'SELECT remittance_id
                         FROM shift_remittances
                         WHERE user_id = :user_id AND shift_date = :shift_date AND trip_id IS NULL
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $existingClose->execute(['user_id' => $actorId, 'shift_date' => $closingDate]);
                    if ($existingClose->fetchColumn() !== false) {
                        throw new DomainException('A shift closing report has already been saved for this cashier and date.');
                    }

                    $totals = finance_shift_totals($pdo, $actorId, $closingDate);
                    $closeInsert = $pdo->prepare(
                        'INSERT INTO shift_remittances
                            (user_id, trip_id, shift_date, beginning_cash, cash_collections,
                             gcash_collections, other_collections, deposits_collected,
                             deposits_refunded, rider_remittance, total_expenses,
                             ending_cash, closing_notes)
                         VALUES
                            (:user_id, NULL, :shift_date, :beginning_cash, :cash_collections,
                             :gcash_collections, :other_collections, :deposits_collected,
                             :deposits_refunded, :rider_remittance, :total_expenses,
                             :ending_cash, :closing_notes)'
                    );
                    $closeInsert->execute([
                        'user_id' => $actorId,
                        'shift_date' => $closingDate,
                        'beginning_cash' => number_format($beginningCents / 100, 2, '.', ''),
                        'cash_collections' => number_format($totals['cash_collections'], 2, '.', ''),
                        'gcash_collections' => number_format($totals['gcash_collections'], 2, '.', ''),
                        'other_collections' => number_format($totals['other_collections'], 2, '.', ''),
                        'deposits_collected' => number_format($totals['deposits_collected'], 2, '.', ''),
                        'deposits_refunded' => number_format($totals['deposits_refunded'], 2, '.', ''),
                        'rider_remittance' => number_format($totals['rider_remittance'], 2, '.', ''),
                        'total_expenses' => number_format($totals['total_expenses'], 2, '.', ''),
                        'ending_cash' => number_format($endingCents / 100, 2, '.', ''),
                        'closing_notes' => $closingNotes !== '' ? $closingNotes : null,
                    ]);
                    $remittanceId = (int) $pdo->lastInsertId();
                    audit_log_record(
                        $pdo,
                        'Cashier Shift Closed',
                        'Saved a shift closing report for ' . $closingDate . '.',
                        'shift_remittances',
                        $remittanceId,
                        null,
                        [
                            'shift_date' => $closingDate,
                            'beginning_cash' => number_format($beginningCents / 100, 2, '.', ''),
                            'ending_cash' => number_format($endingCents / 100, 2, '.', ''),
                            'cash_collections' => number_format($totals['cash_collections'], 2, '.', ''),
                            'total_expenses' => number_format($totals['total_expenses'], 2, '.', ''),
                        ]
                    );
                    $pdo->commit();
                    $_SESSION['finance_flash'] = 'Shift closing report saved.';
                    finance_redirect($financeRoute, $closingDate, 'finance-shift-report');
                } catch (DomainException $exception) {
                    finance_rollback($pdo);
                    $errors[] = $exception->getMessage();
                } catch (Throwable $exception) {
                    finance_rollback($pdo);
                    error_log('Cashier shift closing failed: ' . $exception->getMessage());
                    $errors[] = 'The shift closing report could not be saved.';
                }
            }
        } else {
            http_response_code(400);
            $errors[] = 'The requested financial action is not valid.';
        }
    }
}

$reportDate = finance_input($_POST, 'shift_date') !== ''
    && finance_valid_date(finance_input($_POST, 'shift_date'))
    ? finance_input($_POST, 'shift_date')
    : $reportDate;
$dateEnd = (new DateTimeImmutable($reportDate))->modify('+1 day')->format('Y-m-d');
$dayTotals = finance_shift_totals($pdo, $actorId, $reportDate);

$allPaymentsStatement = $pdo->prepare(
    "SELECT
         COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN payment_amount ELSE 0 END), 0) AS cash_total,
         COALESCE(SUM(CASE WHEN payment_method = 'GCash' THEN payment_amount ELSE 0 END), 0) AS gcash_total,
         COALESCE(SUM(payment_amount), 0) AS paid_total
     FROM payments
     WHERE payment_status = 'Completed'
       AND payment_date >= :start_date
       AND payment_date < :end_date"
);
$allPaymentsStatement->execute([
    'start_date' => $reportDate . ' 00:00:00',
    'end_date' => $dateEnd . ' 00:00:00',
]);
$allPaymentTotals = $allPaymentsStatement->fetch() ?: [];

$depositBalance = (float) $pdo->query(
    "SELECT COALESCE(SUM(deposit_amount - refunded_amount), 0)
     FROM container_deposits
     WHERE deposit_status IN ('Held', 'Partially Refunded')"
)->fetchColumn();

$openOrders = $pdo->query(
    "SELECT o.order_id, o.order_number, o.order_type, o.total_amount,
            c.customer_name,
            COALESCE(paid.total_paid, 0) AS total_paid
     FROM orders o
     LEFT JOIN customers c ON c.customer_id = o.customer_id
     LEFT JOIN (
         SELECT order_id, SUM(payment_amount) AS total_paid
         FROM payments
         WHERE payment_status = 'Completed'
         GROUP BY order_id
     ) paid ON paid.order_id = o.order_id
     WHERE o.delivery_status <> 'Cancelled'
       AND o.total_amount > COALESCE(paid.total_paid, 0)
     ORDER BY o.order_date DESC, o.order_id DESC
     LIMIT 200"
)->fetchAll();

$recentPaymentsStatement = $pdo->prepare(
    'SELECT p.payment_id, p.payment_method, p.payment_amount, p.payment_date,
            p.reference_number, o.order_number, o.order_type,
            COALESCE(c.customer_name, \'Walk-in customer\') AS customer_name,
            COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', e.first_name, e.last_name)), \'\'), u.username, \'Account unavailable\') AS received_by_name
     FROM payments p
     INNER JOIN orders o ON o.order_id = p.order_id
     LEFT JOIN customers c ON c.customer_id = o.customer_id
     LEFT JOIN users u ON u.user_id = p.received_by
     LEFT JOIN employees e ON e.employee_id = u.employee_id
     WHERE p.payment_status = \'Completed\'
       AND p.payment_date >= :start_date
       AND p.payment_date < :end_date
     ORDER BY p.payment_date DESC, p.payment_id DESC
     LIMIT 25'
);
$recentPaymentsStatement->execute([
    'start_date' => $reportDate . ' 00:00:00',
    'end_date' => $dateEnd . ' 00:00:00',
]);
$recentPayments = $recentPaymentsStatement->fetchAll();

$expensesStatement = $pdo->prepare(
    'SELECT x.expense_id, x.expense_category, x.description, x.amount, x.expense_date,
            COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', e.first_name, e.last_name)), \'\'), u.username, \'Account unavailable\') AS paid_by_name
     FROM expenses x
     LEFT JOIN users u ON u.user_id = x.paid_by
     LEFT JOIN employees e ON e.employee_id = u.employee_id
     WHERE x.expense_date >= :start_date AND x.expense_date < :end_date
     ORDER BY x.expense_date DESC, x.expense_id DESC
     LIMIT 50'
);
$expensesStatement->execute([
    'start_date' => $reportDate . ' 00:00:00',
    'end_date' => $dateEnd . ' 00:00:00',
]);
$dailyExpenses = $expensesStatement->fetchAll();

$tripStatement = $pdo->query(
    "SELECT t.trip_id, t.trip_number, t.cash_collected, t.cash_remitted,
            t.trip_date, rider.username AS rider_username,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', employee.first_name, employee.last_name)), ''), rider.username) AS rider_name
     FROM delivery_trips t
     INNER JOIN users rider ON rider.user_id = t.rider_id
     LEFT JOIN employees employee ON employee.employee_id = rider.employee_id
     WHERE t.trip_status = 'Completed' AND t.cash_collected > t.cash_remitted
     ORDER BY t.trip_date DESC, t.trip_id DESC"
);
$remittableTrips = $tripStatement->fetchAll();

$remittanceHistoryStatement = $pdo->prepare(
    'SELECT sr.remittance_id, sr.trip_id, sr.shift_date, sr.beginning_cash,
            sr.cash_collections, sr.gcash_collections, sr.other_collections,
            sr.deposits_collected, sr.deposits_refunded, sr.rider_remittance,
            sr.total_expenses, sr.ending_cash, sr.closing_notes, sr.created_at,
            t.trip_number,
            COALESCE(NULLIF(TRIM(CONCAT_WS(\' \', e.first_name, e.last_name)), \'\'), u.username) AS cashier_name
     FROM shift_remittances sr
     LEFT JOIN delivery_trips t ON t.trip_id = sr.trip_id
     INNER JOIN users u ON u.user_id = sr.user_id
     LEFT JOIN employees e ON e.employee_id = u.employee_id
     WHERE sr.user_id = :user_id AND sr.shift_date = :shift_date
     ORDER BY sr.created_at DESC, sr.remittance_id DESC'
);
$remittanceHistoryStatement->execute(['user_id' => $actorId, 'shift_date' => $reportDate]);
$remittanceHistory = $remittanceHistoryStatement->fetchAll();

$closeStatement = $pdo->prepare(
    'SELECT remittance_id, beginning_cash, cash_collections, gcash_collections,
            other_collections, deposits_collected, deposits_refunded,
            rider_remittance, total_expenses, ending_cash, closing_notes, created_at
     FROM shift_remittances
     WHERE user_id = :user_id AND shift_date = :shift_date AND trip_id IS NULL
     ORDER BY remittance_id DESC
     LIMIT 1'
);
$closeStatement->execute(['user_id' => $actorId, 'shift_date' => $reportDate]);
$savedClose = $closeStatement->fetch() ?: null;
$shiftSnapshot = $savedClose !== null
    ? $savedClose
    : array_merge($dayTotals, [
        'beginning_cash' => finance_input($_POST, 'beginning_cash') !== ''
            ? finance_input($_POST, 'beginning_cash')
            : '0.00',
        'ending_cash' => finance_input($_POST, 'ending_cash') !== ''
            ? finance_input($_POST, 'ending_cash')
            : '0.00',
    ]);
$beginningSnapshotCents = (int) round((float) ($shiftSnapshot['beginning_cash'] ?? 0) * 100);
$expectedCashCents = $beginningSnapshotCents
    + (int) round((float) ($shiftSnapshot['cash_collections'] ?? 0) * 100)
    + (int) round((float) ($shiftSnapshot['rider_remittance'] ?? 0) * 100)
    + (int) round((float) ($shiftSnapshot['deposits_collected'] ?? 0) * 100)
    - (int) round((float) ($shiftSnapshot['total_expenses'] ?? 0) * 100)
    - (int) round((float) ($shiftSnapshot['deposits_refunded'] ?? 0) * 100);
$endingSnapshotCents = (int) round((float) ($shiftSnapshot['ending_cash'] ?? 0) * 100);
$cashVarianceCents = $endingSnapshotCents - $expectedCashCents;

$historyFrom = finance_input($_GET, 'from');
$historyTo = finance_input($_GET, 'to');
if (!finance_valid_date($historyFrom) || $historyFrom > $today) {
    $historyFrom = $reportDate;
}
if (!finance_valid_date($historyTo) || $historyTo > $today || $historyTo < $historyFrom) {
    $historyTo = $reportDate;
}
$historyEnd = (new DateTimeImmutable($historyTo))->modify('+1 day')->format('Y-m-d');
$historyStatement = $pdo->prepare(
    "SELECT history.transaction_id, history.transaction_type, history.amount,
            history.transaction_date, history.recorded_by_name, history.description
     FROM (
         SELECT ft.transaction_id, ft.transaction_type, ft.amount, ft.transaction_date,
                COALESCE(NULLIF(TRIM(CONCAT_WS(' ', e.first_name, e.last_name)), ''),
                         u.username, 'Account unavailable') AS recorded_by_name,
                ft.description
         FROM financial_transactions ft
         LEFT JOIN users u ON u.user_id = ft.recorded_by
         LEFT JOIN employees e ON e.employee_id = u.employee_id
         WHERE ft.transaction_date >= ? AND ft.transaction_date < ?
         UNION ALL
         SELECT -p.payment_id, 'Payment', p.payment_amount, p.payment_date,
                COALESCE(NULLIF(TRIM(CONCAT_WS(' ', pe.first_name, pe.last_name)), ''),
                         pu.username, 'Account unavailable'),
                CONCAT('Order ', o.order_number, ' · ', p.payment_method)
         FROM payments p
         INNER JOIN orders o ON o.order_id = p.order_id
         LEFT JOIN users pu ON pu.user_id = p.received_by
         LEFT JOIN employees pe ON pe.employee_id = pu.employee_id
         WHERE p.payment_status = 'Completed'
           AND p.payment_date >= ? AND p.payment_date < ?
           AND NOT EXISTS (
               SELECT 1 FROM financial_transactions ft
               WHERE ft.reference_table = 'payments' AND ft.reference_id = p.payment_id
           )
         UNION ALL
         SELECT -x.expense_id, 'Expense', x.amount, x.expense_date,
                COALESCE(NULLIF(TRIM(CONCAT_WS(' ', xe.first_name, xe.last_name)), ''),
                         xu.username, 'Account unavailable'),
                CONCAT(x.expense_category, CASE WHEN x.description IS NULL OR x.description = ''
                    THEN '' ELSE CONCAT(' · ', x.description) END)
         FROM expenses x
         LEFT JOIN users xu ON xu.user_id = x.paid_by
         LEFT JOIN employees xe ON xe.employee_id = xu.employee_id
         WHERE x.expense_date >= ? AND x.expense_date < ?
           AND NOT EXISTS (
               SELECT 1 FROM financial_transactions ft
               WHERE ft.reference_table = 'expenses' AND ft.reference_id = x.expense_id
           )
         UNION ALL
         SELECT -d.deposit_id, 'Deposit', d.deposit_amount, d.deposit_date,
                'Container deposit', CONCAT('Refundable container deposit #', d.deposit_id)
         FROM container_deposits d
         WHERE d.deposit_date >= ? AND d.deposit_date < ?
           AND NOT EXISTS (
               SELECT 1 FROM financial_transactions ft
               WHERE ft.reference_table = 'container_deposits'
                 AND ft.reference_id = d.deposit_id
                 AND ft.transaction_type = 'Deposit'
           )
         UNION ALL
         SELECT -d.deposit_id, 'Deposit Refund', d.refunded_amount, d.refund_date,
                'Container deposit', CONCAT('Refundable deposit refund #', d.deposit_id)
         FROM container_deposits d
         WHERE d.refunded_amount > 0
           AND d.refund_date >= ? AND d.refund_date < ?
           AND NOT EXISTS (
               SELECT 1 FROM financial_transactions ft
               WHERE ft.reference_table = 'container_deposits'
                 AND ft.reference_id = d.deposit_id
                 AND ft.transaction_type = 'Deposit Refund'
           )
     ) history
     ORDER BY history.transaction_date DESC, history.transaction_id DESC
     LIMIT 200"
);
$historyStatement->execute([
    $historyFrom . ' 00:00:00', $historyEnd . ' 00:00:00',
    $historyFrom . ' 00:00:00', $historyEnd . ' 00:00:00',
    $historyFrom . ' 00:00:00', $historyEnd . ' 00:00:00',
    $historyFrom . ' 00:00:00', $historyEnd . ' 00:00:00',
    $historyFrom . ' 00:00:00', $historyEnd . ' 00:00:00',
]);
$financialHistory = $historyStatement->fetchAll();

$pageTitle = $financeTitle;
require __DIR__ . '/../../includes/header.php';
?>
<script src="<?= escape_html(app_base_url('assets/js/financials.js')) ?>" defer></script>
<section class="pos-page finance-page" aria-labelledby="finance-title">
    <div class="pos-page-heading">
        <div>
            <h1 class="page-heading" id="finance-title"><?= escape_html($financeTitle) ?></h1>
            <p class="page-description">Cashier: <?= escape_html($actorName) ?> · refundable gallon deposits are tracked separately from order payments.</p>
        </div>
        <form class="finance-date-filter" method="get" action="<?= escape_html(app_base_url($financeRoute)) ?>">
            <label for="finance-report-date">Business date</label>
            <input id="finance-report-date" type="date" name="date" value="<?= escape_html($reportDate) ?>" max="<?= escape_html($today) ?>">
            <button class="pos-button pos-button-secondary" type="submit">View date</button>
        </form>
    </div>

    <nav class="finance-tabs" aria-label="Financial management sections">
        <?php foreach ($financeViews as $viewKey => $viewInfo): ?>
            <a href="<?= escape_html(app_base_url($financeRoutes[$viewKey] . '?date=' . rawurlencode($reportDate))) ?>"
               class="<?= $financeView === $viewKey ? 'is-active' : '' ?>"
               <?= $financeView === $viewKey ? 'aria-current="page"' : '' ?>>
                <?= escape_html($viewInfo['title']) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($flashMessage !== ''): ?>
        <div class="pos-notice pos-notice-success" role="status"><?= escape_html((string) $flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="pos-notice pos-notice-error" role="alert">
            <strong>Financial action could not be completed</strong>
            <ul><?php foreach ($errors as $error): ?><li><?= escape_html($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <div class="finance-summary-grid" aria-label="Daily financial summary">
        <article class="finance-summary-card">
            <span>Customer payments · <?= escape_html($reportDate) ?></span>
            <strong>₱<?= number_format((float) ($allPaymentTotals['paid_total'] ?? 0), 2) ?></strong>
            <small>Completed order payments only; refundable deposits are excluded.</small>
        </article>
        <article class="finance-summary-card">
            <span>Cash / GCash payments</span>
            <strong>₱<?= number_format((float) ($allPaymentTotals['cash_total'] ?? 0), 2) ?> / ₱<?= number_format((float) ($allPaymentTotals['gcash_total'] ?? 0), 2) ?></strong>
            <small>Customer payments across the station for this date.</small>
        </article>
        <article class="finance-summary-card finance-summary-deposit">
            <span>Refundable deposits held</span>
            <strong>₱<?= number_format($depositBalance, 2) ?></strong>
            <small>Unrefunded Held and Partially Refunded deposits; not water sales.</small>
        </article>
        <article class="finance-summary-card">
            <span>Cash in this cashier shift</span>
            <strong>₱<?= number_format((float) $dayTotals['cash_collections'], 2) ?></strong>
            <small>Cash payments received by this account on the selected date.</small>
        </article>
        <article class="finance-summary-card">
            <span>Operating expenses · cashier</span>
            <strong>₱<?= number_format((float) $dayTotals['total_expenses'], 2) ?></strong>
            <small>Expenses entered by this cashier for the selected date.</small>
        </article>
        <article class="finance-summary-card">
            <span>Rider cash remitted · cashier</span>
            <strong>₱<?= number_format((float) $dayTotals['rider_remittance'], 2) ?></strong>
            <small>Cash handed in and recorded by this cashier.</small>
        </article>
        <article class="finance-summary-card finance-summary-deposit">
            <span>Deposits collected · refunded</span>
            <strong>₱<?= number_format((float) $dayTotals['deposits_collected'], 2) ?> · ₱<?= number_format((float) $dayTotals['deposits_refunded'], 2) ?></strong>
            <small>Station-wide refundable deposit movement for this date; not water sales.</small>
        </article>
    </div>

    <?php if ($financeView === 'payments'): ?>
        <section class="pos-panel" aria-labelledby="finance-payment-title">
            <div class="pos-panel-heading">
                <div><h2 id="finance-payment-title">Record a customer payment</h2><p>Apply cash or GCash to an unpaid walk-in or delivery order. Payments cannot exceed its remaining balance.</p></div>
            </div>
            <form class="pos-form finance-form-grid" method="post" action="<?= escape_html(app_base_url($financeRoute . '?date=' . rawurlencode($reportDate))) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="record_payment">
                <label class="finance-form-wide">
                    <span>Order <i>*</i></span>
                    <select name="order_id" required>
                        <option value="">Select an outstanding order</option>
                        <?php foreach ($openOrders as $order): ?>
                            <?php $balance = max(0, (float) $order['total_amount'] - (float) $order['total_paid']); ?>
                            <option value="<?= (int) $order['order_id'] ?>"
                                    data-balance="<?= number_format($balance, 2, '.', '') ?>">
                                <?= escape_html($order['order_number'] . ' · ' . $order['order_type'] . ' · ' . ($order['customer_name'] ?? 'Walk-in customer')) ?>
                                · Balance ₱<?= number_format($balance, 2) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><span>Payment method <i>*</i></span><select name="payment_method" required><option value="Cash">Cash</option><option value="GCash">GCash</option></select></label>
                <label><span>Amount (₱) <i>*</i></span><input type="number" name="payment_amount" min="0.01" step="0.01" required></label>
                <label><span>GCash reference (optional)</span><input type="text" name="reference_number" maxlength="100"></label>
                <div class="finance-form-actions"><button class="pos-button" type="submit">Record payment</button></div>
            </form>
        </section>
        <section class="pos-panel" id="finance-payment-history" aria-labelledby="finance-payment-history-title">
            <div class="pos-panel-heading"><div><h2 id="finance-payment-history-title">Completed customer payments</h2><p>Payments received on <?= escape_html($reportDate) ?>. Refundable container deposits are not included in these totals.</p></div></div>
            <div class="finance-table-wrap">
                <table class="finance-table"><thead><tr><th>Date</th><th>Order</th><th>Customer</th><th>Method</th><th>Reference</th><th>Received by</th><th class="finance-number">Amount</th></tr></thead>
                    <tbody>
                    <?php if ($recentPayments === []): ?><tr><td colspan="7" class="finance-empty">No completed payments found for this date.</td></tr>
                    <?php else: foreach ($recentPayments as $payment): ?>
                        <tr>
                            <td><?= escape_html(date('M j, Y g:i A', strtotime((string) $payment['payment_date']))) ?></td>
                            <td><?= escape_html($payment['order_number'] . ' · ' . $payment['order_type']) ?></td>
                            <td><?= escape_html($payment['customer_name']) ?></td>
                            <td><span class="finance-type-pill"><?= escape_html($payment['payment_method']) ?></span></td>
                            <td><?= escape_html((string) ($payment['reference_number'] ?? '—')) ?></td>
                            <td><?= escape_html($payment['received_by_name']) ?></td>
                            <td class="finance-number">₱<?= number_format((float) $payment['payment_amount'], 2) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php elseif ($financeView === 'expenses'): ?>
        <section class="pos-panel" aria-labelledby="finance-expense-title">
            <div class="pos-panel-heading"><div><h2 id="finance-expense-title">Record an operating expense</h2><p>Expense entry and financial history are saved together.</p></div></div>
            <form class="pos-form finance-form-grid" method="post" action="<?= escape_html(app_base_url($financeRoute . '?date=' . rawurlencode($reportDate))) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="record_expense">
                <label><span>Category <i>*</i></span><input type="text" name="expense_category" maxlength="100" required placeholder="Fuel, utilities, supplies"></label>
                <label><span>Amount (₱) <i>*</i></span><input type="number" name="amount" min="0.01" step="0.01" required></label>
                <label class="finance-form-wide"><span>Description</span><input type="text" name="description" maxlength="255"></label>
                <div class="finance-form-actions"><button class="pos-button" type="submit">Save expense</button></div>
            </form>
        </section>
        <section class="pos-panel" id="finance-expense-history" aria-labelledby="finance-expense-history-title">
            <div class="pos-panel-heading"><div><h2 id="finance-expense-history-title">Daily operating expenses</h2><p><?= escape_html($reportDate) ?> · this cashier recorded ₱<?= number_format((float) $dayTotals['total_expenses'], 2) ?>; the table lists station expenses for the day.</p></div></div>
            <div class="finance-table-wrap">
                <table class="finance-table"><thead><tr><th>Date</th><th>Category</th><th>Description</th><th>Paid by</th><th class="finance-number">Amount</th></tr></thead>
                    <tbody>
                    <?php if ($dailyExpenses === []): ?><tr><td colspan="5" class="finance-empty">No expenses recorded for this date.</td></tr>
                    <?php else: foreach ($dailyExpenses as $expense): ?>
                        <tr><td><?= escape_html(date('M j, Y g:i A', strtotime((string) $expense['expense_date']))) ?></td><td><?= escape_html($expense['expense_category']) ?></td><td><?= escape_html((string) ($expense['description'] ?? '—')) ?></td><td><?= escape_html($expense['paid_by_name']) ?></td><td class="finance-number finance-outflow">−₱<?= number_format((float) $expense['amount'], 2) ?></td></tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php elseif ($financeView === 'remittances'): ?>
        <section class="finance-remittance-grid" id="finance-trip-remittances">
            <div class="pos-panel">
                <div class="pos-panel-heading"><div><h2>Record rider cash remittance</h2><p>Only completed trips with unremitted rider cash are available. Partial remittances are supported.</p></div></div>
                <form class="pos-form" method="post" action="<?= escape_html(app_base_url($financeRoute . '?date=' . rawurlencode($reportDate))) ?>">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <input type="hidden" name="action" value="record_rider_remittance">
                    <label><span>Completed trip <i>*</i></span>
                        <select name="trip_id" required>
                            <option value="">Select a trip with cash due</option>
                            <?php foreach ($remittableTrips as $trip): ?>
                                <?php $due = max(0, (float) $trip['cash_collected'] - (float) $trip['cash_remitted']); ?>
                                <option value="<?= (int) $trip['trip_id'] ?>" data-balance="<?= number_format($due, 2, '.', '') ?>">
                                    <?= escape_html($trip['trip_number'] . ' · Rider ' . $trip['rider_name']) ?> · Due ₱<?= number_format($due, 2) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label><span>Amount received (₱) <i>*</i></span><input type="number" name="rider_remittance" min="0.01" step="0.01" required></label>
                    <label><span>Received on <i>*</i></span><input type="date" name="shift_date" value="<?= escape_html($reportDate) ?>" max="<?= escape_html($today) ?>" required></label>
                    <div class="finance-form-actions"><button class="pos-button" type="submit">Record remittance</button></div>
                </form>
            </div>
            <div class="pos-panel finance-deposit-note">
                <div class="pos-panel-heading"><div><h2>Cash and deposit treatment</h2><p>Daily cash movement used by the closing calculation.</p></div></div>
                <ul>
                    <li>Order payments are water sales collections; GCash and other non-cash tenders do not increase till cash.</li>
                    <li>Rider cash is added to the till only when handed to this cashier.</li>
                    <li>Refundable deposits are tracked separately and never added to water sales.</li>
                    <li>Deposits collected increase cash on hand; deposit refunds and operating expenses reduce it.</li>
                    <li>Deposit records do not identify a cashier; deposit totals are station-wide for the selected date. Expenses are treated as till cash outflows because their tender is not stored.</li>
                </ul>
            </div>
        </section>

        <section class="pos-panel" aria-labelledby="finance-close-title">
            <div class="pos-panel-heading"><div><h2 id="finance-close-title">Close cashier shift</h2><p>Calculated totals are based on completed payments received by you, your rider remittances, refundable deposits, and your recorded expenses for the selected date.</p></div></div>
            <?php if ($savedClose !== null): ?>
                <div class="pos-notice pos-notice-success">This cashier already saved a closing report for <?= escape_html($reportDate) ?>. The saved report is read-only.</div>
            <?php endif; ?>
            <form class="pos-form finance-close-form" method="post" action="<?= escape_html(app_base_url($financeRoute . '?date=' . rawurlencode($reportDate))) ?>" data-finance-close>
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="close_shift">
                <input type="hidden" name="shift_date" value="<?= escape_html($reportDate) ?>">
                <div class="finance-form-grid">
                    <label><span>Beginning cash (₱) <i>*</i></span><input class="js-finance-beginning" type="number" name="beginning_cash" min="0" step="0.01" value="<?= escape_html(finance_input($_POST, 'beginning_cash') !== '' ? finance_input($_POST, 'beginning_cash') : (string) ($savedClose['beginning_cash'] ?? '0.00')) ?>" required <?= $savedClose !== null ? 'disabled' : '' ?>></label>
                    <label><span>Physical ending cash (₱) <i>*</i></span><input class="js-finance-ending" type="number" name="ending_cash" min="0" step="0.01" value="<?= escape_html(finance_input($_POST, 'ending_cash') !== '' ? finance_input($_POST, 'ending_cash') : (string) ($savedClose['ending_cash'] ?? '')) ?>" required <?= $savedClose !== null ? 'disabled' : '' ?>></label>
                    <label class="finance-form-wide"><span>Closing notes</span><input type="text" name="closing_notes" maxlength="255" value="<?= escape_html(finance_input($_POST, 'closing_notes') !== '' ? finance_input($_POST, 'closing_notes') : (string) ($savedClose['closing_notes'] ?? '')) ?>" <?= $savedClose !== null ? 'disabled' : '' ?>></label>
                </div>
                <div class="finance-close-calculation"
                     data-cash="<?= escape_html(number_format((float) $shiftSnapshot['cash_collections'], 2, '.', '')) ?>"
                     data-rider="<?= escape_html(number_format((float) $shiftSnapshot['rider_remittance'], 2, '.', '')) ?>"
                     data-deposits="<?= escape_html(number_format((float) $shiftSnapshot['deposits_collected'], 2, '.', '')) ?>"
                     data-expenses="<?= escape_html(number_format((float) $shiftSnapshot['total_expenses'], 2, '.', '')) ?>"
                     data-refunds="<?= escape_html(number_format((float) $shiftSnapshot['deposits_refunded'], 2, '.', '')) ?>">
                    <div><span>Cash payments received by cashier</span><strong>₱<?= number_format((float) $shiftSnapshot['cash_collections'], 2) ?></strong></div>
                    <div><span>GCash collections (non-cash)</span><strong>₱<?= number_format((float) $shiftSnapshot['gcash_collections'], 2) ?></strong></div>
                    <div><span>Other non-cash collections</span><strong>₱<?= number_format((float) $shiftSnapshot['other_collections'], 2) ?></strong></div>
                    <div><span>Rider cash remitted</span><strong>₱<?= number_format((float) $shiftSnapshot['rider_remittance'], 2) ?></strong></div>
                    <div><span>Refundable deposits collected</span><strong>₱<?= number_format((float) $shiftSnapshot['deposits_collected'], 2) ?></strong></div>
                    <div><span>Deposit refunds</span><strong class="finance-outflow">−₱<?= number_format((float) $shiftSnapshot['deposits_refunded'], 2) ?></strong></div>
                    <div><span>Operating expenses</span><strong class="finance-outflow">−₱<?= number_format((float) $shiftSnapshot['total_expenses'], 2) ?></strong></div>
                    <div class="finance-close-expected"><span>Expected ending cash</span><strong data-expected-cash>₱<?= number_format($expectedCashCents / 100, 2) ?></strong></div>
                    <div><span>Cash variance (physical minus expected)</span><strong data-cash-variance class="<?= $cashVarianceCents === 0 ? '' : 'finance-variance' ?>">₱<?= number_format($cashVarianceCents / 100, 2) ?></strong></div>
                </div>
                <?php if ($savedClose === null): ?><div class="finance-form-actions"><button class="pos-button" type="submit" data-confirm="Save and lock this cashier's closing report for the selected date?">Save shift closing report</button></div><?php endif; ?>
            </form>
        </section>

        <section class="pos-panel" id="finance-shift-report" aria-labelledby="finance-shift-report-title">
            <div class="pos-panel-heading"><div><h2 id="finance-shift-report-title">Shift closing and remittance history</h2><p>Entries for <?= escape_html($reportDate) ?> · recorded by <?= escape_html($actorName) ?>.</p></div></div>
            <div class="finance-table-wrap">
                <table class="finance-table"><thead><tr><th>Recorded</th><th>Entry</th><th>Cash</th><th>GCash / other</th><th>Deposits · refund</th><th>Rider cash</th><th>Expenses</th><th>Beginning / ending</th><th>Variance</th></tr></thead>
                    <tbody>
                    <?php if ($remittanceHistory === []): ?><tr><td colspan="9" class="finance-empty">No remittances or shift closings recorded for this date.</td></tr>
                    <?php else: foreach ($remittanceHistory as $entry): ?>
                        <?php
                        $entryExpectedCents = (int) round((float) $entry['beginning_cash'] * 100)
                            + (int) round((float) $entry['cash_collections'] * 100)
                            + (int) round((float) $entry['rider_remittance'] * 100)
                            + (int) round((float) $entry['deposits_collected'] * 100)
                            - (int) round((float) $entry['deposits_refunded'] * 100)
                            - (int) round((float) $entry['total_expenses'] * 100);
                        $entryVarianceCents = (int) round((float) $entry['ending_cash'] * 100) - $entryExpectedCents;
                        ?>
                        <tr>
                            <td><?= escape_html(date('M j, g:i A', strtotime((string) $entry['created_at']))) ?></td>
                            <td><?= $entry['trip_id'] === null ? 'Shift close' : 'Trip ' . escape_html((string) ($entry['trip_number'] ?? 'unavailable')) ?></td>
                            <td>₱<?= number_format((float) $entry['cash_collections'], 2) ?></td>
                            <td>₱<?= number_format((float) $entry['gcash_collections'], 2) ?> / ₱<?= number_format((float) $entry['other_collections'], 2) ?></td>
                            <td>₱<?= number_format((float) $entry['deposits_collected'], 2) ?> / −₱<?= number_format((float) $entry['deposits_refunded'], 2) ?></td>
                            <td>₱<?= number_format((float) $entry['rider_remittance'], 2) ?></td>
                            <td>₱<?= number_format((float) $entry['total_expenses'], 2) ?></td>
                            <td>₱<?= number_format((float) $entry['beginning_cash'], 2) ?> / ₱<?= number_format((float) $entry['ending_cash'], 2) ?></td>
                            <td class="<?= $entryVarianceCents === 0 ? '' : 'finance-variance' ?>">₱<?= number_format($entryVarianceCents / 100, 2) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php else: ?>
        <section class="pos-panel" aria-labelledby="finance-history-title">
            <div class="pos-panel-heading">
                <div><h2 id="finance-history-title">Financial transaction history</h2><p>Payments, expenses, deposits, deposit refunds, and rider remittances. Deposits remain a separate liability and are not classified as water sales.</p></div>
            </div>
            <form class="finance-history-filter" method="get" action="<?= escape_html(app_base_url($financeRoute)) ?>">
                <label><span>From</span><input type="date" name="from" value="<?= escape_html($historyFrom) ?>" max="<?= escape_html($today) ?>"></label>
                <label><span>To</span><input type="date" name="to" value="<?= escape_html($historyTo) ?>" max="<?= escape_html($today) ?>"></label>
                <button class="pos-button pos-button-secondary" type="submit">Filter history</button>
            </form>
            <div class="finance-table-wrap">
                <table class="finance-table"><thead><tr><th>Date</th><th>Type</th><th>Description</th><th>Recorded by</th><th class="finance-number">Amount</th></tr></thead>
                    <tbody>
                    <?php if ($financialHistory === []): ?><tr><td colspan="5" class="finance-empty">No financial transactions found for this period.</td></tr>
                    <?php else: foreach ($financialHistory as $transaction): ?>
                        <?php $isOutflow = in_array($transaction['transaction_type'], ['Expense', 'Deposit Refund'], true); ?>
                        <tr>
                            <td><?= escape_html(date('M j, Y g:i A', strtotime((string) $transaction['transaction_date']))) ?></td>
                            <td><span class="finance-type-pill<?= $transaction['transaction_type'] === 'Deposit' ? ' finance-type-deposit' : '' ?>"><?= escape_html($transaction['transaction_type']) ?></span></td>
                            <td><?= escape_html((string) ($transaction['description'] ?? '—')) ?></td>
                            <td><?= escape_html((string) $transaction['recorded_by_name']) ?></td>
                            <td class="finance-number <?= $isOutflow ? 'finance-outflow' : '' ?>"><?= $isOutflow ? '−' : '+' ?>₱<?= number_format((float) $transaction['amount'], 2) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="finance-history-note">Showing at most 200 entries. Refundable deposits are listed separately from order payment revenue.</p>
        </section>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
