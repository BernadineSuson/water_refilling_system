<?php

declare(strict_types=1);

$dsn = 'mysql:host=localhost;dbname=water_refilling_db;charset=utf8mb4';

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

try {
    $pdo = new PDO($dsn, 'root', '', $options);
} catch (PDOException $exception) {
    error_log('Database connection failed: ' . $exception->getMessage());

    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }

    exit('A database connection error occurred.');
}