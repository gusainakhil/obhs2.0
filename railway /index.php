<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Authentication is handled only by website/login.php.
if (!isset($_SESSION['user_id']) || (int) ($_SESSION['type'] ?? 0) !== 4) {
    header('Location: ../website/login.php');
    exit;
}

define('RAILWAY_ROUND_ONLY', true);

// Display only the existing Round-Wise Summary functionality in this portal.
chdir(__DIR__ . '/..');
require __DIR__ . '/../round_wise_summary.php';
