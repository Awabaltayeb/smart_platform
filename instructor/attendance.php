<?php
require_once '../config/auth_check.php';
requireRole('instructor');
require_once '../config/db.php';

$instructorId = $_SESSION['instructor_id'] ?? 0;

$myCoursesStmt = $pdo->prepare("SELECT course_id, course_code, course_name FROM courses WHERE instructor_id = ? ORDER BY course_id DESC");
$myCoursesStmt->execute([$instructorId]);
$myCourses = $myCoursesStmt->fetchAll();

if (empty($myCourses)) {
    header("Location: dashboard.php");
    exit;
}

$courseId = (int)($_GET['course_id'] ?? $myCourses[0]['course_id']);
$selectedDate = $_GET['date'] ?? date('Y-m-d');

$cStmt = $pdo->prepare("SELECT * FROM courses WHERE course_id = ? AND instructor_id = ?");
$cStmt->execute([$courseId, $instructorId]);
$course = $cStmt->fetch();
if (!$course) {
    header("Location: dashboard.php");
    exit;
}

function generateQrSession(PDO $pdo, int $courseId, int $instructorId, string $date): string {
    $pdo->prepare("UPDATE attendance_sessions SET is_active = 0 WHERE course_id = ? AND instructor_id = ?")
        ->execute([$courseId, $instructorId]);

    $token = strtoupper(bin2hex(random_bytes(4)));
    $stmt = $pdo->prepare("
        INSERT INTO attendance_sessions (course_id, instructor_id, session_date, token, expires_at, is_active)
        VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 35 SECOND), 1)
    ");
    $stmt->execute([$courseId, $instructorId, $date, $token]);
    return $token;
}

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    if ($_GET['ajax'] === 'refresh_qr') {
        $newToken = generateQrSession($pdo, $courseId, $instructorId, $selectedDate);
        echo json_encode(['token' => $newToken]);
        exit;
    }
    if ($_GET['ajax'] === 'stop_qr') {
        $pdo->prepare("UPDATE attendance_sessions SET is_active = 0 WHERE course_id = ? AND instructor_id = ?")
            ->execute([$courseId, $instructorId]);
        echo json_encode(['stopped' => true]);
        exit;
    }
    if ($_GET['ajax'] === 'list') {
        $lStmt = $pdo->prepare("
            SELECT u.full_name, st.student_number, a.status, a.method
            FROM attendance a
            JOIN students st ON a.student_id = st.student_id
            JOIN users u ON st.user_id = u.user_id
            WHERE a.course_id = ? AND a.date = ?
            ORDER BY u.full_name
        ");
        $lStmt->execute([$courseId, $selectedDate]);
        echo json_encode($lStmt->fetchAll());
        exit;
    }
}

$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_manual') {
    $postDate = $_POST['attendance_date'] ?? $selectedDate;
    $statuses = $_POST['status'] ?? [];
    $allowedStatuses = ['present', 'absent', 'late', 'excused'];

    foreach ($statuses as $studId => $st) {
        $studId = (int)$studId;
        if (!in_array($st, $allowedStatuses, true)) {
            continue;
        }
        $check = $pdo->prepare("SELECT attendance_id FROM attendance WHERE course_id = ? AND student_id = ? AND date = ? LIMIT 1");
        $check->execute([$courseId, $studId, $postDate]);
        $existingId = $check->fetchColumn();

        if ($existingId) {
            $pdo->prepare("UPDATE attendance SET status = ?, recorded_by = ? WHERE attendance_id = ?")
                ->execute([$st, $instructorId, $existingId]);
        } else {
            $pdo->prepare("INSERT INTO attendance (course_id, student_id, date, status, recorded_by, method) VALUES (?, ?, ?, ?, ?, 'manual')")
                ->execute([$courseId, $studId, $postDate, $st, $instructorId]);
        }
    }
    $selectedDate = $postDate;
    $success = "تم حفظ واعتماد قائمة الحضور لتاريخ ($selectedDate) بنجاح.";
}

