<?php
session_start();

$allowedRoles = ['student', 'instructor', 'admin'];

if (isset($_SESSION['user_id'], $_SESSION['role']) && in_array($_SESSION['role'], $allowedRoles, true)) {
    header("Location: " . $_SESSION['role'] . "/dashboard.php");
    exit;
}

header("Location: auth/login.php");
exit;