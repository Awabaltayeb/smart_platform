<?php
require_once '../config/auth_check.php';
requireRole('instructor');
require_once '../config/db.php';

$instructorId = $_SESSION['instructor_id'] ?? 0;
$courseId = (int)($_GET['id'] ?? 0);

$cStmt = $pdo->prepare("SELECT * FROM courses WHERE course_id = ? AND instructor_id = ?");
$cStmt->execute([$courseId, $instructorId]);
$course = $cStmt->fetch();

if (!$course) {
    header("Location: dashboard.php");
    exit;
}

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'upload_material') {
        $title = trim($_POST['title'] ?? '');
        if ($title === '' || !isset($_FILES['material_file']) || $_FILES['material_file']['error'] !== UPLOAD_ERR_OK) {
            $error = 'يرجى كتابة عنوان المادة واختيار ملف صالح.';
        } else {
            $ext = strtolower(pathinfo($_FILES['material_file']['name'], PATHINFO_EXTENSION));
            $allowed = ['pdf', 'pptx', 'ppt', 'docx', 'doc', 'zip', 'txt', 'png', 'jpg', 'jpeg'];
            if (!in_array($ext, $allowed, true)) {
                $error = 'صيغة الملف غير مدعومة للمواد التعليمية.';
            } else {
                $uploadDir = '../uploads/materials/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                $newFileName = time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (move_uploaded_file($_FILES['material_file']['tmp_name'], $uploadDir . $newFileName)) {
                    $dbPath = 'uploads/materials/' . $newFileName;
                    $stmt = $pdo->prepare("INSERT INTO materials (course_id, title, file_path) VALUES (?, ?, ?)");
                    $stmt->execute([$courseId, $title, $dbPath]);

                    $studStmt = $pdo->prepare("SELECT s.user_id FROM enrollments e JOIN students s ON e.student_id = s.student_id WHERE e.course_id = ?");
                    $studStmt->execute([$courseId]);
                    $nStmt = $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
                    foreach ($studStmt->fetchAll() as $st) {
                        $nStmt->execute([$st['user_id'], "محتوى جديد في ({$course['course_name']}): $title"]);
                    }

                    $success = 'تم رفع المادة التعليمية بنجاح.';
                } else {
                    $error = 'حدث خطأ أثناء حفظ الملف على الخادم.';
                }
            }
        }
    } elseif ($action === 'delete_material') {
        $materialId = (int)($_POST['material_id'] ?? 0);
        $mStmt = $pdo->prepare("SELECT file_path FROM materials WHERE material_id = ? AND course_id = ?");
        $mStmt->execute([$materialId, $courseId]);
        $filePath = $mStmt->fetchColumn();

        if ($filePath) {
            $fullPath = '../' . $filePath;
            if (file_exists($fullPath)) {
                unlink($fullPath);
            }
            $pdo->prepare("DELETE FROM materials WHERE material_id = ?")->execute([$materialId]);
            $success = 'تم حذف المادة التعليمية.';
        }
    } elseif ($action === 'add_assignment') {
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $dueDate = str_replace('T', ' ', $_POST['due_date'] ?? '');
        $maxScore = (int)($_POST['max_score'] ?? 10);

        if ($title === '' || $dueDate === '') {
            $error = 'يرجى إدخال عنوان الواجب والموعد النهائي.';
        } else {
            $stmt = $pdo->prepare("INSERT INTO assignments (course_id, title, description, due_date, max_score) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$courseId, $title, $desc, $dueDate, $maxScore]);

            $studStmt = $pdo->prepare("SELECT s.user_id FROM enrollments e JOIN students s ON e.student_id = s.student_id WHERE e.course_id = ?");
            $studStmt->execute([$courseId]);
            $nStmt = $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
            foreach ($studStmt->fetchAll() as $st) {
                $nStmt->execute([$st['user_id'], "واجب جديد في ({$course['course_name']}): $title"]);
            }

            $success = 'تم نشر الواجب بنجاح.';
        }
    } elseif ($action === 'grade_submission') {
        $submissionId = (int)($_POST['submission_id'] ?? 0);
        $score = (int)($_POST['score'] ?? 0);
        $feedback = trim($_POST['feedback'] ?? '');

        $checkStmt = $pdo->prepare("
            SELECT s.submission_id, a.title, a.max_score, st.user_id
            FROM submissions s
            JOIN assignments a ON s.assignment_id = a.assignment_id
            JOIN students st ON s.student_id = st.student_id
            WHERE s.submission_id = ? AND a.course_id = ?
        ");
        $checkStmt->execute([$submissionId, $courseId]);
        $subInfo = $checkStmt->fetch();

        if (!$subInfo) {
            $error = 'التسليم غير موجود.';
        } elseif ($score < 0 || $score > (int)$subInfo['max_score']) {
            $error = "الدرجة يجب أن تكون بين 0 و {$subInfo['max_score']}.";
        } else {
            $uStmt = $pdo->prepare("UPDATE submissions SET score = ?, feedback = ? WHERE submission_id = ?");
            $uStmt->execute([$score, $feedback, $submissionId]);

            $nStmt = $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
            $nStmt->execute([$subInfo['user_id'], "تم تقييم ({$subInfo['title']}) في {$course['course_name']}: الدرجة $score/{$subInfo['max_score']}"]);

            $success = 'تم حفظ التقييم وإشعار الطالب بنجاح.';
        }
    } elseif ($action === 'send_notification') {
        $msg = trim($_POST['message'] ?? '');
        if ($msg === '') {
            $error = 'يرجى كتابة نص التنبيه.';
        } else {
            $studStmt = $pdo->prepare("SELECT s.user_id FROM enrollments e JOIN students s ON e.student_id = s.student_id WHERE e.course_id = ?");
            $studStmt->execute([$courseId]);
            $studentsUsers = $studStmt->fetchAll();

            $nStmt = $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
            foreach ($studentsUsers as $st) {
                $nStmt->execute([$st['user_id'], "[{$course['course_code']}] $msg"]);
            }
            $success = 'تم إرسال التنبيه إلى ' . count($studentsUsers) . ' طالب.';
        }
    }
}

$materialsStmt = $pdo->prepare("SELECT * FROM materials WHERE course_id = ? ORDER BY uploaded_at DESC");
$materialsStmt->execute([$courseId]);
$materials = $materialsStmt->fetchAll();

$enrolledCountStmt = $pdo->prepare("SELECT COUNT(*) FROM enrollments WHERE course_id = ?");
$enrolledCountStmt->execute([$courseId]);
$enrolledCount = (int)$enrolledCountStmt->fetchColumn();

$assignmentsStmt = $pdo->prepare("SELECT a.*, (SELECT COUNT(*) FROM submissions s WHERE s.assignment_id = a.assignment_id) AS submissions_count FROM assignments a WHERE a.course_id = ? ORDER BY a.due_date DESC");
$assignmentsStmt->execute([$courseId]);
$assignments = $assignmentsStmt->fetchAll();

$selectedAssignmentId = (int)($_GET['assignment_id'] ?? 0);
$selectedAssignment = null;
$submissionsList = [];
if ($selectedAssignmentId > 0) {
    $aCheck = $pdo->prepare("SELECT * FROM assignments WHERE assignment_id = ? AND course_id = ?");
    $aCheck->execute([$selectedAssignmentId, $courseId]);
    $selectedAssignment = $aCheck->fetch();

    if ($selectedAssignment) {
        $subListStmt = $pdo->prepare("
            SELECT st.student_id, st.student_number, u.full_name,
                   s.submission_id, s.file_path, s.submitted_at, s.score, s.feedback, s.is_late
            FROM enrollments e
            JOIN students st ON e.student_id = st.student_id
            JOIN users u ON st.user_id = u.user_id
            LEFT JOIN submissions s ON s.student_id = st.student_id AND s.assignment_id = ?
            WHERE e.course_id = ?
            ORDER BY u.full_name
        ");
        $subListStmt->execute([$selectedAssignmentId, $courseId]);
        $submissionsList = $subListStmt->fetchAll();
    }
}

$lastDateStmt = $pdo->prepare("SELECT MAX(date) FROM attendance WHERE course_id = ?");
$lastDateStmt->execute([$courseId]);
$lastAttDate = $lastDateStmt->fetchColumn();
$lastAttRecords = [];
if ($lastAttDate) {
    $attRecStmt = $pdo->prepare("SELECT u.full_name, a.status FROM attendance a JOIN students s ON a.student_id = s.student_id JOIN users u ON s.user_id = u.user_id WHERE a.course_id = ? AND a.date = ?");
    $attRecStmt->execute([$courseId, $lastAttDate]);
    $lastAttRecords = $attRecStmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة المقرر: <?= htmlspecialchars($course['course_name'], ENT_QUOTES, 'UTF-8') ?></title>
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
        <h5 class="mb-0 fw-bold">إدارة مقرر: <?= htmlspecialchars($course['course_name'] . ' (' . $course['course_code'] . ')', ENT_QUOTES, 'UTF-8') ?></h5>
        <div class="d-flex gap-2">
            <a href="quizzes.php?course_id=<?= $courseId ?>" class="btn btn-success btn-sm">الاختبارات (AI)</a>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">العودة للوحة الأستاذ</a>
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

    <div class="card card-box p-3 mb-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="fw-bold mb-0">المحتوى التعليمي</h5>
            <button class="btn btn-platform btn-sm" data-bs-toggle="modal" data-bs-target="#uploadModal">+ رفع ملف</button>
        </div>
        <?php if (empty($materials)): ?>
            <p class="text-muted mb-0">لم يتم رفع مواد تعليمية لهذا المقرر بعد.</p>
        <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($materials as $m): ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        <div>
                            <a href="../<?= htmlspecialchars($m['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="fw-semibold text-decoration-none">
                                📄 <?= htmlspecialchars($m['title'], ENT_QUOTES, 'UTF-8') ?>
                            </a>
                            <span class="text-muted small ms-2">(<?= htmlspecialchars($m['uploaded_at'], ENT_QUOTES, 'UTF-8') ?>)</span>
                        </div>
                        <form method="POST" onsubmit="return confirm('حذف هذا الملف؟');">
                            <input type="hidden" name="action" value="delete_material">
                            <input type="hidden" name="material_id" value="<?= (int)$m['material_id'] ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm">حذف</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <div class="card card-box p-3 mb-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="fw-bold mb-0">الواجبات</h5>
            <button class="btn btn-platform btn-sm" data-bs-toggle="modal" data-bs-target="#assignmentModal">+ واجب جديد</button>
        </div>
        <?php if (empty($assignments)): ?>
            <p class="text-muted mb-0">لا توجد واجبات مضافة لهذا المقرر بعد.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr><th>العنوان</th><th>تاريخ الاستحقاق</th><th>الدرجة القصوى</th><th>التسليمات</th><th>إجراء</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignments as $a): ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($a['title'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($a['due_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= (int)$a['max_score'] ?></td>
                                <td><?= (int)$a['submissions_count'] ?> / <?= $enrolledCount ?></td>
                                <td>
                                    <a href="course.php?id=<?= $courseId ?>&assignment_id=<?= (int)$a['assignment_id'] ?>#submissions-box" class="btn btn-platform btn-sm">تقييم التسليمات</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($selectedAssignment): ?>
        <div id="submissions-box" class="card card-box p-3 mb-4 border border-primary">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold text-primary mb-0">تسليمات: <?= htmlspecialchars($selectedAssignment['title'], ENT_QUOTES, 'UTF-8') ?> (الدرجة القصوى: <?= (int)$selectedAssignment['max_score'] ?>)</h5>
                <a href="course.php?id=<?= $courseId ?>" class="btn btn-sm btn-outline-secondary">إغلاق القائمة</a>
            </div>
            <?php if (empty($submissionsList)): ?>
                <p class="text-muted">لا يوجد طلاب مسجلون في هذا المقرر.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr><th>الطالب</th><th>حالة التسليم</th><th>الملف</th><th>الدرجة والملاحظات</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($submissionsList as $sub): ?>
                                <tr>
                                    <td>
                                        <strong><?= htmlspecialchars($sub['full_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                        <div class="small text-muted"><?= htmlspecialchars($sub['student_number'], ENT_QUOTES, 'UTF-8') ?></div>
                                    </td>
                                    <td>
                                        <?php if (!$sub['submission_id']): ?>
                                            <span class="badge bg-secondary">لم يُسلّم</span>
                                        <?php else: ?>
                                            <span class="badge <?= (int)$sub['is_late'] === 1 ? 'bg-warning text-dark' : 'bg-success' ?>">
                                                <?= (int)$sub['is_late'] === 1 ? 'متأخر' : 'مسلّم في الوقت' ?>
                                            </span>
                                            <div class="small text-muted mt-1"><?= htmlspecialchars($sub['submitted_at'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($sub['submission_id']): ?>
                                            <a href="../<?= htmlspecialchars($sub['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="btn btn-sm btn-outline-primary">عرض / تحميل الملف</a>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($sub['submission_id']): ?>
                                            <form method="POST" class="d-flex flex-wrap gap-2 align-items-center">
                                                <input type="hidden" name="action" value="grade_submission">
                                                <input type="hidden" name="submission_id" value="<?= (int)$sub['submission_id'] ?>">
                                                <input type="number" name="score" class="form-control form-control-sm" style="width: 80px;" min="0" max="<?= (int)$selectedAssignment['max_score'] ?>" placeholder="الدرجة" value="<?= $sub['score'] !== null ? (int)$sub['score'] : '' ?>" required>
                                                <input type="text" name="feedback" class="form-control form-control-sm" style="min-width: 160px; flex: 1;" placeholder="ملاحظات..." value="<?= htmlspecialchars($sub['feedback'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                                                <button type="submit" class="btn btn-success btn-sm">حفظ</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="text-muted small">بانتظار التسليم</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-md-6">
            <div class="card card-box p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="fw-bold mb-0">الحضور</h5>
                    <a href="attendance.php?course_id=<?= $courseId ?>" class="btn btn-platform btn-sm">بدء جلسة حضور (QR / يدوي)</a>
                </div>
                <p class="small text-muted">آخر محاضرة مسجلة: <strong><?= $lastAttDate ?: 'لم تُسجل جلسات بعد' ?></strong></p>
                <?php if (!empty($lastAttRecords)): ?>
                    <table class="table table-sm">
                        <thead><tr><th>الطالب</th><th>الحالة</th></tr></thead>
                        <tbody>
                            <?php $map = ['present' => 'حاضر', 'absent' => 'غائب', 'late' => 'متأخر', 'excused' => 'معذور']; ?>
                            <?php foreach ($lastAttRecords as $rec): ?>
                                <tr>
                                    <td><?= htmlspecialchars($rec['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= $map[$rec['status']] ?? $rec['status'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card card-box p-3 h-100">
                <h5 class="fw-bold mb-3">إرسال تنبيه لطلاب المقرر</h5>
                <form method="POST">
                    <input type="hidden" name="action" value="send_notification">
                    <div class="mb-3">
                        <textarea name="message" class="form-control" rows="3" placeholder="اكتب تنبيهاً سيصل لجميع طلاب المقرر..." required></textarea>
                    </div>
                    <button type="submit" class="btn btn-platform">إرسال التنبيه الآن</button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="uploadModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" enctype="multipart/form-data" class="modal-content">
            <input type="hidden" name="action" value="upload_material">
            <div class="modal-header">
                <h5 class="modal-title">رفع مادة تعليمية جديدة</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">عنوان المحاضرة / الملف</label>
                    <input type="text" name="title" class="form-control" placeholder="المحاضرة 1: مقدمة" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">اختر الملف (PDF, PPTX, DOCX, ZIP...)</label>
                    <input type="file" name="material_file" class="form-control" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-platform">رفع ونشر</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="assignmentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="add_assignment">
            <div class="modal-header">
                <h5 class="modal-title">إضافة واجب جديد</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">عنوان الواجب</label>
                    <input type="text" name="title" class="form-control" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">التعليمات</label>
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
                <button type="submit" class="btn btn-platform">حفظ الواجب</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>