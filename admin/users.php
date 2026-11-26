<?php
require_once '../config/auth_check.php';
requireRole('admin');
require_once '../config/db.php';

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. إضافة طالب جديد
    if ($action === 'add_student') {
        $fullName = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $studentNumber = trim($_POST['student_number'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $level = (int)($_POST['level'] ?? 1);

        if ($fullName === '' || $email === '' || $password === '' || $studentNumber === '' || $department === '') {
            $error = 'يرجى تعبئة جميع الحقول المطلوبة للطالب.';
        } else {
            try {
                $pdo->beginTransaction();
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'student')");
                $stmt->execute([$fullName, $email, $hash]);
                $newUserId = $pdo->lastInsertId();

                $sStmt = $pdo->prepare("INSERT INTO students (user_id, student_number, department, level) VALUES (?, ?, ?, ?)");
                $sStmt->execute([$newUserId, $studentNumber, $department, $level]);

                $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
                $lStmt->execute([$_SESSION['user_id'], 'إضافة طالب', "تم إضافة الطالب: $fullName ($studentNumber)"]);

                $pdo->commit();
                $success = "تم إضافة الطالب ($fullName) بنجاح.";
            } catch (PDOException $e) {
                $pdo->rollBack();
                $error = 'تعذر الإضافة: البريد الإلكتروني أو الرقم الجامعي مسجل مسبقاً.';
            }
        }
    }

    // 2. إضافة أستاذ جديد
    elseif ($action === 'add_instructor') {
        $fullName = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $department = trim($_POST['department'] ?? '');
        $title = trim($_POST['title'] ?? 'أستاذ');

        if ($fullName === '' || $email === '' || $password === '' || $department === '') {
            $error = 'يرجى تعبئة جميع الحقول المطلوبة لعضو هيئة التدريس.';
        } else {
            try {
                $pdo->beginTransaction();
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'instructor')");
                $stmt->execute([$fullName, $email, $hash]);
                $newUserId = $pdo->lastInsertId();

                $iStmt = $pdo->prepare("INSERT INTO instructors (user_id, department, title) VALUES (?, ?, ?)");
                $iStmt->execute([$newUserId, $department, $title]);

                $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
                $lStmt->execute([$_SESSION['user_id'], 'إضافة أستاذ', "تم إضافة الأستاذ: $fullName"]);

                $pdo->commit();
                $success = "تم إضافة الأستاذ ($fullName) بنجاح.";
            } catch (PDOException $e) {
                $pdo->rollBack();
                $error = 'تعذر الإضافة: البريد الإلكتروني مسجل مسبقاً.';
            }
        }
    }

    // 3. تفعيل / تعطيل حساب
    elseif ($action === 'toggle_status') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        if ($targetId === (int)$_SESSION['user_id']) {
            $error = 'لا يمكنك تعطيل حسابك الشخصي أثناء تسجيل الدخول.';
        } else {
            $stmt = $pdo->prepare("UPDATE users SET is_active = 1 - is_active WHERE user_id = ?");
            $stmt->execute([$targetId]);

            $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
            $lStmt->execute([$_SESSION['user_id'], 'تغيير حالة حساب', "تم تغيير حالة الحساب رقم #$targetId"]);
            $success = 'تم تحديث حالة الحساب بنجاح.';
        }
    }

    // 4. تعديل بيانات المستخدم
    elseif ($action === 'edit_user') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        $fullName = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $newPass = $_POST['new_password'] ?? '';

        if ($fullName === '' || $email === '') {
            $error = 'الاسم والبريد الإلكتروني مطلوبان.';
        } else {
            try {
                if ($newPass !== '') {
                    $hash = password_hash($newPass, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("UPDATE users SET full_name = ?, email = ?, password_hash = ? WHERE user_id = ?");
                    $stmt->execute([$fullName, $email, $hash, $targetId]);
                } else {
                    $stmt = $pdo->prepare("UPDATE users SET full_name = ?, email = ? WHERE user_id = ?");
                    $stmt->execute([$fullName, $email, $targetId]);
                }

                $lStmt = $pdo->prepare("INSERT INTO system_logs (user_id, action, details) VALUES (?, ?, ?)");
                $lStmt->execute([$_SESSION['user_id'], 'تعديل مستخدم', "تم تعديل بيانات المستخدم #$targetId ($fullName)"]);
                $success = 'تم تحديث بيانات المستخدم بنجاح.';
            } catch (PDOException $e) {
                $error = 'البريد الإلكتروني مستخدم لحساب آخر.';
            }
        }
    }
}

