<?php

require_once __DIR__ . '/includes/auth.php';

require_login();

header('Content-Type: application/json');

$q = trim($_GET['q'] ?? '');

if (mb_strlen($q) < 1) {
    echo json_encode([]);
    exit;
}

$db = db();
$stmt = $db->prepare('SELECT id, name, phone FROM clients WHERE name LIKE :q OR phone LIKE :q ORDER BY name ASC LIMIT 10');
$stmt->execute([':q' => '%' . $q . '%']);

$results = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode($results, JSON_UNESCAPED_UNICODE);