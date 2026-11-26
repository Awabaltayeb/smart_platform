<?php
require_once 'config/db.php';

try {
    // التأكد من عدم تكرار الإدخال إذا أعدت تحديث الصفحة
    $check = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($check > 0) {
        echo "<h3 style='font-family: Tahoma; color: #856404; direction: rtl;'>المستخدمون التجريبيون موجودون بالفعل في قاعدة البيانات!</h3>";
        exit;
    }

    // تشفير كلمة المرور 123456
    $passwordHash = password_hash('123456', PASSWORD_DEFAULT);

    // 1. إضافة مدير النظام
    $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'admin')");
    $stmt->execute(['مدير النظام', 'admin@univ.edu', $passwordHash]);

    // 2. إضافة عضو هيئة تدريس (أستاذ)
    $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'instructor')");
    $stmt->execute(['د. أحمد محمد', 'instructor@univ.edu', $passwordHash]);
    $instructorUserId = $pdo->lastInsertId();

    $stmtInst = $pdo->prepare("INSERT INTO instructors (user_id, department, title) VALUES (?, ?, ?)");
    $stmtInst->execute([$instructorUserId, 'علوم الحاسب', 'أستاذ مساعد']);

    // 3. إضافة طالب
    $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'student')");
    $stmt->execute(['سارة علي', 'student@univ.edu', $passwordHash]);
    $studentUserId = $pdo->lastInsertId();

    $stmtStud = $pdo->prepare("INSERT INTO students (user_id, student_number, department, level) VALUES (?, ?, ?, ?)");
    $stmtStud->execute([$studentUserId, '2026001', 'علوم الحاسب', 2]);

    echo "<div style='font-family: Tahoma; direction: rtl; padding: 20px; background: #d4edda; color: #155724; border-radius: 8px; max-width: 500px; margin: 40px auto;'>
            <h2>✅ تم الاتصال وإضافة الحسابات بنجاح!</h2>
            <p><strong>كلمة المرور للجميع:</strong> 123456</p>
            <ul>
                <li>المدير: admin@univ.edu</li>
                <li>الأستاذ: instructor@univ.edu</li>
                <li>الطالب: student@univ.edu</li>
            </ul>
          </div>";
} catch (PDOException $e) {
    echo "حدث خطأ: " . $e->getMessage();
}