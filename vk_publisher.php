<?php
/**
 * Публикация и удаление постов в группе ВКонтакте
 * 
 * Методы:
 *   - isConfigured() — проверка настроек
 *   - publishWork($work) — публикация работы на стене группы
 *   - deletePostByWorkId($work_id) — удаление поста при удалении работы
 * 
 * Зависимости: config.php (константы VK_GROUP_ID, VK_ACCESS_TOKEN),
 *              pdo (таблица vk_publications), fio_helper.php
 */

if (!defined('VK_GROUP_ID') || !defined('VK_ACCESS_TOKEN')) {
    // Если константы не определены — пробуем прочитать из .env напрямую
    $env_path = __DIR__ . '/.env';
    if (is_file($env_path)) {
        foreach (file($env_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (strpos($line, '=') === false) continue;
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if (strlen($value) >= 2 && (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))) {
                $value = substr($value, 1, -1);
            }
            if (!defined($key)) define($key, $value);
        }
    }
    if (!defined('VK_GROUP_ID')) define('VK_GROUP_ID', '');
    if (!defined('VK_ACCESS_TOKEN')) define('VK_ACCESS_TOKEN', '');
}

require_once __DIR__ . '/fio_helper.php';

class VKPublisher {
    private $token;
    private $group_id;
    private $api_version = '5.131';
    
    public function __construct() {
        $this->token = VK_ACCESS_TOKEN;
        $this->group_id = (int)VK_GROUP_ID;
    }
    
    /**
     * Проверка, настроен ли VK
     */
    public function isConfigured() {
        return !empty($this->token) && $this->group_id > 0;
    }
    
