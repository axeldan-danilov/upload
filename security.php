<?php
/**
 * Проверка безопасности загружаемых файлов
 * 
 * ПРИНЦИП ДЛЯ КАРТИНОК (blacklist-подход):
 * - Файл с расширением картинки должен быть НЕ программой/скриптом
 * - GitHub Pages статический, поэтому не исполнит PHP/EXE под видом картинки
 * 
 * ПРИНЦИП ДЛЯ JS (смягчённый):
 * - eval() разрешён (для динамических условий в играх)
 * - document.write()/writeln() разрешены (для генераторов открыток)
 * - innerHTML = "..." разрешён (только опасные варианты блокируются)
 * - location.replace() разрешён для относительных URL
 * - Notification убран (браузер сам спросит разрешение)
 */
class SecurityChecker {
    
    // ===== СИГНАТУРЫ ИЗВЕСТНЫХ КАРТИНОК =====
    private static $image_signatures = [
        "\xFF\xD8"           => 'JPEG',
        "\x89\x50\x4E\x47"   => 'PNG',
        "\x47\x49\x46\x38"   => 'GIF',
        "\x52\x49\x46\x46"   => 'WebP/RIFF',
        "\x42\x4D"           => 'BMP',
        "\x00\x00\x01\x00"   => 'ICO',
        "\x00\x00\x02\x00"   => 'CUR',
        "\x49\x49\x2A\x00"   => 'TIFF (LE)',
        "\x4D\x4D\x00\x2A"   => 'TIFF (BE)',
        "\x00\x00\x00\x0C\x6A\x50\x20" => 'JP2',
        "\xFF\x4F\xFF"        => 'JPEG XL',
        "\x66\x74\x79\x70\x61\x76\x69" => 'AVIF',
        "\x66\x74\x79\x70\x68\x65\x69" => 'HEIC',
        "\x66\x74\x79\x70\x6D\x69\x66" => 'HEIF',
    ];
    
    // ===== СИГНАТУРЫ ПРОГРАММ И СКРИПТОВ (BLACKLIST) =====
    private static $dangerous_signatures = [
        "<?php"              => 'PHP-скрипт',
        "<?="                => 'PHP short echo tag',
        "<?"                 => 'PHP open tag',
        "#!"                 => 'Shebang (shell/interpreter)',
        "\x4D\x5A"           => 'Windows executable (MZ)',
        "\x7F\x45\x4C\x46"   => 'Linux ELF binary',
        "\xCA\xFE\xBA\xBE"   => 'Java class / Mach-O',
        "\xFE\xED\xFA\xCE"   => 'Mach-O (big-endian)',
        "\xCF\xFA\xED\xFE"   => 'Mach-O (little-endian)',
        "<script"            => 'HTML script tag',
        "<html"              => 'HTML документ',
        "<!DOCTYPE"          => 'HTML документ',
        "<!doctype"          => 'HTML документ',
    ];
    
    /**
     * Проверка картинок: файл должен быть НЕ программой
     */
    public static function verifyImageFile($filepath, $expected_extension) {
        if (!in_array(strtolower($expected_extension), IMAGE_EXTENSIONS)) {
            return true;
        }
        
        $handle = fopen($filepath, 'rb');
        if (!$handle) return false;
        $header = fread($handle, 64);
        fclose($handle);
        
        if ($header === false || strlen($header) < 2) {
            return false;
        }
        
        // SVG — текстовый формат, проверяем отдельно
        if (strtolower($expected_extension) === 'svg') {
            return self::checkSVG($filepath);
        }
        
        // 1. Начинается с сигнатуры известной картинки → принимаем
        foreach (self::$image_signatures as $sig => $name) {
            if (strpos($header, $sig) === 0) {
                return true;
            }
        }
        
        // 2. Начинается с сигнатуры программы → блокируем
        foreach (self::$dangerous_signatures as $sig => $name) {
            if (strpos($header, $sig) === 0) {
                error_log("BLOCKED: {$filepath} — signature '{$name}' with extension .{$expected_extension}");
                return false;
            }
        }
        
        // 3. Неизвестный формат, но не программа → принимаем
        // (GitHub Pages статический, файл не исполнится сервером)
        return true;
    }
    
