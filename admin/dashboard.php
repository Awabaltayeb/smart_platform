<?php
require_once '../config/auth_check.php';
requireRole('admin');
require_once '../config/db.php';

$studentsCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn();
$instructorsCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'instructor'")->fetchColumn();
$coursesCount = (int)$pdo->query("SELECT COUNT(*) FROM courses")->fetchColumn();
$totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

$settingsRows = $pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
$lastLog = $pdo->query("SELECT action, created_at FROM system_logs ORDER BY log_id DESC LIMIT 1")->fetch();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة تحكم مدير النظام - المنصة الذكية</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .role-banner { background-color: #d4edda; color: #155724; padding: 10px 16px; border-radius: 8px; font-weight: 600; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
    </style>
</head>
<body>
<nav class="top-navbar mb-4">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">منصة الواجبات والحضور والمقررات</h5>
        <div class="d-flex align-items-center gap-3">
            <span>مرحباً، <?= htmlspecialchars($_SESSION['full_name'], ENT_QUOTES, 'UTF-8') ?></span>
            <a href="../auth/logout.php" class="btn btn-outline-light btn-sm">تسجيل الخروج</a>
        </div>
    </div>
</nav>
<div class="container pb-5">
    <div class="d-flex justify-content-between align-items-center role-banner mb-4">
        <span>واجهة مدير النظام</span>
        <a href="../reports/index.php" class="btn btn-success btn-sm">📊 التقارير الشاملة</a>
    </div>
    <div class="row g-3">
        <div class="col-md-6">
            <div class="card card-box p-3 h-100">
                <h6 class="fw-bold mb-3">إدارة المستخدمين</h6>
                <p class="small mb-2">عدد الطلاب: <strong><?= $studentsCount ?></strong> | عدد الأساتذة: <strong><?= $instructorsCount ?></strong></p>
                <div class="d-flex flex-wrap gap-2 mt-auto">
                    <a href="users.php" class="btn btn-platform btn-sm">+ طالب / + أستاذ</a>
                    <a href="users.php" class="btn btn-outline-primary btn-sm">عرض وإدارة الكل (<?= $totalUsers ?>)</a>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card card-box p-3 h-100">
                <h6 class="fw-bold mb-3">إدارة المقررات</h6>
                <p class="small mb-2">إجمالي المقررات المسجلة: <strong><?= $coursesCount ?></strong></p>
                <div class="d-flex flex-wrap gap-2 mt-auto">
                    <a href="courses.php" class="btn btn-platform btn-sm">+ مقرر / ربط طلاب</a>
                    <a href="courses.php" class="btn btn-outline-primary btn-sm">تعيين أستاذ</a>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card card-box p-3 h-100">
                <h6 class="fw-bold mb-3">الإعدادات العامة</h6>
                <p class="small mb-1">الفصل الدراسي الحالي: <strong><?= htmlspecialchars($settingsRows['current_semester'] ?? 'خريف 2025-2026', ENT_QUOTES, 'UTF-8') ?></strong></p>
                <p class="small mb-1">حد الغياب المسموح: <strong><?= htmlspecialchars($settingsRows['max_absence_percent'] ?? '25', ENT_QUOTES, 'UTF-8') ?>%</strong></p>
                <p class="small mb-3">صيغ الملفات المسموحة: <strong><?= htmlspecialchars(strtoupper($settingsRows['allowed_extensions'] ?? 'PDF, DOCX, ZIP'), ENT_QUOTES, 'UTF-8') ?></strong></p>
                <a href="settings.php" class="btn btn-outline-primary btn-sm mt-auto align-self-start">تعديل الإعدادات</a>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card card-box p-3 h-100">
                <h6 class="fw-bold mb-3">سجلات النظام</h6>
                <p class="small mb-1">حالة قاعدة البيانات: <span class="badge bg-success">متصل ويعمل</span></p>
                <p class="small mb-3">آخر نشاط: <strong><?= $lastLog ? htmlspecialchars($lastLog['action'] . ' (' . $lastLog['created_at'] . ')', ENT_QUOTES, 'UTF-8') : 'لا يوجد' ?></strong></p>
                <a href="settings.php" class="btn btn-platform btn-sm mt-auto align-self-start">عرض السجلات</a>
            </div>
        </div>
    </div>
</div>
</body>
</html>