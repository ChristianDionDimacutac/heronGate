<?php
// dashboard.php - HeronGate Role-Based Portal Router
require_once 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (isset($_SESSION['admin']) && ($_SESSION['admin']['role'] ?? '') === 'Admin') {
    header("Location: admin_dashboard.php");
    exit;
}

if (!isset($_SESSION['user'])) {
    header("Location: index.php");
    exit;
}

$role =$_SESSION['user']['role'] ?? 'Student';

if ($role === 'Admin') { header("Location: admin_dashboard.php"); } elseif ($role === 'Employee') {
    header("Location: employee_dashboard.php");
} else {
    header("Location: student_dashboard.php");
}
exit;