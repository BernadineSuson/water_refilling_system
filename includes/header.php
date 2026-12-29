<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = current_user();
$pageTitle = isset($pageTitle) ? (string) $pageTitle : 'Dashboard';
$activeMenu = isset($activeMenu) ? (string) $activeMenu : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0c5364">
    <title><?= escape_html($pageTitle) ?> | Water Refilling Station</title>
    <link rel="stylesheet" href="<?= escape_html(app_base_url('assets/css/admin.css')) ?>">
    <script src="<?= escape_html(app_base_url('assets/js/app.js')) ?>" defer></script>
</head>
<body>
    <div class="app-shell">
        <?php require __DIR__ . '/sidebar.php'; ?>
        <div class="main-panel">
            <?php require __DIR__ . '/navbar.php'; ?>
            <main class="page-content">