    /**
     * Опубликовать работу на стене группы
     * @param array $work Данные работы из БД
     * @return array ['success' => bool, 'post_id' => int|null, 'error' => string]
     */
    public function publishWork($work) {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'VK не настроен (пустой токен или ID группы)'];
        }
        
        global $pdo;
        
        // Проверяем, не опубликована ли уже
        try {
            $stmt = $pdo->prepare("SELECT vk_post_id FROM vk_publications WHERE work_id = ?");
            $stmt->execute([$work['id']]);
            if ($stmt->fetchColumn()) {
                return ['success' => false, 'error' => 'Работа уже опубликована в VK'];
            }
        } catch (Throwable $e) {
            error_log('VK check publication error: ' . $e->getMessage());
        }
        
        // Формируем текст поста
        $fio = fio_parse($work['FIO_game'] ?? '');
        $participants = $fio['participants'] ?: 'Неизвестный автор';
        $school = $fio['school'] ?? '';
        $teacher = $fio['teacher'] ?? '';
        
        $nomination_labels = [
            'site' => '🌐 Сайт',
            'drawing' => '🎨 Рисунок сайта',
            'constructor' => '🛠️ Сайт на конструкторе'
        ];
        $nom_label = $nomination_labels[$work['nomination'] ?? 'site'] ?? 'Работа';
        
        $text = "🏆 {$nom_label} конкурса «Планета Web»\n\n";
        $text .= "📌 {$work['name_game']}\n\n";
        $text .= "👤 {$participants}\n";
        if (!empty($school)) $text .= "🏫 {$school}\n";
        if (!empty($teacher)) $text .= "👨‍🏫 Руководитель: {$teacher}\n";
        
        if (!empty($work['goal_game'])) {
            $desc = mb_substr(strip_tags($work['goal_game']), 0, 250);
            $text .= "\n📝 {$desc}" . (mb_strlen(strip_tags($work['goal_game'])) > 250 ? '...' : '') . "\n";
        }
        
        $text .= "\n🔗 Смотреть работу: {$work['url_game']}\n";
        $text .= "\n#ПланетаWeb #Конкурс #WebDesign #СказкиНародовМира";
        
        // Прикрепляем картинку (если есть url_ico)
        $attachment = '';
        if (!empty($work['url_ico']) && strpos($work['url_ico'], 'http') === 0) {
            $photo = $this->uploadPhoto($work['url_ico']);
            if ($photo) {
                $attachment = "photo{$photo['owner_id']}_{$photo['id']}";
            }
        }
        
        // Публикуем пост
        $url = 'https://api.vk.com/method/wall.post';
        $params = [
            'owner_id' => - $this->group_id,
            'message' => $text,
            'from_group' => 1,
            'attachments' => $attachment,
            'access_token' => $this->token,
            'v' => $this->api_version,
        ];
        
        $response = $this->apiCall($url, $params);
        
        if ($response && isset($response['post_id'])) {
            $this->savePublication($work['id'], $response['post_id']);
            error_log("VK published work #{$work['id']} → post #{$response['post_id']}");
            return ['success' => true, 'post_id' => $response['post_id']];
        }
        
        $error_msg = $response['error']['error_msg'] ?? 'Неизвестная ошибка VK API';
        error_log("VK publish failed work #{$work['id']}: {$error_msg}");
        return ['success' => false, 'error' => $error_msg];
    }
    
    /**
     * Удалить пост VK, связанный с работой
     * @param int $work_id ID работы
     * @return array ['success' => bool, 'error' => string]
     */
    public function deletePostByWorkId($work_id) {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'VK не настроен'];
        }
        
        global $pdo;
        try {
            $stmt = $pdo->prepare("SELECT vk_post_id, vk_owner_id FROM vk_publications WHERE work_id = ?");
            $stmt->execute([$work_id]);
            $pub = $stmt->fetch();
            
            if (!$pub) {
                return ['success' => true, 'error' => 'Пост не найден (возможно, уже удалён)'];
            }
            
            $url = 'https://api.vk.com/method/wall.delete';
            $params = [
                'owner_id' => $pub['vk_owner_id'],
                'post_id' => $pub['vk_post_id'],
                'access_token' => $this->token,
                'v' => $this->api_version,
            ];
            
            $response = $this->apiCall($url, $params);
            
            // Убираем запись из БД независимо от ответа (пост мог быть удалён вручную)
            $pdo->prepare("DELETE FROM vk_publications WHERE work_id = ?")->execute([$work_id]);
            
            if ($response) {
                error_log("VK deleted post for work #{$work_id}");
                return ['success' => true];
            }
            
            return ['success' => true, 'error' => 'Пост удалён из БД (VK API не ответил)'];
        } catch (Throwable $e) {
            error_log('VK delete error: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    /**
     * Загрузить картинку на сервер VK (для прикрепления к посту)
     */
    private function uploadPhoto($image_url) {
        // 1. Получаем адрес для загрузки
        $url = 'https://api.vk.com/method/photos.getWallUploadServer';
        $params = [
            'group_id' => $this->group_id,
            'access_token' => $this->token,
            'v' => $this->api_version,
        ];
        $server_data = $this->apiCall($url, $params);
        if (!$server_data || !isset($server_data['upload_url'])) {
            error_log('VK getWallUploadServer failed');
            return null;
        }
        
        // 2. Скачиваем картинку
        $ch = curl_init($image_url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'PWeb-VKBot/1.0',
        ]);
        $image_content = curl_exec($ch);
        $content_type = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        
        if ($image_content === false || strlen($image_content) < 100) {
            error_log('VK download image failed: ' . $image_url);
            return null;
        }
        
        // Определяем MIME
        $mime = 'image/jpeg';
        if (stripos($content_type, 'png') !== false) $mime = 'image/png';
        elseif (stripos($content_type, 'gif') !== false) $mime = 'image/gif';
        elseif (stripos($content_type, 'webp') !== false) $mime = 'image/webp';
        $ext = 'jpg';
        if ($mime === 'image/png') $ext = 'png';
        elseif ($mime === 'image/gif') $ext = 'gif';
        elseif ($mime === 'image/webp') $ext = 'webp';
        
        // 3. Загружаем на сервер VK
        $tmp_file = tempnam(sys_get_temp_dir(), 'vk_img_') . '.' . $ext;
        file_put_contents($tmp_file, $image_content);
        
        $ch = curl_init($server_data['upload_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['photo' => new CURLFile($tmp_file, $mime, 'photo.' . $ext)],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT => 60,
        ]);
        $upload_response = json_decode(curl_exec($ch), true);
        curl_close($ch);
        @unlink($tmp_file);
        
        if (!$upload_response || !isset($upload_response['photo'])) {
            error_log('VK upload photo failed: ' . json_encode($upload_response));
            return null;
        }
        
        // 4. Сохраняем фото
        $url = 'https://api.vk.com/method/photos.saveWallPhoto';
        $params = [
            'group_id' => $this->group_id,
            'photo' => $upload_response['photo'],
            'server' => $upload_response['server'],
            'hash' => $upload_response['hash'],
            'access_token' => $this->token,
            'v' => $this->api_version,
        ];
        $save_response = $this->apiCall($url, $params);
        
        if ($save_response && isset($save_response[0])) {
            return $save_response[0];
        }
        return null;
    }
    
    /**
     * Сохранить связь работа↔пост в БД
     */
    private function savePublication($work_id, $post_id) {
        global $pdo;
        try {
            $pdo->prepare("
                INSERT INTO vk_publications (work_id, vk_post_id, vk_owner_id, published_at)
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE vk_post_id = VALUES(vk_post_id), published_at = NOW()
            ")->execute([$work_id, $post_id, - $this->group_id]);
        } catch (Throwable $e) {
            error_log('VK save publication error: ' . $e->getMessage());
        }
    }
    
    /**
     * Универсальный вызов VK API
     */
    private function apiCall($url, $params) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Expect:'],
        ]);
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);
        
        if ($response === false) {
            error_log("VK API cURL error: {$curl_error} (HTTP {$http_code})");
            return null;
        }
        
        $decoded = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('VK API invalid JSON: ' . substr($response, 0, 200));
            return null;
        }
        
        if (isset($decoded['error'])) {
            error_log("VK API error #{$decoded['error']['error_code']}: {$decoded['error']['error_msg']}");
            return null;
        }
        
        return $decoded['response'] ?? null;
    }
}