    /**
     * Проверка SVG на XSS
     */
    private static function checkSVG($filepath) {
        $content = file_get_contents($filepath);
        if ($content === false) return false;
        
        $trimmed = ltrim($content, "\xEF\xBB\xBF \t\n\r");
        if (stripos($trimmed, '<svg') !== 0 && stripos($trimmed, '<?xml') !== 0) {
            return false;
        }
        
        if (preg_match('/<script[\s>]/i', $content)) return false;
        if (preg_match('/javascript\s*:/i', $content)) return false;
        if (preg_match('/on\w+\s*=\s*["\'][^"\']*\(/i', $content)) return false;
        if (preg_match('/<foreignObject/i', $content)) return false;
        if (preg_match('/xlink:href\s*=\s*["\']https?:\/\//i', $content)) return false;
        
        return true;
    }
    
    /**
     * Старая функция для совместимости
     */
    public static function verifyMagicBytes($filepath, $expected_extension) {
        return self::verifyImageFile($filepath, $expected_extension);
    }
    
    public static function checkHTML($filepath) {
        $content = file_get_contents($filepath);
        if ($content === false) return ['Файл не удалось прочитать'];
        $errors = [];
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        
        $forbidden_tags = ['object', 'embed', 'applet', 'base'];
        foreach ($forbidden_tags as $tag) {
            $nodes = $dom->getElementsByTagName($tag);
            if ($nodes->length > 0) {
                $errors[] = "Запрещённый тег: <{$tag}>";
            }
        }
        
        // IFRAME — только видеохостинги
        $iframes = $dom->getElementsByTagName('iframe');
        for ($i = 0; $i < $iframes->length; $i++) {
            $iframe = $iframes->item($i);
            $src = trim($iframe->getAttribute('src'));
            $allowed_domains = [
                'youtube.com', 'www.youtube.com',
                'youtube-nocookie.com', 'www.youtube-nocookie.com',
                'vimeo.com', 'player.vimeo.com',
                'rutube.ru', 'video.yandex.ru',
                'vk.com', 'vkvideo.ru'
            ];
            $is_allowed = false;
            foreach ($allowed_domains as $domain) {
                if (strpos($src, $domain) !== false) { $is_allowed = true; break; }
            }
            if (!$is_allowed) {
                $errors[] = "<iframe> разрешён только для YouTube, Vimeo, Rutube, VK Video. Найдено: {$src}";
            }
            $sandbox = $iframe->getAttribute('sandbox');
            if (strpos($sandbox, 'allow-scripts') !== false) {
                $errors[] = "<iframe> с sandbox=\"allow-scripts\" запрещён";
            }
        }
        
        // FORM — без внешнего action
        $forms = $dom->getElementsByTagName('form');
        for ($i = 0; $i < $forms->length; $i++) {
            $form = $forms->item($i);
            $action = trim($form->getAttribute('action'));
            if (!empty($action) && preg_match('/^https?:\/\//i', $action)) {
                $errors[] = "Форма отправляет данные на внешний URL: {$action}";
            }
        }
        
        // SCRIPT
        $scripts = $dom->getElementsByTagName('script');
        for ($i = 0; $i < $scripts->length; $i++) {
            $script = $scripts->item($i);
            $src = $script->getAttribute('src');
            $type = strtolower(trim($script->getAttribute('type')));
            $textContent = trim($script->textContent);
            $allowed_types = ['application/json', 'application/ld+json', 'application/x-javascript', 
                              'text/javascript', 'text/ecmascript', 'application/ecmascript', 'module', ''];
            if (!in_array($type, $allowed_types)) {
                $errors[] = "Неизвестный тип скрипта: type=\"{$type}\"";
                continue;
            }
            if (!empty($src)) {
                if (preg_match('/^https?:\/\//i', $src)) {
                    $errors[] = "Внешний CDN-скрипт запрещён: {$src}";
                }
                if (preg_match('/^\s*(javascript|data|vbscript):/i', $src)) {
                    $errors[] = "Опасная схема URL в script src: {$src}";
                }
            } elseif (!empty($textContent)) {
                $inline_errors = self::checkJSContent($textContent, 'inline-скрипт');
                $errors = array_merge($errors, $inline_errors);
            }
        }
        
        // ON*-атрибуты
        $allElements = $dom->getElementsByTagName('*');
        foreach ($allElements as $el) {
            $attrs = $el->attributes;
            for ($i = 0; $i < $attrs->length; $i++) {
                $attr = $attrs->item($i);
                $attr_name = strtolower($attr->name);
                if (strpos($attr_name, 'on') === 0) {
                    $attr_value = trim($attr->value);
                    if (!empty($attr_value)) {
                        $inline_errors = self::checkJSContent($attr_value, "атрибут {$attr_name}");
                        $errors = array_merge($errors, $inline_errors);
                    }
                }
            }
            foreach (['href', 'src', 'action'] as $attr) {
                $val = strtolower(trim($el->getAttribute($attr)));
                if (preg_match('/^\s*(javascript|vbscript):/i', $val)) {
                    $errors[] = "Опасная схема URL в {$attr}: {$val}";
                }
            }
        }
        
        // STYLE
        $styles = $dom->getElementsByTagName('style');
        foreach ($styles as $style) {
            $css = $style->textContent;
            if (preg_match('/expression\s*\(|behavior\s*:|javascript\s*:/i', $css)) {
                $errors[] = "Опасный CSS: expression/behavior/javascript";
            }
        }
        
        // data: URI
        foreach ($allElements as $el) {
            $src = strtolower(trim($el->getAttribute('src')));
            if (preg_match('/^data:text\/html/i', $src)) {
                $errors[] = "Опасный data: URI в src тега <{$el->tagName}>";
            }
        }
        
        return $errors;
    }
    
