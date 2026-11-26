<?php
require_once '../config/auth_check.php';
requireRole('student');
require_once '../config/db.php';

$studentId = $_SESSION['student_id'] ?? 0;
$userId = $_SESSION['user_id'];
$success = '';
$error = '';

$tokenInput = trim($_POST['token'] ?? ($_GET['token'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['token'])) {
    if (str_contains($tokenInput, 'token=')) {
        parse_str(parse_url($tokenInput, PHP_URL_QUERY) ?? '', $q);
        $tokenInput = trim($q['token'] ?? $tokenInput);
    }
    $tokenInput = strtoupper($tokenInput);

    if ($tokenInput === '') {
        $error = 'يرجى مسح رمز QR أو إدخال رمز الحضور.';
    } else {
        $sStmt = $pdo->prepare("
            SELECT s.*, c.course_name
            FROM attendance_sessions s
            JOIN courses c ON s.course_id = c.course_id
            WHERE s.token = ? AND s.is_active = 1 AND s.expires_at >= NOW()
            LIMIT 1
        ");
        $sStmt->execute([$tokenInput]);
        $session = $sStmt->fetch();

        if (!$session) {
            $error = 'رمز الحضور غير صحيح أو انتهت صلاحيته (30 ثانية). يرجى مسح الرمز الجديد.';
        } else {
            $eStmt = $pdo->prepare("SELECT enrollment_id FROM enrollments WHERE student_id = ? AND course_id = ? LIMIT 1");
            $eStmt->execute([$studentId, $session['course_id']]);
            if (!$eStmt->fetchColumn()) {
                $error = 'غير مسجل في هذا المقرر! لا يمكن تسجيل حضورك.';
            } else {
                $dupStmt = $pdo->prepare("SELECT attendance_id FROM attendance WHERE course_id = ? AND student_id = ? AND date = ? LIMIT 1");
                $dupStmt->execute([$session['course_id'], $studentId, $session['session_date']]);
                if ($dupStmt->fetchColumn()) {
                    $success = "تم تسجيل حضورك مسبقاً في محاضرة ({$session['course_name']}) بتاريخ {$session['session_date']}.";
                } else {
                    $insStmt = $pdo->prepare("
                        INSERT INTO attendance (course_id, student_id, date, status, recorded_by, method)
                        VALUES (?, ?, ?, 'present', ?, 'QR')
                    ");
                    $insStmt->execute([$session['course_id'], $studentId, $session['session_date'], $session['instructor_id']]);

                    $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
                        ->execute([$userId, "تم تسجيل حضورك عبر QR في مقرر: {$session['course_name']} ({$session['session_date']})"]);

                    $success = "تم تسجيل حضورك بنجاح في مقرر ({$session['course_name']})!";
                }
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
    <title>تسجيل الحضور عبر QR - الطالب</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/html5-qrcode"></script>
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); max-width: 520px; margin: auto; }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
    </style>
</head>
<body>
<nav class="top-navbar mb-4">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">تسجيل الحضور عبر QR</h5>
        <a href="dashboard.php" class="btn btn-outline-light btn-sm">العودة للوحة الطالب</a>
    </div>
</nav>
<div class="container pb-5">
    <div class="card card-box p-4 text-center">
        <h5 class="fw-bold mb-3">امسح رمز المحاضرة أو أدخل الرمز</h5>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success">✅ <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger">⚠️ <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <div id="reader" class="mb-3 rounded overflow-hidden"></div>
        <button type="button" id="camBtn" class="btn btn-outline-primary btn-sm mb-4" onclick="startCamera()">📷 فتح الكاميرا لمسح الـ QR</button>

        <hr>

        <form method="POST" id="qrForm" class="text-start">
            <label class="form-label small fw-bold">أو أدخل رمز الجلسة الظاهر على شاشة الأستاذ:</label>
            <div class="input-group">
                <input type="text" name="token" id="tokenInput" class="form-control text-center fw-bold" placeholder="مثال: A1B2C3D4" required>
                <button type="submit" class="btn btn-platform">تسجيل الحضور</button>
            </div>
        </form>
    </div>
</div>
<script>
let html5QrCode = null;
function startCamera() {
    document.getElementById('camBtn').disabled = true;
    html5QrCode = new Html5Qrcode("reader");
    html5QrCode.start(
        { facingMode: "environment" },
        { fps: 10, qrbox: { width: 220, height: 220 } },
        (decodedText) => {
            html5QrCode.stop().then(() => {
                document.getElementById('tokenInput').value = decodedText;
                document.getElementById('qrForm').submit();
            });
        },
        () => {}
    ).catch(() => {
        alert('تعذر فتح الكاميرا على هذا الجهاز، يمكنك كتابة الرمز الظاهر على الشاشة مباشرة.');
        document.getElementById('camBtn').disabled = false;
    });
}
</script>
</body>
</html>