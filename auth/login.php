<?php
session_start();
require_once '../config/db.php';

$allowedRoles = ['student', 'instructor', 'admin'];
if (isset($_SESSION['user_id'], $_SESSION['role']) && in_array($_SESSION['role'], $allowedRoles, true)) {
    header("Location: ../" . $_SESSION['role'] . "/dashboard.php");
    exit;
}

$error = '';
$emailValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $emailValue = $email;

    if ($email === '' || $password === '') {
        $error = 'يرجى إدخال البريد الإلكتروني وكلمة المرور.';
    } else {
        $stmt = $pdo->prepare("SELECT user_id, full_name, email, password_hash, role, is_active FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'البريد الإلكتروني أو كلمة المرور غير صحيحة.';
        } elseif ((int)$user['is_active'] !== 1) {
            $error = 'هذا الحساب معطّل حالياً، يرجى مراجعة مدير النظام.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['email'] = $user['email'];
            $_SESSION['role'] = $user['role'];

            if ($user['role'] === 'student') {
                $sStmt = $pdo->prepare("SELECT student_id FROM students WHERE user_id = ? LIMIT 1");
                $sStmt->execute([$user['user_id']]);
                $_SESSION['student_id'] = $sStmt->fetchColumn();
            } elseif ($user['role'] === 'instructor') {
                $iStmt = $pdo->prepare("SELECT instructor_id FROM instructors WHERE user_id = ? LIMIT 1");
                $iStmt->execute([$user['user_id']]);
                $_SESSION['instructor_id'] = $iStmt->fetchColumn();
            }

            try {
                $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
                $lStmt->execute([$user['user_id'], 'تسجيل دخول', "دخول المستخدم: {$user['full_name']} ({$user['role']})"]);
            } catch (PDOException $e) {
            }

            header("Location: ../" . $user['role'] . "/dashboard.php");
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تسجيل الدخول - منصة الواجبات والحضور والمقررات</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', Tahoma, sans-serif; background-color: #f0f2f5; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .login-wrapper { width: 100%; max-width: 440px; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 8px 25px rgba(0, 0, 0, 0.08); }
        .platform-header { background-color: #2c3e50; color: #ffffff; text-align: center; padding: 28px 20px; }
        .platform-header h1 { font-size: 1.35rem; font-weight: 700; margin-bottom: 6px; }
        .platform-header p { font-size: 0.9rem; color: #cfd8dc; margin: 0; }
        .login-body { padding: 30px 28px; }
        .btn-login { background-color: #3498db; border: none; padding: 10px; font-weight: 600; font-size: 1rem; }
        .btn-login:hover { background-color: #2980b9; }
    </style>
</head>
<body>
<div class="login-wrapper">
    <div class="platform-header">
        <h1>منصة الواجبات والحضور والمقررات</h1>
        <p>نظام إدارة التعليم والمتابعة الأكاديمية</p>
    </div>
    <div class="login-body">
        <h4 class="text-center fw-bold mb-4">تسجيل الدخول</h4>
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger text-center py-2" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>
        <form method="POST" action="" novalidate>
            <div class="mb-3">
                <label for="email" class="form-label fw-semibold">البريد الإلكتروني</label>
                <input type="email" class="form-control" id="email" name="email" placeholder="example@univ.edu" value="<?= htmlspecialchars($emailValue, ENT_QUOTES, 'UTF-8') ?>" required>
            </div>
            <div class="mb-4">
                <label for="password" class="form-label fw-semibold">كلمة المرور</label>
                <input type="password" class="form-control" id="password" name="password" placeholder="********" required>
            </div>
            <button type="submit" class="btn btn-primary btn-login w-100 mb-3">دخول</button>
            <div class="text-center">
                <a href="#" class="text-decoration-none small" data-bs-toggle="modal" data-bs-target="#forgotModal">نسيت كلمة المرور؟</a>
            </div>
        </form>
    </div>
</div>
<div class="modal fade" id="forgotModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">استعادة كلمة المرور</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
            </div>
            <div class="modal-body">يرجى التواصل مع مدير النظام أو الدعم الفني لإعادة تعيين كلمة المرور الخاصة بحسابك الجامعي.</div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>