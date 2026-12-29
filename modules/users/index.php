<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('Owner/Admin');
require_once __DIR__ . '/../../config/database.php';

$allowedRoleNames = [
    'Owner/Admin',
    'Station Cashier',
    'Delivery Rider',
    'Station Helper',
];
$allowedAccountStatuses = ['Active', 'Inactive', 'Locked'];

$roleStatement = $pdo->query(
    "SELECT role_id, role_name
     FROM roles
     WHERE role_name IN ('Owner/Admin', 'Station Cashier', 'Delivery Rider', 'Station Helper')
     ORDER BY FIELD(role_name, 'Owner/Admin', 'Station Cashier', 'Delivery Rider', 'Station Helper')"
);
$roles = $roleStatement->fetchAll();
$roleIds = array_map(static function (array $role): int {
    return (int) $role['role_id'];
}, $roles);
$roleNamesById = [];
foreach ($roles as $role) {
    $roleNamesById[(int) $role['role_id']] = $role['role_name'];
}
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$errors = [];
$flashMessage = $_SESSION['user_management_flash'] ?? '';
unset($_SESSION['user_management_flash']);

$userForm = [
    'user_id' => '',
    'username' => '',
    'role_id' => '',
    'account_status' => 'Active',
    'employee_id' => '',
    'contact_number' => '',
    'vehicle_plate_number' => '',
    'employee_first_name' => '',
    'employee_last_name' => '',
    'employee_contact_number' => '',
    'employee_email' => '',
    'employee_address' => '',
    'employee_position' => '',
    'employee_date_hired' => '',
    'employee_employment_status' => 'Active',
];
$employeeForm = [
    'employee_id' => '',
    'first_name' => '',
    'last_name' => '',
    'contact_number' => '',
    'email' => '',
    'address' => '',
    'position' => '',
    'date_hired' => '',
    'employment_status' => 'Active',
];
$editingOwnAccount = false;

function user_management_audit(
    PDO $pdo,
    int $actorId,
    string $activityType,
    string $description,
    string $affectedTable,
    int $affectedRecordId,
    array $previousValue,
    array $newValue
): void {
    $statement = $pdo->prepare(
        'INSERT INTO audit_logs
            (user_id, activity_type, activity_description, affected_table, affected_record_id,
             previous_value, new_value, ip_address)
         VALUES
            (:user_id, :activity_type, :activity_description, :affected_table, :affected_record_id,
             :previous_value, :new_value, :ip_address)'
    );
    $statement->execute([
        'user_id' => $actorId,
        'activity_type' => $activityType,
        'activity_description' => $description,
        'affected_table' => $affectedTable,
        'affected_record_id' => $affectedRecordId,
        'previous_value' => $previousValue === [] ? null : json_encode($previousValue, JSON_THROW_ON_ERROR),
        'new_value' => $newValue === [] ? null : json_encode($newValue, JSON_THROW_ON_ERROR),
        'ip_address' => filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
    ]);
}

