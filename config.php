<?php
/**
 * Конфигурация системы
 */
function loadEnv($path) {
    if (!file_exists($path)) return false;
    $env = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if (strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ((substr($value, 0, 1) === '"' && substr($value, -1) === '"') ||
                (substr($value, 0, 1) === "'" && substr($value, -1) === "'")) {
                $value = substr($value, 1, -1);
            }
            $env[$key] = $value;
        }
    }
    return $env;
}

$env_path = __DIR__ . '/.env';
$env = loadEnv($env_path);
if (!$env) {
    http_response_code(500);
    die('Файл .env не найден');
}

define('DB_HOST', $env['DB_HOST'] ?? 'localhost');
define('DB_PORT', $env['DB_PORT'] ?? '3306');
define('DB_NAME', $env['DB_NAME'] ?? '');
define('DB_USER', $env['DB_USER'] ?? 'root');
define('DB_PASS', $env['DB_PASS'] ?? '');
define('GITHUB_TOKEN', $env['GITHUB_TOKEN'] ?? '');
define('GITHUB_REPO', $env['GITHUB_REPO'] ?? '');
define('GITHUB_BRANCH', $env['GITHUB_BRANCH'] ?? 'main');
define('APP_SECRET', $env['APP_SECRET'] ?? '');
define('APP_ENV', $env['APP_ENV'] ?? 'production');
define('APP_DEBUG', filter_var($env['APP_DEBUG'] ?? 'false', FILTER_VALIDATE_BOOLEAN));
define('MAX_UPLOADS_PER_HOUR', (int)($env['MAX_UPLOADS_PER_HOUR'] ?? 10));
define('MAX_UPLOADS_PER_IP_PER_HOUR', (int)($env['MAX_UPLOADS_PER_IP_PER_HOUR'] ?? 50));
define('ADMIN_EMAIL', $env['ADMIN_EMAIL'] ?? '');
define('VK_GROUP_ID', $env['VK_GROUP_ID'] ?? '');
define('VK_ACCESS_TOKEN', $env['VK_ACCESS_TOKEN'] ?? '');
define('VK_USER_TOKEN', $env['VK_USER_TOKEN'] ?? '');
define('VK_DEFAULT_ICON', $env['VK_DEFAULT_ICON'] ?? '');

// ===== ДОМЕН И ТЕМА КОНКУРСА =====
define('SITE_URL', 'https://пвеб.рф');
define('CONTEST_THEME', 'Сказки народов мира: оживи историю');

function getContestYear() {
    $month = (int)date('n');
    $year = (int)date('Y');
    return $month >= 7 ? $year + 1 : $year;
}
define('CONTEST_YEAR', getContestYear());

$required = ['DB_NAME', 'GITHUB_TOKEN', 'GITHUB_REPO', 'APP_SECRET'];
foreach ($required as $var) {
    if (empty(constant($var))) {
        http_response_code(500);
        die("Параметр {$var} не установлен в .env");
    }
}

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    http_response_code(500);
    die("Ошибка подключения к БД: " . (APP_DEBUG ? $e->getMessage() : 'Внутренняя ошибка'));
}

define('MAX_FILE_SIZE', 10 * 1024 * 1024);
define('MAX_TOTAL_SIZE', 50 * 1024 * 1024);

// ===== ФОРМАТЫ ИЗОБРАЖЕНИЙ =====
define('IMAGE_EXTENSIONS', [
    'jpg', 'jpeg', 'png', 'gif', 'svg',
    'webp', 'avif', 'bmp', 'ico', 'cur',
    'tiff', 'tif', 'apng', 'jxl',
    'heic', 'heif', 'jp2', 'j2k'
]);

// ===== ФОРМАТЫ АУДИО/ВИДЕО =====
define('MEDIA_EXTENSIONS', [
    'mp3', 'wav', 'ogg', 'webm', 'mp4',
    'm4a', 'flac', 'aac', 'opus',
    'mov', 'avi', 'mkv', 'm4v'
]);

// ===== ФОРМАТЫ ШРИФТОВ =====
define('FONT_EXTENSIONS', [
    'ttf', 'otf', 'woff', 'woff2', 'eot'
]);

// ===== ФОРМАТЫ ТЕКСТА/ДАННЫХ =====
define('DATA_EXTENSIONS', [
    'xml', 'csv', 'txt', 'md', 'json'
]);

// ===== ФОРМАТЫ ДОКУМЕНТОВ (для аннотаций) =====
define('DOC_EXTENSIONS', [
    'pdf', 'doc', 'docx', 'odt', 'rtf',
    'ppt', 'pptx', 'odp',
    'xls', 'xlsx', 'ods',
    'html', 'htm'
]);

// ===== ИТОГОВЫЙ СПИСОК РАЗРЕШЁННЫХ РАСШИРЕНИЙ =====
define('ALLOWED_EXTENSIONS', array_merge(
    ['html', 'css', 'js'],
    IMAGE_EXTENSIONS,
    MEDIA_EXTENSIONS,
    FONT_EXTENSIONS,
    DATA_EXTENSIONS,
    DOC_EXTENSIONS
));

define('ALLOWED_ARCHIVE_EXTENSIONS', ['zip']);
define('MAX_ZIP_SIZE', 30 * 1024 * 1024);
define('MAX_UNZIP_SIZE', 50 * 1024 * 1024);
define('MAX_FILES_IN_ZIP', 200);
define('FORBIDDEN_IN_ZIP', ['php', 'exe', 'dll', 'sh', 'bat', 'cmd', 'com', 'scr', 'pif', 'jar', 'jsp', 'asp', 'aspx']);

function getUserId() {
    return isset($_COOKIE['id']) ? (int)$_COOKIE['id'] : null;
}

function getUserEmail($user_id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT user_email FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $result = $stmt->fetch();
    return $result['user_email'] ?? null;
}

function getUserFullName($user_id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT user_lastname, user_name FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $result = $stmt->fetch();
    if (!$result) return 'Неизвестный пользователь';
    $full = trim($result['user_lastname'] . ' ' . $result['user_name']);
    return $full ?: 'Пользователь #' . $user_id;
}

$_user_cache = null;

function getUserData($user_id) {
    global $pdo, $_user_cache;
    if ($_user_cache !== null && $_user_cache['id'] === $user_id) return $_user_cache;
    $stmt = $pdo->prepare("SELECT id, user_login, user_name, user_lastname, user_email, privileges, status FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $result = $stmt->fetch();
    if ($result) $_user_cache = $result;
    return $result;
}

function isAdmin() {
    $user_id = getUserId();
    if (!$user_id) return false;
    $user = getUserData($user_id);
    return ($user['privileges'] ?? '') === 'admin';
}