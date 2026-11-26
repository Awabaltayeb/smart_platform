<?php
require_once '../config/auth_check.php';
requireRole('admin');
require_once '../config/db.php';

$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $semester = trim($_POST['current_semester'] ?? 'خريف 2025-2026');
    $maxAbsence = (int)($_POST['max_absence_percent'] ?? 25);
    $extensions = strtolower(trim($_POST['allowed_extensions'] ?? 'pdf,docx,zip,pptx'));
    $aiProvider = ($_POST['ai_provider'] ?? 'gemini') === 'groq' ? 'groq' : 'gemini';
    $aiApiKey = trim($_POST['ai_api_key'] ?? '');

    $stmt = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $stmt->execute(['current_semester', $semester]);
    $stmt->execute(['max_absence_percent', (string)$maxAbsence]);
    $stmt->execute(['allowed_extensions', $extensions]);
    $stmt->execute(['ai_provider', $aiProvider]);
    $stmt->execute(['ai_api_key', $aiApiKey]);

    $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
    $lStmt->execute([$_SESSION['user_id'], 'تحديث الإعدادات', "الفصل: $semester | الغياب: $maxAbsence% | مزود AI: $aiProvider"]);

    $success = 'تم حفظ الإعدادات العامة وإعدادات الذكاء الاصطناعي بنجاح.';
}

$settingsRows = $pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
$logs = $pdo->query("SELECT l.*, u.full_name FROM system_logs l LEFT JOIN users u ON l.user_id = u.user_id ORDER BY l.log_id DESC LIMIT 30")->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الإعدادات والسجلات - لوحة المدير</title>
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
        <h5 class="mb-0 fw-bold">الإعدادات العامة وسجلات النظام</h5>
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
    <div class="row g-4">
        <div class="col-md-5">
            <div class="card card-box p-3">
                <h6 class="fw-bold mb-3">ضبط الإعدادات العامة</h6>
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">الفصل الدراسي الحالي</label>
                        <input type="text" name="current_semester" class="form-control" value="<?= htmlspecialchars($settingsRows['current_semester'] ?? 'خريف 2025-2026', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">حد الغياب المسموح (%)</label>
                        <input type="number" name="max_absence_percent" class="form-control" min="1" max="100" value="<?= htmlspecialchars($settingsRows['max_absence_percent'] ?? '25', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">صيغ الملفات المسموحة للرفع (مفصولة بفاصلة)</label>
                        <input type="text" name="allowed_extensions" class="form-control" value="<?= htmlspecialchars($settingsRows['allowed_extensions'] ?? 'pdf,docx,zip,pptx', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <hr>
                    <h6 class="fw-bold mb-2 text-primary">🤖 إعدادات الذكاء الاصطناعي (لتصحيح الاختبارات)</h6>
                    <div class="mb-2">
                        <label class="form-label small">مزود الذكاء الاصطناعي</label>
                        <select name="ai_provider" class="form-select">
                            <option value="gemini" <?= ($settingsRows['ai_provider'] ?? 'gemini') === 'gemini' ? 'selected' : '' ?>>Google Gemini (مجاني)</option>
                            <option value="groq" <?= ($settingsRows['ai_provider'] ?? '') === 'groq' ? 'selected' : '' ?>>Groq Llama 3.3 (مجاني وسريع)</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small">مفتاح API (اتركه فارغاً لاستخدام المحرك الذكي الداخلي تلقائياً)</label>
                        <input type="password" name="ai_api_key" class="form-control" value="<?= htmlspecialchars($settingsRows['ai_api_key'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="اختياري: الصق مفتاح API هنا">
                    </div>
                    <button type="submit" class="btn btn-platform w-100">حفظ الإعدادات</button>
                </form>
            </div>
        </div>
        <div class="col-md-7">
            <div class="card card-box p-3">
                <h6 class="fw-bold mb-3">آخر سجلات النظام</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead class="table-light">
                            <tr><th>العملية</th><th>التفاصيل</th><th>بواسطة</th><th>التاريخ</th></tr>
                        </thead>
                        <tbody>
                            <?php if (empty($logs)): ?>
                                <tr><td colspan="4" class="text-center text-muted">لا توجد سجلات مسجلة بعد.</td></tr>
                            <?php else: ?>
                                <?php foreach ($logs as $log): ?>
                                    <tr>
                                        <td class="fw-semibold small"><?= htmlspecialchars($log['action'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="small"><?= htmlspecialchars($log['details'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="small text-muted"><?= htmlspecialchars($log['full_name'] ?? 'النظام', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="small text-muted"><?= htmlspecialchars($log['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
