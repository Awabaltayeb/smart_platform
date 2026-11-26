<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'], $_SESSION['role']) || !in_array($_SESSION['role'], ['instructor', 'admin'], true)) {
    header("Location: ../auth/login.php");
    exit;
}

require_once '../config/db.php';

$role = $_SESSION['role'];
$instructorId = $_SESSION['instructor_id'] ?? 0;
$backUrl = $role === 'admin' ? '../admin/dashboard.php' : '../instructor/dashboard.php';
$maxAbsenceLimit = (int)($pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'max_absence_percent'")->fetchColumn() ?: 25);

if ($role === 'instructor') {
    $coursesStmt = $pdo->prepare("SELECT course_id, course_code, course_name FROM courses WHERE instructor_id = ? ORDER BY course_name");
    $coursesStmt->execute([$instructorId]);
    $coursesList = $coursesStmt->fetchAll();

    $studStmt = $pdo->prepare("
        SELECT DISTINCT st.student_id, st.student_number, u.full_name
        FROM enrollments e
        JOIN courses c ON e.course_id = c.course_id
        JOIN students st ON e.student_id = st.student_id
        JOIN users u ON st.user_id = u.user_id
        WHERE c.instructor_id = ?
        ORDER BY u.full_name
    ");
    $studStmt->execute([$instructorId]);
    $studentsList = $studStmt->fetchAll();
} else {
    $coursesList = $pdo->query("SELECT course_id, course_code, course_name FROM courses ORDER BY course_name")->fetchAll();
    $studentsList = $pdo->query("SELECT st.student_id, st.student_number, u.full_name FROM students st JOIN users u ON st.user_id = u.user_id ORDER BY u.full_name")->fetchAll();
}

$reportType = $_GET['report_type'] ?? ($role === 'admin' ? 'overview' : '');
$selectedStudentId = (int)($_GET['student_id'] ?? 0);
$selectedCourseId = (int)($_GET['course_id'] ?? 0);
$export = $_GET['export'] ?? '';

$reportTitle = '';
$studentInfo = null;
$studentAssignments = [];
$studentQuizzes = [];
$studentAttendance = [];
$courseInfo = null;
$courseRows = [];
$overviewRows = [];

if ($reportType === 'student' && $selectedStudentId > 0) {
    $stStmt = $pdo->prepare("SELECT st.student_id, st.student_number, st.department, st.level, u.full_name, u.email FROM students st JOIN users u ON st.user_id = u.user_id WHERE st.student_id = ?");
    $stStmt->execute([$selectedStudentId]);
    $studentInfo = $stStmt->fetch();

    if ($studentInfo) {
        $reportTitle = "تقرير أداء الطالب: {$studentInfo['full_name']} ({$studentInfo['student_number']})";
        $instFilter = $role === 'instructor' ? " AND c.instructor_id = ?" : "";
        $params = $role === 'instructor' ? [$selectedStudentId, $instructorId] : [$selectedStudentId];

        $aSql = "
            SELECT c.course_code, c.course_name, a.title, a.max_score, s.score, s.submitted_at, s.is_late
            FROM enrollments e
            JOIN courses c ON e.course_id = c.course_id
            JOIN assignments a ON a.course_id = c.course_id
            LEFT JOIN submissions s ON s.assignment_id = a.assignment_id AND s.student_id = e.student_id
            WHERE e.student_id = ? $instFilter
            ORDER BY c.course_code, a.due_date
        ";
        $aStmt = $pdo->prepare($aSql);
        $aStmt->execute($params);
        $studentAssignments = $aStmt->fetchAll();

        $qSql = "
            SELECT c.course_code, c.course_name, q.title, q.total_score, qa.total_score AS earned_score, qa.submitted_at
            FROM enrollments e
            JOIN courses c ON e.course_id = c.course_id
            JOIN quizzes q ON q.course_id = c.course_id AND q.is_published = 1
            LEFT JOIN quiz_attempts qa ON qa.quiz_id = q.quiz_id AND qa.student_id = e.student_id
            WHERE e.student_id = ? $instFilter
            ORDER BY c.course_code, q.quiz_id DESC
        ";
        $qStmt = $pdo->prepare($qSql);
        $qStmt->execute($params);
        $studentQuizzes = $qStmt->fetchAll();

        $attSql = "
            SELECT c.course_code, c.course_name,
                   COUNT(att.attendance_id) AS total_sessions,
                   SUM(CASE WHEN att.status IN ('present', 'late') THEN 1 ELSE 0 END) AS attended_sessions,
                   SUM(CASE WHEN att.status = 'absent' THEN 1 ELSE 0 END) AS absent_sessions
            FROM enrollments e
            JOIN courses c ON e.course_id = c.course_id
            LEFT JOIN attendance att ON att.course_id = c.course_id AND att.student_id = e.student_id
            WHERE e.student_id = ? $instFilter
            GROUP BY c.course_id
        ";
        $attStmt = $pdo->prepare($attSql);
        $attStmt->execute($params);
        $studentAttendance = $attStmt->fetchAll();
    }
} elseif ($reportType === 'course' && $selectedCourseId > 0) {
    $cSql = "SELECT c.*, u.full_name AS instructor_name FROM courses c LEFT JOIN instructors i ON c.instructor_id = i.instructor_id LEFT JOIN users u ON i.user_id = u.user_id WHERE c.course_id = ?" . ($role === 'instructor' ? " AND c.instructor_id = ?" : "");
    $cStmt = $pdo->prepare($cSql);
    $cStmt->execute($role === 'instructor' ? [$selectedCourseId, $instructorId] : [$selectedCourseId]);
    $courseInfo = $cStmt->fetch();

    if ($courseInfo) {
        $reportTitle = "تقرير شامل للمقرر: {$courseInfo['course_name']} ({$courseInfo['course_code']})";
        $rStmt = $pdo->prepare("
            SELECT st.student_number, u.full_name,
                   (SELECT COALESCE(SUM(s.score), 0) FROM submissions s JOIN assignments a ON s.assignment_id = a.assignment_id WHERE a.course_id = e.course_id AND s.student_id = st.student_id AND s.score IS NOT NULL) AS earned_score,
                   (SELECT COALESCE(SUM(a.max_score), 0) FROM assignments a WHERE a.course_id = e.course_id) AS total_max_score,
                   (SELECT COALESCE(SUM(qa.total_score), 0) FROM quiz_attempts qa JOIN quizzes q ON qa.quiz_id = q.quiz_id WHERE q.course_id = e.course_id AND qa.student_id = st.student_id) AS quiz_earned,
                   (SELECT COALESCE(SUM(q.total_score), 0) FROM quizzes q WHERE q.course_id = e.course_id AND q.is_published = 1) AS quiz_max,
                   (SELECT COUNT(*) FROM attendance att WHERE att.course_id = e.course_id AND att.student_id = st.student_id) AS total_att,
                   (SELECT COUNT(*) FROM attendance att WHERE att.course_id = e.course_id AND att.student_id = st.student_id AND att.status = 'absent') AS absent_count,
                   (SELECT COUNT(*) FROM attendance att WHERE att.course_id = e.course_id AND att.student_id = st.student_id AND att.status IN ('present', 'late')) AS present_count
            FROM enrollments e
            JOIN students st ON e.student_id = st.student_id
            JOIN users u ON st.user_id = u.user_id
            WHERE e.course_id = ?
            ORDER BY absent_count DESC, u.full_name ASC
        ");
        $rStmt->execute([$selectedCourseId]);
        $courseRows = $rStmt->fetchAll();
    }
} elseif ($reportType === 'overview' && $role === 'admin') {
    $reportTitle = 'التقرير الإجمالي لجميع المقررات الدراسية';
    $overviewRows = $pdo->query("
        SELECT c.course_code, c.course_name, c.semester, u.full_name AS instructor_name,
               (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.course_id) AS students_count,
               (SELECT COUNT(*) FROM assignments a WHERE a.course_id = c.course_id) AS assignments_count,
               (SELECT COUNT(*) FROM quizzes q WHERE q.course_id = c.course_id AND q.is_published = 1) AS quizzes_count,
               (SELECT ROUND(AVG((s.score / a.max_score) * 100), 1) FROM submissions s JOIN assignments a ON s.assignment_id = a.assignment_id WHERE a.course_id = c.course_id AND s.score IS NOT NULL AND a.max_score > 0) AS avg_grade_pct,
               (SELECT ROUND((SUM(CASE WHEN att.status IN ('present','late') THEN 1 ELSE 0 END) / NULLIF(COUNT(*),0)) * 100, 1) FROM attendance att WHERE att.course_id = c.course_id) AS avg_att_pct
        FROM courses c
        LEFT JOIN instructors i ON c.instructor_id = i.instructor_id
        LEFT JOIN users u ON i.user_id = u.user_id
        ORDER BY c.course_code
    ")->fetchAll();
}

if ($export === 'excel' && $reportTitle !== '') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="report_' . $reportType . '_' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');

    fputcsv($out, [$reportTitle]);
    fputcsv($out, []);

    if ($reportType === 'student' && $studentInfo) {
        fputcsv($out, ['المقرر', 'الواجب', 'الدرجة المحصلة', 'الدرجة القصوى', 'الحالة']);
        foreach ($studentAssignments as $a) {
            $status = $a['score'] !== null ? 'مقيم' : ($a['submitted_at'] ? 'بانتظار التقييم' : 'لم يسلم');
            fputcsv($out, [$a['course_code'] . ' - ' . $a['course_name'], $a['title'], $a['score'] ?? '-', $a['max_score'], $status]);
        }
        fputcsv($out, []);
        fputcsv($out, ['المقرر', 'الاختبار الذكي', 'الدرجة', 'الدرجة الكلية', 'الحالة']);
        foreach ($studentQuizzes as $qz) {
            fputcsv($out, [$qz['course_code'] . ' - ' . $qz['course_name'], $qz['title'], $qz['earned_score'] ?? '-', $qz['total_score'], $qz['submitted_at'] ? 'مكتمل' : 'لم يختبر']);
        }
        fputcsv($out, []);
        fputcsv($out, ['المقرر', 'إجمالي المحاضرات', 'الحضور', 'الغياب', 'نسبة الحضور', 'حالة الغياب']);
        foreach ($studentAttendance as $att) {
            $tot = (int)$att['total_sessions'];
            $abs = (int)($att['absent_sessions'] ?? 0);
            $pct = $tot > 0 ? round(($att['attended_sessions'] / $tot) * 100) . '%' : '-';
            $absPct = $tot > 0 ? round(($abs / $tot) * 100, 1) : 0;
            $warn = ($tot > 0 && $absPct > $maxAbsenceLimit) ? "تجاوز الحد ($absPct%)" : 'ضمن الحد';
            fputcsv($out, [$att['course_code'] . ' - ' . $att['course_name'], $tot, $att['attended_sessions'] ?? 0, $abs, $pct, $warn]);
        }
    } elseif ($reportType === 'course' && $courseInfo) {
        fputcsv($out, ['الرقم الجامعي', 'اسم الطالب', 'الواجبات', 'الاختبارات (AI)', 'مرات الغياب', 'نسبة الحضور', 'تنبيه الغياب']);
        foreach ($courseRows as $r) {
            $totAtt = (int)$r['total_att'];
            $absCnt = (int)$r['absent_count'];
            $attPct = $totAtt > 0 ? round(($r['present_count'] / $totAtt) * 100) . '%' : '-';
            $absPct = $totAtt > 0 ? round(($absCnt / $totAtt) * 100, 1) : 0;
            $warn = ($totAtt > 0 && $absPct > $maxAbsenceLimit) ? "تجاوز الحد ($absPct%)" : 'منتظم';
            fputcsv($out, [$r['student_number'], $r['full_name'], $r['earned_score'] . '/' . $r['total_max_score'], $r['quiz_earned'] . '/' . $r['quiz_max'], $absCnt, $attPct, $warn]);
        }
    } elseif ($reportType === 'overview' && $role === 'admin') {
        fputcsv($out, ['رمز المقرر', 'اسم المقرر', 'الأستاذ', 'عدد الطلاب', 'الواجبات', 'الاختبارات', 'متوسط الدرجات %', 'نسبة الحضور %']);
        foreach ($overviewRows as $o) {
            fputcsv($out, [$o['course_code'], $o['course_name'], $o['instructor_name'] ?? 'غير معين', $o['students_count'], $o['assignments_count'], $o['quizzes_count'], $o['avg_grade_pct'] ?? '-', $o['avg_att_pct'] ?? '-']);
        }
    }
    fclose($out);
    exit;
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>التقارير الأكاديمية - المنصة الذكية</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff; }
            .card-box { box-shadow: none; border: 1px solid #ddd; }
        }
    </style>
</head>
<body>
<nav class="top-navbar mb-4 no-print">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">شاشة التقارير الأكاديمية</h5>
        <div class="d-flex gap-2">
            <a href="<?= $backUrl ?>" class="btn btn-outline-light btn-sm">العودة للوحة التحكم</a>
            <a href="../auth/logout.php" class="btn btn-danger btn-sm">خروج</a>
        </div>
    </div>
</nav>
<div class="container pb-5">
    <div class="row g-3 mb-4 no-print">
        <div class="col-md-<?= $role === 'admin' ? '4' : '6' ?>">
            <div class="card card-box p-3 h-100">
                <h6 class="fw-bold mb-3">تقرير أداء طالب</h6>
                <form method="GET">
                    <input type="hidden" name="report_type" value="student">
                    <select name="student_id" class="form-select mb-3" required>
                        <option value="">-- اختر الطالب --</option>
                        <?php foreach ($studentsList as $st): ?>
                            <option value="<?= (int)$st['student_id'] ?>" <?= $selectedStudentId === (int)$st['student_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($st['full_name'] . ' (' . $st['student_number'] . ')', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-platform w-100">عرض التقرير</button>
                </form>
            </div>
        </div>
        <div class="col-md-<?= $role === 'admin' ? '4' : '6' ?>">
            <div class="card card-box p-3 h-100">
                <h6 class="fw-bold mb-3">تقرير شامل للمقرر</h6>
                <form method="GET">
                    <input type="hidden" name="report_type" value="course">
                    <select name="course_id" class="form-select mb-3" required>
                        <option value="">-- اختر المقرر --</option>
                        <?php foreach ($coursesList as $c): ?>
                            <option value="<?= (int)$c['course_id'] ?>" <?= $selectedCourseId === (int)$c['course_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['course_code'] . ' - ' . $c['course_name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-platform w-100">عرض التقرير</button>
                </form>
            </div>
        </div>
        <?php if ($role === 'admin'): ?>
            <div class="col-md-4">
                <div class="card card-box p-3 h-100 d-flex flex-column justify-content-between">
                    <div>
                        <h6 class="fw-bold mb-2">تقارير إجمالية (للمدير)</h6>
                        <p class="small text-muted">عرض إحصائيات جميع المقررات ونسب الدرجات والحضور.</p>
                    </div>
                    <a href="?report_type=overview" class="btn btn-dark w-100">عرض التقرير الإجمالي</a>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($reportTitle !== ''): ?>
        <div class="card card-box p-4">
            <div class="d-flex justify-content-between align-items-center mb-4 border-bottom pb-3">
                <div>
                    <h4 class="fw-bold mb-1"><?= htmlspecialchars($reportTitle, ENT_QUOTES, 'UTF-8') ?></h4>
                    <span class="small text-muted">تاريخ التقرير: <?= date('Y-m-d H:i') ?> | حد الغياب المسموح: <?= $maxAbsenceLimit ?>%</span>
                </div>
                <div class="d-flex gap-2 no-print">
                    <button onclick="window.print()" class="btn btn-danger btn-sm">تصدير / طباعة PDF</button>
                    <a href="?<?= http_build_query(array_merge($_GET, ['export' => 'excel'])) ?>" class="btn btn-success btn-sm">تصدير Excel</a>
                </div>
            </div>

            <?php if ($reportType === 'student' && $studentInfo): ?>
                <h6 class="fw-bold mb-2">1. درجات الواجبات</h6>
                <div class="table-responsive mb-4">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr><th>المقرر</th><th>الواجب</th><th>الدرجة</th><th>الحالة</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($studentAssignments)): ?>
                                <tr><td colspan="4" class="text-center text-muted">لا توجد واجبات مسجلة.</td></tr>
                            <?php else: ?>
                                <?php foreach ($studentAssignments as $a): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($a['course_code'] . ' - ' . $a['course_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($a['title'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= $a['score'] !== null ? (int)$a['score'] . ' / ' . (int)$a['max_score'] : '-' ?></td>
                                        <td><?= $a['score'] !== null ? 'مُقيّم' : ($a['submitted_at'] ? 'بانتظار التقييم' : 'لم يُسلّم') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <h6 class="fw-bold mb-2">2. نتائج الاختبارات الإلكترونية (AI)</h6>
                <div class="table-responsive mb-4">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr><th>المقرر</th><th>الاختبار</th><th>النتيجة</th><th>الحالة</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($studentQuizzes)): ?>
                                <tr><td colspan="4" class="text-center text-muted">لا توجد اختبارات منشورة.</td></tr>
                            <?php else: ?>
                                <?php foreach ($studentQuizzes as $qz): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($qz['course_code'] . ' - ' . $qz['course_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($qz['title'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="fw-bold"><?= $qz['earned_score'] !== null ? (float)$qz['earned_score'] . ' / ' . (int)$qz['total_score'] : '-' ?></td>
                                        <td><?= $qz['submitted_at'] ? '<span class="badge bg-success">مصحح بالذكاء الاصطناعي</span>' : '<span class="badge bg-secondary">لم يختبر بعد</span>' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <h6 class="fw-bold mb-2">3. ملخص الحضور والغياب</h6>
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr><th>المقرر</th><th>الجلسات</th><th>الحضور</th><th>الغياب</th><th>نسبة الحضور</th><th>الحالة</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($studentAttendance as $att): ?>
                                <?php
                                $tot = (int)$att['total_sessions'];
                                $abs = (int)($att['absent_sessions'] ?? 0);
                                $pct = $tot > 0 ? round(($att['attended_sessions'] / $tot) * 100) . '%' : '-';
                                $absPct = $tot > 0 ? round(($abs / $tot) * 100, 1) : 0;
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($att['course_code'] . ' - ' . $att['course_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= $tot ?></td>
                                    <td><?= (int)($att['attended_sessions'] ?? 0) ?></td>
                                    <td><?= $abs ?></td>
                                    <td class="fw-bold"><?= $pct ?></td>
                                    <td>
                                        <?php if ($tot > 0 && $absPct > $maxAbsenceLimit): ?>
                                            <span class="badge bg-danger">⚠️ تجاوز حد الغياب (<?= $absPct ?>%)</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">ضمن الحد</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php elseif ($reportType === 'course' && $courseInfo): ?>
                <?php
                $sumPct = 0; $cntPct = 0;
                foreach ($courseRows as $r) {
                    if ($r['total_max_score'] > 0) {
                        $sumPct += ($r['earned_score'] / $r['total_max_score']) * 100;
                        $cntPct++;
                    }
                }
                $avgCoursePct = $cntPct > 0 ? round($sumPct / $cntPct, 1) . '%' : 'لا توجد درجات بعد';
                ?>
                <div class="alert alert-light border mb-3">
                    <strong>الأستاذ:</strong> <?= htmlspecialchars($courseInfo['instructor_name'] ?? 'غير معين', ENT_QUOTES, 'UTF-8') ?> |
                    <strong>عدد الطلاب:</strong> <?= count($courseRows) ?> |
                    <strong>متوسط درجات الواجبات:</strong> <?= $avgCoursePct ?>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr><th>الرقم الجامعي</th><th>اسم الطالب</th><th>الواجبات</th><th>الاختبارات (AI)</th><th>الغياب</th><th>نسبة الحضور</th><th>الوضع</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($courseRows)): ?>
                                <tr><td colspan="7" class="text-center text-muted">لا يوجد طلاب مسجلون في هذا المقرر.</td></tr>
                            <?php else: ?>
                                <?php foreach ($courseRows as $r): ?>
                                    <?php
                                    $totAtt = (int)$r['total_att'];
                                    $absCnt = (int)$r['absent_count'];
                                    $attPct = $totAtt > 0 ? round(($r['present_count'] / $totAtt) * 100) . '%' : '-';
                                    $absPct = $totAtt > 0 ? round(($absCnt / $totAtt) * 100, 1) : 0;
                                    ?>
                                    <tr>
                                        <td><?= htmlspecialchars($r['student_number'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="fw-semibold"><?= htmlspecialchars($r['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= (int)$r['earned_score'] ?> / <?= (int)$r['total_max_score'] ?></td>
                                        <td class="fw-bold text-primary"><?= (float)$r['quiz_earned'] ?> / <?= (int)$r['quiz_max'] ?></td>
                                        <td class="<?= $absCnt > 0 ? 'text-danger fw-bold' : '' ?>"><?= $absCnt ?></td>
                                        <td><?= $attPct ?></td>
                                        <td>
                                            <?php if ($totAtt > 0 && $absPct > $maxAbsenceLimit): ?>
                                                <span class="badge bg-danger">⚠️ تجاوز (<?= $absPct ?>%)</span>
                                            <?php else: ?>
                                                <span class="badge bg-success">منتظم</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php elseif ($reportType === 'overview' && $role === 'admin'): ?>
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr><th>الرمز</th><th>اسم المقرر</th><th>الأستاذ</th><th>الطلاب</th><th>الواجبات</th><th>الاختبارات</th><th>متوسط الواجبات</th><th>نسبة الحضور</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($overviewRows)): ?>
                                <tr><td colspan="8" class="text-center text-muted">لا توجد مقررات مسجلة.</td></tr>
                            <?php else: ?>
                                <?php foreach ($overviewRows as $o): ?>
                                    <tr>
                                        <td class="fw-bold"><?= htmlspecialchars($o['course_code'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($o['course_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($o['instructor_name'] ?? 'غير معين', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= (int)$o['students_count'] ?></td>
                                        <td><?= (int)$o['assignments_count'] ?></td>
                                        <td><?= (int)$o['quizzes_count'] ?></td>
                                        <td><?= $o['avg_grade_pct'] !== null ? $o['avg_grade_pct'] . '%' : '-' ?></td>
                                        <td><?= $o['avg_att_pct'] !== null ? $o['avg_att_pct'] . '%' : '-' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
</body>
</html>
