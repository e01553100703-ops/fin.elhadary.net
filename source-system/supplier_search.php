<?php
require_once __DIR__ . '/includes/auth.php';
require_login();

$db = db();
$q = trim($_GET['q'] ?? '');
$results = [];

if ($q !== '') {
    $stmt = $db->prepare('SELECT id, name, phone, email FROM suppliers WHERE name LIKE :q OR phone LIKE :q ORDER BY name ASC LIMIT 20');
    $like = '%' . $q . '%';
    $stmt->execute([':q' => $like]);
    $rows = $stmt->fetchAll();
    foreach ($rows as $r) {
        $results[] = [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'phone' => $r['phone'],
            'email' => $r['email']
        ];
    }
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($results, JSON_UNESCAPED_UNICODE);