    public static function checkJS($filepath) {
        $content = file_get_contents($filepath);
        if ($content === false) return ['Файл не удалось прочитать'];
        return self::checkJSContent($content, basename($filepath));
    }
    
    private static function checkJSContent($content, $source) {
        $errors = [];
        $normalized = preg_replace('/\/\*.*?\*\//ms', '', $content);
        $normalized = preg_replace('/\/\/.*$/m', '', $normalized);
        $normalized = preg_replace('/\s+/', '', $normalized);
        $normalized = strtolower($normalized);
        
        $dangerous = [
            'newfunction(' => 'new Function() — динамическое создание кода',
            'innerhtml=document.' => 'innerHTML=document. — инъекция HTML',
            'innerhtml=window.' => 'innerHTML=window. — опасное присваивание',
            'innerhtml=eval(' => 'innerHTML=eval() — выполнение кода',
            'outerhtml=document.' => 'outerHTML=document. — инъекция HTML',
            'insertadjacenthtml(' => 'insertAdjacentHTML() — инъекция HTML',
            'fetch(' => 'fetch() — сетевые запросы',
            'xmlhttprequest' => 'XMLHttpRequest — сетевые запросы',
            'websocket' => 'WebSocket — сетевые соединения',
            'navigator.sendbeacon' => 'sendBeacon — отправка данных',
            'document.cookie' => 'document.cookie — доступ к куки',
            'window.open(' => 'window.open() — открытие окон',
            'top.location=' => 'top.location= — перенаправление',
            'parent.location=' => 'parent.location= — перенаправление',
            'self.location=' => 'self.location= — перенаправление',
            'window.location=' => 'window.location= — перенаправление',
            'location.assign(' => 'location.assign() — перенаправление',
            'document.domain' => 'document.domain — доступ к домену',
            'postmessage(' => 'postMessage — межстраничная связь',
            'indexeddb' => 'IndexedDB — локальное хранилище',
            'webgl' => 'WebGL — доступ к GPU',
            'webaudio' => 'WebAudio — доступ к аудио',
            'getusermedia' => 'getUserMedia — доступ к камере/микрофону',
            'geolocation' => 'geolocation — доступ к геолокации',
            'service_worker' => 'Service Worker — фоновые процессы',
            'importscripts' => 'importScripts — загрузка скриптов',
            'atob(' => 'atob() — декодирование base64',
            'btoa(' => 'btoa() — кодирование base64',
            'unescape(' => 'unescape() — декодирование',
            'string.fromcharcode' => 'String.fromCharCode — динамическая генерация строк',
        ];
        
        foreach ($dangerous as $pattern => $name) {
            if (strpos($normalized, $pattern) !== false) {
                $errors[] = "Запрещённая конструкция в {$source}: {$name}";
            }
        }
        
        // location.replace() разрешён для относительных URL
        if (preg_match('/location\.replace\s*\(\s*[\'"]https?:\/\//i', $content)) {
            $errors[] = "Запрещено в {$source}: location.replace() с внешним URL";
        }
        if (preg_match('/location\.href\s*=\s*[\'"]https?:\/\//i', $content)) {
            $errors[] = "Запрещено в {$source}: location.href = внешний URL";
        }
        
        if (preg_match('/settimeout\s*\(\s*[\'"]/', $normalized) ||
            preg_match('/setinterval\s*\(\s*[\'"]/', $normalized)) {
            $errors[] = "Запрещено в {$source}: setTimeout/setInterval со строкой кода";
        }
        
        if (preg_match('/[A-Za-z0-9+\/=]{200,}/', $content)) {
            $errors[] = "Подозрительная длинная base64 строка в {$source}";
        }
        
        if (strlen($content) > 1000 && self::calculateEntropy($content) > 6.0) {
            $errors[] = "Подозрительно высокая энтропия кода в {$source}";
        }
        
        return $errors;
    }
    
