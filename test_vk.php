<?php
/**
 * Пошаговая диагностика VK API
 * Откройте: http://localhost1/upload/test_vk.php
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
ob_start();

echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>VK API Test</title>';
echo '<style>body{font-family:Arial,sans-serif;max-width:900px;margin:40px auto;padding:0 20px;line-height:1.6;}';
echo '.ok{color:#28a745;font-weight:bold;} .fail{color:#dc3545;font-weight:bold;} .warn{color:#f0a500;font-weight:bold;}';
echo '.step{border:1px solid #e0e0e0;border-radius:8px;padding:15px 20px;margin-bottom:15px;background:#f8f9fa;}';
echo '.step h3{margin:0 0 10px;font-size:1.1em;} .step pre{background:#fff;padding:10px;border-radius:6px;overflow-x:auto;font-size:0.9em;}';
echo '.step code{background:#fff;padding:2px 6px;border-radius:4px;font-size:0.9em;}</style></head><body>';
echo '<h1>🧪 Диагностика VK API</h1>';

$all_ok = true;
$step = 0;

function step($title) {
    global $step;
    $step++;
    echo '<div class="step"><h3>Шаг ' . $step . ': ' . $title . '</h3>';
}

function end_step() {
    echo '</div>';
}

function ok($text) { echo '<p class="ok">✅ ' . htmlspecialchars($text) . '</p>'; }
function fail($text) { echo '<p class="fail">❌ ' . htmlspecialchars($text) . '</p>'; global $all_ok; $all_ok = false; }
function warn($text) { echo '<p class="warn">⚠️ ' . htmlspecialchars($text) . '</p>'; }
function info($text) { echo '<p>ℹ️ ' . htmlspecialchars($text) . '</p>'; }
function dump($data) { echo '<pre>' . htmlspecialchars(print_r($data, true)) . '</pre>'; }

// ===== ШАГ 1: Файл vk_publisher.php =====
step('Файл vk_publisher.php существует');
if (file_exists(__DIR__ . '/vk_publisher.php')) {
    ok('Файл vk_publisher.php найден');
    info('Размер: ' . filesize(__DIR__ . '/vk_publisher.php') . ' байт');
} else {
    fail('Файл vk_publisher.php НЕ НАЙДЕН! Создайте его.');
}
end_step();

// ===== ШАГ 2: Подключение config.php =====
step('Подключение config.php');
try {
    require_once __DIR__ . '/config.php';
    ok('config.php подключён успешно');
} catch (Throwable $e) {
    fail('Ошибка подключения config.php: ' . $e->getMessage());
    end_step();
    echo '<h2 style="color:red;">Дальнейшие проверки невозможны</h2></body></html>';
    exit;
}
end_step();

// ===== ШАГ 3: VK-константы =====
step('VK-константы в config.php');
$has_group_id = defined('VK_GROUP_ID') && VK_GROUP_ID !== '';
$has_token = defined('VK_ACCESS_TOKEN') && VK_ACCESS_TOKEN !== '';

if ($has_group_id) {
    ok('VK_GROUP_ID = ' . VK_GROUP_ID);
} else {
    fail('VK_GROUP_ID не определён или пуст');
    info('Добавьте в upload/.env строку: VK_GROUP_ID=212762429');
}

if ($has_token) {
    $masked = substr(VK_ACCESS_TOKEN, 0, 15) . '...' . substr(VK_ACCESS_TOKEN, -5);
    ok('VK_ACCESS_TOKEN = ' . $masked);
    info('Длина токена: ' . strlen(VK_ACCESS_TOKEN) . ' символов (должно быть ~85+)');
} else {
    fail('VK_ACCESS_TOKEN не определён или пуст');
    info('Добавьте в upload/.env строку: VK_ACCESS_TOKEN=vk1.a.xxx...');
}
end_step();

// ===== ШАГ 4: Проверка .env =====
step('Содержимое upload/.env (VK-строки)');
$env_path = __DIR__ . '/.env';
if (file_exists($env_path)) {
    $lines = file($env_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $vk_lines = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (stripos($line, 'VK_') === 0 || stripos($line, 'DB_') === 0) {
            $vk_lines[] = $line;
        }
    }
    if (!empty($vk_lines)) {
        dump($vk_lines);
    } else {
        warn('В .env нет строк VK_* или DB_*');
    }
} else {
    fail('.env не найден');
}
end_step();

// ===== ШАГ 5: Проверка cURL =====
step('PHP cURL доступен');
if (extension_loaded('curl')) {
    ok('Расширение cURL загружено');
    info('Версия: ' . curl_version()['version']);
} else {
    fail('Расширение cURL НЕ загружено! Включите в php.ini: extension=curl');
}
end_step();

// ===== ШАГ 6: Прямой запрос к VK API (без токена) =====
step('Соединение с api.vk.com (без токена)');
$ch = curl_init('https://api.vk.com/method/wall.get?owner_id=-212762429&count=1&v=5.131');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
    CURLOPT_VERBOSE => true,
    CURLOPT_STDERR => fopen('php://temp', 'w+'),
]);
$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
$curl_errno = curl_errno($ch);
curl_close($ch);

if ($http_code === 200) {
    ok("HTTP {$http_code} — соединение с VK работает");
    $decoded = json_decode($response, true);
    if (isset($decoded['error'])) {
        info('VK вернул ошибку (это нормально без токена): ' . $decoded['error']['error_msg']);
    }
} else {
    fail("HTTP {$http_code}, cURL errno={$curl_errno}, error={$curl_error}");
    if ($curl_errno === 60) {
        warn('Ошибка SSL сертификата. Скачайте cacert.pem и добавьте в php.ini: curl.cainfo = "путь/cacert.pem"');
    } elseif ($curl_errno === 7) {
        warn('Не удалось подключиться. Проверьте интернет/файрвол.');
    } elseif ($curl_errno === 28) {
        warn('Таймаут соединения. Попробуйте позже.');
    }
}
end_step();

// ===== ШАГ 7: Проверка токена через wall.get =====
step('Проверка токена через wall.get');
if (!$has_token) {
    fail('Токен не задан, проверка невозможна');
} else {
    $url = 'https://api.vk.com/method/wall.get?owner_id=-' . VK_GROUP_ID . '&count=1&access_token=' . VK_ACCESS_TOKEN . '&v=5.131';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);
    
    if ($http_code !== 200) {
        fail("HTTP {$http_code}: {$curl_error}");
    } else {
        $decoded = json_decode($response, true);
        if (isset($decoded['response'])) {
            ok('Токен РАБОЧИЙ! wall.get вернул данные');
            $count = $decoded['response']['count'] ?? 0;
            info("Всего постов на стене: {$count}");
            if (!empty($decoded['response']['items'])) {
                $last = $decoded['response']['items'][0];
                info('Последний пост: ID=' . $last['id'] . ', текст=' . mb_substr($last['text'] ?? '', 0, 60));
            }
        } elseif (isset($decoded['error'])) {
            $err = $decoded['error'];
            fail("VK error #{$err['error_code']}: {$err['error_msg']}");
            if ($err['error_code'] === 5) {
                info('Ошибка 5: User authorization failed — токен неверный или отозван');
            } elseif ($err['error_code'] === 7) {
                info('Ошибка 7: Permission to perform this action is denied — у токена нет права wall');
            } elseif ($err['error_code'] === 15) {
                info('Ошибка 15: Access denied — токен не имеет доступа к этой группе');
            } elseif ($err['error_code'] === 214) {
                info('Ошибка 214: Access to wall denied — стена группы закрыта для записи');
            }
        } else {
            warn('Неожиданный ответ VK:');
            dump($decoded);
        }
    }
}
end_step();

// ===== ШАГ 8: Проверка прав на публикацию (wall.post в режиме "тест") =====
step('Проверка прав на публикацию (тестовый пост)');
if (!$has_token) {
    fail('Токен не задан');
} else {
    $test_message = '[Тест] Проверка API ' . date('H:i:s') . ' — этот пост будет удалён автоматически';
    $url = 'https://api.vk.com/method/wall.post';
    $params = http_build_query([
        'owner_id' => - (int)VK_GROUP_ID,
        'message' => $test_message,
        'access_token' => VK_ACCESS_TOKEN,
        'v' => '5.131',
    ]);
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $params,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);
    
    if ($http_code !== 200) {
        fail("HTTP {$http_code}: {$curl_error}");
    } else {
        $decoded = json_decode($response, true);
        if (isset($decoded['response']['post_id'])) {
            $post_id = $decoded['response']['post_id'];
            ok("Пост СОЗДАН! ID поста: {$post_id}");
            info("Ссылка: https://vk.com/wall-" . VK_GROUP_ID . "_{$post_id}");
            
            // Автоматически удаляем тестовый пост
            $url_del = 'https://api.vk.com/method/wall.delete';
            $params_del = http_build_query([
                'owner_id' => - (int)VK_GROUP_ID,
                'post_id' => $post_id,
                'access_token' => VK_ACCESS_TOKEN,
                'v' => '5.131',
            ]);
            $ch = curl_init($url_del);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $params_del,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $del_response = curl_exec($ch);
            curl_close($ch);
            $del_decoded = json_decode($del_response, true);
            
            if (isset($del_decoded['response']) && $del_decoded['response'] === 1) {
                ok("Тестовый пост УДАЛЁН (ID {$post_id}) — проверка завершена");
            } else {
                warn("Не удалось удалить тестовый пост. Удалите вручную: https://vk.com/wall-" . VK_GROUP_ID . "_{$post_id}");
            }
        } elseif (isset($decoded['error'])) {
            $err = $decoded['error'];
            fail("wall.post error #{$err['error_code']}: {$err['error_msg']}");
            if ($err['error_code'] === 7) {
                info('Ошибка 7: у токена НЕТ ПРАВА wall. Пересоздайте ключ с правом "wall"');
            } elseif ($err['error_code'] === 214) {
                info('Ошибка 214: стена группы закрыта. Откройте: Управление → Разделы → Стена → "Открытая" или "Ограниченная"');
            } elseif ($err['error_code'] === 15) {
                info('Ошибка 15: токен не имеет доступа к этой группе. Проверьте, что токен создан именно для группы ' . VK_GROUP_ID);
            }
        } else {
            warn('Неожиданный ответ:');
            dump($decoded);
        }
    }
}
end_step();

// ===== ШАГ 9: Проверка таблицы vk_publications =====
step('Таблица vk_publications в БД');
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'vk_publications'");
    if ($stmt->fetch()) {
        ok('Таблица vk_publications существует');
        $stmt = $pdo->query("SELECT COUNT(*) FROM vk_publications");
        $count = $stmt->fetchColumn();
        info("Записей в таблице: {$count}");
    } else {
        fail('Таблица vk_publications НЕ СУЩЕСТВУЕТ');
        info('Создайте таблицу:');
        echo '<pre>CREATE TABLE IF NOT EXISTS `vk_publications` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `work_id` INT NOT NULL,
  `vk_post_id` BIGINT NOT NULL,
  `vk_owner_id` INT NOT NULL,
  `published_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `idx_work` (`work_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;</pre>';
    }
} catch (Throwable $e) {
    fail('Ошибка БД: ' . $e->getMessage());
}
end_step();

// ===== ИТОГ =====
echo '<div class="step" style="background:' . ($all_ok ? '#d4edda' : '#f8d7da') . ';border-color:' . ($all_ok ? '#28a745' : '#dc3545') . '">';
echo '<h3>📊 ИТОГ</h3>';
if ($all_ok) {
    echo '<p class="ok">Все проверки пройдены! VK API работает корректно.</p>';
    echo '<p>Теперь можно публиковать работы из админ-панели.</p>';
} else {
    echo '<p class="fail">Есть проблемы. Исправьте ошибки выше и повторите проверку.</p>';
}
echo '</div>';

echo '</body></html>';