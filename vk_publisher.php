<?php
/**
 * Публикация и редактирование постов в группе ВКонтакте
 * 
 * Формат поста:
 *   - Номинация и тема конкурса
 *   - Название работы (выделено 🔹)
 *   - Автор, школа, руководитель
 *   - Описание
 *   - Ссылка на работу (одна ссылка для корректного превью VK)
 *   - Хештеги
 * 
 * При удалении работы пост РЕДАКТИРУЕТСЯ (wall.edit):
 *   добавляется пометка «❌ Удалено» и дата.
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

// Дефолтная иконка для постов VK (если у работы нет своей)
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
        $text = $this->buildPostText($work, 'published');

        // Прикрепляем картинку (3 уровня fallback)
        $attachment = $this->attachIcon($work);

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
     * Прикрепить иконку к посту (3 уровня fallback)
     * @return string attachment строка или пустая строка
     */
    private function attachIcon($work) {
        $icon_url = null;
        $source = 'none';

        // Попытка 1: иконка из БД (url_ico)
        if (!empty($work['url_ico']) && strpos($work['url_ico'], 'http') === 0) {
            $icon_url = $work['url_ico'];
            $source = 'url_ico';
        }

        // Попытка 2: найти картинку в папке работы на GitHub
        if (!$icon_url && !empty($work['directory_name'])) {
            $fallback = $this->findIconInDirectory($work['directory_name']);
            if ($fallback) {
                $icon_url = $fallback;
                $source = 'directory';
            }
        }

        // Попытка 3: дефолтная иконка конкурса
        if (!$icon_url && VK_DEFAULT_ICON) {
            $icon_url = VK_DEFAULT_ICON;
            $source = 'default';
        }

        if (!$icon_url) {
            error_log("VK NO ICON for work #{$work['id']} — post will be text-only");
            return '';
        }

        $photo = $this->uploadPhoto($icon_url);
        if ($photo) {
            error_log("VK icon attached [{$source}] for work #{$work['id']}: {$icon_url}");
            return "photo{$photo['owner_id']}_{$photo['id']}";
        }

        error_log("VK icon FAILED [{$source}] for work #{$work['id']}: {$icon_url}");
        return '';
    }

    /**
     * Найти первую картинку в папке работы на GitHub
     * Использует GitHub Contents API
     */
    private function findIconInDirectory($directory_name) {
        try {
            $parts = explode('/', GITHUB_REPO);
            $username = $parts[0];
            $repo_name = $parts[1];
            $api_url = "https://api.github.com/repos/{$username}/{$repo_name}/contents/{$directory_name}";

            $ch = curl_init($api_url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT => 'PWeb-VKBot/1.0',
                CURLOPT_HTTPHEADER => [
                    'Accept: application/vnd.github.v3+json',
                    'Authorization: token ' . GITHUB_TOKEN,
                ],
            ]);
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($http_code !== 200) {
                error_log("GitHub API error for {$directory_name}: HTTP {$http_code}");
                return null;
            }

            $files = json_decode($response, true);
            if (!is_array($files)) return null;

            $img_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $preferred = null;  // файлы с именем ico.*
            $fallback = null;   // первая картинка

            foreach ($files as $f) {
                if (($f['type'] ?? '') !== 'file') continue;
                $name = $f['name'] ?? '';
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (!in_array($ext, $img_exts)) continue;

                $base = strtolower(pathinfo($name, PATHINFO_FILENAME));
                if ($base === 'ico' && $preferred === null) {
                    $preferred = $f['download_url'];
                }
                if ($fallback === null) {
                    $fallback = $f['download_url'];
                }
            }

            $chosen = $preferred ?? $fallback;
            if ($chosen) {
                error_log("findIconInDirectory found: {$chosen}");
            }
            return $chosen;
        } catch (Throwable $e) {
            error_log('findIconInDirectory error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Пометить пост как удалённый (редактирование существующего поста)
     * Добавляет в конец текста пометку «❌ Удалено» с датой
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

            // 1. Получаем текущий текст поста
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

            // 2. Проверяем, не помечен ли уже как удалённый
            if (mb_strpos($original_text, '❌ Удалено') !== false) {
                return ['success' => true, 'error' => 'Пост уже помечен как удалённый'];
            }

            // 3. Добавляем пометку об удалении
            $deletion_mark = "\n\n━━━━━━━━━━━━━━━━━━━━\n❌ Удалено " . date('d.m.Y H:i');
            $new_text = $original_text . $deletion_mark;

            // 4. Редактируем пост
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

    /**
     * Обработать удаление работы: пометить пост как удалённый
     */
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

            // Редактируем пост, добавляя пометку «Удалено»
            $result = $this->markPostAsDeleted($work_id);

            if ($result['success']) {
                return ['success' => true];
            }

            return $result;
        } catch (Throwable $e) {
            error_log('VK delete error: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Сформировать текст поста (НОВЫЙ ФОРМАТ)
     * 
     * Пример:
     * Номинация: Сайт на конструкторе
     * Тема: Сказки народов мира: оживи историю
     * 
     * 🔹🔹🔹 День Спасибо 🔹🔹🔹
     * 
     * 👤 Новоселов Даниил Антонович
     * 🏫 МАОУ ДО «Технополис»
     * 👨‍🏫 Руководитель: Гартунг Валерия Владимировна
     * 
     * 📝 Интерактивная страница...
     * 
     * 🔗 https://novoselovdaniil.tilda.ws/novdaniel
     * 
     * #ПланетаWeb #Конкурс #ВебДизайн
     */
    private function buildPostText($work, $status = 'published') {
        $fio = fio_parse($work['FIO_game'] ?? '');
        $participants = $fio['participants'] ?: 'Неизвестный автор';
        $school = $fio['school'] ?? '';
        $teacher = $fio['teacher'] ?? '';

        // Маппинг номинаций (без эмодзи)
        $nomination_labels = [
            'site' => 'Сайт',
            'drawing' => 'Рисунок сайта',
            'constructor' => 'Сайт на конструкторе'
        ];
        $nom_label = $nomination_labels[$work['nomination'] ?? 'site'] ?? 'Работа';

        // Тема конкурса из константы
        $theme = defined('CONTEST_THEME') ? CONTEST_THEME : 'Тема конкурса';

        // Формируем текст поста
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

        // ОДНА ссылка на работу (для корректного превью VK)
        $text .= "\n🔗 {$work['url_game']}\n";
        
        // Хештеги
        $text .= "\n#ПланетаWeb #Конкурс #ВебДизайн";

        return $text;
    }

    /**
     * Загрузить картинку на сервер VK
     */
    private function uploadPhoto($image_url) {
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

        $mime = 'image/jpeg';
        if (stripos($content_type, 'png') !== false) $mime = 'image/png';
        elseif (stripos($content_type, 'gif') !== false) $mime = 'image/gif';
        elseif (stripos($content_type, 'webp') !== false) $mime = 'image/webp';
        $ext = 'jpg';
        if ($mime === 'image/png') $ext = 'png';
        elseif ($mime === 'image/gif') $ext = 'gif';
        elseif ($mime === 'image/webp') $ext = 'webp';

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