$studentsStmt = $pdo->prepare("
    SELECT st.student_id, st.student_number, u.full_name, a.status, a.method
    FROM enrollments e
    JOIN students st ON e.student_id = st.student_id
    JOIN users u ON st.user_id = u.user_id
    LEFT JOIN attendance a ON a.student_id = st.student_id AND a.course_id = e.course_id AND a.date = ?
    WHERE e.course_id = ?
    ORDER BY u.full_name
");
$studentsStmt->execute([$selectedDate, $courseId]);
$students = $studentsStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تسجيل الحضور - <?= htmlspecialchars($course['course_name'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f4f6f9; }
        .top-navbar { background-color: #2c3e50; color: #fff; padding: 14px 0; }
        .card-box { border: none; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .btn-platform { background-color: #3498db; color: #fff; border: none; }
        .btn-platform:hover { background-color: #2980b9; color: #fff; }
        #qrcode { display: inline-block; padding: 12px; background: #fff; border: 1px solid #dee2e6; border-radius: 10px; }
    </style>
</head>
<body>
<nav class="top-navbar mb-4">
    <div class="container d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold">تسجيل الحضور - <?= htmlspecialchars($course['course_name'], ENT_QUOTES, 'UTF-8') ?></h5>
        <div class="d-flex gap-2">
            <a href="course.php?id=<?= $courseId ?>" class="btn btn-outline-light btn-sm">إدارة المقرر</a>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">لوحة الأستاذ</a>
        </div>
    </div>
</nav>
<div class="container pb-5">
    <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="card card-box p-3 mb-4">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label small fw-bold">المقرر الدراسي</label>
                <select name="course_id" class="form-select" onchange="this.form.submit()">
                    <?php foreach ($myCourses as $mc): ?>
                        <option value="<?= (int)$mc['course_id'] ?>" <?= (int)$mc['course_id'] === $courseId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($mc['course_code'] . ' - ' . $mc['course_name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">تاريخ المحاضرة</label>
                <input type="date" name="date" class="form-control" value="<?= htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8') ?>" onchange="this.form.submit()">
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-outline-primary w-100">تحديث العرض</button>
            </div>
        </form>
    </div>

    <div class="row g-4">
        <div class="col-md-5">
            <div class="card card-box p-4 text-center h-100">
                <h5 class="fw-bold mb-2">وضع QR Code</h5>
                <p class="small text-muted mb-3">يتجدد الرمز تلقائياً كل 30 ثانية، وعند المسح يُسجّل الطالب فوراً.</p>

                <div class="d-flex justify-content-center gap-2 mb-3">
                    <button type="button" id="startQrBtn" class="btn btn-platform" onclick="startQrSession()">عرض رمز QR</button>
                    <button type="button" id="stopQrBtn" class="btn btn-outline-danger d-none" onclick="stopQrSession()">إيقاف الجلسة</button>
                </div>

                <div id="qrArea" class="d-none">
                    <div id="qrcode" class="mb-3"></div>
                    <div class="mb-2">
                        <span class="text-muted small">الرمز المباشر (للاختبار اليدوي):</span>
                        <div class="fs-4 fw-bold text-primary" id="tokenText">--------</div>
                    </div>
                    <div class="badge bg-warning text-dark fs-6">
                        يتجدد خلال: <span id="countdown">30</span> ثانية
                    </div>
                </div>

                <hr class="my-4">
                <h6 class="fw-bold text-start mb-2">الحضور المسجل اليوم (<span id="liveCount">0</span>)</h6>
                <ul class="list-group list-group-flush text-start small" id="liveAttendanceList">
                    <li class="list-group-item text-muted px-0">جاري المراقبة...</li>
                </ul>
            </div>
        </div>

        <div class="col-md-7">
            <div class="card card-box p-4 h-100">
                <h5 class="fw-bold mb-3">الوضع اليدوي (تاريخ: <?= htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8') ?>)</h5>
                <?php if (empty($students)): ?>
                    <div class="alert alert-info">لا يوجد طلاب مسجلون في هذا المقرر حتى الآن.</div>
                <?php else: ?>
                    <form method="POST">
                        <input type="hidden" name="action" value="save_manual">
                        <input type="hidden" name="attendance_date" value="<?= htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8') ?>">

                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead class="table-light">
                                    <tr><th>الطالب</th><th>الحالة</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($students as $st): ?>
                                        <?php $cur = $st['status'] ?? 'present'; ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold"><?= htmlspecialchars($st['full_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                                <div class="small text-muted"><?= htmlspecialchars($st['student_number'], ENT_QUOTES, 'UTF-8') ?></div>
                                            </td>
                                            <td>
                                                <div class="btn-group btn-group-sm" role="group">
                                                    <input type="radio" class="btn-check" name="status[<?= (int)$st['student_id'] ?>]" id="p_<?= (int)$st['student_id'] ?>" value="present" <?= $cur === 'present' ? 'checked' : '' ?>>
                                                    <label class="btn btn-outline-success" for="p_<?= (int)$st['student_id'] ?>">حاضر</label>

                                                    <input type="radio" class="btn-check" name="status[<?= (int)$st['student_id'] ?>]" id="a_<?= (int)$st['student_id'] ?>" value="absent" <?= $cur === 'absent' ? 'checked' : '' ?>>
                                                    <label class="btn btn-outline-danger" for="a_<?= (int)$st['student_id'] ?>">غائب</label>

                                                    <input type="radio" class="btn-check" name="status[<?= (int)$st['student_id'] ?>]" id="l_<?= (int)$st['student_id'] ?>" value="late" <?= $cur === 'late' ? 'checked' : '' ?>>
                                                    <label class="btn btn-outline-warning" for="l_<?= (int)$st['student_id'] ?>">متأخر</label>

                                                    <input type="radio" class="btn-check" name="status[<?= (int)$st['student_id'] ?>]" id="e_<?= (int)$st['student_id'] ?>" value="excused" <?= $cur === 'excused' ? 'checked' : '' ?>>
                                                    <label class="btn btn-outline-info" for="e_<?= (int)$st['student_id'] ?>">معذور</label>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <button type="submit" class="btn btn-platform w-100 mt-3 fw-bold">حفظ واعتماد الحضور اليدوي</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
const courseId = <?= $courseId ?>;
const selectedDate = <?= json_encode($selectedDate) ?>;
let qrTimer = null;
let secondsLeft = 30;
let qrInstance = null;

function refreshQrToken() {
    fetch(`attendance.php?course_id=${courseId}&date=${encodeURIComponent(selectedDate)}&ajax=refresh_qr`)
        .then(r => r.json())
        .then(data => {
            document.getElementById('tokenText').textContent = data.token;
            const qrContainer = document.getElementById('qrcode');
            qrContainer.innerHTML = '';
            qrInstance = new QRCode(qrContainer, {
                text: new URL('../student/scan_qr.php', window.location.href).href + '?token=' + data.token,
                width: 180,
                height: 180
            });
            secondsLeft = 30;
            document.getElementById('countdown').textContent = secondsLeft;
        });
}

function startQrSession() {
    document.getElementById('qrArea').classList.remove('d-none');
    document.getElementById('startQrBtn').classList.add('d-none');
    document.getElementById('stopQrBtn').classList.remove('d-none');

    refreshQrToken();
    if (qrTimer) clearInterval(qrTimer);
    qrTimer = setInterval(() => {
        secondsLeft--;
        if (secondsLeft <= 0) {
            refreshQrToken();
        } else {
            document.getElementById('countdown').textContent = secondsLeft;
        }
    }, 1000);
}

function stopQrSession() {
    if (qrTimer) clearInterval(qrTimer);
    fetch(`attendance.php?course_id=${courseId}&date=${encodeURIComponent(selectedDate)}&ajax=stop_qr`);
    document.getElementById('qrArea').classList.add('d-none');
    document.getElementById('startQrBtn').classList.remove('d-none');
    document.getElementById('stopQrBtn').classList.add('d-none');
}

function loadLiveAttendance() {
    fetch(`attendance.php?course_id=${courseId}&date=${encodeURIComponent(selectedDate)}&ajax=list`)
        .then(r => r.json())
        .then(rows => {
            const list = document.getElementById('liveAttendanceList');
            const map = { present: 'حاضر', absent: 'غائب', late: 'متأخر', excused: 'معذور' };
            document.getElementById('liveCount').textContent = rows.length;
            if (rows.length === 0) {
                list.innerHTML = '<li class="list-group-item text-muted px-0">لم يسجل أحد بعد اليوم.</li>';
                return;
            }
            list.innerHTML = rows.map(row => `
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <span>${row.full_name}</span>
                    <span class="badge ${row.status === 'present' ? 'bg-success' : 'bg-secondary'}">
                        ${map[row.status] || row.status} (${row.method})
                    </span>
                </li>
            `).join('');
        });
}

loadLiveAttendance();
setInterval(loadLiveAttendance, 4000);
</script>
</body>
</html>