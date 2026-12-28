<?php
/**
 * Публикация и редактирование постов в группе ВКонтакте
 * 
 * ВАЖНО: НЕ использует attachIcon/uploadPhoto — сервисный ключ VK
 * не имеет прав на загрузку фото (error #27).
 * 
 * Формат поста:
 *   Номинация: ...
 *   Тема: ...
 *   🔹🔹🔹 Название 🔹🔹🔹
 *   👤 Автор / 🏫 Школа / 👨‍🏫 Руководитель
 *   📝 Описание
 *   🔗 Ссылка на работу
 *   #ПланетаWeb #Конкурс #ВебДизайн
 */

if (!defined('VK_GROUP_ID') || !defined('VK_ACCESS_TOKEN')) {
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

if (!defined('VK_DEFAULT_ICON')) {
    define('VK_DEFAULT_ICON', '');
}

class VKPublisher {
    private $token;
    private $group_id;
    private $api_version = '5.131';

    public function __construct() {
        $this->token = VK_ACCESS_TOKEN;
        $this->group_id = (int)VK_GROUP_ID;
    }

    public function isConfigured() {
        return !empty($this->token) && $this->group_id > 0;
    }

    /**
     * Опубликовать работу на стене группы.
     * БЕЗ attachments — сервисный ключ не имеет прав на загрузку фото.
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
        $text = $this->buildPostText($work, 'published');

        // Публикуем пост БЕЗ attachments
        $url = 'https://api.vk.com/method/wall.post';
        $params = [
            'owner_id' => - $this->group_id,
            'message' => $text,
            'from_group' => 1,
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
     * Пометить пост как удалённый (редактирование существующего поста)
     */
    public function markPostAsDeleted($work_id) {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'VK не настроен'];
        }

        global $pdo;
        try {
            $stmt = $pdo->prepare("SELECT vk_post_id FROM vk_publications WHERE work_id = ?");
            $stmt->execute([$work_id]);
            $pub = $stmt->fetch();

            if (!$pub) {
                return ['success' => true, 'error' => 'Пост в VK не найден (работа не публиковалась)'];
            }

            $url = 'https://api.vk.com/method/wall.getById';
            $params = [
                'posts' => "-{$this->group_id}_{$pub['vk_post_id']}",
                'extended' => 0,
                'access_token' => $this->token,
                'v' => $this->api_version,
            ];

            $response = $this->apiCall($url, $params);

            if (!$response || empty($response[0]['text'])) {
                return ['success' => false, 'error' => 'Не удалось получить текст поста (wall.getById)'];
            }

            $original_text = $response[0]['text'];

            if (mb_strpos($original_text, '❌ Удалено') !== false) {
                return ['success' => true, 'error' => 'Пост уже помечен как удалённый'];
            }

            $deletion_mark = "\n\n━━━━━━━━━━━━━━━━━━━━\n❌ Удалено " . date('d.m.Y H:i');
            $new_text = $original_text . $deletion_mark;

            $url = 'https://api.vk.com/method/wall.edit';
            $params = [
                'owner_id' => - $this->group_id,
                'post_id' => $pub['vk_post_id'],
                'message' => $new_text,
                'access_token' => $this->token,
                'v' => $this->api_version,
            ];

            $response = $this->apiCall($url, $params);

            if ($response) {
                $pdo->prepare("UPDATE vk_publications SET deleted_at = NOW() WHERE work_id = ?")
                    ->execute([$work_id]);
                error_log("VK post #{$pub['vk_post_id']} marked as deleted for work #{$work_id}");
                return ['success' => true];
            }

            return ['success' => false, 'error' => 'wall.edit не удался (проверьте права токена)'];
        } catch (Throwable $e) {
            error_log('VK mark deleted error: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function deletePostByWorkId($work_id) {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'VK не настроен'];
        }

        global $pdo;
        try {
            $stmt = $pdo->prepare("SELECT vk_post_id FROM vk_publications WHERE work_id = ?");
            $stmt->execute([$work_id]);
            $pub = $stmt->fetch();

            if (!$pub) {
                return ['success' => true, 'error' => 'Пост в VK не найден'];
            }

            return $this->markPostAsDeleted($work_id);
        } catch (Throwable $e) {
            error_log('VK delete error: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Сформировать текст поста
     */
    private function buildPostText($work, $status = 'published') {
        $fio = fio_parse($work['FIO_game'] ?? '');
        $participants = $fio['participants'] ?: 'Неизвестный автор';
        $school = $fio['school'] ?? '';
        $teacher = $fio['teacher'] ?? '';

        $nomination_labels = [
            'site' => 'Сайт',
            'drawing' => 'Рисунок сайта',
            'constructor' => 'Сайт на конструкторе'
        ];
        $nom_label = $nomination_labels[$work['nomination'] ?? 'site'] ?? 'Работа';

        $theme = defined('CONTEST_THEME') ? CONTEST_THEME : 'Тема конкурса';

        $text = "Номинация: {$nom_label}\n";
        $text .= "Тема: {$theme}\n\n";
        $text .= "🔹🔹🔹 {$work['name_game']} 🔹🔹🔹\n\n";
        $text .= "👤 {$participants}\n";
        if (!empty($school)) $text .= "🏫 {$school}\n";
        if (!empty($teacher)) $text .= "👨‍🏫 Руководитель: {$teacher}\n";

        if (!empty($work['goal_game'])) {
            $desc = mb_substr(strip_tags($work['goal_game']), 0, 250);
            $text .= "\n📝 {$desc}" . (mb_strlen(strip_tags($work['goal_game'])) > 250 ? '...' : '') . "\n";
        }

        $text .= "\n🔗 {$work['url_game']}\n";
        $text .= "\n#ПланетаWeb #Конкурс #ВебДизайн";

        return $text;
    }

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