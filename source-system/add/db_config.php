<?php
// c:\xampp\htdocs\new\db_config.php

$servername = "localhost"; // أو عنوان IP لخادم قاعدة البيانات
$username = "appuser";        // اسم مستخدم قاعدة البيانات
$password = "App@2026!";      // كلمة مرور قاعدة البيانات
$dbname = "usersels"; // <<-- قم بتغيير هذا إلى اسم قاعدة البيانات الخاصة بك

// إنشاء الاتصال
$conn = new mysqli($servername, $username, $password, $dbname);

// التحقق من الاتصال
if ($conn->connect_error) {
    die("فشل الاتصال: " . $conn->connect_error);
}
?>
