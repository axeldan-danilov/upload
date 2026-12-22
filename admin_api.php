<?php
session_start();
require_once 'config.php';
require_once 'csrf.php';

header('Content-Type: application/json; charset=utf-8');

$user_id = getUserId();
if (!$user_id || !isAdmin()) {
    echo json_encode(['success' => false, 'error' => 'Доступ запрещён']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? '';

if ($action === 'mark_read') {
    $tid = (int)($input['user_id'] ?? 0);
    if ($tid > 0) {
        $pdo->prepare("UPDATE admin_messages SET status='handled' WHERE user_id=? AND is_admin=0 AND status='new'")
            ->execute([$tid]);
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Неверный user_id']);
    }
    exit;
}

echo json_encode(['success' => false, 'error' => 'Неизвестное действие']);