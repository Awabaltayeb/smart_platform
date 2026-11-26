<?php
require_once '../config/auth_check.php';
requireRole('instructor');
require_once '../config/db.php';

$instructorId = $_SESSION['instructor_id'] ?? 0;
$success = '';
$error = '';

$defaultSemester = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'current_semester'")->fetchColumn() ?: 'خريف 2025-2026';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_course') {
        $code = strtoupper(trim($_POST['course_code'] ?? ''));
        $name = trim($_POST['course_name'] ?? '');
        $semester = trim($_POST['semester'] ?? $defaultSemester);
        $desc = trim($_POST['description'] ?? '');

        if ($code === '' || $name === '') {
            $error = 'يرجى إدخال رمز المقرر واسمه.';
        } else {
            try {
                $stmt = $pdo->prepare("INSERT INTO courses (instructor_id, course_code, course_name, description, semester) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$instructorId, $code, $name, $desc, $semester]);
                $success = "تم إنشاء المقرر ($name) بنجاح.";
            } catch (PDOException $e) {
                $error = 'رمز المقرر مسجل مسبقاً.';
            }
        }
    } elseif ($action === 'create_assignment') {
        $courseId = (int)($_POST['course_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $dueDate = str_replace('T', ' ', $_POST['due_date'] ?? '');
        $maxScore = (int)($_POST['max_score'] ?? 10);

        $ownStmt = $pdo->prepare("SELECT course_name FROM courses WHERE course_id = ? AND instructor_id = ?");
        $ownStmt->execute([$courseId, $instructorId]);
        $courseName = $ownStmt->fetchColumn();

        if (!$courseName || $title === '' || $dueDate === '') {
            $error = 'يرجى التأكد من جميع بيانات الواجب.';
        } else {
            $stmt = $pdo->prepare("INSERT INTO assignments (course_id, title, description, due_date, max_score) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$courseId, $title, $desc, $dueDate, $maxScore]);

            $studStmt = $pdo->prepare("SELECT s.user_id FROM enrollments e JOIN students s ON e.student_id = s.student_id WHERE e.course_id = ?");
            $studStmt->execute([$courseId]);
            $nStmt = $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
            foreach ($studStmt->fetchAll() as $st) {
                $nStmt->execute([$st['user_id'], "واجب جديد في ($courseName): $title"]);
            }

            $success = "تم إضافة الواجب ($title) وإشعار الطلاب بنجاح.";
        }
    }
}

$coursesStmt = $pdo->prepare("
    SELECT c.course_id, c.course_code, c.course_name, c.semester,
           (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.course_id) AS students_count,
           (SELECT COUNT(*) FROM submissions s
            JOIN assignments a ON s.assignment_id = a.assignment_id
            WHERE a.course_id = c.course_id AND s.score IS NULL) AS ungraded_count,
           (SELECT COUNT(*) FROM attendance att WHERE att.course_id = c.course_id) AS total_att,
           (SELECT COUNT(*) FROM attendance att WHERE att.course_id = c.course_id AND att.status = 'absent') AS absent_att
    FROM courses c
    WHERE c.instructor_id = ?
    ORDER BY c.course_id DESC
");
$coursesStmt->execute([$instructorId]);
$courses = $coursesStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة تحكم الأستاذ - المنصة الذكية</title>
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
        <span>واجهة عضو هيئة التدريس</span>
        <a href="../reports/index.php" class="btn btn-success btn-sm">📊 التقارير الأكاديمية</a>
    </div>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="d-flex flex-wrap gap-2 mb-4">
        <button class="btn btn-platform" data-bs-toggle="modal" data-bs-target="#newCourseModal">+ إنشاء مقرر</button>
        <button class="btn btn-platform" data-bs-toggle="modal" data-bs-target="#newAssignmentModal" <?= empty($courses) ? 'disabled' : '' ?>>+ إنشاء واجب</button>
        <?php if (!empty($courses)): ?>
            <a href="quizzes.php?course_id=<?= (int)$courses[0]['course_id'] ?>" class="btn btn-success">🤖 الاختبارات (AI)</a>
            <a href="attendance.php?course_id=<?= (int)$courses[0]['course_id'] ?>" class="btn btn-outline-primary">تسجيل حضور سريع</a>
        <?php endif; ?>
    </div>

    <h5 class="fw-bold mb-3">المقررات التي أدرسها</h5>
    <?php if (empty($courses)): ?>
        <div class="alert alert-info">لا توجد مقررات مسندة إليك حتى الآن. يمكنك إنشاء مقرر جديد من الزر أعلاه.</div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($courses as $course): ?>
                <?php $absenceRate = $course['total_att'] > 0 ? round(($course['absent_att'] / $course['total_att']) * 100) : 0; ?>
                <div class="col-md-4">
                    <div class="card card-box p-3 h-100">
                        <h6 class="fw-bold"><?= htmlspecialchars($course['course_name'], ENT_QUOTES, 'UTF-8') ?></h6>
                        <p class="text-muted small mb-2">الرمز: <?= htmlspecialchars($course['course_code'], ENT_QUOTES, 'UTF-8') ?> | <?= htmlspecialchars($course['semester'], ENT_QUOTES, 'UTF-8') ?></p>
                        <p class="mb-1 small">عدد الطلاب: <strong><?= (int)$course['students_count'] ?></strong></p>
                        <p class="mb-1 small">واجبات غير مُقيّمة: <strong><?= (int)$course['ungraded_count'] ?></strong></p>
                        <p class="mb-3 small">نسبة الغياب: <strong><?= $absenceRate ?>%</strong></p>
                        <div class="d-flex flex-wrap gap-1 mt-auto">
                            <a href="course.php?id=<?= (int)$course['course_id'] ?>" class="btn btn-platform btn-sm flex-grow-1">إدارة المقرر</a>
                            <a href="quizzes.php?course_id=<?= (int)$course['course_id'] ?>" class="btn btn-success btn-sm">الاختبارات</a>
                            <a href="attendance.php?course_id=<?= (int)$course['course_id'] ?>" class="btn btn-outline-primary btn-sm">الحضور</a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="modal fade" id="newCourseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="create_course">
            <div class="modal-header">
                <h5 class="modal-title">إنشاء مقرر جديد</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">رمز المقرر</label>
                    <input type="text" name="course_code" class="form-control" placeholder="CS201" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">اسم المقرر</label>
                    <input type="text" name="course_name" class="form-control" placeholder="هياكل البيانات" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">الفصل الدراسي</label>
                    <input type="text" name="semester" class="form-control" value="<?= htmlspecialchars($defaultSemester, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">وصف المقرر</label>
                    <textarea name="description" class="form-control" rows="2"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-platform">حفظ المقرر</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="newAssignmentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="create_assignment">
            <div class="modal-header">
                <h5 class="modal-title">إنشاء واجب جديد</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">المقرر</label>
                    <select name="course_id" class="form-select" required>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= (int)$c['course_id'] ?>"><?= htmlspecialchars($c['course_code'] . ' - ' . $c['course_name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label">عنوان الواجب</label>
                    <input type="text" name="title" class="form-control" placeholder="واجب 1" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">التعليمات / الوصف</label>
                    <textarea name="description" class="form-control" rows="2"></textarea>
                </div>
                <div class="row g-2">
                    <div class="col-7">
                        <label class="form-label">الموعد النهائي</label>
                        <input type="datetime-local" name="due_date" class="form-control" required>
                    </div>
                    <div class="col-5">
                        <label class="form-label">الدرجة القصوى</label>
                        <input type="number" name="max_score" class="form-control" value="10" min="1" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-platform">نشر الواجب</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
