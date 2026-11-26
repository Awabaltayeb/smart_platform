<?php
// ملف الاتصال بقاعدة البيانات باستخدام PDO الآمن
$host = 'localhost';
$dbname = 'smart_platform_db';
$username = 'root';
$password = ''; // كلمة المرور الافتراضية في XAMPP تكون فارغة

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    die("فشل الاتصال بقاعدة البيانات: " . $e->getMessage());
}