function user_management_valid_date(string $value): bool
{
    if ($value === '') {
        return true;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function user_management_string(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? trim($source[$key])
        : '';
}

function user_management_set_flash(string $message): void
{
    $_SESSION['user_management_flash'] = $message;
}

if ($requestMethod === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errors[] = 'Your session expired. Refresh the page and submit the form again.';
    } else {
        $action = user_management_string($_POST, 'action');
        $actorId = (int) (current_user()['user_id'] ?? 0);

        if ($action === 'save_user') {
            $userForm['user_id'] = user_management_string($_POST, 'user_id');
            $userForm['username'] = user_management_string($_POST, 'username');
            $userForm['role_id'] = user_management_string($_POST, 'role_id');
            $userForm['account_status'] = user_management_string($_POST, 'account_status');
            $userForm['employee_id'] = user_management_string($_POST, 'employee_id');
            $userForm['contact_number'] = user_management_string($_POST, 'contact_number');
            $userForm['vehicle_plate_number'] = user_management_string($_POST, 'vehicle_plate_number');
            $userForm['employee_first_name'] = user_management_string($_POST, 'employee_first_name');
            $userForm['employee_last_name'] = user_management_string($_POST, 'employee_last_name');
            $userForm['employee_contact_number'] = user_management_string($_POST, 'employee_contact_number');
            $userForm['employee_email'] = user_management_string($_POST, 'employee_email');
            $userForm['employee_address'] = user_management_string($_POST, 'employee_address');
            $userForm['employee_position'] = user_management_string($_POST, 'employee_position');
            $userForm['employee_date_hired'] = user_management_string($_POST, 'employee_date_hired');
            $userForm['employee_employment_status'] = user_management_string($_POST, 'employee_employment_status');
            $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
            $passwordConfirmation = isset($_POST['password_confirmation']) && is_string($_POST['password_confirmation'])
                ? $_POST['password_confirmation']
                : '';

            $userId = null;
            if ($userForm['user_id'] !== '') {
                $validatedId = filter_var($userForm['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($validatedId === false) {
                    $errors[] = 'The selected user is invalid.';
                } else {
                    $userId = (int) $validatedId;
                }
            }

            $roleId = filter_var($userForm['role_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($userForm['username'] === '' || strlen($userForm['username']) > 80) {
                $errors[] = 'Username is required and must be 80 characters or fewer.';
            }
            if ($roleId === false || !in_array((int) $roleId, $roleIds, true)) {
                $errors[] = 'Select one of the available system roles.';
            }
            if (!in_array($userForm['account_status'], $allowedAccountStatuses, true)) {
                $errors[] = 'Select a valid account status.';
            }
            if ($userId === null && $password === '') {
                $errors[] = 'A password is required for a new account.';
            }
            if ($password !== '' && strlen($password) < 12) {
                $errors[] = 'Passwords must contain at least 12 characters.';
            }
            if ($password !== '' && $password !== $passwordConfirmation) {
                $errors[] = 'The password confirmation does not match.';
            }
            if (strlen($userForm['contact_number']) > 30 || strlen($userForm['vehicle_plate_number']) > 30) {
                $errors[] = 'Contact number and vehicle plate number must be 30 characters or fewer.';
            }
            if (!in_array($userForm['employee_employment_status'], ['Active', 'Inactive'], true)) {
                $errors[] = 'Select a valid employee status.';
            }

            $employeeId = null;
            $employeeSelection = $userForm['employee_id'];
            if ($employeeSelection !== '' && $employeeSelection !== 'new') {
                $validatedEmployeeId = filter_var(
                    $employeeSelection,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validatedEmployeeId === false) {
                    $errors[] = 'Select a valid employee profile.';
                } else {
                    $employeeId = (int) $validatedEmployeeId;
                }
            } elseif ($employeeSelection === 'new') {
                if ($userForm['employee_first_name'] === '' || strlen($userForm['employee_first_name']) > 100) {
                    $errors[] = 'Employee first name is required and must be 100 characters or fewer.';
                }
                if ($userForm['employee_last_name'] === '' || strlen($userForm['employee_last_name']) > 100) {
                    $errors[] = 'Employee last name is required and must be 100 characters or fewer.';
                }
                if (strlen($userForm['employee_contact_number']) > 30
                    || strlen($userForm['employee_email']) > 150
                    || strlen($userForm['employee_position']) > 100
                ) {
                    $errors[] = 'Employee contact, email, or position exceeds the allowed length.';
                }
                if ($userForm['employee_email'] !== '' && !filter_var($userForm['employee_email'], FILTER_VALIDATE_EMAIL)) {
                    $errors[] = 'Enter a valid employee email address.';
                }
                if (!user_management_valid_date($userForm['employee_date_hired'])) {
                    $errors[] = 'Enter a valid employee hire date.';
                }
            }

            $existingUser = null;
            if ($userId !== null) {
                $existingStatement = $pdo->prepare(
                    'SELECT u.user_id, u.username, u.role_id, u.account_status, u.employee_id, r.role_name
                     FROM users u
                     INNER JOIN roles r ON r.role_id = u.role_id
                     WHERE u.user_id = :user_id
                     LIMIT 1'
                );
                $existingStatement->execute(['user_id' => $userId]);
                $existingUser = $existingStatement->fetch();
                if ($existingUser === false) {
                    $errors[] = 'The selected user no longer exists.';
                    $existingUser = null;
                }
            }

            if ($existingUser !== null && $userId === $actorId
                && ((int) $roleId !== (int) $existingUser['role_id'] || $userForm['account_status'] !== 'Active')
            ) {
                $errors[] = 'You cannot change your own role or deactivate your own account.';
            }

            if ($userForm['username'] !== '') {
                $duplicateUsername = $pdo->prepare(
                    'SELECT user_id FROM users WHERE username = :username AND (:user_id IS NULL OR user_id <> :excluded_user_id) LIMIT 1'
                );
                $duplicateUsername->execute([
                    'username' => $userForm['username'],
                    'user_id' => $userId,
                    'excluded_user_id' => $userId,
                ]);
                if ($duplicateUsername->fetchColumn() !== false) {
                    $errors[] = 'That username is already in use.';
                }
            }

            if ($employeeId !== null) {
                $availableEmployee = $pdo->prepare(
                    'SELECT e.employee_id
                     FROM employees e
                     LEFT JOIN users u ON u.employee_id = e.employee_id
                     WHERE e.employee_id = :employee_id
                       AND (u.user_id IS NULL OR u.user_id = :user_id)
                     LIMIT 1'
                );
                $availableEmployee->execute([
                    'employee_id' => $employeeId,
                    'user_id' => $userId,
                ]);
                if ($availableEmployee->fetchColumn() === false) {
                    $errors[] = 'That employee profile is already assigned to another user.';
                }
            }

            if ($userForm['employee_email'] !== '' && $employeeSelection === 'new') {
                $duplicateEmployeeEmail = $pdo->prepare('SELECT employee_id FROM employees WHERE email = :email LIMIT 1');
                $duplicateEmployeeEmail->execute(['email' => $userForm['employee_email']]);
                if ($duplicateEmployeeEmail->fetchColumn() !== false) {
                    $errors[] = 'That employee email address is already in use.';
                }
            }

            if ($existingUser !== null
                && $existingUser['role_name'] === 'Owner/Admin'
                && $existingUser['account_status'] === 'Active'
                && ((int) $roleId !== (int) $existingUser['role_id'] || $userForm['account_status'] !== 'Active')
            ) {
                $activeAdmins = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM users u
                     INNER JOIN roles r ON r.role_id = u.role_id
                     WHERE r.role_name = 'Owner/Admin'
                       AND u.account_status = 'Active'
                       AND u.user_id <> :user_id"
                );
                $activeAdmins->execute(['user_id' => $userId]);
                if ((int) $activeAdmins->fetchColumn() === 0) {
                    $errors[] = 'At least one active Owner/Admin account must remain.';
                }
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();

                    if ($employeeSelection === 'new') {
                        $employeeInsert = $pdo->prepare(
                            'INSERT INTO employees
                                (first_name, last_name, contact_number, email, address, position, date_hired, employment_status)
                             VALUES
                                (:first_name, :last_name, :contact_number, :email, :address, :position, :date_hired, :employment_status)'
                        );
                        $employeeInsert->execute([
                            'first_name' => $userForm['employee_first_name'],
                            'last_name' => $userForm['employee_last_name'],
                            'contact_number' => $userForm['employee_contact_number'] ?: null,
                            'email' => $userForm['employee_email'] ?: null,
                            'address' => $userForm['employee_address'] ?: null,
                            'position' => $userForm['employee_position'] ?: null,
                            'date_hired' => $userForm['employee_date_hired'] ?: null,
                            'employment_status' => $userForm['employee_employment_status'],
                        ]);
                        $employeeId = (int) $pdo->lastInsertId();

                        user_management_audit(
                            $pdo,
                            $actorId,
                            'Employee Created',
                            'Created employee profile ' . $employeeId . ' while creating a user account.',
                            'employees',
                            $employeeId,
                            [],
                            ['changed_fields' => ['first_name', 'last_name', 'contact_number', 'email', 'address', 'position', 'date_hired', 'employment_status']]
                        );
                    }

                    $hashedPassword = $password === '' ? null : password_hash($password, PASSWORD_DEFAULT);

                    if ($userId === null) {
                        $insertUser = $pdo->prepare(
                            'INSERT INTO users
                                (employee_id, role_id, username, password_hash, contact_number, vehicle_plate_number, account_status)
                             VALUES
                                (:employee_id, :role_id, :username, :password_hash, :contact_number, :vehicle_plate_number, :account_status)'
                        );
                        $insertUser->execute([
                            'employee_id' => $employeeId,
                            'role_id' => (int) $roleId,
                            'username' => $userForm['username'],
                            'password_hash' => $hashedPassword,
                            'contact_number' => $userForm['contact_number'] ?: null,
                            'vehicle_plate_number' => $userForm['vehicle_plate_number'] ?: null,
                            'account_status' => $userForm['account_status'],
                        ]);
                        $savedUserId = (int) $pdo->lastInsertId();

                        user_management_audit(
                            $pdo,
                            $actorId,
                            'User Created',
                            'Created user account ' . $savedUserId . '.',
                            'users',
                            $savedUserId,
                            [],
                            [
                                'username' => $userForm['username'],
                                'role_name' => $roleNamesById[(int) $roleId],
                                'account_status' => $userForm['account_status'],
                                'employee_id' => $employeeId,
                            ]
                        );
                    } else {
                        $updateSql = 'UPDATE users
                                      SET employee_id = :employee_id,
                                          role_id = :role_id,
                                          username = :username,
                                          contact_number = :contact_number,
                                          vehicle_plate_number = :vehicle_plate_number,
                                          account_status = :account_status';
                        $parameters = [
                            'employee_id' => $employeeId,
                            'role_id' => (int) $roleId,
                            'username' => $userForm['username'],
                            'contact_number' => $userForm['contact_number'] ?: null,
                            'vehicle_plate_number' => $userForm['vehicle_plate_number'] ?: null,
                            'account_status' => $userForm['account_status'],
                            'user_id' => $userId,
                        ];
                        if ($hashedPassword !== null) {
                            $updateSql .= ', password_hash = :password_hash';
                            $parameters['password_hash'] = $hashedPassword;
                        }
                        $updateSql .= ' WHERE user_id = :user_id';
                        $pdo->prepare($updateSql)->execute($parameters);

                        $changedFields = [];
                        if ($existingUser['username'] !== $userForm['username']) {
                            $changedFields[] = 'username';
                        }
                        if ((int) $existingUser['role_id'] !== (int) $roleId) {
                            $changedFields[] = 'role';
                        }
                        if ($existingUser['account_status'] !== $userForm['account_status']) {
                            $changedFields[] = 'account_status';
                        }
                        if ((int) ($existingUser['employee_id'] ?? 0) !== (int) ($employeeId ?? 0)) {
                            $changedFields[] = 'employee_id';
                        }
                        if ($hashedPassword !== null) {
                            $changedFields[] = 'password';
                        }

                        user_management_audit(
                            $pdo,
                            $actorId,
                            'User Updated',
                            'Updated user account ' . $userId . '.',
                            'users',
                            $userId,
                            [
                                'username' => $existingUser['username'],
                                'role_name' => $existingUser['role_name'],
                                'account_status' => $existingUser['account_status'],
                                'employee_id' => $existingUser['employee_id'],
                            ],
                            [
                                'username' => $userForm['username'],
                                'role_name' => $roleNamesById[(int) $roleId],
                                'account_status' => $userForm['account_status'],
                                'employee_id' => $employeeId,
                                'password_changed' => $hashedPassword !== null,
                                'changed_fields' => $changedFields,
                            ]
                        );

                        if ($userId === $actorId) {
                            $_SESSION['user']['username'] = $userForm['username'];
                            $_SESSION['user']['role_id'] = (int) $roleId;
                            $_SESSION['user']['role_name'] = $roleNamesById[(int) $roleId];
                        }
                    }

                    $pdo->commit();
                    user_management_set_flash($userId === null ? 'User account created.' : 'User account updated.');
                    header('Location: ' . app_base_url('modules/users/index.php'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('User management save failed: ' . $exception->getMessage());
                    $errors[] = 'The user could not be saved because of a database constraint or storage error.';
                }
            }
        } elseif ($action === 'toggle_status') {
            $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($targetId === false) {
                $errors[] = 'The selected user is invalid.';
            } elseif ((int) $targetId === $actorId) {
                $errors[] = 'You cannot deactivate your own account.';
            } else {
                try {
                    $targetStatement = $pdo->prepare(
                        'SELECT u.user_id, u.username, u.account_status, r.role_name
                         FROM users u
                         INNER JOIN roles r ON r.role_id = u.role_id
                         WHERE u.user_id = :user_id
                         LIMIT 1'
                    );
                    $targetStatement->execute(['user_id' => (int) $targetId]);
                    $targetUser = $targetStatement->fetch();

                    if ($targetUser === false) {
                        $errors[] = 'The selected user no longer exists.';
                    } else {
                        $newStatus = $targetUser['account_status'] === 'Active' ? 'Inactive' : 'Active';

                        if ($targetUser['role_name'] === 'Owner/Admin'
                            && $targetUser['account_status'] === 'Active'
                            && $newStatus !== 'Active'
                        ) {
                            $activeAdmins = $pdo->prepare(
                                "SELECT COUNT(*)
                                 FROM users u
                                 INNER JOIN roles r ON r.role_id = u.role_id
                                 WHERE r.role_name = 'Owner/Admin'
                                   AND u.account_status = 'Active'
                                   AND u.user_id <> :user_id"
                            );
                            $activeAdmins->execute(['user_id' => (int) $targetId]);
                            if ((int) $activeAdmins->fetchColumn() === 0) {
                                $errors[] = 'At least one active Owner/Admin account must remain.';
                            }
                        }

                        if ($errors === []) {
                            $pdo->beginTransaction();
                            $pdo->prepare('UPDATE users SET account_status = :status WHERE user_id = :user_id')
                                ->execute(['status' => $newStatus, 'user_id' => (int) $targetId]);
                            user_management_audit(
                                $pdo,
                                $actorId,
                                $newStatus === 'Active' ? 'User Activated' : 'User Deactivated',
                                'Changed account status for user ' . (int) $targetId . ' from '
                                    . $targetUser['account_status'] . ' to ' . $newStatus . '.',
                                'users',
                                (int) $targetId,
                                ['account_status' => $targetUser['account_status']],
                                ['account_status' => $newStatus]
                            );
                            $pdo->commit();
                            user_management_set_flash('Account status updated.');
                            header('Location: ' . app_base_url('modules/users/index.php'));
                            exit;
                        }
                    }
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('User account status update failed: ' . $exception->getMessage());
                    $errors[] = 'The account status could not be updated.';
                }
            }
        } elseif ($action === 'save_employee') {
            foreach ($employeeForm as $field => $defaultValue) {
                if ($field === 'employee_id') {
                    $employeeForm[$field] = user_management_string($_POST, $field);
                } else {
                    $employeeForm[$field] = user_management_string($_POST, $field);
                }
            }

            $employeeId = null;
            if ($employeeForm['employee_id'] !== '') {
                $validatedEmployeeId = filter_var(
                    $employeeForm['employee_id'],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($validatedEmployeeId === false) {
                    $errors[] = 'The selected employee is invalid.';
                } else {
                    $employeeId = (int) $validatedEmployeeId;
                }
            }
            if ($employeeForm['first_name'] === '' || strlen($employeeForm['first_name']) > 100) {
                $errors[] = 'First name is required and must be 100 characters or fewer.';
            }
            if ($employeeForm['last_name'] === '' || strlen($employeeForm['last_name']) > 100) {
                $errors[] = 'Last name is required and must be 100 characters or fewer.';
            }
            if (strlen($employeeForm['contact_number']) > 30
                || strlen($employeeForm['email']) > 150
                || strlen($employeeForm['position']) > 100
            ) {
                $errors[] = 'Employee contact, email, or position exceeds the allowed length.';
            }
            if ($employeeForm['email'] !== '' && !filter_var($employeeForm['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid employee email address.';
            }
            if (!user_management_valid_date($employeeForm['date_hired'])) {
                $errors[] = 'Enter a valid employee hire date.';
            }
            if (!in_array($employeeForm['employment_status'], ['Active', 'Inactive'], true)) {
                $errors[] = 'Select a valid employee status.';
            }

            if ($employeeForm['email'] !== '') {
                $emailCheck = $pdo->prepare(
                    'SELECT employee_id
                     FROM employees
                     WHERE email = :email
                       AND (:employee_id IS NULL OR employee_id <> :excluded_employee_id)
                     LIMIT 1'
                );
                $emailCheck->execute([
                    'email' => $employeeForm['email'],
                    'employee_id' => $employeeId,
                    'excluded_employee_id' => $employeeId,
                ]);
                if ($emailCheck->fetchColumn() !== false) {
                    $errors[] = 'That employee email address is already in use.';
                }
            }

            $existingEmployee = null;
            if ($employeeId !== null) {
                $employeeCheck = $pdo->prepare(
                    'SELECT employee_id, first_name, last_name, contact_number, email, address,
                            position, date_hired, employment_status
                     FROM employees
                     WHERE employee_id = :employee_id'
                );
                $employeeCheck->execute(['employee_id' => $employeeId]);
                $existingEmployee = $employeeCheck->fetch();
                if ($existingEmployee === false) {
                    $errors[] = 'The selected employee no longer exists.';
                }
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    if ($employeeId === null) {
                        $employeeSave = $pdo->prepare(
                            'INSERT INTO employees
                                (first_name, last_name, contact_number, email, address, position, date_hired, employment_status)
                             VALUES
                                (:first_name, :last_name, :contact_number, :email, :address, :position, :date_hired, :employment_status)'
                        );
                        $employeeSave->execute([
                            'first_name' => $employeeForm['first_name'],
                            'last_name' => $employeeForm['last_name'],
                            'contact_number' => $employeeForm['contact_number'] ?: null,
                            'email' => $employeeForm['email'] ?: null,
                            'address' => $employeeForm['address'] ?: null,
                            'position' => $employeeForm['position'] ?: null,
                            'date_hired' => $employeeForm['date_hired'] ?: null,
                            'employment_status' => $employeeForm['employment_status'],
                        ]);
                        $savedEmployeeId = (int) $pdo->lastInsertId();
                        $activity = 'Employee Created';
                        $description = 'Created employee profile ' . $savedEmployeeId . '.';
                        $previous = [];
                        $newEmployeeAudit = [
                            'position' => $employeeForm['position'] ?: null,
                            'date_hired' => $employeeForm['date_hired'] ?: null,
                            'employment_status' => $employeeForm['employment_status'],
                        ];
                    } else {
                        $employeeSave = $pdo->prepare(
                            'UPDATE employees
                             SET first_name = :first_name,
                                 last_name = :last_name,
                                 contact_number = :contact_number,
                                 email = :email,
                                 address = :address,
                                 position = :position,
                                 date_hired = :date_hired,
                                 employment_status = :employment_status
                             WHERE employee_id = :employee_id'
                        );
                        $employeeSave->execute([
                            'first_name' => $employeeForm['first_name'],
                            'last_name' => $employeeForm['last_name'],
                            'contact_number' => $employeeForm['contact_number'] ?: null,
                            'email' => $employeeForm['email'] ?: null,
                            'address' => $employeeForm['address'] ?: null,
                            'position' => $employeeForm['position'] ?: null,
                            'date_hired' => $employeeForm['date_hired'] ?: null,
                            'employment_status' => $employeeForm['employment_status'],
                            'employee_id' => $employeeId,
                        ]);
                        $savedEmployeeId = $employeeId;
                        $activity = 'Employee Updated';
                        $trackedEmployeeFields = [
                            'first_name' => $employeeForm['first_name'],
                            'last_name' => $employeeForm['last_name'],
                            'contact_number' => $employeeForm['contact_number'] ?: null,
                            'email' => $employeeForm['email'] ?: null,
                            'address' => $employeeForm['address'] ?: null,
                            'position' => $employeeForm['position'] ?: null,
                            'date_hired' => $employeeForm['date_hired'] ?: null,
                            'employment_status' => $employeeForm['employment_status'],
                        ];
                        $previous = [];
                        $newEmployeeAudit = [];
                        $changedEmployeeFields = [];
                        foreach ($trackedEmployeeFields as $field => $newValue) {
                            $oldValue = $existingEmployee[$field] ?? null;
                            if ((string) ($oldValue ?? '') !== (string) ($newValue ?? '')) {
                                $changedEmployeeFields[] = $field;
                                if (in_array($field, ['position', 'date_hired', 'employment_status'], true)) {
                                    $previous[$field] = $oldValue;
                                    $newEmployeeAudit[$field] = $newValue;
                                }
                            }
                        }
                        $description = 'Updated employee profile ' . $savedEmployeeId
                            . '; fields submitted: ' . implode(', ', $changedEmployeeFields) . '.';
                    }

                    user_management_audit(
                        $pdo,
                        $actorId,
                        $activity,
                        $description,
                        'employees',
                        $savedEmployeeId,
                        $previous,
                        $newEmployeeAudit
                    );
                    $pdo->commit();
                    user_management_set_flash($employeeId === null ? 'Employee profile created.' : 'Employee profile updated.');
                    header('Location: ' . app_base_url('modules/users/index.php#employees'));
                    exit;
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Employee profile save failed: ' . $exception->getMessage());
                    $errors[] = 'The employee profile could not be saved because of a database constraint or storage error.';
                }
            }
        } else {
            http_response_code(400);
            $errors[] = 'The requested user management action is not valid.';
        }
    }
}

if ($requestMethod !== 'POST' || $errors !== []) {
    $editUserId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestMethod !== 'POST' && $editUserId !== false && $editUserId !== null) {
        $editStatement = $pdo->prepare(
            'SELECT u.user_id, u.username, u.role_id, u.account_status, u.employee_id,
                    u.contact_number, u.vehicle_plate_number
             FROM users u
             WHERE u.user_id = :user_id
             LIMIT 1'
        );
        $editStatement->execute(['user_id' => (int) $editUserId]);
        $record = $editStatement->fetch();
        if ($record === false) {
            $errors[] = 'The requested user account was not found.';
        } else {
            $userForm = array_merge($userForm, $record);
            $editingOwnAccount = (int) $record['user_id'] === (int) (current_user()['user_id'] ?? 0);
        }
    }

    $editEmployeeId = filter_input(INPUT_GET, 'edit_employee', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestMethod !== 'POST' && $editEmployeeId !== false && $editEmployeeId !== null) {
        $employeeEditStatement = $pdo->prepare(
            'SELECT employee_id, first_name, last_name, contact_number, email, address,
                    position, date_hired, employment_status
             FROM employees
             WHERE employee_id = :employee_id
             LIMIT 1'
        );
        $employeeEditStatement->execute(['employee_id' => (int) $editEmployeeId]);
        $employeeRecord = $employeeEditStatement->fetch();
        if ($employeeRecord === false) {
            $errors[] = 'The requested employee profile was not found.';
        } else {
            $employeeForm = array_merge($employeeForm, $employeeRecord);
        }
    }
}

$search = user_management_string($_GET, 'q');
$filterRoleId = filter_input(INPUT_GET, 'role_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$filterStatus = user_management_string($_GET, 'status');
$where = [];
$parameters = [];
if ($search !== '') {
    $where[] = '(u.username LIKE :username_search
                 OR u.contact_number LIKE :contact_search
                 OR u.vehicle_plate_number LIKE :plate_search
                 OR e.first_name LIKE :first_name_search
                 OR e.last_name LIKE :last_name_search)';
    $like = '%' . $search . '%';
    $parameters['username_search'] = $like;
    $parameters['contact_search'] = $like;
    $parameters['plate_search'] = $like;
    $parameters['first_name_search'] = $like;
    $parameters['last_name_search'] = $like;
}
if ($filterRoleId !== false && $filterRoleId !== null && in_array((int) $filterRoleId, $roleIds, true)) {
    $where[] = 'u.role_id = :filter_role_id';
    $parameters['filter_role_id'] = (int) $filterRoleId;
}
if (in_array($filterStatus, $allowedAccountStatuses, true)) {
    $where[] = 'u.account_status = :filter_status';
    $parameters['filter_status'] = $filterStatus;
}

$userSql = 'SELECT u.user_id, u.username, u.role_id, r.role_name, u.contact_number,
                   u.vehicle_plate_number, u.account_status, u.last_login, u.created_at,
                   e.employee_id, e.first_name, e.last_name, e.position
            FROM users u
            INNER JOIN roles r ON r.role_id = u.role_id
            LEFT JOIN employees e ON e.employee_id = u.employee_id';
if ($where !== []) {
    $userSql .= ' WHERE ' . implode(' AND ', $where);
}
$userSql .= ' ORDER BY u.created_at DESC, u.user_id DESC';
$userListStatement = $pdo->prepare($userSql);
$userListStatement->execute($parameters);
$users = $userListStatement->fetchAll();

$employeeStatement = $pdo->query(
    'SELECT e.employee_id, e.first_name, e.last_name, e.contact_number, e.email,
            e.position, e.date_hired, e.employment_status, u.user_id, u.username
     FROM employees e
     LEFT JOIN users u ON u.employee_id = e.employee_id
     ORDER BY e.last_name, e.first_name'
);
$employees = $employeeStatement->fetchAll();

$availableEmployeesStatement = $pdo->prepare(
    'SELECT e.employee_id, e.first_name, e.last_name, e.position
     FROM employees e
     LEFT JOIN users u ON u.employee_id = e.employee_id
     WHERE u.user_id IS NULL OR u.user_id = :current_user_id
     ORDER BY e.last_name, e.first_name'
);
$availableEmployeesStatement->execute([
    'current_user_id' => $userForm['user_id'] !== '' ? (int) $userForm['user_id'] : 0,
]);
$availableEmployees = $availableEmployeesStatement->fetchAll();

$counts = [
    'total' => count($users),
    'active' => 0,
    'employees' => count($employees),
];
foreach ($users as $userRow) {
    if ($userRow['account_status'] === 'Active') {
        $counts['active']++;
    }
}

$pageTitle = 'User Management';
$activeMenu = 'users';
require __DIR__ . '/../../includes/header.php';
?>
<section class="users-page" aria-labelledby="users-title">
    <div class="users-page-heading">
        <div>
            <h1 class="page-heading" id="users-title">User Management</h1>
            <p class="page-description">Manage staff profiles, system access, roles, and account status.</p>
        </div>
        <a class="users-primary-button" href="#user-form">Add user</a>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="users-alert users-alert-success" role="status"><?= escape_html((string) $flashMessage) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="users-alert users-alert-error" role="alert">
            <strong>Please review the following:</strong>
            <ul>
                <?php foreach (array_unique($errors) as $error): ?>
                    <li><?= escape_html($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (count($roles) !== count($allowedRoleNames)): ?>
        <div class="users-alert users-alert-error" role="alert">
            One or more required system roles are missing from the roles table. User assignments may be incomplete.
        </div>
    <?php endif; ?>

    <div class="users-stat-grid">
        <article class="users-stat-card">
            <span>Users in results</span>
            <strong><?= (int) $counts['total'] ?></strong>
        </article>
        <article class="users-stat-card">
            <span>Active in results</span>
            <strong><?= (int) $counts['active'] ?></strong>
        </article>
        <article class="users-stat-card">
            <span>Employee profiles</span>
            <strong><?= (int) $counts['employees'] ?></strong>
        </article>
    </div>

    <section class="users-panel" aria-labelledby="user-list-title">
        <div class="users-panel-heading">
            <div>
                <h2 id="user-list-title">Registered users</h2>
                <p>Search by username, employee name, contact number, or vehicle plate.</p>
            </div>
        </div>
        <form class="users-filter-form" method="get" action="<?= escape_html(app_base_url('modules/users/index.php')) ?>">
            <label class="users-search-field">
                <span>Search users</span>
                <input type="search" name="q" value="<?= escape_html($search) ?>" maxlength="100" placeholder="Search users...">
            </label>
            <label>
                <span>Role</span>
                <select name="role_id">
                    <option value="">All roles</option>
                    <?php foreach ($roles as $role): ?>
                        <option value="<?= (int) $role['role_id'] ?>" <?= (string) $filterRoleId === (string) $role['role_id'] ? 'selected' : '' ?>>
                            <?= escape_html($role['role_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span>Status</span>
                <select name="status">
                    <option value="">All statuses</option>
                    <?php foreach ($allowedAccountStatuses as $status): ?>
                        <option value="<?= escape_html($status) ?>" <?= $filterStatus === $status ? 'selected' : '' ?>>
                            <?= escape_html($status) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="users-secondary-button" type="submit">Apply filters</button>
            <a class="users-clear-link" href="<?= escape_html(app_base_url('modules/users/index.php')) ?>">Clear</a>
        </form>

        <div class="users-table-wrap">
            <table class="users-table">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Employee</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Last login</th>
                        <th class="users-actions-heading">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($users === []): ?>
                        <tr><td class="users-empty" colspan="6">No users match these filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($users as $userRow): ?>
                            <?php $isSelf = (int) $userRow['user_id'] === (int) (current_user()['user_id'] ?? 0); ?>
                            <tr>
                                <td>
                                    <strong><?= escape_html($userRow['username']) ?></strong>
                                    <?php if ($userRow['contact_number'] !== null && $userRow['contact_number'] !== ''): ?>
                                        <small><?= escape_html($userRow['contact_number']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($userRow['employee_id'] !== null): ?>
                                        <strong><?= escape_html(trim($userRow['first_name'] . ' ' . $userRow['last_name'])) ?></strong>
                                        <small><?= escape_html((string) ($userRow['position'] ?? 'Employee')) ?></small>
                                    <?php else: ?>
                                        <span class="users-muted">No linked profile</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= escape_html($userRow['role_name']) ?></td>
                                <td><span class="users-status users-status-<?= escape_html(strtolower($userRow['account_status'])) ?>"><?= escape_html($userRow['account_status']) ?></span></td>
                                <td><?= $userRow['last_login'] === null ? '<span class="users-muted">Never</span>' : escape_html($userRow['last_login']) ?></td>
                                <td class="users-actions">
                                    <a class="users-action-link" href="<?= escape_html(app_base_url('modules/users/index.php?edit=' . (int) $userRow['user_id'] . '#user-form')) ?>">Edit</a>
                                    <?php if (!$isSelf): ?>
                                        <form method="post" action="<?= escape_html(app_base_url('modules/users/index.php')) ?>" data-confirm="<?= $userRow['account_status'] === 'Active' ? 'Deactivate' : 'Activate' ?> this account?">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="user_id" value="<?= (int) $userRow['user_id'] ?>">
                                            <button class="users-action-button" type="submit">
                                                <?= $userRow['account_status'] === 'Active' ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="users-muted">Current account</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="users-panel" id="user-form" aria-labelledby="user-form-title">
        <div class="users-panel-heading">
            <div>
                <h2 id="user-form-title"><?= $userForm['user_id'] !== '' ? 'Edit user account' : 'Add user account' ?></h2>
                <p>Passwords are securely hashed. Leave password fields blank when keeping an existing password.</p>
            </div>
            <?php if ($userForm['user_id'] !== ''): ?>
                <a class="users-clear-link" href="<?= escape_html(app_base_url('modules/users/index.php#user-form')) ?>">New user</a>
            <?php endif; ?>
        </div>
        <form method="post" action="<?= escape_html(app_base_url('modules/users/index.php#user-form')) ?>" class="users-form">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="user_id" value="<?= escape_html((string) $userForm['user_id']) ?>">

            <div class="users-form-grid">
                <label>
                    <span>Username <i>*</i></span>
                    <input type="text" name="username" maxlength="80" autocomplete="off" required value="<?= escape_html((string) $userForm['username']) ?>">
                </label>
                <label>
                    <span>Role <i>*</i></span>
                    <select name="role_id" required>
                        <option value="">Choose a role</option>
                        <?php foreach ($roles as $role): ?>
                            <option value="<?= (int) $role['role_id'] ?>" <?= (string) $userForm['role_id'] === (string) $role['role_id'] ? 'selected' : '' ?>>
                                <?= escape_html($role['role_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>
                    <span>Account status <i>*</i></span>
                    <select name="account_status" required <?= $editingOwnAccount ? 'disabled' : '' ?>>
                        <?php foreach ($allowedAccountStatuses as $status): ?>
                            <option value="<?= escape_html($status) ?>" <?= $userForm['account_status'] === $status ? 'selected' : '' ?>>
                                <?= escape_html($status) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($editingOwnAccount): ?>
                        <input type="hidden" name="account_status" value="Active">
                        <small class="users-help">You cannot deactivate your own account.</small>
                    <?php endif; ?>
                </label>
                <label>
                    <span><?= $userForm['user_id'] !== '' ? 'New password' : 'Password' ?> <?= $userForm['user_id'] === '' ? '<i>*</i>' : '' ?></span>
                    <input type="password" name="password" minlength="12" autocomplete="new-password" <?= $userForm['user_id'] === '' ? 'required' : '' ?>>
                    <small class="users-help">At least 12 characters<?= $userForm['user_id'] !== '' ? '; leave blank to keep current password' : '' ?>.</small>
                </label>
                <label>
                    <span>Confirm password <?= $userForm['user_id'] === '' ? '<i>*</i>' : '' ?></span>
                    <input type="password" name="password_confirmation" minlength="12" autocomplete="new-password" <?= $userForm['user_id'] === '' ? 'required' : '' ?>>
                </label>
                <label>
                    <span>Account contact number</span>
                    <input type="tel" name="contact_number" maxlength="30" value="<?= escape_html((string) $userForm['contact_number']) ?>">
                </label>
                <label>
                    <span>Vehicle plate number</span>
                    <input type="text" name="vehicle_plate_number" maxlength="30" value="<?= escape_html((string) $userForm['vehicle_plate_number']) ?>">
                </label>
                <label>
                    <span>Linked employee profile</span>
                    <select name="employee_id" id="user-employee-select">
                        <option value="">No employee profile</option>
                        <option value="new" <?= $userForm['employee_id'] === 'new' ? 'selected' : '' ?>>Create a new employee profile</option>
                        <?php foreach ($availableEmployees as $employee): ?>
                            <option value="<?= (int) $employee['employee_id'] ?>" <?= (string) $userForm['employee_id'] === (string) $employee['employee_id'] ? 'selected' : '' ?>>
                                <?= escape_html(trim($employee['first_name'] . ' ' . $employee['last_name'])) ?>
                                <?= $employee['position'] ? ' — ' . escape_html($employee['position']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <fieldset class="users-employee-fields" data-new-employee-fields <?= $userForm['employee_id'] === 'new' ? '' : 'hidden' ?>>
                <legend>New employee information</legend>
                <div class="users-form-grid">
                    <label><span>First name <i>*</i></span><input type="text" name="employee_first_name" maxlength="100" value="<?= escape_html((string) $userForm['employee_first_name']) ?>"></label>
                    <label><span>Last name <i>*</i></span><input type="text" name="employee_last_name" maxlength="100" value="<?= escape_html((string) $userForm['employee_last_name']) ?>"></label>
                    <label><span>Employee contact number</span><input type="tel" name="employee_contact_number" maxlength="30" value="<?= escape_html((string) $userForm['employee_contact_number']) ?>"></label>
                    <label><span>Employee email</span><input type="email" name="employee_email" maxlength="150" value="<?= escape_html((string) $userForm['employee_email']) ?>"></label>
                    <label><span>Position</span><input type="text" name="employee_position" maxlength="100" value="<?= escape_html((string) $userForm['employee_position']) ?>"></label>
                    <label><span>Date hired</span><input type="date" name="employee_date_hired" value="<?= escape_html((string) $userForm['employee_date_hired']) ?>"></label>
                    <label><span>Employment status</span><select name="employee_employment_status"><option value="Active" <?= $userForm['employee_employment_status'] === 'Active' ? 'selected' : '' ?>>Active</option><option value="Inactive" <?= $userForm['employee_employment_status'] === 'Inactive' ? 'selected' : '' ?>>Inactive</option></select></label>
                    <label class="users-full-width"><span>Address</span><textarea name="employee_address" rows="2"><?= escape_html((string) $userForm['employee_address']) ?></textarea></label>
                </div>
            </fieldset>

            <div class="users-form-actions">
                <button class="users-primary-button" type="submit"><?= $userForm['user_id'] !== '' ? 'Save changes' : 'Create user' ?></button>
                <a class="users-clear-link" href="<?= escape_html(app_base_url('modules/users/index.php')) ?>">Cancel</a>
            </div>
        </form>
    </section>

    <section class="users-panel" id="employees" aria-labelledby="employees-title">
        <div class="users-panel-heading">
            <div>
                <h2 id="employees-title">Employee profiles</h2>
                <p>Maintain staff details independently of their system login accounts.</p>
            </div>
            <?php if ($employeeForm['employee_id'] !== ''): ?>
                <a class="users-clear-link" href="<?= escape_html(app_base_url('modules/users/index.php#employees')) ?>">New employee</a>
            <?php endif; ?>
        </div>
        <form method="post" action="<?= escape_html(app_base_url('modules/users/index.php#employees')) ?>" class="users-form">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_employee">
            <input type="hidden" name="employee_id" value="<?= escape_html((string) $employeeForm['employee_id']) ?>">
            <div class="users-form-grid">
                <label><span>First name <i>*</i></span><input type="text" name="first_name" maxlength="100" required value="<?= escape_html((string) $employeeForm['first_name']) ?>"></label>
                <label><span>Last name <i>*</i></span><input type="text" name="last_name" maxlength="100" required value="<?= escape_html((string) $employeeForm['last_name']) ?>"></label>
                <label><span>Contact number</span><input type="tel" name="contact_number" maxlength="30" value="<?= escape_html((string) $employeeForm['contact_number']) ?>"></label>
                <label><span>Email</span><input type="email" name="email" maxlength="150" value="<?= escape_html((string) $employeeForm['email']) ?>"></label>
                <label><span>Position</span><input type="text" name="position" maxlength="100" value="<?= escape_html((string) $employeeForm['position']) ?>"></label>
                <label><span>Date hired</span><input type="date" name="date_hired" value="<?= escape_html((string) $employeeForm['date_hired']) ?>"></label>
                <label><span>Employment status</span><select name="employment_status"><option value="Active" <?= $employeeForm['employment_status'] === 'Active' ? 'selected' : '' ?>>Active</option><option value="Inactive" <?= $employeeForm['employment_status'] === 'Inactive' ? 'selected' : '' ?>>Inactive</option></select></label>
                <label class="users-full-width"><span>Address</span><textarea name="address" rows="2"><?= escape_html((string) $employeeForm['address']) ?></textarea></label>
            </div>
            <div class="users-form-actions">
                <button class="users-primary-button" type="submit"><?= $employeeForm['employee_id'] !== '' ? 'Update employee' : 'Add employee profile' ?></button>
                <?php if ($employeeForm['employee_id'] !== ''): ?>
                    <a class="users-clear-link" href="<?= escape_html(app_base_url('modules/users/index.php#employees')) ?>">Cancel</a>
                <?php endif; ?>
            </div>
        </form>

        <div class="users-table-wrap users-employee-table-wrap">
            <table class="users-table">
                <thead><tr><th>Employee</th><th>Position</th><th>Employment</th><th>Login account</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if ($employees === []): ?>
                        <tr><td class="users-empty" colspan="5">No employee profiles have been added.</td></tr>
                    <?php else: ?>
                        <?php foreach ($employees as $employee): ?>
                            <tr>
                                <td>
                                    <strong><?= escape_html(trim($employee['first_name'] . ' ' . $employee['last_name'])) ?></strong>
                                    <small><?= escape_html((string) ($employee['contact_number'] ?? '')) ?></small>
                                </td>
                                <td><?= escape_html((string) ($employee['position'] ?? '—')) ?></td>
                                <td><span class="users-status users-status-<?= escape_html(strtolower($employee['employment_status'])) ?>"><?= escape_html($employee['employment_status']) ?></span></td>
                                <td><?= $employee['user_id'] === null ? '<span class="users-muted">Not linked</span>' : escape_html($employee['username']) ?></td>
                                <td><a class="users-action-link" href="<?= escape_html(app_base_url('modules/users/index.php?edit_employee=' . (int) $employee['employee_id'] . '#employees')) ?>">Edit profile</a></td>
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
