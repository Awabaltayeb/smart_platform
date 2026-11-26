<?php
require_once '../config/auth_check.php';
requireRole('student');
require_once '../config/db.php';

$studentId = $_SESSION['student_id'] ?? 0;
$assignmentId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT a.*, (NOW() > a.due_date) AS is_past_due, c.course_name, c.course_code, c.instructor_id
    FROM assignments a
    JOIN courses c ON a.course_id = c.course_id
    JOIN enrollments e ON e.course_id = c.course_id AND e.student_id = ?
    WHERE a.assignment_id = ?
");
$stmt->execute([$studentId, $assignmentId]);
$assignment = $stmt->fetch();

if (!$assignment) {
    header("Location: dashboard.php");
    exit;
}

$subStmt = $pdo->prepare("SELECT * FROM submissions WHERE assignment_id = ? AND student_id = ?");
$subStmt->execute([$assignmentId, $studentId]);
$existingSub = $subStmt->fetch();

$extSetting = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'allowed_extensions'")->fetchColumn() ?: 'pdf,docx,zip';
$allowedExts = array_filter(array_map('trim', explode(',', strtolower($extSetting))));

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($existingSub && $existingSub['score'] !== null) {
        $error = 'تم تقييم هذا الواجب بالفعل ولا يمكن تعديل التسليم.';
    } elseif ((int)$assignment['is_past_due'] === 1 && !isset($_POST['confirm_late'])) {
        $error = 'يرجى تحديد خانة التأكيد للموافقة على التسليم المتأخر.';
    } elseif (!isset($_FILES['assignment_file']) || $_FILES['assignment_file']['error'] !== UPLOAD_ERR_OK) {
        $error = 'يرجى اختيار ملف صالح للرفع.';
    } else {
        $fileName = $_FILES['assignment_file']['name'];
        $fileSize = $_FILES['assignment_file']['size'];
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if (!in_array($ext, $allowedExts, true)) {
            $error = 'صيغة الملف غير مسموحة! الصيغ المقبولة هي: ' . strtoupper(implode(', ', $allowedExts));
        } elseif ($fileSize > 15 * 1024 * 1024) {
            $error = 'حجم الملف كبير جداً (الحد الأقصى 15 ميجابايت).';
        } else {
            $uploadDir = '../uploads/submissions/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            $newFileName = 'sub_' . $studentId . '_' . $assignmentId . '_' . time() . '.' . $ext;
            if (move_uploaded_file($_FILES['assignment_file']['tmp_name'], $uploadDir . $newFileName)) {
                $dbPath = 'uploads/submissions/' . $newFileName;
                $isLate = (int)$assignment['is_past_due'];

                if ($existingSub) {
                    $oldPath = '../' . $existingSub['file_path'];
                    if (file_exists($oldPath)) {
                        unlink($oldPath);
                    }
                    $uStmt = $pdo->prepare("UPDATE submissions SET file_path = ?, submitted_at = CURRENT_TIMESTAMP, is_late = ? WHERE submission_id = ?");
                    $uStmt->execute([$dbPath, $isLate, $existingSub['submission_id']]);
                } else {
                    $iStmt = $pdo->prepare("INSERT INTO submissions (assignment_id, student_id, file_path, is_late) VALUES (?, ?, ?, ?)");
                    $iStmt->execute([$assignmentId, $studentId, $dbPath, $isLate]);
                }

                if ($isLate === 1 && !empty($assignment['instructor_id'])) {
                    $instUserStmt = $pdo->prepare("SELECT user_id FROM instructors WHERE instructor_id = ?");
                    $instUserStmt->execute([$assignment['instructor_id']]);
                    $instUserId = $instUserStmt->fetchColumn();
                    if ($instUserId) {
                        $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
                            ->execute([$instUserId, "تنبيه تأخر: قام الطالب ({$_SESSION['full_name']}) بتسليم ({$assignment['title']}) بعد الموعد النهائي."]);
                    }
                }

                $subStmt->execute([$assignmentId, $studentId]);
                $existingSub = $subStmt->fetch();
                $success = 'تم تسليم الواجب بنجاح!';
            } else {
                $error = 'تعذر حفظ الملف على الخادم.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تسليم الواجب: <?= htmlspecialchars($assignment['title'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); max-width: 650px; margin: auto; }
        .drop-zone { border: 2px dashed #3498db; border-radius: 10px; padding: 30px 20px; text-align: center; background-color: #f8fbfe; cursor: pointer; }
        .drop-zone.dragover { background-color: #e3f2fd; }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
    </style>
</head>
<body>
<nav class="top-navbar mb-4">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">تسليم الواجب</h5>
        <a href="course.php?id=<?= (int)$assignment['course_id'] ?>" class="btn btn-outline-light btn-sm">العودة للمقرر</a>
    </div>
</nav>
<div class="container pb-5">
    <div class="card card-box p-4">
        <h4 class="fw-bold mb-3"><?= htmlspecialchars($assignment['title'], ENT_QUOTES, 'UTF-8') ?></h4>
        <div class="bg-light p-3 rounded mb-3 small">
            <p class="mb-1"><strong>المقرر:</strong> <?= htmlspecialchars($assignment['course_name'] . ' (' . $assignment['course_code'] . ')', ENT_QUOTES, 'UTF-8') ?></p>
            <p class="mb-1"><strong>التعليمات:</strong> <?= nl2br(htmlspecialchars($assignment['description'] ?: 'لا توجد تعليمات إضافية.', ENT_QUOTES, 'UTF-8')) ?></p>
            <p class="mb-1"><strong>الموعد النهائي:</strong> <?= htmlspecialchars($assignment['due_date'], ENT_QUOTES, 'UTF-8') ?></p>
            <p class="mb-0"><strong>الدرجة القصوى:</strong> <?= (int)$assignment['max_score'] ?> | <strong>الصيغ المسموحة:</strong> <?= strtoupper(implode(', ', $allowedExts)) ?></p>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($success !== '' || $existingSub): ?>
            <div class="alert alert-success">
                <strong>✅ <?= $success !== '' ? $success : 'تم تسليم هذا الواجب مسبقاً' ?></strong><br>
                <span class="small">الملف المرفوع: <a href="../<?= htmlspecialchars($existingSub['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="fw-bold"><?= basename($existingSub['file_path']) ?></a></span><br>
                <span class="small">وقت التسليم: <?= htmlspecialchars($existingSub['submitted_at'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php if ((int)$existingSub['is_late'] === 1): ?>
                    <span class="badge bg-warning text-dark ms-2">تسليم متأخر</span>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$existingSub || $existingSub['score'] === null): ?>
            <form method="POST" enctype="multipart/form-data">
                <?php if ((int)$assignment['is_past_due'] === 1): ?>
                    <div class="alert alert-warning small">
                        <strong>تنبيه:</strong> لقد تجاوزت الموعد النهائي لهذا الواجب، وسيتم تسجيل التسليم كـ "متأخر".
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" name="confirm_late" id="confirmLate" required>
                            <label class="form-check-label fw-semibold" for="confirmLate">أؤكد رغبتي في تسليم الواجب رغم التأخير</label>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="drop-zone mb-3" id="dropZone" onclick="document.getElementById('fileInput').click();">
                    <p class="mb-1 fw-semibold">اسحب الملف وأفلته هنا أو اضغط لاختيار ملف</p>
                    <p class="text-muted small mb-0" id="fileNameDisplay">لم يتم اختيار أي ملف بعد</p>
                    <input type="file" name="assignment_file" id="fileInput" class="d-none" required>
                </div>

                <button type="submit" class="btn btn-platform w-100 py-2 fw-bold">إرسال التسليم</button>
            </form>
        <?php endif; ?>
    </div>
</div>
<script>
const dropZone = document.getElementById('dropZone');
const fileInput = document.getElementById('fileInput');
const fileNameDisplay = document.getElementById('fileNameDisplay');
if (fileInput) {
    fileInput.addEventListener('change', () => {
        if (fileInput.files.length > 0) fileNameDisplay.textContent = 'تم اختيار: ' + fileInput.files[0].name;
    });
    dropZone.addEventListener('dragover', (e) => { e.preventDefault(); dropZone.classList.add('dragover'); });
    dropZone.addEventListener('dragleave', () => dropZone.classList.remove('dragover'));
    dropZone.addEventListener('drop', (e) => {
        e.preventDefault(); dropZone.classList.remove('dragover');
        if (e.dataTransfer.files.length > 0) {
            fileInput.files = e.dataTransfer.files;
            fileNameDisplay.textContent = 'تم اختيار: ' + e.dataTransfer.files[0].name;
        }
    });
}
</script>
</body>
</html>