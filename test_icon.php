<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
require_once 'config.php';

echo "<h2>🔍 Диагностика автоопределения иконки</h2><pre>";

// 1. Проверяем метод
require_once 'github.php';
$github = new GitHubUploader();

if (!method_exists($github, 'findIconInDirectory')) {
    echo "❌ Метод findIconInDirectory() НЕ НАЙДЕН\n";
    exit;
}
echo "✅ Метод findIconInDirectory() существует\n\n";

// 2. Берём работу с пустым url_ico
$stmt = $pdo->query("SELECT id, name_game, directory_name, url_ico, status 
                     FROM pw_project 
                     WHERE (url_ico IS NULL OR url_ico = '') 
                     AND directory_name IS NOT NULL AND directory_name != ''
                     ORDER BY id DESC LIMIT 5");
$works = $stmt->fetchAll();

if (empty($works)) {
    echo "⚠️ Нет работ с пустым url_ico и заполненным directory_name\n";
    echo "   Все работы уже имеют иконку, или directory_name пустой\n";
    exit;
}

echo "Найдено работ без иконки: " . count($works) . "\n\n";

foreach ($works as $w) {
    echo "=== Работа #{$w['id']}: {$w['name_game']} ===\n";
    echo "Статус: {$w['status']}\n";
    echo "Папка: {$w['directory_name']}\n";
    echo "url_ico: " . ($w['url_ico'] ?: '(пусто)') . "\n\n";

    // Проверяем getDirectoryFiles
    $files = $github->getDirectoryFiles($w['directory_name']);
    echo "Файлов в папке: " . count($files) . "\n";
    
    if (empty($files)) {
        echo "❌ Папка пуста или недоступна\n";
        echo "   Возможные причины:\n";
        echo "   - GITHUB_TOKEN отозван (401 Bad credentials)\n";
        echo "   - Папка не существует в репозитории (404)\n";
        echo "   - GITHUB_REPO неверный\n";
        
        // Проверяем токен напрямую
        $test_url = "https://api.github.com/repos/" . GITHUB_REPO . "/contents/" . $w['directory_name'];
        $ch = curl_init($test_url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . GITHUB_TOKEN,
                'Accept: application/vnd.github+json'
            ],
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        echo "\n   Прямой запрос к GitHub: HTTP {$code}\n";
        if ($code === 401) echo "   → Токен невалиден! Создайте новый Fine-grained token\n";
        elseif ($code === 404) echo "   → Папка не найдена в репозитории\n";
        else echo "   Ответ: " . substr($resp, 0, 200) . "\n";
    } else {
        echo "Список файлов:\n";
        foreach ($files as $f) {
            echo "  - {$f['name']} (type: {$f['type']})\n";
        }
        echo "\n";

        // Вызываем findIconInDirectory
        $icon = $github->findIconInDirectory($w['directory_name']);
        if ($icon) {
            echo "✅ Найдена иконка: {$icon}\n";
        } else {
            echo "❌ Иконка не найдена (нет картинок в папке?)\n";
        }
    }
    echo str_repeat('-', 60) . "\n\n";
}

echo "</pre>";