    private static function calculateEntropy($str) {
        $freq = array_count_values(str_split($str));
        $len = strlen($str);
        $entropy = 0;
        foreach ($freq as $count) {
            $p = $count / $len;
            $entropy -= $p * log($p, 2);
        }
        return $entropy;
    }
    
    public static function sanitizeFilename($filename) {
        $filename = basename($filename);
        $filename = preg_replace('/[^a-zA-Z0-9а-яА-Я._-]/u', '_', $filename);
        $filename = str_replace('..', '', $filename);
        $filename = substr($filename, 0, 100);
        if (empty($filename)) $filename = 'file_' . bin2hex(random_bytes(4));
        return $filename;
    }
    
    public static function sanitizePath($filepath) {
        $filepath = str_replace(['..', '\\'], ['', '/'], $filepath);
        $filepath = ltrim($filepath, '/');
        $segments = explode('/', $filepath);
        $safe_segments = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') continue;
            $safe = preg_replace('/[^a-zA-Z0-9а-яА-Я._-]/u', '_', $segment);
            $safe = substr($safe, 0, 100);
            if (!empty($safe)) $safe_segments[] = $safe;
        }
        if (empty($safe_segments)) return 'file_' . bin2hex(random_bytes(4));
        return implode('/', $safe_segments);
    }
    
    public static function extractZip($zip_path, $dest_dir) {
        if (!extension_loaded('zip')) {
            throw new Exception("Расширение PHP 'zip' не включено.");
        }
        if (!is_dir($dest_dir)) mkdir($dest_dir, 0755, true);
        $zip = new ZipArchive();
        $open_result = $zip->open($zip_path);
        if ($open_result !== true) {
            throw new Exception("Не удалось открыть архив (ошибка {$open_result}).");
        }
        if ($zip->numFiles > MAX_FILES_IN_ZIP) {
            $zip->close();
            throw new Exception("В архиве слишком много файлов ({$zip->numFiles}). Максимум: " . MAX_FILES_IN_ZIP);
        }
        $total_uncompressed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $total_uncompressed += $stat['size'];
        }
        if ($total_uncompressed > MAX_UNZIP_SIZE) {
            $zip->close();
            throw new Exception("Распакованный размер архива превышает " . (MAX_UNZIP_SIZE / 1024 / 1024) . " MB");
        }
        $extracted_files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $entry_name = $stat['name'];
            if (substr($entry_name, -1) === '/') continue;
            if (strpos($entry_name, '..') !== false || substr($entry_name, 0, 1) === '/' || strpos($entry_name, '\\') !== false) {
                $zip->close();
                throw new Exception("Архив содержит опасный путь: {$entry_name}");
            }
            $basename = basename($entry_name);
            if (strpos($entry_name, '__MACOSX') !== false || 
                strpos($basename, 'Thumbs.db') !== false || 
                strpos($basename, '.DS_Store') !== false) continue;
            
            $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
            if (in_array($ext, FORBIDDEN_IN_ZIP)) {
                $zip->close();
                throw new Exception("В архиве запрещённый файл: {$entry_name}");
            }
            if (!in_array($ext, ALLOWED_EXTENSIONS)) {
                $zip->close();
                throw new Exception("В архиве недопустимый тип файла: {$entry_name}");
            }
            $zip->extractTo($dest_dir, $entry_name);
            $full_path = $dest_dir . '/' . $entry_name;
            if (!file_exists($full_path)) {
                $zip->close();
                throw new Exception("Не удалось извлечь: {$entry_name}");
            }
            $file_size = filesize($full_path);
            if ($file_size > MAX_FILE_SIZE) {
                $zip->close();
                throw new Exception("Файл {$entry_name} слишком большой");
            }
            if (in_array($ext, IMAGE_EXTENSIONS)) {
                if (!self::verifyImageFile($full_path, $ext)) {
                    $zip->close();
                    throw new Exception("Файл {$entry_name} повреждён или является программой");
                }
            }
            $extracted_files[] = ['name' => $entry_name, 'path' => $full_path, 'ext' => $ext];
        }
        $zip->close();
        if (empty($extracted_files)) {
            throw new Exception("Архив пуст или содержит только невидимые файлы");
        }
        return $extracted_files;
    }
    
    public static function removeDirectory($dir) {
        if (!is_dir($dir)) return;
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            if (is_dir($path)) self::removeDirectory($path);
            else @unlink($path);
        }
        @rmdir($dir);
    }
    
    public static function generateDirectoryName($project_name) {
        $translit = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
            'е' => 'e', 'ё' => 'yo', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
            'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
            'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
            'у' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch',
            'ш' => 'sh', 'щ' => 'shch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
            'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
            'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'G', 'Д' => 'D',
            'Е' => 'E', 'Ё' => 'Yo', 'Ж' => 'Zh', 'З' => 'Z', 'И' => 'I',
            'Й' => 'Y', 'К' => 'K', 'Л' => 'L', 'М' => 'M', 'Н' => 'N',
            'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T',
            'У' => 'U', 'Ф' => 'F', 'Х' => 'Kh', 'Ц' => 'Ts', 'Ч' => 'Ch',
            'Ш' => 'Sh', 'Щ' => 'Shch', 'Ъ' => '', 'Ы' => 'Y', 'Ь' => '',
            'Э' => 'E', 'Ю' => 'Yu', 'Я' => 'Ya',
        ];
        $result = strtr($project_name, $translit);
        $result = mb_strtolower($result, 'UTF-8');
        $result = preg_replace('/[^a-z0-9._-]+/u', '-', $result);
        $result = preg_replace('/-+/', '-', $result);
        $result = trim($result, '-.');
        if (mb_strlen($result) > 50) {
            $result = mb_substr($result, 0, 50);
            $result = trim($result, '-.');
        }
        if (empty($result)) $result = 'project';
        $timestamp = date('YmdHis');
        $random = substr(md5(uniqid(mt_rand(), true)), 0, 6);
        return $result . '-' . $timestamp . '-' . $random;
    }
}