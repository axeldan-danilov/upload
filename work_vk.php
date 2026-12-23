<?php
/**
 * API: получить данные работы + ссылку на пост VK
 * GET: ?id=123
 */
error_reporting(E_ERROR | E_PARSE);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config.php';

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    echo json_encode(['error' => 'Не указан ID работы']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT p.id, p.name_game, p.url_game, p.url_ico, p.nomination, p.status,
               vk.vk_post_id, vk.vk_owner_id
        FROM pw_project p
        LEFT JOIN vk_publications vk ON vk.work_id = p.id
        WHERE p.id = ? AND p.status = 'approved'
    ");
    $stmt->execute([$id]);
    $work = $stmt->fetch();
    
    if (!$work) {
        echo json_encode(['error' => 'Работа не найдена']);
        exit;
    }
    
    $vk_post_url = null;
    if (!empty($work['vk_post_id']) && !empty($work['vk_owner_id'])) {
        $vk_post_url = "https://vk.com/wall{$work['vk_owner_id']}_{$work['vk_post_id']}";
    }
    
    echo json_encode([
        'success' => true,
        'work' => [
            'id' => $work['id'],
            'name' => $work['name_game'],
            'url' => $work['url_game'],
            'icon' => $work['url_ico'],
            'nomination' => $work['nomination'],
            'vk_post_url' => $vk_post_url,
            'vk_post_id' => $work['vk_post_id']
        ]
    ]);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
}