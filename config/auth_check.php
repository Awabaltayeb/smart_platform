<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function requireRole(string $expectedRole): void
{
    if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
        header("Location: ../auth/login.php");
        exit;
    }

    if ($_SESSION['role'] !== $expectedRole) {
        header("Location: ../" . $_SESSION['role'] . "/dashboard.php");
        exit;
    }
}