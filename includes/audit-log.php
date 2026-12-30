<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function audit_log_record(
    PDO $pdo,
    string $activityType,
    string $description,
    ?string $affectedTable = null,
    ?int $affectedRecordId = null,
    ?array $previousValue = null,
    ?array $newValue = null
): void {
    $user = current_user();
    $statement = $pdo->prepare(
        'INSERT INTO audit_logs
            (user_id, activity_type, activity_description, affected_table,
             affected_record_id, previous_value, new_value, ip_address)
         VALUES
            (:user_id, :activity_type, :activity_description, :affected_table,
             :affected_record_id, :previous_value, :new_value, :ip_address)'
    );
    $statement->execute([
        'user_id' => $user === null ? null : (int) $user['user_id'],
        'activity_type' => $activityType,
        'activity_description' => $description,
        'affected_table' => $affectedTable,
        'affected_record_id' => $affectedRecordId,
        'previous_value' => $previousValue === null
            ? null
            : json_encode($previousValue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'new_value' => $newValue === null
            ? null
            : json_encode($newValue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'ip_address' => filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
    ]);
}
