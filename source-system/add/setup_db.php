<?php
// c:\xampp\htdocs\new\setup_db.php

require 'db_config.php';

// SQL لإنشاء جدول العملاء
$sql = "CREATE TABLE IF NOT EXISTS customers (
    id INT(11) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_code VARCHAR(10) NOT NULL UNIQUE,
    customer_name_ar VARCHAR(255) NOT NULL,
    company_name VARCHAR(255) NOT NULL,
    phone_number VARCHAR(20) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    subscription_start_date DATE NOT NULL,
    subscription_end_date DATE NOT NULL,
    registration_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)";

if ($conn->query($sql) === TRUE) {
    echo "تم إنشاء جدول 'customers' بنجاح أو أنه موجود بالفعل.";
} else {
    echo "خطأ في إنشاء الجدول: " . $conn->error;
}

$conn->close();

echo "<br><br>";
echo "يمكنك الآن حذف هذا الملف (setup_db.php).";

?>