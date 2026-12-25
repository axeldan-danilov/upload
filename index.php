<?php
require_once 'config.php';
require_once 'csrf.php';
require_once 'icons.php';
$user_id = getUserId();
if (!$user_id) {
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Требуется авторизация</title>';
    echo '<link rel="stylesheet" href="style.css"></head><body>';
    echo '<div class="container"><div style="padding:50px;text-align:center;">';
    echo '<h2>⚠️ Требуется авторизация</h2>';
    echo '<p>Вы не авторизованы на сайте.</p>';
    echo '<a href="/" style="display:inline-block;margin-top:20px;padding:12px 25px;background:#667eea;color:white;text-decoration:none;border-radius:8px;">На главную</a>';
    echo '</div></div></body></html>';
    exit;
}
$user = getUserData($user_id);
if (!$user) { die('Ошибка: пользователь не найден'); }
$is_admin = isAdmin();
$csrf_token = CSRF::generateToken();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Загрузка работы — Конкурс pweb.рф</title>
<link rel="stylesheet" href="style.css">
<style>
/* ===== Шапка ===== */
header { text-align: center; padding: 30px 20px 20px; }
header h1 { font-size: 2em; margin-bottom: 0; line-height: 1.3; }
header .subtitle { font-size: 1.1em; opacity: 0.85; margin-bottom: 12px; line-height: 1.5; }
.user-info { font-size: 1.05em; margin-bottom: 18px; line-height: 1.6; display: flex; align-items: center; justify-content: center; flex-wrap: wrap; gap: 10px; }
.user-info .admin-badge { background: #ffc107; color: #333; padding: 4px 14px; border-radius: 50px; font-size: 0.85em; font-weight: 600; letter-spacing: 0.3px; }
.header-nav { display: flex; justify-content: center; gap: 12px; flex-wrap: wrap; margin-top: 10px; }
.nav-btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border-radius: 50px; text-decoration: none; color: #fff; font-size: 0.95em; font-weight: 500; background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.25); backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px); transition: all 0.25s ease; line-height: 1.4; }
.nav-btn:hover { background: rgba(255,255,255,0.22); border-color: rgba(255,255,255,0.5); transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
.nav-btn svg { width: 18px; height: 18px; flex-shrink: 0; transition: transform 0.25s ease; }
.nav-btn:hover svg { transform: scale(1.15); }
.nav-btn.accent { background: rgba(255,255,255,0.95); color: #5a4fcf; border-color: transparent; font-weight: 600; box-shadow: 0 4px 14px rgba(0,0,0,0.2); }
.nav-btn.accent:hover { background: #fff; box-shadow: 0 6px 20px rgba(0,0,0,0.25); }
.nav-icon { stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; fill: none; }

/* ===== Переключатель номинаций ===== */
.nomination-selector { margin-bottom: 30px; }
.nomination-selector h2 { text-align: center; color: #333; margin-bottom: 20px; font-size: 1.4em; }
.nomination-cards { 
    display: flex; 
    gap: 20px; 
    margin-top: 15px; 
}
.nomination-cards .nomination-card { 
    flex: 1; 
}
@media (max-width: 768px) {
    .nomination-cards { 
        flex-direction: column; 
    }
}
.nomination-card { cursor: pointer; }
.nomination-card input[type="radio"] { display: none; }
.nomination-card .card-content { border: 2px solid #e0e0e0; border-radius: 12px; padding: 25px 20px; text-align: center; transition: all 0.3s; background: white; height: 100%; box-sizing: border-box; }
.nomination-card input[type="radio"]:checked + .card-content { border-color: #667eea; background: #f8f9ff; box-shadow: 0 4px 12px rgba(102,126,234,0.2); }
.nomination-card:hover .card-content { border-color: #667eea; transform: translateY(-2px); }
.card-icon { margin-bottom: 10px; }
.card-icon svg { width: 48px; height: 48px; }
.card-title { font-size: 1.2em; font-weight: 600; color: #333; margin-bottom: 8px; }
.card-desc { color: #666; font-size: 0.85em; line-height: 1.4; }

/* ===== Формы номинаций ===== */
.nomination-form { display: none; }
.nomination-form.active { display: block; }

/* ===== Общие стили ===== */
.file-name.is-zip { color: #f0a500; font-weight: bold; }
.file-name.has-path { color: #667eea; font-size: 0.9em; }
.file-name.is-index { color: #28a745; font-weight: bold; }
.upload-buttons { display: flex; gap: 10px; margin-top: 15px; flex-wrap: wrap; justify-content: center; }
.upload-buttons .btn { flex: 1; min-width: 150px; max-width: 220px; }
.debug-info { margin-top: 10px; padding: 10px; background: #f0f0f0; border-radius: 5px; font-size: 0.85em; display: none; }
.form-group select { width: 100%; padding: 12px; border: 2px solid #e0e0e0; border-radius: 8px; font-size: 1em; background: white; cursor: pointer; font-family: inherit; appearance: none; -webkit-appearance: none; background-image: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23667eea' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e"); background-repeat: no-repeat; background-position: right 12px center; background-size: 20px; padding-right: 40px; }
.form-group select:focus { outline: none; border-color: #667eea; }
.form-group select.error { border-color: #dc3545; background-color: #fff5f5; }
.form-group select option[value="0"] { color: #999; }
.lvl-hint { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px; }
.lvl-hint span { font-size: 0.8em; padding: 4px 10px; background: #f0f2ff; color: #667eea; border-radius: 12px; }

/* Прогресс-бар */
#progressContainer { display: none; margin-top: 20px; padding: 20px; background: #f8f9ff; border: 2px solid #667eea; border-radius: 12px; }
.progress-track { background: #e0e0e0; border-radius: 10px; overflow: hidden; height: 30px; position: relative; }
.progress-fill { background: linear-gradient(90deg, #667eea 0%, #764ba2 100%); height: 100%; width: 0%; transition: width 0.3s ease; border-radius: 10px; }
.progress-text { position: absolute; top: 50%; left: 50%; transform: translate(-50%,-50%); font-weight: bold; color: #333; }

/* Зоны загрузки для рисунков и конструктора */
#dropZoneDrawing, #dropZoneConstructor { transition: all 0.3s; }
#dropZoneDrawing.dragover, #dropZoneConstructor.dragover { border-color: #667eea !important; background: #f8f9ff !important; }

/* ===== Результат успешной загрузки ===== */
.result.success {
    background: #d4edda;
    border: 2px solid #28a745;
    border-radius: 12px;
    padding: 25px;
    margin-top: 20px;
    color: #155724;
}
.result.success h3 { color: #155724; margin-bottom: 15px; }
.success-info {
    background: #fff3cd;
    border-left: 4px solid #ffc107;
    padding: 12px 16px;
    border-radius: 6px;
    margin: 15px 0;
    color: #856404;
    font-size: 0.95em;
    line-height: 1.5;
}
.success-info strong { color: #664d03; }
.success-actions {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 20px;
    justify-content: center;
}
.success-actions .btn {
    padding: 12px 24px;
    border-radius: 8px;
    text-decoration: none;
    font-weight: 600;
    font-size: 1em;
    color: #fff !important;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: all 0.3s;
    border: none;
    cursor: pointer;
}
.success-actions .btn-secondary { background: #6c757d; }
.success-actions .btn-secondary:hover { background: #5a6268; transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }

/* ===== Информация об иконке ===== */
.icon-info {
    margin-top: 15px;
    padding: 12px 16px;
    background: #f0f4ff;
    border-left: 3px solid #667eea;
    border-radius: 6px;
    text-align: left;
    font-size: 0.88em;
    color: #4a5568;
    line-height: 1.5;
}
.icon-info strong { color: #4a5568; }
.icon-info code {
    background: #e0e7ff;
    color: #4338ca;
    padding: 1px 6px;
    border-radius: 3px;
    font-size: 0.95em;
}
.icon-info .icon-hint {
    display: flex;
    align-items: flex-start;
    gap: 8px;
}
.icon-info .icon-hint-icon {
    flex-shrink: 0;
    line-height: 1;
    margin-top: 2px;
}
.icon-info .icon-hint-icon svg {
    width: 24px;
    height: 24px;
}

/* ===== SVG-иконки ===== */
.icon {
    display: inline-block;
    vertical-align: middle;
    flex-shrink: 0;
}

/* Для кнопок */
.btn svg {
    width: 18px;
    height: 18px;
    margin-right: 6px;
}

/* Для заголовков секций */
h2 svg, h3 svg {
    width: 24px;
    height: 24px;
    margin-right: 8px;
    vertical-align: middle;
}

/* Для upload-icon */
.upload-icon {
    margin-bottom: 15px;
    opacity: 0.6;
}
.upload-icon svg {
    width: 64px;
    height: 64px;
}

/* ===== Фон страницы ===== */
body {
    margin: 0 !important;
    padding: 0 !important;
    min-height: 100vh;
    background-color: #eef1f6;
    background-image: url('../jpg/emblem1.png'), url('../jpg/bottom.png');
    background-position: top center, bottom center;
    background-size: 100% auto, 100% auto;
    background-repeat: no-repeat, no-repeat;
    background-attachment: fixed, fixed;
    background-origin: border-box;
}

/* ===== Парящий контейнер ===== */
.container {
    position: relative;
    z-index: 1;
    max-width: 1000px;
    margin: 100px auto 140px;
    border-radius: 20px;
    overflow: hidden;
    box-shadow: 0 15px 50px rgba(0, 0, 0, 0.25), 0 5px 15px rgba(0, 0, 0, 0.1);
    background: #fff;
}

@media (max-width: 1040px) {
    .container { margin: 140px 15px 90px; }
    .upload-form { padding: 20px; }
}
</style>
</head>
<body>
<div class="container">
    <header>
        <h1>Загрузка работы</h1>
        <p class="subtitle">конкурс интерактивных страниц "Планета Web"</p>
        <div class="user-info">
            <span>
                <svg class="nav-icon" viewBox="0 0 24 24" style="width:18px;height:18px;vertical-align:middle;margin-right:4px;">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                <?= htmlspecialchars($user['user_lastname'] . ' ' . $user['user_name']) ?>
            </span>
            <?php if ($is_admin): ?><span class="admin-badge">Администратор</span><?php endif; ?>
        </div>
        <nav class="header-nav">
            <a href="user_panel.php" class="nav-btn">
                <svg class="nav-icon" viewBox="0 0 24 24">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                Мои работы
            </a>
            <?php if ($is_admin): ?>
            <a href="admin_panel.php" class="nav-btn">
                <svg class="nav-icon" viewBox="0 0 24 24">
                    <circle cx="12" cy="12" r="3"/>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>
                </svg>
                Админ-панель
            </a>
            <?php endif; ?>
            <a href="../index.html" class="nav-btn accent">
                <svg class="nav-icon" viewBox="0 0 24 24">
                    <path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/>
                    <path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/>
                    <path d="M4 22h16"/>
                    <path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20 7 22"/>
                    <path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20 17 22"/>
                    <path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/>
                </svg>
                Все работы
            </a>
        </nav>
    </header>

    <div class="upload-form">
        <div class="nomination-selector">
            <h2>Выберите номинацию</h2>
            <div class="nomination-cards">
                <label class="nomination-card">
                    <input type="radio" name="nomination" value="site" checked>
                    <div class="card-content">
                        <div class="card-icon"><?= icon('globe', 48, '#667eea') ?></div>
                        <div class="card-title">Сайт</div>
                        <div class="card-desc">Создание интерактивной веб-страницы с нуля</div>
                    </div>
                </label>
                <label class="nomination-card">
                    <input type="radio" name="nomination" value="drawing">
                    <div class="card-content">
                        <div class="card-icon"><?= icon('palette', 48, '#667eea') ?></div>
                        <div class="card-title">Рисунок сайта</div>
                        <div class="card-desc">Дизайн-макет с текстовой аннотацией</div>
                    </div>
                </label>
                <label class="nomination-card">
                    <input type="radio" name="nomination" value="constructor">
                    <div class="card-content">
                        <div class="card-icon"><?= icon('wrench', 48, '#667eea') ?></div>
                        <div class="card-title">Сайт на конструкторе</div>
                        <div class="card-desc">Ссылка на готовый сайт + скриншоты</div>
                    </div>
                </label>
            </div>
        </div>

        <form id="uploadForm" enctype="multipart/form-data" novalidate>
            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
            <input type="hidden" name="nomination" id="nominationField" value="site">

            <div class="form-section">
                <h2><?= icon('clipboard') ?> Информация о работе</h2>
                <div class="form-group">
                    <label>ФИО участников *</label>
                    <input type="text" id="participant_name" name="participant_name" 
                        placeholder="Иванов Иван Иванович, Петров Пётр Петрович" required>
                    <small style="color:#666;font-size:0.85em;">Если участников несколько — перечислите через запятую</small>
                </div>

                <div class="form-group">
                    <label>Образовательное учреждение с населённым пунктом *</label>
                    <input type="text" id="educational_institution" name="educational_institution" 
                        placeholder="МБОУ гимназия имени Ф.К. Салманова, г. Сургут" required>
                </div>

                <div class="form-group">
                    <label>ФИО руководителя проекта *</label>
                    <input type="text" id="teacher" name="teacher" 
                        placeholder="Перепяткин Павел Дмитриевич" required>
                </div>
                <div class="form-group">
                    <label for="user_lvl">Уровень образования *</label>
                    <select id="user_lvl" name="user_lvl" required>
                        <option value="0" disabled selected>Выберите уровень образования</option>
                        <option value="1">🧸 Воспитанники детского сада</option>
                        <option value="2">🎒 Ученики 1-4 класса</option>
                        <option value="3">📚 Ученики 5-8 класса</option>
                        <option value="4">🎓 Ученики 9-11 класса</option>
                        <option value="5">🎓 Студенты</option>
                    </select>
                    <div class="lvl-hint"><span>От категории зависит распределение мест в конкурсе</span></div>
                </div>
                <div class="form-group">
                    <label for="project_name">Название работы *</label>
                    <input type="text" id="project_name" name="project_name" placeholder="Например: Интерактивная карта России" required>
                </div>
                <div class="form-group">
                    <label for="description">Описание работы *</label>
                    <textarea id="description" name="description" rows="4" placeholder="Кратко опишите вашу работу" required></textarea>
                </div>
            </div>

            <!-- Форма для номинации "Сайт" -->
            <div id="site-form" class="nomination-form active">
                <div class="form-section">
                    <h2><?= icon('folder') ?> Загрузка файлов</h2>
                    <div class="file-upload-area" id="dropZone">
                        <div class="upload-icon"><?= icon('folder', 64, '#667eea') ?></div>
                        <p class="upload-text">Перетащите файлы, папку или ZIP-архив сюда</p>
                        <p class="file-types">
                            <strong>Три способа загрузки:</strong><br>
                            1️⃣ <strong>Файлами</strong> — выберите все файлы сразу<br>
                            2️⃣ <strong>Папкой</strong> — выберите папку с проектом (структура папок сохраняется)<br>
                            3️⃣ <strong>Архивом</strong> — один файл <code>.zip</code> (до 30 MB)<br><br>
                            Разрешённые типы: HTML, CSS, JS, JSON, JPG, PNG, GIF, SVG, WEBP, BMP, ICO, MP3, WAV, OGG, WEBM, MP4, TTF, OTF, WOFF, WOFF2, EOT, XML, CSV, TXT, MD, ZIP<br>
                            Максимальный размер: 10 MB на файл, 50 MB суммарно
                        </p>
                        <div class="upload-buttons">
                            <button type="button" class="btn btn-secondary" onclick="document.getElementById('fileInput').click()">
                                <?= icon('file') ?> Выбрать файлы
                            </button>
                            <button type="button" class="btn btn-secondary" onclick="document.getElementById('folderInput').click()">
                                <?= icon('folder') ?> Выбрать папку
                            </button>
                            <button type="button" class="btn btn-secondary" onclick="document.getElementById('zipInput').click()">
                                <?= icon('package') ?> Выбрать ZIP
                            </button>
                        </div>
                        <input type="file" id="fileInput" name="files[]" multiple
                               accept=".html,.css,.js,.json,.jpg,.jpeg,.png,.gif,.svg,.webp,.bmp,.ico,.mp3,.wav,.ogg,.webm,.mp4,.ttf,.otf,.woff,.woff2,.eot,.xml,.csv,.txt,.md,.zip" style="display: none;">
                        <input type="file" id="folderInput" name="folder[]" webkitdirectory directory multiple style="display: none;">
                        <input type="file" id="zipInput" name="zip" accept=".zip" style="display: none;">
                    </div>
                    <div id="fileList" class="file-list"></div>
                    <div id="debugInfo" class="debug-info"></div>
                    
                    <div class="icon-info">
                        <div class="icon-hint">
                            <span class="icon-hint-icon"><?= icon('image', 24, '#667eea') ?></span>
                            <div>
                                <strong>Иконка проекта.</strong> Чтобы задать свою иконку, добавьте файл с именем 
                                <code>ico.png</code>, <code>ico.jpg</code> или <code>ico.gif</code> в корень проекта — 
                                он будет использован как обложка работы. Если такого файла нет, система автоматически 
                                возьмёт первую найденную картинку из проекта.
                            </div>
                        </div>
                    </div>
                </div>
                <div class="form-section">
                    <h2><?= icon('alert') ?> Требования к материалам</h2>
                    <ul class="requirements">
                        <li>Главный файл должен называться <code>index.html</code></li>
                        <li>Все ресурсы (CSS, JS, изображения, аудио, видео, шрифты) должны быть в той же папке</li>
                        <li>Не используйте внешние зависимости (CDN, внешние скрипты)</li>
                        <li>JavaScript разрешён (inline и внешние файлы) — но без опасных функций</li>
                        <li>Inline-обработчики разрешены: <code>onclick</code>, <code>onload</code>, <code>onerror</code> и т.д.</li>
                        <li>Запрещены: <code>fetch()</code>, <code>document.cookie</code>, <code>window.open()</code>, <code>WebSocket</code>, <code>localStorage</code></li>
                        <li>Запрещены: <code>object</code>, <code>embed</code>, <code>applet</code></li>
                        <li><code>&lt;iframe&gt;</code> разрешён только для YouTube, Vimeo, Rutube, VK Video</li>
                        <li><code>&lt;form&gt;</code> разрешён без внешнего action (для форм ответов в ребусах)</li>
                        <li>Если загружаете <code>.zip</code> — внутри должен быть <code>index.html</code> в корне</li>
                        <li>Архив/папка может содержать подпапки (assets/, css/, images/ и т.д.)</li>
                    </ul>
                </div>
            </div>

            <!-- Форма для номинации "Рисунок" -->
            <div id="drawing-form" class="nomination-form">
                <div class="form-section">
                    <h2><?= icon('image') ?> Загрузка материалов</h2>
                    <div class="file-upload-area" id="dropZoneDrawing">
                        <div class="upload-icon"><?= icon('palette', 64, '#667eea') ?></div>
                        <p class="upload-text">Перетащите картинки и файл аннотации сюда</p>
                        <div class="upload-buttons">
                            <button type="button" class="btn btn-secondary" onclick="event.stopPropagation(); document.getElementById('drawingImages').click()">
                                <?= icon('image') ?> Выбрать картинки
                            </button>
                            <button type="button" class="btn btn-secondary" onclick="event.stopPropagation(); document.getElementById('drawingText').click()">
                                <?= icon('file') ?> Выбрать аннотацию
                            </button>
                        </div>
                        <input type="file" id="drawingImages" name="images[]" multiple
                               accept=".jpg,.jpeg,.png,.gif,.svg,.webp,.bmp,.ico" style="display: none;">
                        <input type="file" id="drawingText" name="annotation"
                               accept=".txt,.md,.rtf,.csv,.doc,.docx,.odt,.pdf,.ppt,.pptx,.odp,.xls,.xlsx,.ods,.html,.htm"
                               style="display: none;">
                    </div>
                    <div id="drawingFileList" class="file-list"></div>
                    
                    <div class="icon-info">
                        <div class="icon-hint">
                            <span class="icon-hint-icon"><?= icon('image', 24, '#667eea') ?></span>
                            <div>
                                <strong>Иконка проекта.</strong> Если хотите задать свою иконку — назовите одну из 
                                картинок <code>ico.png</code>, <code>ico.jpg</code> или <code>ico.gif</code>. 
                                Иначе в качестве иконки будет использована первая загруженная картинка.
                            </div>
                        </div>
                    </div>
                    
                    <div class="requirements">
                        <h3><?= icon('alert') ?> Требования:</h3>
                        <ul>
                            <li>Минимум 1 картинка, максимум 10</li>
                            <li>Обязателен файл аннотации: <strong>TXT, MD, PDF, DOC, DOCX, ODT, RTF, PPT, PPTX, XLS, XLSX, CSV, HTML</strong></li>
                            <li>Форматы картинок: JPG, PNG, GIF, SVG, WEBP, BMP, ICO</li>
                            <li>Максимальный размер одной картинки: 10 MB</li>
                            <li>Максимальный размер файла аннотации: 5 MB</li>
                            <li>Общий размер загрузки: до 50 MB</li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Форма для номинации "Сайт на конструкторе" -->
            <div id="constructor-form" class="nomination-form">
                <div class="form-section">
                    <h2><?= icon('link') ?> Ссылка на сайт</h2>
                    <div class="form-group">
                        <label for="constructor_url">URL вашего сайта *</label>
                        <input type="url" id="constructor_url" name="constructor_url"
                               placeholder="https://example.com">
                        <small>Вставьте полную ссылку на ваш сайт, созданный в конструкторе</small>
                    </div>
                </div>

                <div class="form-section">
                    <h2><?= icon('camera') ?> Скриншоты сайта</h2>
                    <div class="file-upload-area" id="dropZoneConstructor">
                        <div class="upload-icon"><?= icon('camera', 64, '#667eea') ?></div>
                        <p class="upload-text">Перетащите скриншоты вашего сайта сюда</p>
                        <div class="upload-buttons">
                            <button type="button" class="btn btn-secondary" onclick="event.stopPropagation(); document.getElementById('constructorImages').click()">
                                <?= icon('image') ?> Выбрать картинки
                            </button>
                        </div>
                        <input type="file" id="constructorImages" name="images[]" multiple
                               accept=".jpg,.jpeg,.png,.gif,.svg,.webp,.bmp,.ico" style="display: none;">
                    </div>
                    <div id="constructorFileList" class="file-list"></div>
                    
                    <div class="icon-info">
                        <div class="icon-hint">
                            <span class="icon-hint-icon"><?= icon('image', 24, '#667eea') ?></span>
                            <div>
                                <strong>Иконка проекта.</strong> Если хотите задать свою иконку — назовите одну из 
                                картинок <code>ico.png</code>, <code>ico.jpg</code> или <code>ico.gif</code>. 
                                Иначе в качестве иконки будет использована первая загруженная картинка.
                            </div>
                        </div>
                    </div>
                    
                    <div class="requirements">
                        <h3><?= icon('alert') ?> Требования:</h3>
                        <ul>
                            <li>Минимум 1 скриншот, максимум 10</li>
                            <li>Форматы картинок: JPG, PNG, GIF, SVG, WEBP, BMP, ICO</li>
                            <li>Максимальный размер одной картинки: 10 MB</li>
                            <li>Общий размер загрузки: до 50 MB</li>
                            <li>Рекомендуется первый скриншот — главный экран сайта</li>
                        </ul>
                    </div>
                </div>

                <div class="form-section">
                    <h3><?= icon('info') ?> Требования к сайту</h3>
                    <ul class="requirements">
                        <li>Сайт должен быть доступен по ссылке</li>
                        <li>Сайт должен быть создан в любом конструкторе (Tilda, Wix, WordPress и т.д.)</li>
                        <li>Сайт должен соответствовать теме конкурса</li>
                    </ul>
                </div>
            </div>

            <button type="submit" class="btn btn-primary" id="submitBtn">
                <span class="btn-text"><?= icon('rocket') ?> Загрузить и опубликовать</span>
                <span class="btn-loader" style="display: none;"><?= icon('clock') ?> Загрузка...</span>
            </button>
        </form>

        <div id="progressContainer">
            <h3 style="color:#667eea; margin-bottom:15px;"><?= icon('clock') ?> Загрузка проекта...</h3>
            <div class="progress-track">
                <div class="progress-fill" id="progressBar"></div>
                <div class="progress-text" id="progressPercent">0%</div>
            </div>
            <div id="progressStage" style="margin-top:12px; color:#666; font-size:0.95em;">Подготовка файлов...</div>
            <div id="progressDetails" style="margin-top:8px; color:#888; font-size:0.85em;"></div>
        </div>

        <div id="result" class="result" style="display: none;"></div>
    </div>
</div>

<script>
// ===== Переключение номинаций =====
document.querySelectorAll('input[name="nomination"]').forEach(radio => {
    radio.addEventListener('change', (e) => {
        const nomination = e.target.value;
        document.getElementById('nominationField').value = nomination;
        document.querySelectorAll('.nomination-form').forEach(f => f.classList.remove('active'));

        const constructorUrl = document.getElementById('constructor_url');
        const drawingImages = document.getElementById('drawingImages');
        const drawingText = document.getElementById('drawingText');
        const constructorImages = document.getElementById('constructorImages');
        if (constructorUrl) constructorUrl.removeAttribute('required');
        if (drawingImages) drawingImages.removeAttribute('required');
        if (drawingText) drawingText.removeAttribute('required');
        if (constructorImages) constructorImages.removeAttribute('required');

        if (nomination === 'site') {
            document.getElementById('site-form').classList.add('active');
        } else if (nomination === 'drawing') {
            document.getElementById('drawing-form').classList.add('active');
            if (drawingImages) drawingImages.setAttribute('required', 'required');
            if (drawingText) drawingText.setAttribute('required', 'required');
        } else if (nomination === 'constructor') {
            document.getElementById('constructor-form').classList.add('active');
            if (constructorUrl) constructorUrl.setAttribute('required', 'required');
            if (constructorImages) constructorImages.setAttribute('required', 'required');
        }
    });
});

// ===== Загрузка файлов (номинация "Сайт") =====
const dropZone = document.getElementById('dropZone');
const fileInput = document.getElementById('fileInput');
const folderInput = document.getElementById('folderInput');
const zipInput = document.getElementById('zipInput');
const fileList = document.getElementById('fileList');
const debugInfo = document.getElementById('debugInfo');
const form = document.getElementById('uploadForm');
const submitBtn = document.getElementById('submitBtn');
const result = document.getElementById('result');
const userLvlSelect = document.getElementById('user_lvl');
const progressContainer = document.getElementById('progressContainer');
const progressBar = document.getElementById('progressBar');
const progressPercent = document.getElementById('progressPercent');
const progressStage = document.getElementById('progressStage');
const progressDetails = document.getElementById('progressDetails');

let selectedFiles = [];

dropZone.addEventListener('dragover', (e) => { e.preventDefault(); dropZone.classList.add('dragover'); });
dropZone.addEventListener('dragleave', () => { dropZone.classList.remove('dragover'); });
dropZone.addEventListener('drop', (e) => {
    e.preventDefault(); dropZone.classList.remove('dragover');
    const items = e.dataTransfer.items;
    const entries = [];
    if (items && items.length > 0 && items[0].webkitGetAsEntry) {
        for (let i = 0; i < items.length; i++) {
            const entry = items[i].webkitGetAsEntry();
            if (entry) entries.push(entry);
        }
        if (entries.length > 0) {
            processEntries(entries).then(files => { addFiles(files); })
                .catch(err => { showError('Ошибка чтения папки: ' + err.message); });
            return;
        }
    }
    handleFiles(e.dataTransfer.files);
});
dropZone.addEventListener('click', (e) => {
    if (e.target.tagName !== 'BUTTON' && !e.target.closest('button')) fileInput.click();
});

fileInput.addEventListener('change', (e) => { handleFiles(e.target.files); fileInput.value = ''; });

folderInput.addEventListener('change', (e) => {
    const files = [];
    const basePath = e.target.files[0]?.webkitRelativePath?.split('/')[0] || '';
    Array.from(e.target.files).forEach(file => {
        let relativePath = file.webkitRelativePath;
        if (basePath && relativePath.startsWith(basePath + '/')) {
            relativePath = relativePath.substring(basePath.length + 1);
        }
        const renamed = new File([file], relativePath, { type: file.type });
        files.push(renamed);
    });
    addFiles(files);
    folderInput.value = '';
});

zipInput.addEventListener('change', (e) => {
    if (e.target.files.length > 0) addFiles(Array.from(e.target.files));
    zipInput.value = '';
});

function readEntry(entry, path = '') {
    return new Promise((resolve, reject) => {
        if (entry.isFile) {
            entry.file(file => { resolve([new File([file], path + file.name, { type: file.type })]); }, reject);
        } else if (entry.isDirectory) {
            const reader = entry.createReader();
            const allEntries = [];
            const readBatch = () => {
                reader.readEntries(entries => {
                    if (entries.length === 0) {
                        Promise.all(allEntries.map(e => readEntry(e, path + entry.name + '/')))
                            .then(results => resolve(results.flat()))
                            .catch(reject);
                    } else { allEntries.push(...entries); readBatch(); }
                }, reject);
            };
            readBatch();
        } else { resolve([]); }
    });
}
function processEntries(entries) { return Promise.all(entries.map(e => readEntry(e, ''))).then(results => results.flat()); }

function handleFiles(files) {
    const newFiles = Array.from(files).filter(file => {
        if (file.size === 0) { console.warn('Пропущен пустой файл:', file.name); return false; }
        return true;
    });
    addFiles(newFiles);
}
function addFiles(newFiles) {
    if (newFiles.length === 0) { showError('Не выбраны файлы для загрузки'); return; }
    selectedFiles = [...selectedFiles, ...newFiles];
    displayFiles(); updateDebugInfo();
}
function displayFiles() {
    fileList.innerHTML = '';
    if (selectedFiles.length === 0) { fileList.style.display = 'none'; return; }
    fileList.style.display = 'block';
    selectedFiles.forEach((file, index) => {
        const fileItem = document.createElement('div');
        fileItem.className = 'file-item';
        const name = file.name;
        const isIndex = name.toLowerCase() === 'index.html' || name.toLowerCase().endsWith('/index.html');
        const isZip = name.toLowerCase().endsWith('.zip');
        const hasPath = name.includes('/');
        let icon = '', className = '';
        if (isIndex) { icon = '⭐ '; className = 'is-index'; }
        else if (isZip) { icon = '📦 '; className = 'is-zip'; }
        else if (hasPath) { icon = '📄 '; className = 'has-path'; }
        const displayName = name.length > 60 ? '...' + name.slice(-57) : name;
        fileItem.innerHTML = `<span class="file-name ${className}" title="${name}">${icon}${displayName}</span><span class="file-size">${formatFileSize(file.size)}</span><button type="button" class="remove-file" onclick="removeFile(${index})" title="Удалить">×</button>`;
        fileList.appendChild(fileItem);
    });
}
function removeFile(index) { selectedFiles.splice(index, 1); displayFiles(); updateDebugInfo(); }
function formatFileSize(bytes) {
    if (bytes === 0) return '0 Bytes';
    const k = 1024; const sizes = ['Bytes', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return Math.round(bytes / Math.pow(k, i) * 100) / 100 + ' ' + sizes[i];
}
function updateDebugInfo() {
    if (selectedFiles.length === 0) { debugInfo.style.display = 'none'; return; }
    const hasIndex = selectedFiles.some(file => { const name = file.name.toLowerCase(); return name === 'index.html' || name.endsWith('/index.html'); });
    const hasZip = selectedFiles.some(file => file.name.toLowerCase().endsWith('.zip'));
    debugInfo.innerHTML = `<strong>Отладка:</strong><br>Файлов выбрано: ${selectedFiles.length}<br>index.html найден: ${hasIndex ? '✅' : '❌'}<br>ZIP найден: ${hasZip ? '✅' : '❌'}<br>Уровень образования: ${userLvlSelect.value !== '0' ? '✅ ' + userLvlSelect.options[userLvlSelect.selectedIndex].text : '❌ не выбран'}<br><br><strong>Список файлов (с путями):</strong><br>${selectedFiles.map(f => `• ${f.name} (${formatFileSize(f.size)})`).join('<br>')}`;
    debugInfo.style.display = 'block';
}

// ===== ЗАГРУЗКА ДЛЯ НОМИНАЦИИ "РИСУНОК" =====
const dropZoneDrawing = document.getElementById('dropZoneDrawing');
const drawingImagesInput = document.getElementById('drawingImages');
const drawingTextInput = document.getElementById('drawingText');
const drawingFileList = document.getElementById('drawingFileList');

let drawingImagesList = [];
let drawingTextFile = null;

const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'bmp', 'ico'];
const DOC_EXTS = ['txt', 'md', 'rtf', 'csv', 'doc', 'docx', 'odt', 'pdf', 
                  'ppt', 'pptx', 'odp', 'xls', 'xlsx', 'ods', 'html', 'htm'];

if (dropZoneDrawing) {
    dropZoneDrawing.addEventListener('dragover', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropZoneDrawing.classList.add('dragover');
    });
    dropZoneDrawing.addEventListener('dragleave', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropZoneDrawing.classList.remove('dragover');
    });
    dropZoneDrawing.addEventListener('drop', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropZoneDrawing.classList.remove('dragover');
        
        const files = Array.from(e.dataTransfer.files);
        files.forEach(file => {
            const ext = file.name.split('.').pop().toLowerCase();
            if (IMAGE_EXTS.includes(ext)) {
                drawingImagesList.push(file);
            } else if (DOC_EXTS.includes(ext)) {
                drawingTextFile = file;
            }
        });
        updateDrawingFileList();
    });
}

if (drawingImagesInput) {
    drawingImagesInput.addEventListener('change', (e) => {
        const files = Array.from(e.target.files);
        drawingImagesList = [...drawingImagesList, ...files];
        updateDrawingFileList();
        drawingImagesInput.value = '';
    });
}

if (drawingTextInput) {
    drawingTextInput.addEventListener('change', (e) => {
        if (e.target.files.length > 0) {
            drawingTextFile = e.target.files[0];
            updateDrawingFileList();
        }
        drawingTextInput.value = '';
    });
}

function updateDrawingFileList() {
    if (!drawingFileList) return;
    
    let html = '';
    
    drawingImagesList.forEach((file, index) => {
        const ext = file.name.split('.').pop().toLowerCase();
        const isImage = IMAGE_EXTS.includes(ext);
        const icon = isImage ? '🖼️' : '📄';
        html += `<div class="file-item">
            <span class="file-name ${isImage ? 'has-path' : ''}">${icon} ${file.name}</span>
            <span class="file-size">${formatFileSize(file.size)}</span>
            <button type="button" class="remove-file" onclick="removeDrawingImage(${index})" title="Удалить">×</button>
        </div>`;
    });
    
    if (drawingTextFile) {
        html += `<div class="file-item">
            <span class="file-name">📄 ${drawingTextFile.name}</span>
            <span class="file-size">${formatFileSize(drawingTextFile.size)}</span>
            <button type="button" class="remove-file" onclick="removeDrawingText()" title="Удалить">×</button>
        </div>`;
    }
    
    drawingFileList.innerHTML = html;
    drawingFileList.style.display = html ? 'block' : 'none';
}

function removeDrawingImage(index) {
    drawingImagesList.splice(index, 1);
    updateDrawingFileList();
}

function removeDrawingText() {
    drawingTextFile = null;
    updateDrawingFileList();
}

// ===== ЗАГРУЗКА ДЛЯ НОМИНАЦИИ "КОНСТРУКТОР" =====
const dropZoneConstructor = document.getElementById('dropZoneConstructor');
const constructorImagesInput = document.getElementById('constructorImages');
const constructorFileList = document.getElementById('constructorFileList');

let constructorImagesList = [];

if (dropZoneConstructor) {
    dropZoneConstructor.addEventListener('dragover', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropZoneConstructor.classList.add('dragover');
    });
    dropZoneConstructor.addEventListener('dragleave', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropZoneConstructor.classList.remove('dragover');
    });
    dropZoneConstructor.addEventListener('drop', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropZoneConstructor.classList.remove('dragover');
        
        const files = Array.from(e.dataTransfer.files);
        files.forEach(file => {
            const ext = file.name.split('.').pop().toLowerCase();
            if (IMAGE_EXTS.includes(ext)) {
                constructorImagesList.push(file);
            }
        });
        updateConstructorFileList();
    });
}

if (constructorImagesInput) {
    constructorImagesInput.addEventListener('change', (e) => {
        const files = Array.from(e.target.files);
        constructorImagesList = [...constructorImagesList, ...files];
        updateConstructorFileList();
        constructorImagesInput.value = '';
    });
}

function updateConstructorFileList() {
    if (!constructorFileList) return;
    
    let html = '';
    
    constructorImagesList.forEach((file, index) => {
        html += `<div class="file-item">
            <span class="file-name has-path">🖼️ ${file.name}</span>
            <span class="file-size">${formatFileSize(file.size)}</span>
            <button type="button" class="remove-file" onclick="removeConstructorImage(${index})" title="Удалить">×</button>
        </div>`;
    });
    
    constructorFileList.innerHTML = html;
    constructorFileList.style.display = html ? 'block' : 'none';
}

function removeConstructorImage(index) {
    constructorImagesList.splice(index, 1);
    updateConstructorFileList();
}

// ===== Прогресс-бар =====
function showProgress() {
    progressContainer.style.display = 'block';
    setProgress(0, 'Подготовка файлов...', '');
}
function setProgress(percent, stage, details) {
    progressBar.style.width = percent + '%';
    progressPercent.textContent = Math.round(percent) + '%';
    progressStage.textContent = stage;
    progressDetails.textContent = details;
}
function hideProgress() {
    progressContainer.style.display = 'none';
}

// ===== Отправка формы =====
form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const nomination = document.getElementById('nominationField').value;

    if (userLvlSelect.value === '0' || !userLvlSelect.value) {
        userLvlSelect.classList.add('error');
        showError('Пожалуйста, выберите уровень образования');
        userLvlSelect.scrollIntoView({ behavior: 'smooth', block: 'center' });
        userLvlSelect.focus();
        return;
    }
    userLvlSelect.classList.remove('error');

    const descriptionField = document.getElementById('description');
    const descriptionValue = descriptionField.value.trim();
    if (!descriptionValue) {
        descriptionField.style.borderColor = '#dc3545';
        descriptionField.style.backgroundColor = '#fff5f5';
        showError('Пожалуйста, заполните описание работы');
        descriptionField.scrollIntoView({ behavior: 'smooth', block: 'center' });
        descriptionField.focus();
        return;
    }
    descriptionField.style.borderColor = '';
    descriptionField.style.backgroundColor = '';

    if (nomination === 'site') {
        if (selectedFiles.length === 0) { showError('Пожалуйста, выберите файлы'); return; }
        const hasIndex = selectedFiles.some(file => { const name = file.name.toLowerCase(); return name === 'index.html' || name.endsWith('/index.html'); });
        const hasZip = selectedFiles.some(file => file.name.toLowerCase().endsWith('.zip'));
        if (!hasIndex && !hasZip) { showError('Нужен файл index.html или архив .zip с index.html внутри'); return; }
    } else if (nomination === 'drawing') {
        if (drawingImagesList.length === 0) {
            showError('Пожалуйста, выберите хотя бы одну картинку');
            return;
        }
        if (!drawingTextFile) {
            showError('Пожалуйста, выберите файл аннотации');
            return;
        }
        if (drawingImagesList.length > 10) {
            showError('Максимум 10 картинок');
            return;
        }
    } else if (nomination === 'constructor') {
        const url = document.getElementById('constructor_url').value.trim();
        if (!url) { showError('Пожалуйста, вставьте ссылку на сайт'); return; }
        if (!url.startsWith('http://') && !url.startsWith('https://')) {
            showError('Ссылка должна начинаться с http:// или https://');
            return;
        }
        if (constructorImagesList.length === 0) {
            showError('Пожалуйста, добавьте хотя бы один скриншот сайта');
            return;
        }
        if (constructorImagesList.length > 10) {
            showError('Максимум 10 скриншотов');
            return;
        }
    }

    submitBtn.disabled = true;
    submitBtn.querySelector('.btn-text').style.display = 'none';
    submitBtn.querySelector('.btn-loader').style.display = 'inline';
    result.style.display = 'none';
    showProgress();

    const formData = new FormData();
    for (const [key, value] of new FormData(form).entries()) {
        if (key !== 'files[]' && key !== 'folder[]' && key !== 'images[]' && key !== 'annotation') {
            formData.append(key, value);
        }
    }

    if (nomination === 'site') {
        selectedFiles.forEach(file => {
            formData.append('files[]', file, file.name);
            formData.append('file_paths[]', file.name);
        });
    } else if (nomination === 'drawing') {
        drawingImagesList.forEach(img => {
            formData.append('images[]', img, img.name);
        });
        if (drawingTextFile) {
            formData.append('annotation', drawingTextFile, drawingTextFile.name);
        }
    } else if (nomination === 'constructor') {
        formData.append('constructor_url', document.getElementById('constructor_url').value.trim());
        constructorImagesList.forEach(img => {
            formData.append('images[]', img, img.name);
        });
    }

    try {
        const data = await uploadWithProgress(formData);
        if (data.success) { showSuccess(data); } else { showError(data.message); }
    } catch (error) {
        console.error('Upload error:', error);
        showError('Ошибка при загрузке: ' + error.message);
    } finally {
        submitBtn.disabled = false;
        submitBtn.querySelector('.btn-text').style.display = 'inline';
        submitBtn.querySelector('.btn-loader').style.display = 'none';
    }
});

function uploadWithProgress(formData) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.timeout = 600000;
        xhr.upload.addEventListener('progress', (e) => {
            if (e.lengthComputable) {
                const uploadPercent = (e.loaded / e.total) * 30;
                setProgress(uploadPercent, '📤 Отправка файлов на сервер...',
                    `${formatFileSize(e.loaded)} из ${formatFileSize(e.total)}`);
            }
        });
        xhr.addEventListener('load', () => {
            if (xhr.status >= 200 && xhr.status < 300) {
                try {
                    const data = JSON.parse(xhr.responseText);
                    setProgress(100, '✅ Готово!', '');
                    setTimeout(hideProgress, 500);
                    resolve(data);
                } catch (e) {
                    reject(new Error('Сервер вернул не JSON: ' + xhr.responseText.substring(0, 200)));
                }
            } else if (xhr.status === 504) {
                reject(new Error('⏱ Превышено время ожидания сервера (504). Попробуйте загрузить меньше файлов или файлы меньшего размера.'));
            } else {
                reject(new Error(`HTTP ${xhr.status}: ${xhr.responseText.substring(0, 200)}`));
            }
        });
        xhr.addEventListener('timeout', () => {
            reject(new Error('⏱ Превышено время ожидания. Попробуйте загрузить меньше файлов.'));
        });
        xhr.addEventListener('error', () => reject(new Error('Сетевая ошибка')));
        xhr.open('POST', 'upload.php', true);
        xhr.withCredentials = true;
        xhr.upload.addEventListener('loadend', () => {
            const stages = [
                { percent: 35, stage: '🔍 Проверка безопасности...', details: 'Анализ файлов' },
                { percent: 60, stage: '☁️ Загрузка на GitHub...', details: 'Отправка в репозиторий' },
                { percent: 92, stage: '💾 Сохранение в БД...', details: 'Регистрация работы' },
            ];
            let i = 0;
            (function next() {
                if (i < stages.length) {
                    setProgress(stages[i].percent, stages[i].stage, stages[i].details);
                    i++;
                    setTimeout(next, 500);
                }
            })();
        });
        xhr.send(formData);
    });
}

userLvlSelect.addEventListener('change', () => {
    if (userLvlSelect.value !== '0') userLvlSelect.classList.remove('error');
    updateDebugInfo();
});

function showSuccess(data) {
    result.className = 'result success';
    
    const hasGithub = data.data.github_url ? true : false;
    const iconInfo = data.data.icon_url 
        ? `<p><strong>Иконка:</strong> <a href="${data.data.icon_url}" target="_blank" style="color:#155724;word-break:break-all;">${data.data.icon_url}</a></p>`
        : '';
    
    result.innerHTML = `
        <h3>✅ ${data.message}</h3>
        <div class="success-info">
            <strong>⏳ Файлы проходят проверку.</strong><br>
            Ссылка станет активной в течение 10 минут.
        </div>
        <p><strong>ID заявки:</strong> ${data.data.id}</p>
        <p><strong>Категория:</strong> ${data.data.user_lvl_text}</p>
        <p><strong>Превью:</strong> <a href="${data.data.preview_url}" target="_blank" style="color:#155724;word-break:break-all;">${data.data.preview_url}</a></p>
        ${iconInfo}
        ${hasGithub ? `<p><strong>Репозиторий:</strong> <a href="${data.data.github_url}" target="_blank" style="color:#155724;word-break:break-all;">${data.data.github_url}</a></p>` : ''}
        <div class="success-actions">
            <a href="user_panel.php" class="btn btn-secondary">Мои работы</a>
        </div>
    `;
    result.style.display = 'block';
    form.reset();
    selectedFiles = [];
    drawingImagesList = [];
    drawingTextFile = null;
    constructorImagesList = [];
    displayFiles();
    updateDrawingFileList();
    updateConstructorFileList();
    hideProgress();
    result.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function showError(message) {
    hideProgress();
    result.className = 'result error';
    result.innerHTML = `<h3>❌ Ошибка</h3><pre>${message}</pre>`;
    result.style.display = 'block';
    result.scrollIntoView({ behavior: 'smooth', block: 'center' });
}
</script>
<?php 
require_once 'chatbot_widget.php'; 
// Убедитесь, что $user_id определён
/* if (!isset($user_id)) $user_id = getUserId();
require_once 'messenger_widget.php';*/
?> 
</body>
</html>