// جلب جميع المستخدمين مع تفاصيلهم
$users = $pdo->query("
    SELECT u.user_id, u.full_name, u.email, u.role, u.is_active, u.created_at,
           s.student_number, s.department AS s_dept, s.level,
           i.department AS i_dept, i.title
    FROM users u
    LEFT JOIN students s ON u.user_id = s.user_id
    LEFT JOIN instructors i ON u.user_id = i.user_id
    ORDER BY u.user_id DESC
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة المستخدمين - لوحة المدير</title>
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
        <h5 class="mb-0 fw-bold">إدارة المستخدمين</h5>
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

    <div class="d-flex flex-wrap gap-2 mb-4">
        <button class="btn btn-platform" data-bs-toggle="modal" data-bs-target="#addStudentModal">+ إضافة طالب جديد</button>
        <button class="btn btn-platform" data-bs-toggle="modal" data-bs-target="#addInstructorModal">+ إضافة أستاذ جديد</button>
    </div>

    <div class="card card-box p-3">
        <h6 class="fw-bold mb-3">قائمة المستخدمين (<?= count($users) ?>)</h6>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>الاسم الكامل</th>
                        <th>البريد الإلكتروني</th>
                        <th>الدور</th>
                        <th>التفاصيل</th>
                        <th>الحالة</th>
                        <th>إجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td><?= (int)$u['user_id'] ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars($u['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <?php if ($u['role'] === 'admin'): ?>
                                    <span class="badge bg-dark">مدير نظام</span>
                                <?php elseif ($u['role'] === 'instructor'): ?>
                                    <span class="badge bg-primary">أستاذ</span>
                                <?php else: ?>
                                    <span class="badge bg-info text-dark">طالب</span>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted">
                                <?php if ($u['role'] === 'student'): ?>
                                    رقم: <?= htmlspecialchars($u['student_number'] ?? '-', ENT_QUOTES, 'UTF-8') ?> | <?= htmlspecialchars($u['s_dept'] ?? '', ENT_QUOTES, 'UTF-8') ?> (مستوى <?= (int)$u['level'] ?>)
                                <?php elseif ($u['role'] === 'instructor'): ?>
                                    <?= htmlspecialchars($u['title'] ?? '', ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars($u['i_dept'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                <?php else: ?>
                                    صلاحيات كاملة
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ((int)$u['is_active'] === 1): ?>
                                    <span class="badge bg-success">نشط</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">معطل</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex gap-1">
                                    <button class="btn btn-sm btn-outline-primary"
                                            onclick="openEditModal(<?= (int)$u['user_id'] ?>, '<?= htmlspecialchars($u['full_name'], ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?>')">
                                        تعديل
                                    </button>
                                    <?php if ((int)$u['user_id'] !== (int)$_SESSION['user_id']): ?>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                            <button type="submit" class="btn btn-sm <?= (int)$u['is_active'] === 1 ? 'btn-outline-warning' : 'btn-outline-success' ?>">
                                                <?= (int)$u['is_active'] === 1 ? 'تعطيل' : 'تفعيل' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal إضافة طالب -->
<div class="modal fade" id="addStudentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="add_student">
            <div class="modal-header">
                <h5 class="modal-title">إضافة طالب جديد</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">الاسم الكامل</label>
                    <input type="text" name="full_name" class="form-control" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">البريد الإلكتروني</label>
                    <input type="email" name="email" class="form-control" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">كلمة المرور</label>
                    <input type="password" name="password" class="form-control" value="123456" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">الرقم الجامعي</label>
                    <input type="text" name="student_number" class="form-control" required>
                </div>
                <div class="row g-2">
                    <div class="col-8">
                        <label class="form-label">القسم</label>
                        <input type="text" name="department" class="form-control" value="علوم الحاسب" required>
                    </div>
                    <div class="col-4">
                        <label class="form-label">المستوى</label>
                        <input type="number" name="level" class="form-control" value="1" min="1" max="8" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-platform">حفظ الطالب</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal إضافة أستاذ -->
<div class="modal fade" id="addInstructorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="add_instructor">
            <div class="modal-header">
                <h5 class="modal-title">إضافة عضو هيئة تدريس</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">الاسم الكامل</label>
                    <input type="text" name="full_name" class="form-control" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">البريد الإلكتروني</label>
                    <input type="email" name="email" class="form-control" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">كلمة المرور</label>
                    <input type="password" name="password" class="form-control" value="123456" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">القسم</label>
                    <input type="text" name="department" class="form-control" value="علوم الحاسب" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">الدرجة العلمية / اللقب</label>
                    <input type="text" name="title" class="form-control" value="أستاذ مساعد" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-platform">حفظ الأستاذ</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal تعديل مستخدم -->
<div class="modal fade" id="editUserModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="edit_user">
            <input type="hidden" name="user_id" id="edit_user_id">
            <div class="modal-header">
                <h5 class="modal-title">تعديل بيانات المستخدم</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label">الاسم الكامل</label>
                    <input type="text" name="full_name" id="edit_full_name" class="form-control" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">البريد الإلكتروني</label>
                    <input type="email" name="email" id="edit_email" class="form-control" required>
                </div>
                <div class="mb-2">
                    <label class="form-label">كلمة مرور جديدة (اتركها فارغة إذا لا تريد تغييرها)</label>
                    <input type="password" name="new_password" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-platform">حفظ التعديلات</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function openEditModal(id, name, email) {
    document.getElementById('edit_user_id').value = id;
    document.getElementById('edit_full_name').value = name;
    document.getElementById('edit_email').value = email;
    new bootstrap.Modal(document.getElementById('editUserModal')).show();
}
</script>
</body>
</html>