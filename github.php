<?php
/**
 * Работа с GitHub API
 * Исправления:
 * - getBasePageUrl() для корректных URL иконок
 * - Увеличен CONNECTTIMEOUT до 30 сек
 * - Подробная диагностика таймаутов
 * - Retry с увеличением таймаута
 */
class GitHubUploader {
    private $token;
    private $repo;
    private $branch;
    
    public function __construct() {
        $this->token = GITHUB_TOKEN;
        $this->repo = GITHUB_REPO;
        $this->branch = GITHUB_BRANCH;
    }
    
    private function encodePath($path) {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
    
    /**
     * Рассчитать таймаут в зависимости от размера файла
     */
    private function calculateTimeout($file_size) {
        $size_mb = $file_size / (1024 * 1024);
        $timeout = 30 + ($size_mb * 15);
        return max(60, min(300, (int)$timeout));
    }
    
    /**
     * Загрузка файла с оптимизацией
     */
    public function uploadFile($local_path, $repo_path, $commit_message, $is_new_file = false, $max_retries = 3) {
        $content = file_get_contents($local_path);
        if ($content === false) {
            throw new Exception("Не удалось прочитать файл: {$local_path}");
        }
        
        $file_size = strlen($content);
        $base64_content = base64_encode($content);
        if ($base64_content === false) {
            throw new Exception("Не удалось закодировать файл в base64");
        }
        
        $encoded_path = $this->encodePath($repo_path);
        $url = "https://api.github.com/repos/{$this->repo}/contents/{$encoded_path}";
        
        $existing_sha = null;
        if (!$is_new_file) {
            $existing_sha = $this->getFileSha($repo_path);
        }
        
        $data = [
            'message' => $commit_message,
            'content' => $base64_content,
            'branch' => $this->branch
        ];
        if ($existing_sha) {
            $data['sha'] = $existing_sha;
        }
        
        $json_payload = json_encode($data);
        $base_timeout = $this->calculateTimeout($file_size);
        
        $last_error = '';
        $last_errno = 0;
        
        for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
            $current_timeout = $base_timeout * $attempt;
            
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json_payload);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $this->token,
                'Content-Type: application/json',
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2022-11-28',
                'User-Agent: PWeb-Contest-Uploader',
                'Expect:'
            ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, $current_timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30); // ← УВЕЛИЧЕНО с 15 до 30
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($ch, CURLOPT_TCP_KEEPALIVE, 1);
            curl_setopt($ch, CURLOPT_TCP_KEEPIDLE, 30);
            curl_setopt($ch, CURLOPT_TCP_KEEPINTVL, 15);
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curl_error = curl_error($ch);
            $curl_errno = curl_errno($ch);
            $total_time = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
            curl_close($ch);
            
            error_log("GitHub attempt {$attempt}/{$max_retries}: {$repo_path}, size={$file_size}, timeout={$current_timeout}, connect_timeout=30, http={$http_code}, errno={$curl_errno}, error='{$curl_error}', time=" . round($total_time, 1) . "s");
            
            $last_error = $curl_error;
            $last_errno = $curl_errno;
            
            if ($http_code === 0 && $attempt < $max_retries) {
                $this->logError($http_code, $url, $repo_path, $curl_error, $response);
                sleep(3 * $attempt); // ← УВЕЛИЧЕНО с 2 до 3
                continue;
            }
            
            if (!in_array($http_code, [200, 201])) {
                $this->logError($http_code, $url, $repo_path, $curl_error, $response);
                $decoded = json_decode($response, true);
                $error_message = $decoded['message'] ?? $response;
                
                $detail = '';
                if ($http_code === 0) {
                    $detail = $this->describeCurlError($curl_errno, $curl_error);
                }
                
                throw new Exception(
                    "GitHub HTTP {$http_code}: {$error_message}" . 
                    ($detail ? " | {$detail}" : "") . 
                    " | Файл: {$repo_path} (" . round($file_size/1024, 1) . " KB)"
                );
            }
            
