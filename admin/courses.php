<?php
require_once '../config/auth_check.php';
requireRole('admin');
require_once '../config/db.php';

$success = '';
$error = '';

$defaultSemester = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'current_semester'")->fetchColumn() ?: 'خريف 2025-2026';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_course') {
        $code = strtoupper(trim($_POST['course_code'] ?? ''));
        $name = trim($_POST['course_name'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $semester = trim($_POST['semester'] ?? $defaultSemester);
        $instructorId = !empty($_POST['instructor_id']) ? (int)$_POST['instructor_id'] : null;

        if ($code === '' || $name === '' || $semester === '') {
            $error = 'يرجى إدخال رمز المقرر واسمه والفصل الدراسي.';
        } else {
            try {
                $stmt = $pdo->prepare("INSERT INTO courses (instructor_id, course_code, course_name, description, semester) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$instructorId, $code, $name, $desc, $semester]);

                $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
                $lStmt->execute([$_SESSION['user_id'], 'إنشاء مقرر', "تم إنشاء المقرر: $name ($code)"]);

                $success = "تم إنشاء المقرر ($name) بنجاح.";
            } catch (PDOException $e) {
                $error = 'رمز المقرر مسجل مسبقاً، يرجى اختيار رمز آخر.';
            }
        }
    } elseif ($action === 'assign_instructor') {
        $courseId = (int)($_POST['course_id'] ?? 0);
        $instructorId = !empty($_POST['instructor_id']) ? (int)$_POST['instructor_id'] : null;

        $stmt = $pdo->prepare("UPDATE courses SET instructor_id = ? WHERE course_id = ?");
        $stmt->execute([$instructorId, $courseId]);

        $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
        $lStmt->execute([$_SESSION['user_id'], 'تعيين أستاذ', "تم تحديث أستاذ المقرر رقم #$courseId"]);

        $success = 'تم تعيين الأستاذ للمقرر بنجاح.';
    } elseif ($action === 'enroll_student') {
        $courseId = (int)($_POST['course_id'] ?? 0);
        $studentId = (int)($_POST['student_id'] ?? 0);

        if ($courseId <= 0 || $studentId <= 0) {
            $error = 'يرجى اختيار المقرر والطالب.';
        } else {
            try {
                $stmt = $pdo->prepare("INSERT INTO enrollments (student_id, course_id) VALUES (?, ?)");
                $stmt->execute([$studentId, $courseId]);

                $infoStmt = $pdo->prepare("SELECT s.user_id, c.course_name FROM students s, courses c WHERE s.student_id = ? AND c.course_id = ?");
                $infoStmt->execute([$studentId, $courseId]);
                $info = $infoStmt->fetch();
                if ($info) {
                    $nStmt = $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
                    $nStmt->execute([$info['user_id'], "تم تسجيلك في مقرر: " . $info['course_name']]);
                }

                $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
                $lStmt->execute([$_SESSION['user_id'], 'تسجيل طالب', "ربط الطالب #$studentId بالمقرر #$courseId"]);

                $success = 'تم تسجيل الطالب في المقرر بنجاح.';
            } catch (PDOException $e) {
                $error = 'هذا الطالب مسجل بالفعل في هذا المقرر.';
            }
        }
    } elseif ($action === 'unenroll') {
        $enrollmentId = (int)($_POST['enrollment_id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM enrollments WHERE enrollment_id = ?");
        $stmt->execute([$enrollmentId]);
        $success = 'تم إلغاء تسجيل الطالب من المقرر.';
    }
}

$instructors = $pdo->query("SELECT i.instructor_id, u.full_name, i.department FROM instructors i JOIN users u ON i.user_id = u.user_id WHERE u.is_active = 1 ORDER BY u.full_name")->fetchAll();
$students = $pdo->query("SELECT s.student_id, s.student_number, u.full_name FROM students s JOIN users u ON s.user_id = u.user_id WHERE u.is_active = 1 ORDER BY u.full_name")->fetchAll();
$courses = $pdo->query("SELECT c.*, u.full_name AS instructor_name, (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.course_id) AS students_count FROM courses c LEFT JOIN instructors i ON c.instructor_id = i.instructor_id LEFT JOIN users u ON i.user_id = u.user_id ORDER BY c.course_id DESC")->fetchAll();
$enrollments = $pdo->query("SELECT e.enrollment_id, c.course_code, c.course_name, s.student_number, u.full_name AS student_name, e.enrolled_at FROM enrollments e JOIN courses c ON e.course_id = c.course_id JOIN students s ON e.student_id = s.student_id JOIN users u ON s.user_id = u.user_id ORDER BY e.enrollment_id DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة المقررات - لوحة المدير</title>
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
        <h5 class="mb-0 fw-bold">إدارة المقررات والتسجيل</h5>
        <div class="d-flex gap-2">
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">العودة للوحة المدير</a>
            <a href="../auth/logout.php" class="btn btn-danger btn-sm">خروج</a>
        </div>
    </div>
</nav>
<div class="container pb-5">
    <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <div class="row g-4 mb-4">
        <div class="col-md-6">
            <div class="card card-box p-3 h-100">
                <h6 class="fw-bold mb-3">+ إنشاء مقرر جديد</h6>
                <form method="POST">
                    <input type="hidden" name="action" value="add_course">
                    <div class="row g-2 mb-2">
                        <div class="col-4">
                            <label class="form-label small">رمز المقرر</label>
                            <input type="text" name="course_code" class="form-control" placeholder="CS101" required>
                        </div>
                        <div class="col-8">
                            <label class="form-label small">اسم المقرر</label>
                            <input type="text" name="course_name" class="form-control" placeholder="مبادئ البرمجة" required>
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small">الفصل الدراسي</label>
                            <input type="text" name="semester" class="form-control" value="<?= htmlspecialchars($defaultSemester, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small">الأستاذ المسؤول</label>
                            <select name="instructor_id" class="form-select">
                                <option value="">-- اختر لاحقاً --</option>
                                <?php foreach ($instructors as $inst): ?>
                                    <option value="<?= (int)$inst['instructor_id'] ?>"><?= htmlspecialchars($inst['full_name'], ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small">وصف المقرر</label>
                        <textarea name="description" class="form-control" rows="2"></textarea>
                    </div>
                    <button type="submit" class="btn btn-platform w-100">حفظ المقرر</button>
                </form>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card card-box p-3 mb-3">
                <h6 class="fw-bold mb-3">ربط طالب بمقرر</h6>
                <form method="POST">
                    <input type="hidden" name="action" value="enroll_student">
                    <div class="mb-2">
                        <label class="form-label small">اختر المقرر</label>
                        <select name="course_id" class="form-select" required>
                            <option value="">-- اختر المقرر --</option>
                            <?php foreach ($courses as $c): ?>
                                <option value="<?= (int)$c['course_id'] ?>"><?= htmlspecialchars($c['course_code'] . ' - ' . $c['course_name'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small">اختر الطالب</label>
                        <select name="student_id" class="form-select" required>
                            <option value="">-- اختر الطالب --</option>
                            <?php foreach ($students as $s): ?>
                                <option value="<?= (int)$s['student_id'] ?>"><?= htmlspecialchars($s['full_name'] . ' (' . $s['student_number'] . ')', ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-platform w-100">تسجيل الطالب في المقرر</button>
                </form>
            </div>
            <div class="card card-box p-3">
                <h6 class="fw-bold mb-3">تعيين / تغيير أستاذ المقرر</h6>
                <form method="POST" class="row g-2">
                    <input type="hidden" name="action" value="assign_instructor">
                    <div class="col-5">
                        <select name="course_id" class="form-select form-select-sm" required>
                            <option value="">المقرر...</option>
                            <?php foreach ($courses as $c): ?>
                                <option value="<?= (int)$c['course_id'] ?>"><?= htmlspecialchars($c['course_code'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-5">
                        <select name="instructor_id" class="form-select form-select-sm" required>
                            <option value="">الأستاذ...</option>
                            <?php foreach ($instructors as $inst): ?>
                                <option value="<?= (int)$inst['instructor_id'] ?>"><?= htmlspecialchars($inst['full_name'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-2">
                        <button type="submit" class="btn btn-outline-primary btn-sm w-100">تعيين</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="card card-box p-3 mb-4">
        <h6 class="fw-bold mb-3">قائمة المقررات الدراسية (<?= count($courses) ?>)</h6>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr><th>الرمز</th><th>اسم المقرر</th><th>الفصل</th><th>الأستاذ المسؤول</th><th>الطلاب المسجلون</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($courses)): ?>
                        <tr><td colspan="5" class="text-center text-muted">لا توجد مقررات مضافة بعد.</td></tr>
                    <?php else: ?>
                        <?php foreach ($courses as $c): ?>
                            <tr>
                                <td class="fw-bold"><?= htmlspecialchars($c['course_code'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($c['course_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($c['semester'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($c['instructor_name'] ?? 'غير معين', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="badge bg-primary"><?= (int)$c['students_count'] ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card card-box p-3">
        <h6 class="fw-bold mb-3">سجل ارتباط الطلاب بالمقررات (<?= count($enrollments) ?>)</h6>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <thead class="table-light">
                    <tr><th>المقرر</th><th>الطالب</th><th>الرقم الجامعي</th><th>تاريخ التسجيل</th><th>إجراء</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($enrollments)): ?>
                        <tr><td colspan="5" class="text-center text-muted">لا يوجد طلاب مسجلون في مقررات بعد.</td></tr>
                    <?php else: ?>
                        <?php foreach ($enrollments as $en): ?>
                            <tr>
                                <td><?= htmlspecialchars($en['course_code'] . ' - ' . $en['course_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($en['student_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($en['student_number'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="small text-muted"><?= htmlspecialchars($en['enrolled_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('هل تريد إلغاء تسجيل الطالب؟');">
                                        <input type="hidden" name="action" value="unenroll">
                                        <input type="hidden" name="enrollment_id" value="<?= (int)$en['enrollment_id'] ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm">إلغاء</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>