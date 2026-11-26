<?php
require_once '../config/auth_check.php';
requireRole('student');
require_once '../config/db.php';

$studentId = $_SESSION['student_id'] ?? 0;
$courseId = (int)($_GET['id'] ?? 0);

$cStmt = $pdo->prepare("
    SELECT c.*, u.full_name AS instructor_name
    FROM enrollments e
    JOIN courses c ON e.course_id = c.course_id
    LEFT JOIN instructors i ON c.instructor_id = i.instructor_id
    LEFT JOIN users u ON i.user_id = u.user_id
    WHERE e.student_id = ? AND c.course_id = ?
");
$cStmt->execute([$studentId, $courseId]);
$course = $cStmt->fetch();

if (!$course) {
    header("Location: dashboard.php");
    exit;
}

$matStmt = $pdo->prepare("SELECT * FROM materials WHERE course_id = ? ORDER BY uploaded_at DESC");
$matStmt->execute([$courseId]);
$materials = $matStmt->fetchAll();

$assStmt = $pdo->prepare("
    SELECT a.*, (NOW() > a.due_date) AS is_past_due,
           s.submission_id, s.file_path, s.submitted_at, s.score, s.feedback, s.is_late
    FROM assignments a
    LEFT JOIN submissions s ON a.assignment_id = s.assignment_id AND s.student_id = ?
    WHERE a.course_id = ?
    ORDER BY a.due_date ASC
");
$assStmt->execute([$studentId, $courseId]);
$assignments = $assStmt->fetchAll();

$quizzesStmt = $pdo->prepare("
    SELECT q.*, (q.due_date IS NOT NULL AND NOW() > q.due_date) AS is_expired,
           (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id = q.quiz_id) AS questions_count,
           qa.attempt_id, qa.total_score AS earned_score, qa.max_score AS attempt_max
    FROM quizzes q
    LEFT JOIN quiz_attempts qa ON qa.quiz_id = q.quiz_id AND qa.student_id = ?
    WHERE q.course_id = ? AND q.is_published = 1
    ORDER BY q.quiz_id DESC
");
$quizzesStmt->execute([$studentId, $courseId]);
$quizzes = $quizzesStmt->fetchAll();

$attStmt = $pdo->prepare("SELECT date, status, method FROM attendance WHERE course_id = ? AND student_id = ? ORDER BY date DESC");
$attStmt->execute([$courseId, $studentId]);
$attendanceRecords = $attStmt->fetchAll();

$totalAtt = count($attendanceRecords);
$presentCount = 0;
foreach ($attendanceRecords as $rec) {
    if (in_array($rec['status'], ['present', 'late'], true)) {
        $presentCount++;
    }
}
$courseAttendanceRate = $totalAtt > 0 ? round(($presentCount / $totalAtt) * 100) . '%' : 'لا توجد جلسات بعد';
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($course['course_name'], ENT_QUOTES, 'UTF-8') ?> - عرض الطالب</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
    </style>
</head>
<body>
<nav class="top-navbar mb-4">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">مقرر: <?= htmlspecialchars($course['course_name'] . ' (' . $course['course_code'] . ')', ENT_QUOTES, 'UTF-8') ?></h5>
        <div class="d-flex gap-2">
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">العودة للوحة التحكم</a>
            <a href="../auth/logout.php" class="btn btn-danger btn-sm">خروج</a>
        </div>
    </div>
</nav>
<div class="container pb-5">
    <div class="alert alert-light border d-flex justify-content-between align-items-center mb-4">
        <div>
            <strong>الأستاذ:</strong> <?= htmlspecialchars($course['instructor_name'] ?? 'غير محدد', ENT_QUOTES, 'UTF-8') ?>
            <?php if (!empty($course['description'])): ?>
                <span class="text-muted ms-3">| <?= htmlspecialchars($course['description'], ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
        </div>
        <a href="scan_qr.php" class="btn btn-success btn-sm">📷 تسجيل حضور (QR)</a>
    </div>

    <div class="card card-box p-3 mb-4">
        <h5 class="fw-bold mb-3">المحتوى التعليمي</h5>
        <?php if (empty($materials)): ?>
            <p class="text-muted mb-0">لا توجد مواد تعليمية مرفوعة في هذا المقرر بعد.</p>
        <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($materials as $m): ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        <a href="../<?= htmlspecialchars($m['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="text-decoration-none fw-semibold">
                            📄 <?= htmlspecialchars($m['title'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                        <a href="../<?= htmlspecialchars($m['file_path'], ENT_QUOTES, 'UTF-8') ?>" download class="btn btn-sm btn-outline-primary">تحميل</a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <div class="card card-box p-3 mb-4">
        <h5 class="fw-bold mb-3">🤖 الاختبارات الإلكترونية (تصحيح بالذكاء الاصطناعي)</h5>
        <?php if (empty($quizzes)): ?>
            <p class="text-muted mb-0">لا توجد اختبارات منشورة في هذا المقرر حالياً.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr><th>عنوان الاختبار</th><th>الأسئلة</th><th>النتيجة</th><th>الإجراء</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($quizzes as $qz): ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($qz['title'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= (int)$qz['questions_count'] ?></td>
                                <td>
                                    <?php if ($qz['attempt_id']): ?>
                                        <span class="badge bg-success"><?= (float)$qz['earned_score'] ?> / <?= (int)$qz['attempt_max'] ?></span>
                                    <?php elseif ((int)$qz['is_expired'] === 1): ?>
                                        <span class="badge bg-danger">منتهي</span>
                                    <?php else: ?>
                                        <span class="badge bg-primary">متاح الآن</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($qz['attempt_id']): ?>
                                        <a href="take_quiz.php?id=<?= (int)$qz['quiz_id'] ?>" class="btn btn-outline-success btn-sm">عرض النتيجة والتصحيح</a>
                                    <?php elseif ((int)$qz['is_expired'] === 1): ?>
                                        <span class="text-muted small">مغلق</span>
                                    <?php else: ?>
                                        <a href="take_quiz.php?id=<?= (int)$qz['quiz_id'] ?>" class="btn btn-success btn-sm">بدء الاختبار</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="card card-box p-3 mb-4">
        <h5 class="fw-bold mb-3">الواجبات</h5>
        <?php if (empty($assignments)): ?>
            <p class="text-muted mb-0">لا توجد واجبات في هذا المقرر حالياً.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr><th>العنوان</th><th>تاريخ التسليم</th><th>الحالة والدرجة</th><th>الإجراء</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignments as $a): ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($a['title'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php if (!empty($a['feedback'])): ?>
                                        <div class="small text-info mt-1">ملاحظة الأستاذ: <?= htmlspecialchars($a['feedback'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($a['due_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php if ($a['score'] !== null): ?>
                                        <span class="badge bg-success">تم التقييم: <?= (int)$a['score'] ?> / <?= (int)$a['max_score'] ?></span>
                                    <?php elseif ($a['submission_id']): ?>
                                        <span class="badge <?= (int)$a['is_late'] === 1 ? 'bg-warning text-dark' : 'bg-primary' ?>">
                                            <?= (int)$a['is_late'] === 1 ? 'مسلّم (متأخر)' : 'مسلّم' ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge <?= (int)$a['is_past_due'] === 1 ? 'bg-danger' : 'bg-secondary' ?>">
                                            <?= (int)$a['is_past_due'] === 1 ? 'متأخر / لم يُسلّم' : 'لم يُسلّم' ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($a['score'] !== null): ?>
                                        <span class="text-muted small">مُقيّم نهائياً</span>
                                    <?php else: ?>
                                        <a href="submit_assignment.php?id=<?= (int)$a['assignment_id'] ?>" class="btn btn-platform btn-sm">
                                            <?= $a['submission_id'] ? 'تعديل التسليم' : 'تسليم' ?>
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="card card-box p-3">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="fw-bold mb-0">الحضور</h5>
            <span>نسبة الحضور: <strong><?= $courseAttendanceRate ?></strong></span>
        </div>
        <?php if (empty($attendanceRecords)): ?>
            <p class="text-muted mb-0">لا توجد سجلات حضور مسجلة في هذا المقرر بعد.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead class="table-light">
                        <tr><th>التاريخ</th><th>الحالة</th><th>طريقة التسجيل</th></tr>
                    </thead>
                    <tbody>
                        <?php
                        $statusMap = [
                            'present' => ['حاضر', 'bg-success'],
                            'absent'  => ['غائب', 'bg-danger'],
                            'late'    => ['متأخر', 'bg-warning text-dark'],
                            'excused' => ['معذور', 'bg-info text-dark']
                        ];
                        foreach ($attendanceRecords as $rec):
                            $st = $statusMap[$rec['status']] ?? [$rec['status'], 'bg-secondary'];
                        ?>
                            <tr>
                                <td><?= htmlspecialchars($rec['date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="badge <?= $st[1] ?>"><?= $st[0] ?></span></td>
                                <td class="small text-muted"><?= $rec['method'] === 'QR' ? 'رمز QR' : 'يدوي' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
