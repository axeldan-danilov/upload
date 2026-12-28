<?php
/**
 * API: получить количество лайков поста VK для работы
 * GET: ?work_id=123
 * Кэширует результат на 5 минут в таблице vk_likes_cache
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

$work_id = (int)($_GET['work_id'] ?? 0);
if ($work_id <= 0) {
    echo json_encode(['error' => 'Не указан work_id']);
    exit;
}

// Проверяем кэш (5 минут)
try {
    $stmt = $pdo->prepare("
        SELECT likes_count, updated_at 
        FROM vk_likes_cache 
        WHERE work_id = ? AND updated_at > NOW() - INTERVAL 5 MINUTE
    ");
    $stmt->execute([$work_id]);
    $cached = $stmt->fetch();
    
    if ($cached) {
        echo json_encode([
            'success' => true,
            'likes' => (int)$cached['likes_count'],
            'cached' => true,
            'updated_at' => $cached['updated_at']
        ]);
        exit;
    }
} catch (Throwable $e) {
    // Таблицы ещё нет — создадим ниже
}

// Получаем ID поста VK
$stmt = $pdo->prepare("SELECT vk_post_id, vk_owner_id FROM vk_publications WHERE work_id = ?");
$stmt->execute([$work_id]);
$pub = $stmt->fetch();

if (!$pub || !$pub['vk_post_id']) {
    echo json_encode(['success' => true, 'likes' => 0, 'cached' => false]);
    exit;
}

// Запрос к VK API
$url = 'https://api.vk.com/method/wall.getById';
$params = http_build_query([
    'posts' => "{$pub['vk_owner_id']}_{$pub['vk_post_id']}",
    'extended' => 0,
    'access_token' => VK_ACCESS_TOKEN,
    'v' => '5.131'
]);

$ch = curl_init($url . '?' . $params);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_TIMEOUT => 10,
]);
$response = curl_exec($ch);
curl_close($ch);

$decoded = json_decode($response, true);
$likes = 0;

if (isset($decoded['response'][0]['likes']['count'])) {
    $likes = (int)$decoded['response'][0]['likes']['count'];
}

// Создаём таблицу кэша, если её нет
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS vk_likes_cache (
            work_id INT PRIMARY KEY,
            likes_count INT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) {
    error_log('vk_likes_cache create error: ' . $e->getMessage());
}

// Сохраняем в кэш
try {
    $pdo->prepare("
        INSERT INTO vk_likes_cache (work_id, likes_count)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE likes_count = VALUES(likes_count), updated_at = NOW()
    ")->execute([$work_id, $likes]);
} catch (Throwable $e) {
    error_log('vk_likes_cache insert error: ' . $e->getMessage());
}

echo json_encode([
    'success' => true,
    'likes' => $likes,
    'cached' => false
]);