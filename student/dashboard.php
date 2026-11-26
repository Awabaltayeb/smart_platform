<?php
require_once '../config/auth_check.php';
requireRole('student');
require_once '../config/db.php';

$studentId = $_SESSION['student_id'] ?? 0;
$userId = $_SESSION['user_id'];

if (isset($_GET['mark_read'])) {
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$userId]);
    header("Location: dashboard.php");
    exit;
}

$coursesStmt = $pdo->prepare("
    SELECT c.course_id, c.course_code, c.course_name, c.semester, u.full_name AS instructor_name
    FROM enrollments e
    JOIN courses c ON e.course_id = c.course_id
    LEFT JOIN instructors i ON c.instructor_id = i.instructor_id
    LEFT JOIN users u ON i.user_id = u.user_id
    WHERE e.student_id = ?
    ORDER BY c.course_id DESC
");
$coursesStmt->execute([$studentId]);
$courses = $coursesStmt->fetchAll();

$pendingStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM assignments a
    JOIN enrollments e ON a.course_id = e.course_id
    LEFT JOIN submissions s ON a.assignment_id = s.assignment_id AND s.student_id = ?
    WHERE e.student_id = ? AND s.submission_id IS NULL
");
$pendingStmt->execute([$studentId, $studentId]);
$pendingAssignments = (int)$pendingStmt->fetchColumn();

$attStmt = $pdo->prepare("
    SELECT 
        COUNT(*) AS total_sessions,
        SUM(CASE WHEN status IN ('present', 'late') THEN 1 ELSE 0 END) AS attended_sessions
    FROM attendance
    WHERE student_id = ?
");
$attStmt->execute([$studentId]);
$attData = $attStmt->fetch();
$totalSessions = (int)($attData['total_sessions'] ?? 0);
$attendedSessions = (int)($attData['attended_sessions'] ?? 0);
$attendanceText = $totalSessions > 0 ? round(($attendedSessions / $totalSessions) * 100) . '%' : 'لا يوجد سجل بعد';

$notifStmt = $pdo->prepare("SELECT message, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 6");
$notifStmt->execute([$userId]);
$notifications = $notifStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة تحكم الطالب - المنصة الذكية</title>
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
        <span>واجهة الطالب</span>
        <a href="scan_qr.php" class="btn btn-success btn-sm">📷 تسجيل الحضور (QR)</a>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-5">
            <div class="card card-box h-100 p-3">
                <h6 class="fw-bold mb-3">ملخص سريع</h6>
                <p class="mb-2">المقررات المسجلة: <strong><?= count($courses) ?></strong></p>
                <p class="mb-2">الواجبات المعلقة: <strong class="<?= $pendingAssignments > 0 ? 'text-danger' : 'text-success' ?>"><?= $pendingAssignments ?></strong></p>
                <p class="mb-0">نسبة الحضور العامة: <strong><?= $attendanceText ?></strong></p>
            </div>
        </div>
        <div class="col-md-7">
            <div class="card card-box h-100 p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="fw-bold mb-0">تنبيهات حديثة</h6>
                    <?php if (!empty($notifications)): ?>
                        <a href="?mark_read=1" class="small text-decoration-none">تحديد الكل كمقروء</a>
                    <?php endif; ?>
                </div>
                <?php if (empty($notifications)): ?>
                    <p class="text-muted mb-0">لا توجد تنبيهات جديدة حالياً.</p>
                <?php else: ?>
                    <ul class="list-unstyled mb-0 small">
                        <?php foreach ($notifications as $n): ?>
                            <li class="py-1 border-bottom <?= (int)$n['is_read'] === 0 ? 'fw-bold text-dark' : 'text-muted' ?>">
                                • <?= htmlspecialchars($n['message'], ENT_QUOTES, 'UTF-8') ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <h5 class="fw-bold mb-3">المقررات المسجل فيها</h5>
    <?php if (empty($courses)): ?>
        <div class="alert alert-info">لم يتم تسجيلك في أي مقرر دراسي حتى الآن.</div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($courses as $course): ?>
                <div class="col-md-4">
                    <div class="card card-box p-3 h-100">
                        <h6 class="fw-bold"><?= htmlspecialchars($course['course_name'], ENT_QUOTES, 'UTF-8') ?></h6>
                        <p class="text-muted small mb-1">الرمز: <?= htmlspecialchars($course['course_code'], ENT_QUOTES, 'UTF-8') ?></p>
                        <p class="text-muted small mb-3">الأستاذ: <?= htmlspecialchars($course['instructor_name'] ?? 'غير محدد', ENT_QUOTES, 'UTF-8') ?></p>
                        <a href="course.php?id=<?= (int)$course['course_id'] ?>" class="btn btn-platform btn-sm mt-auto">فتح المقرر</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
</body>
</html>