            $result = json_decode($response, true);
            return $result['content']['html_url'] ?? '';
        }
        
        throw new Exception(
            "Не удалось загрузить файл {$repo_path} после {$max_retries} попыток. " .
            "Последняя ошибка: cURL[{$last_errno}] {$last_error}. " .
            $this->describeCurlError($last_errno, $last_error)
        );
    }
    
    /**
     * Человекочитаемое описание ошибок cURL
     */
    private function describeCurlError($errno, $error) {
        if ($errno === 0) return '';
        
        $descriptions = [
            6  => '❌ Не удалось разрешить DNS-имя api.github.com. Проверьте интернет-соединение.',
            7  => '❌ Не удалось подключиться к GitHub. Возможно, блокировка провайдером или файрволом.',
            28 => '❌ Таймаут соединения с GitHub. Попробуйте позже или используйте VPN.',
            35 => '❌ Ошибка SSL. На сервере не настроены корневые сертификаты (cacert.pem).',
            52 => '❌ Пустой ответ от сервера. GitHub API временно недоступен.',
            55 => '❌ Не удалось отправить данные. Соединение разорвано.',
            56 => '❌ Не удалось получить данные. Соединение разорвано.',
        ];
        
        $hint = isset($descriptions[$errno]) ? $descriptions[$errno] : '';
        return $hint ?: "Сетевая ошибка cURL #{$errno}: {$error}";
    }
    
    /**
     * Получить SHA существующего файла
     */
    private function getFileSha($repo_path, $max_retries = 1) {
        $encoded_path = $this->encodePath($repo_path);
        $url = "https://api.github.com/repos/{$this->repo}/contents/{$encoded_path}?ref={$this->branch}";
        
        for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $this->token,
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2022-11-28',
                'User-Agent: PWeb-Contest-Uploader'
            ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30); // ← УВЕЛИЧЕНО
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($http_code === 200) {
                $data = json_decode($response, true);
                return $data['sha'] ?? null;
            }
            if ($http_code === 0 && $attempt < $max_retries) {
                sleep(2);
                continue;
            }
            return null;
        }
        return null;
    }
    
    public function getDirectoryFiles($repo_path) {
        $encoded_path = $this->encodePath($repo_path);
        $url = "https://api.github.com/repos/{$this->repo}/contents/{$encoded_path}?ref={$this->branch}";
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $this->token,
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: PWeb-Contest-Uploader'
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http_code === 200) {
            return json_decode($response, true);
        }
        return [];
    }
    
    /**
     * Ссылка на index.html в папке
     */
    public function getPageUrl($directory_name, $main_file = 'index.html') {
        $parts = explode('/', $this->repo);
        $username = $parts[0];
        $repo_name = $parts[1];
        return "https://{$username}.github.io/{$repo_name}/{$directory_name}/{$main_file}";
    }
    
    /**
     * БАЗОВАЯ ссылка на папку (без index.html)
     * Для формирования URL картинок, иконок и других файлов
     */
    public function getBasePageUrl($directory_name) {
        $parts = explode('/', $this->repo);
        $username = $parts[0];
        $repo_name = $parts[1];
        return "https://{$username}.github.io/{$repo_name}/{$directory_name}";
    }
    
    public function getRepoUrl($directory_name) {
        return "https://github.com/{$this->repo}/tree/{$this->branch}/{$directory_name}";
    }
    
    private function logError($http_code, $url, $repo_path, $curl_error, $response) {
        $log = "=== GitHub Error ===\n";
        $log .= "Time: " . date('Y-m-d H:i:s') . "\n";
        $log .= "HTTP: {$http_code}\n";
        $log .= "URL: {$url}\n";
        $log .= "Repo: {$this->repo}\n";
        $log .= "Path: {$repo_path}\n";
        $log .= "Branch: {$this->branch}\n";
        $log .= "CURL error: {$curl_error}\n";
        $log .= "Response: " . substr($response, 0, 500) . "\n\n";
        $log_file = __DIR__ . '/github_error.log';
        file_put_contents($log_file, $log, FILE_APPEND);
    }

    /**
     * Найти иконку в папке работы на GitHub (2 уровня вложенности)
     * Приоритет:
     *   1. ico.* в корне
     *   2. ico.* в любой подпапке
     *   3. Первая картинка в корне
     *   4. Первая картинка в любой подпапке
     * @param string $directory_name Путь папки (например: 2027/1085/skazka-...)
     * @return string URL картинки или пустая строка
     */
    public function findIconInDirectory($directory_name) {
        $img_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico'];

        // Собираем кандидатов: [ico_file => ..., first_image => ..., source_path => ...]
        $ico_file = null;
        $ico_path = null;
        $first_image = null;
        $first_image_path = null;

        // --- УРОВЕНЬ 1: Корень папки ---
        $root_files = $this->getDirectoryFiles($directory_name);
        if (!empty($root_files)) {
            $result = $this->pickBestIcon($root_files, $directory_name, $img_exts);
            if ($result['ico']) {
                $ico_file = $result['ico'];
                $ico_path = $directory_name;
            }
            if ($result['first'] && !$first_image) {
                $first_image = $result['first'];
                $first_image_path = $directory_name;
            }
        }

        // --- УРОВЕНЬ 2: Подпапки ---
        if (!empty($root_files)) {
            foreach ($root_files as $f) {
                if (($f['type'] ?? '') !== 'dir') continue;
                $sub_name = $f['name'] ?? '';
                if ($sub_name === '' || $sub_name === '.' || $sub_name === '..') continue;

                $sub_path = $directory_name . '/' . $sub_name;
                $sub_files = $this->getDirectoryFiles($sub_path);
                if (empty($sub_files)) continue;

                $result = $this->pickBestIcon($sub_files, $sub_path, $img_exts);

                // ico в подпапке имеет высший приоритет после ico в корне
                if ($result['ico'] && !$ico_file) {
                    $ico_file = $result['ico'];
                    $ico_path = $sub_path;
                }
                if ($result['first'] && !$first_image) {
                    $first_image = $result['first'];
                    $first_image_path = $sub_path;
                }
            }
        }

        // Финальный выбор: ico > первая картинка
        if ($ico_file) {
            $url = $this->getBasePageUrl($ico_path) . '/' . rawurlencode($ico_file);
            error_log("findIconInDirectory: ico найдена → {$url}");
            return $url;
        }
        if ($first_image) {
            $url = $this->getBasePageUrl($first_image_path) . '/' . rawurlencode($first_image);
            error_log("findIconInDirectory: картинка найдена → {$url}");
            return $url;
        }

        error_log("findIconInDirectory: иконка не найдена в {$directory_name}");
        return '';
    }

    /**
     * Выбрать лучший кандидат из списка файлов одной папки
     * @return array ['ico' => имя файла или null, 'first' => имя файла или null]
     */
    private function pickBestIcon($files, $path, $img_exts) {
        $ico = null;
        $first = null;

        foreach ($files as $f) {
            if (($f['type'] ?? '') !== 'file') continue;
            $name = $f['name'] ?? '';
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, $img_exts)) continue;

            $base = strtolower(pathinfo($name, PATHINFO_FILENAME));
            if ($base === 'ico' && $ico === null) {
                $ico = $name;
            }
            if ($first === null) {
                $first = $name;
            }
            // Если нашли и ico, и первую — дальше искать нет смысла
            if ($ico && $first) break;
        }

        return ['ico' => $ico, 'first' => $first];
    }
}