<?php
/**
 * Универсальный обработчик загрузки для трёх номинаций:
 * - site: загрузка файлов сайта (HTML/CSS/JS/картинки)
 * - drawing: загрузка картинок + текста → генерация index.html
 * - constructor: ссылка + скриншоты → БЕЗ index.html
 * 
 * Логика иконок (url_ico) для всех номинаций:
 * - Ищем файл ico.* в корне → если нет, первая картинка → если нет, пусто
 */

ob_start();
error_reporting(E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php_errors.log');
ini_set('max_execution_time', 600);
set_time_limit(600);

session_start();
require_once 'config.php';
require_once 'security.php';
require_once 'csrf.php';
require_once 'ratelimit.php';
require_once 'github.php';
require_once 'fio_helper.php';

function sendJson($data, $http_code = 200) {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($http_code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Валидация URL для конструктора сайтов
 * Принимает любые валидные http/https URL (включая подчёркивания в домене),
 * но отклоняет опасные схемы и локальные адреса
 */
function validateConstructorUrl($url) {
    // 1. Убираем пробелы
    $url = trim($url);
    if ($url === '') {
        return ['valid' => false, 'error' => 'Ссылка не указана'];
    }

    // 2. Если нет схемы — добавляем https://
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }

    // 3. Собственная regex-валидация (допускает подчёркивания, дефисы, цифры в hostname)
    //    Структура: схема://host[:порт]/путь?запрос#фрагмент
    $pattern = '~^https?://'
             . '(?:[a-zA-Z0-9](?:[a-zA-Z0-9_\-]*[a-zA-Z0-9])?\.)+'  // домен (разрешает _ и -)
             . '[a-zA-Z]{2,}'                                        // TLD (ru, ws, com, рф и т.д.)
             . '(?::\d{1,5})?'                                       // порт (опционально)
             . '(?:/[^\s]*)?'                                        // путь
             . '$~i';

    if (!preg_match($pattern, $url)) {
        return ['valid' => false, 'error' => 'Некорректный формат ссылки'];
    }

    // 4. Дополнительно: parse_url должен корректно разобрать
    $parsed = parse_url($url);
    if (!$parsed || empty($parsed['host'])) {
        return ['valid' => false, 'error' => 'Не удалось разобрать ссылку'];
    }

    $host = $parsed['host'];

    // 5. Домен должен содержать точку
    if (!str_contains($host, '.')) {
        return ['valid' => false, 'error' => 'Отсутствует доменное имя'];
    }

    // 6. Отклоняем локальные адреса (защита от SSRF)
    if (preg_match('/^(localhost|127\.|192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.|169\.254\.)/i', $host)) {
        return ['valid' => false, 'error' => 'Локальные адреса запрещены'];
    }

    // 7. Отклоняем IP-адреса напрямую (только домены)
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return ['valid' => false, 'error' => 'Укажите доменное имя, а не IP-адрес'];
    }

    // 8. Отклоняем опасные схемы внутри пути
    if (preg_match('/javascript:|data:|file:|vbscript:/i', $url)) {
        return ['valid' => false, 'error' => 'Запрещённая схема в URL'];
    }

    // 9. Отклоняем URL с пробелами
    if (preg_match('/\s/', $url)) {
        return ['valid' => false, 'error' => 'URL не должен содержать пробелы'];
    }

    return ['valid' => true, 'url' => $url];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(['success' => false, 'message' => 'Неверный метод запроса'], 405);
}

$temp_extract_dir = null;
$temp_upload_dir = null;

try {
    // 1. Авторизация
    $user_id = getUserId();
    if (!$user_id) sendJson(['success' => false, 'message' => 'Необходима авторизация'], 401);
    $user = getUserData($user_id);
    if (!$user) sendJson(['success' => false, 'message' => 'Пользователь не найден'], 403);

    // 2. CSRF
    if (!CSRF::validateToken($_POST['csrf_token'] ?? '')) {
        sendJson(['success' => false, 'message' => 'CSRF token недействителен'], 403);
    }

    // 3. Rate limiting
    $limiter = new RateLimiter($pdo);
    $client_id = $_SERVER['REMOTE_ADDR'];
    $attempts_count = $limiter->getAttemptsCount($client_id, 3600);
    if ($attempts_count >= MAX_UPLOADS_PER_IP_PER_HOUR) {
        sendJson(['success' => false, 'message' => 'Слишком много попыток. Попробуйте через час.'], 429);
    }
    $limiter->record($client_id);

    // 4. Обязательные поля
    $required_fields = ['participant_name', 'educational_institution', 'teacher', 'project_name', 'description'];
    foreach ($required_fields as $field) {
        if (empty(trim($_POST[$field] ?? ''))) {
            sendJson(['success' => false, 'message' => "Поле '{$field}' обязательно"], 400);
        }
    }
    $user_lvl = (int)($_POST['user_lvl'] ?? 0);
    if (!in_array($user_lvl, [1, 2, 3, 4, 5])) {
        sendJson(['success' => false, 'message' => 'Неверный уровень образования'], 400);
    }

    // 5. Номинация
    $nomination = $_POST['nomination'] ?? 'site';
    if (!in_array($nomination, ['site', 'drawing', 'constructor'])) {
        sendJson(['success' => false, 'message' => 'Неверная номинация'], 400);
    }

    // ===== ОБЩАЯ ЛОГИКА =====
    $safe_files = [];
    $temp_upload_dir = sys_get_temp_dir() . '/pweb_upload_' . bin2hex(random_bytes(8));
    $images = [];
    $constructor_url = '';

    if ($nomination === 'site') {
        // ===== НОМИНАЦИЯ: САЙТ =====
        if (empty($_FILES['files'])) {
            sendJson(['success' => false, 'message' => 'Не выбраны файлы'], 400);
        }
        $file_paths = $_POST['file_paths'] ?? [];
        $raw_files = [];
        $file_count = count($_FILES['files']['name']);
        $total_size = 0;
        for ($i = 0; $i < $file_count; $i++) {
            if ($_FILES['files']['error'][$i] === UPLOAD_ERR_OK) {
                $full_name = !empty($file_paths[$i]) ? $file_paths[$i] : $_FILES['files']['name'][$i];
                $raw_files[] = [
                    'name' => $full_name,
                    'tmp_name' => $_FILES['files']['tmp_name'][$i],
                    'size' => $_FILES['files']['size'][$i]
                ];
                $total_size += $_FILES['files']['size'][$i];
            }
        }
        if (empty($raw_files)) sendJson(['success' => false, 'message' => 'Не удалось загрузить файлы'], 400);
        if ($total_size > MAX_TOTAL_SIZE) {
            sendJson(['success' => false, 'message' => "Общий размер превышает " . (MAX_TOTAL_SIZE / 1024 / 1024) . " MB"], 400);
        }

        foreach ($raw_files as $file) {
            $original_name = $file['name'];
            $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

            if (in_array($ext, ALLOWED_ARCHIVE_EXTENSIONS)) {
                if ($file['size'] > MAX_ZIP_SIZE) {
                    sendJson(['success' => false, 'message' => "Архив '{$original_name}' слишком большой"], 400);
                }
                $temp_extract_dir = sys_get_temp_dir() . '/pweb_unzip_' . bin2hex(random_bytes(8));
                $extracted = SecurityChecker::extractZip($file['tmp_name'], $temp_extract_dir);
                foreach ($extracted as $ef) {
                    $safe_files[] = ['name' => $ef['name'], 'path' => $ef['path'], 'ext' => $ef['ext']];
                }
                continue;
            }

            $safe_name = SecurityChecker::sanitizePath($original_name);
            if (!in_array($ext, ALLOWED_EXTENSIONS)) {
                sendJson(['success' => false, 'message' => "Недопустимый тип: '{$original_name}'"], 400);
            }
            if ($file['size'] > MAX_FILE_SIZE) {
                sendJson(['success' => false, 'message' => "Файл '{$original_name}' слишком большой"], 400);
            }
            if (in_array($ext, IMAGE_EXTENSIONS)) {
                if (!SecurityChecker::verifyImageFile($file['tmp_name'], $ext)) {
                    sendJson(['success' => false, 'message' => "Файл '{$original_name}' повреждён или является программой"], 400);
                }
            }

            $dest_path = $temp_upload_dir . '/' . $safe_name;
            $dest_dir = dirname($dest_path);
            if (!is_dir($dest_dir)) mkdir($dest_dir, 0755, true);
            if (!move_uploaded_file($file['tmp_name'], $dest_path)) {
                sendJson(['success' => false, 'message' => "Не удалось сохранить '{$original_name}'"], 400);
            }
            $safe_files[] = ['name' => $safe_name, 'path' => $dest_path, 'ext' => $ext];
        }

    } elseif ($nomination === 'drawing') {
        // ===== НОМИНАЦИЯ: РИСУНОК =====
        if (empty($_FILES['images'])) {
            sendJson(['success' => false, 'message' => 'Не выбраны картинки'], 400);
        }
        if (empty($_FILES['annotation'])) {
            sendJson(['success' => false, 'message' => 'Не выбран файл аннотации'], 400);
        }

        $image_count = count($_FILES['images']['name']);
        if ($image_count < 1 || $image_count > 10) {
            sendJson(['success' => false, 'message' => 'От 1 до 10 картинок'], 400);
        }

        $total_size = 0;

        for ($i = 0; $i < $image_count; $i++) {
            if ($_FILES['images']['error'][$i] === UPLOAD_ERR_OK) {
                $original_name = $_FILES['images']['name'][$i];
                $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

                if (!in_array($ext, IMAGE_EXTENSIONS)) {
                    sendJson(['success' => false, 'message' => "Недопустимый формат: '{$original_name}'"], 400);
                }
                if ($_FILES['images']['size'][$i] > MAX_FILE_SIZE) {
                    sendJson(['success' => false, 'message' => "Картинка '{$original_name}' слишком большая"], 400);
                }

                $safe_name = SecurityChecker::sanitizeFilename($original_name);
                $dest_path = $temp_upload_dir . '/' . $safe_name;
                if (!is_dir($temp_upload_dir)) mkdir($temp_upload_dir, 0755, true);

                if (!move_uploaded_file($_FILES['images']['tmp_name'][$i], $dest_path)) {
                    sendJson(['success' => false, 'message' => "Не удалось сохранить '{$original_name}'"], 400);
                }

                if (!SecurityChecker::verifyImageFile($dest_path, $ext)) {
                    @unlink($dest_path);
                    sendJson(['success' => false, 'message' => "Картинка '{$original_name}' повреждена"], 400);
                }

                $images[] = $safe_name;
                $total_size += $_FILES['images']['size'][$i];
            }
        }

        // Аннотация
        if ($_FILES['annotation']['error'] !== UPLOAD_ERR_OK) {
            sendJson(['success' => false, 'message' => 'Не удалось загрузить аннотацию'], 400);
        }
        $annotation_ext = strtolower(pathinfo($_FILES['annotation']['name'], PATHINFO_EXTENSION));
        $allowed_doc_formats = ['txt', 'md', 'rtf', 'csv', 'doc', 'docx', 'odt', 'pdf',
                                'ppt', 'pptx', 'odp', 'xls', 'xlsx', 'ods', 'html', 'htm'];
        if (!in_array($annotation_ext, $allowed_doc_formats)) {
            sendJson(['success' => false, 'message' => "Недопустимый формат аннотации: {$annotation_ext}"], 400);
        }
        if ($_FILES['annotation']['size'] > 5 * 1024 * 1024) {
            sendJson(['success' => false, 'message' => 'Аннотация слишком большая (макс. 5 MB)'], 400);
        }

        $annotation_safe = 'annotation.' . $annotation_ext;
        $annotation_path = $temp_upload_dir . '/' . $annotation_safe;
        if (!move_uploaded_file($_FILES['annotation']['tmp_name'], $annotation_path)) {
            sendJson(['success' => false, 'message' => 'Не удалось сохранить аннотацию'], 400);
        }
        $total_size += $_FILES['annotation']['size'];

        if ($total_size > MAX_TOTAL_SIZE) {
            sendJson(['success' => false, 'message' => 'Общий размер превышает 50 MB'], 400);
        }

        // Генерация index.html через DrawingGenerator
        require_once 'drawing_generator.php';
        $generator_data = [
            'name' => $_POST['project_name'],
            'fio' => $_POST['participant_name'],
            'description' => $_POST['description'],
            'images' => $images,
            'annotation_file' => $annotation_safe,
            'year' => CONTEST_YEAR,
            'date' => date('Y-m-d'),
            'user_id' => $user_id
        ];

        $index_html = DrawingGenerator::generate($generator_data);
        $index_path = $temp_upload_dir . '/index.html';
        file_put_contents($index_path, $index_html);

        $html_errors = SecurityChecker::checkHTML($index_path);
        if (!empty($html_errors)) {
            SecurityChecker::removeDirectory($temp_upload_dir);
            sendJson(['success' => false, 'message' => "Ошибка в HTML:\n" . implode("\n", $html_errors)], 400);
        }

        $safe_files[] = ['name' => 'index.html', 'path' => $index_path, 'ext' => 'html'];
        foreach ($images as $img) {
            $ext = strtolower(pathinfo($img, PATHINFO_EXTENSION));
            $safe_files[] = ['name' => $img, 'path' => $temp_upload_dir . '/' . $img, 'ext' => $ext];
        }
        $safe_files[] = ['name' => $annotation_safe, 'path' => $annotation_path, 'ext' => $annotation_ext];

    } elseif ($nomination === 'constructor') {
        // ===== НОМИНАЦИЯ: КОНСТРУКТОР =====
        // Только ссылка + картинки (без index.html)
        
        $constructor_url = trim($_POST['constructor_url'] ?? '');
        if (empty($constructor_url)) {
            sendJson(['success' => false, 'message' => 'Укажите ссылку на сайт'], 400);
        }
        
        // Гибкая проверка URL (принимает любые домены, IDN, URL без схемы, подчёркивания)
        $url_validation = validateConstructorUrl($constructor_url);
        if (!$url_validation['valid']) {
            sendJson(['success' => false, 'message' => $url_validation['error']], 400);
        }
        $constructor_url = $url_validation['url'];

        if (empty($_FILES['images'])) {
            sendJson(['success' => false, 'message' => 'Не выбраны скриншоты'], 400);
        }

        $image_count = count($_FILES['images']['name']);
        if ($image_count < 1 || $image_count > 10) {
            sendJson(['success' => false, 'message' => 'От 1 до 10 скриншотов'], 400);
        }

        $total_size = 0;

        for ($i = 0; $i < $image_count; $i++) {
            if ($_FILES['images']['error'][$i] === UPLOAD_ERR_OK) {
                $original_name = $_FILES['images']['name'][$i];
                $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

                if (!in_array($ext, IMAGE_EXTENSIONS)) {
                    sendJson(['success' => false, 'message' => "Недопустимый формат: '{$original_name}'"], 400);
                }
                if ($_FILES['images']['size'][$i] > MAX_FILE_SIZE) {
                    sendJson(['success' => false, 'message' => "Картинка '{$original_name}' слишком большая"], 400);
                }

                $safe_name = SecurityChecker::sanitizeFilename($original_name);
                $dest_path = $temp_upload_dir . '/' . $safe_name;
                if (!is_dir($temp_upload_dir)) mkdir($temp_upload_dir, 0755, true);

                if (!move_uploaded_file($_FILES['images']['tmp_name'][$i], $dest_path)) {
                    sendJson(['success' => false, 'message' => "Не удалось сохранить '{$original_name}'"], 400);
                }

                if (!SecurityChecker::verifyImageFile($dest_path, $ext)) {
                    @unlink($dest_path);
                    sendJson(['success' => false, 'message' => "Картинка '{$original_name}' повреждена"], 400);
                }

                $images[] = $safe_name;
                $total_size += $_FILES['images']['size'][$i];
            }
        }

        if ($total_size > MAX_TOTAL_SIZE) {
            sendJson(['success' => false, 'message' => 'Общий размер превышает 50 MB'], 400);
        }

        // Для конструктора НЕ генерируем index.html
        // Картинки просто загружаются на GitHub для хранения и использования как иконка
        foreach ($images as $img) {
            $ext = strtolower(pathinfo($img, PATHINFO_EXTENSION));
            $safe_files[] = ['name' => $img, 'path' => $temp_upload_dir . '/' . $img, 'ext' => $ext];
        }
    }

    // ===== ПРОВЕРКА БЕЗОПАСНОСТИ (только для site и drawing) =====
    if ($nomination !== 'constructor') {
        $all_errors = [];
        foreach ($safe_files as $file) {
            if ($file['ext'] === 'html') {
                $errors = SecurityChecker::checkHTML($file['path']);
                foreach ($errors as $e) {
                    $all_errors[] = "Файл '{$file['name']}': {$e}";
                }
            } elseif ($file['ext'] === 'js') {
                $errors = SecurityChecker::checkJS($file['path']);
                foreach ($errors as $e) {
                    $all_errors[] = "Файл '{$file['name']}': {$e}";
                }
            }
        }
        if (!empty($all_errors)) {
            if ($temp_extract_dir) SecurityChecker::removeDirectory($temp_extract_dir);
            if ($temp_upload_dir) SecurityChecker::removeDirectory($temp_upload_dir);
            // Показываем полный список проблем
            sendJson([
                'success' => false, 
                'message' => "Проблемы безопасности:\n" . implode("\n", $all_errors)
            ], 400);
        }
    }

    // ===== ПРОВЕРКА INDEX.HTML (только для site и drawing) =====
    if ($nomination !== 'constructor') {
        $has_index = false;
        foreach ($safe_files as $file) {
            if (strtolower(ltrim($file['name'], '/')) === 'index.html') { $has_index = true; break; }
        }
        if (!$has_index) {
            $top_dirs = [];
            foreach ($safe_files as $file) {
                $parts = explode('/', ltrim($file['name'], '/'));
                if (count($parts) > 1) $top_dirs[$parts[0]] = true;
            }
            if (count($top_dirs) === 1) {
                $keys = array_keys($top_dirs);
                $single_root = $keys[0];
                $prefix = $single_root . '/';
                foreach ($safe_files as &$file) {
                    if (strpos($file['name'], $prefix) === 0) $file['name'] = substr($file['name'], strlen($prefix));
                }
                unset($file);
                foreach ($safe_files as $file) {
                    if (strtolower($file['name']) === 'index.html') { $has_index = true; break; }
                }
            }
        }
        if (!$has_index) {
            if ($temp_extract_dir) SecurityChecker::removeDirectory($temp_extract_dir);
            if ($temp_upload_dir) SecurityChecker::removeDirectory($temp_upload_dir);
            sendJson(['success' => false, 'message' => 'Не найден index.html в корне'], 400);
        }
    }

    // ===== ЗАГРУЗКА НА GITHUB =====
    $directory_name = SecurityChecker::generateDirectoryName($_POST['project_name']);
    $full_directory = CONTEST_YEAR . '/' . $user_id . '/' . $directory_name;

    $github = new GitHubUploader();
    $uploaded_count = 0;
    $upload_errors = [];

    foreach ($safe_files as $file) {
        $repo_path = $full_directory . '/' . $file['name'];
        $commit_message = "Публикация работы ({$nomination}): {$_POST['project_name']} от #{$user_id}";
        try {
            $github->uploadFile($file['path'], $repo_path, $commit_message, true);
            $uploaded_count++;
        } catch (Exception $e) {
            // Логируем ошибку, но продолжаем загрузку остальных файлов
            $upload_errors[] = "Файл '{$file['name']}': " . $e->getMessage();
            error_log("GitHub upload error for file '{$file['name']}': " . $e->getMessage());
        }
    }

    // Если все файлы не загрузились — ошибка
    if ($uploaded_count === 0 && !empty($upload_errors)) {
        if ($temp_extract_dir) SecurityChecker::removeDirectory($temp_extract_dir);
        if ($temp_upload_dir) SecurityChecker::removeDirectory($temp_upload_dir);
        sendJson([
            'success' => false, 
            'message' => "Ошибка загрузки файлов:\n" . implode("\n", $upload_errors)
        ], 400);
    }

    if ($temp_extract_dir) SecurityChecker::removeDirectory($temp_extract_dir);
    if ($temp_upload_dir) SecurityChecker::removeDirectory($temp_upload_dir);

    $preview_url = $github->getPageUrl($full_directory);
    $github_url = $github->getRepoUrl($full_directory);
    $base_url = $github->getBasePageUrl($full_directory);

    // ===== ОПРЕДЕЛЕНИЕ ИКОНКИ (единая логика для всех номинаций) =====
    $icon_url = '';
    $image_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico'];

    // 1. Ищем ico.* в корне
    $icon_file = null;
    foreach ($safe_files as $file) {
        $basename = basename($file['name']);
        $name_without_ext = pathinfo($basename, PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
        if (strtolower($name_without_ext) === 'ico' && in_array($ext, $image_exts) && strpos($file['name'], '/') === false) {
            $icon_file = $file;
            break;
        }
    }

    // 2. Если не нашли ico.* — ищем первую картинку
    if (!$icon_file) {
        foreach ($safe_files as $file) {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (in_array($ext, $image_exts)) {
                $icon_file = $file;
                break;
            }
        }
    }

    // 3. Формируем URL иконки
    if ($icon_file) {
        $icon_url = $base_url . '/' . $icon_file['name'];
    }

    // ===== URL ДЛЯ url_game =====
    // Для constructor: url_game = ссылка на внешний сайт
    // Для site/drawing: url_game = ссылка на GitHub Pages
    $final_url_game = ($nomination === 'constructor') ? $constructor_url : $preview_url;

    // ===== СОХРАНЕНИЕ В БД =====
    $stmt = $pdo->prepare("
        INSERT INTO pw_project
        (user_id, FIO_game, name_game, goal_game, url_game, url_ico, directory_name, github_url, date, status, user_lvl, nomination)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?)
    ");
    $stmt->execute([
        $user_id,
        fio_build(
            $_POST['participant_name'] ?? '',
            $_POST['educational_institution'] ?? '',
            $_POST['teacher'] ?? ''
        ),                              
        $_POST['project_name'],
        $_POST['description'],
        $final_url_game,
        $icon_url,
        $full_directory,
        $github_url,
        CONTEST_YEAR,
        $user_lvl,
        $nomination
    ]);
    $submission_id = $pdo->lastInsertId();

    // ===== АВТОПУБЛИКАЦИЯ В VK =====
    $vk_post_url = '';
    require_once 'vk_publisher.php';
    try {
        $publisher = new VKPublisher();
        if ($publisher->isConfigured()) {
            $stmt_vk = $pdo->prepare("SELECT * FROM pw_project WHERE id = ?");
            $stmt_vk->execute([$submission_id]);
            $work_for_vk = $stmt_vk->fetch();
            if ($work_for_vk) {
                $vk_result = $publisher->publishWork($work_for_vk);
                if ($vk_result['success']) {
                    $vk_post_url = "https://vk.com/wall-" . VK_GROUP_ID . "_" . $vk_result['post_id'];
                    $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)")
                        ->execute(['vk_publish_auto', "Работа #{$submission_id} опубликована в VK (post #{$vk_result['post_id']}): {$vk_post_url}", $_SERVER['REMOTE_ADDR']]);
                } else {
                    error_log("VK auto-publish failed for work #{$submission_id}: {$vk_result['error']}");
                }
            }
        }
    } catch (Throwable $e) {
        error_log('VK auto-publish error: ' . $e->getMessage());
    }

    $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
    $icon_status = $icon_url ? "иконка: " . basename($icon_file['name'] ?? '') : "без иконки";
    $upload_errors_info = !empty($upload_errors) ? ", ошибок загрузки: " . count($upload_errors) : "";
    $stmt->execute([
        'upload_' . $nomination,
        "Работа #{$submission_id} ({$nomination}): {$_POST['project_name']} от #{$user_id}, файлов: {$uploaded_count}, {$icon_status}{$upload_errors_info}",
        $_SERVER['REMOTE_ADDR']
    ]);

    $lvl_texts = [1 => '🧸 Воспитанники детского сада', 2 => '🎒 Ученики 1-4 класса',
                  3 => '📚 Ученики 5-8 класса', 4 => '🎓 Ученики 9-11 класса', 5 => '🎓 Студенты'];

    sendJson([
        'success' => true,
        'message' => 'Работа успешно опубликована!' . (!empty($upload_errors) ? ' (с предупреждениями)' : ''),
        'data' => [
            'id' => $submission_id,
            'directory' => $full_directory,
            'preview_url' => $final_url_game,
            'github_url' => $github_url,
            'icon_url' => $icon_url,
            'files_count' => $uploaded_count,
            'user_lvl' => $user_lvl,
            'user_lvl_text' => $lvl_texts[$user_lvl] ?? 'Не указана',
            'upload_warnings' => $upload_errors,
            'vk_post_url' => $vk_post_url
        ]
    ]);

} catch (Throwable $e) {
    // Логируем полную ошибку
    error_log("Upload error: " . $e->getMessage() . "\nStack trace: " . $e->getTraceAsString());
    
    // Клиенту показываем только общее сообщение
    $error_message = 'Произошла ошибка при загрузке. Попробуйте позже.';
    
    // В режиме разработки можно показывать полную ошибку
    if (defined('DEBUG_MODE') && DEBUG_MODE) {
        $error_message = $e->getMessage();
    }
    
    if ($temp_extract_dir && is_dir($temp_extract_dir)) SecurityChecker::removeDirectory($temp_extract_dir);
    if ($temp_upload_dir && is_dir($temp_upload_dir)) SecurityChecker::removeDirectory($temp_upload_dir);
    sendJson(['success' => false, 'message' => $error_message], 400);
}