<?php
/**
 * Личный кабинет участника
 * Поддержка трёх номинаций: site, drawing, constructor
 * Поддержка новых полей: educational_institution, teacher
 */
session_start();
require_once 'config.php';
require_once 'security.php';
require_once 'csrf.php';
require_once 'github.php';
require_once 'fio_helper.php';

$user_id = getUserId();
if (!$user_id) {
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Требуется авторизация</title>';
    echo '<link rel="stylesheet" href="style.css"></head><body>';
    echo '<div class="container"><div style="padding:40px;text-align:center;">';
    echo '<h2>⚠️ Требуется авторизация</h2>';
    echo '<p>Войдите в свой аккаунт на основном сайте.</p>';
    echo '<a href="/" class="btn btn-primary" style="display:inline-block;width:auto;margin-top:20px;">На главную</a>';
    echo '</div></div></body></html>';
    exit;
}

$user = getUserData($user_id);
if (!$user) { die('Ошибка: пользователь не найден в базе данных'); }

$is_admin = isAdmin();
$csrf_token = CSRF::generateToken();
$error = '';
$success = '';

$current_year = (int)CONTEST_YEAR;

// ===== Обработка обновления работы =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update') {
    if (!CSRF::validateToken($_POST['csrf_token'] ?? '')) {
        $error = 'CSRF token недействителен';
    } else {
        $work_id = (int)$_POST['work_id'];
        if ($is_admin) {
            $stmt = $pdo->prepare("SELECT * FROM pw_project WHERE id = ?");
            $stmt->execute([$work_id]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM pw_project WHERE id = ? AND user_id = ?");
            $stmt->execute([$work_id, $user_id]);
        }
        $work = $stmt->fetch();
        
        if (!$work) {
            $error = 'Работа не найдена или нет доступа';
        } elseif ((int)$work['date'] < $current_year) {
            $error = 'Обновление работ прошлых лет запрещено. Год работы: ' . $work['date'];
        } else {
            try {
                $participant_name = trim($_POST['participant_name'] ?? '');
                $educational_institution = trim($_POST['educational_institution'] ?? '');
                $teacher = trim($_POST['teacher'] ?? '');
                $project_name = trim($_POST['project_name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $user_lvl = (int)($_POST['user_lvl'] ?? 0);
                $url_ico = trim($_POST['url_ico'] ?? '');
                
                if (empty($participant_name)) throw new Exception('Укажите ФИО участников');
                if (empty($educational_institution)) throw new Exception('Укажите образовательное учреждение');
                if (empty($teacher)) throw new Exception('Укажите ФИО руководителя');
                if (empty($project_name)) throw new Exception('Укажите название проекта');
                if (empty($description)) throw new Exception('Укажите описание работы');
                if (!in_array($user_lvl, [1, 2, 3, 4, 5])) throw new Exception('Выберите уровень образования');
                
                $url_game = $work['url_game'];
                if ($work['nomination'] === 'constructor') {
                    $new_url = trim($_POST['constructor_url'] ?? '');
                    if (!empty($new_url)) {
                        if (!preg_match('#^https?://#i', $new_url)) $new_url = 'https://' . $new_url;
                        if (filter_var($new_url, FILTER_VALIDATE_URL)) {
                            $url_game = $new_url;
                        } else {
                            throw new Exception('Некорректная ссылка на сайт');
                        }
                    }
                }
                
                $fio_game = fio_build($participant_name, $educational_institution, $teacher);
                
                $stmt = $pdo->prepare("
                    UPDATE pw_project 
                    SET FIO_game = ?, name_game = ?, goal_game = ?, user_lvl = ?, url_ico = ?, url_game = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $fio_game, $project_name, $description,
                    $user_lvl, $url_ico, $url_game, $work_id
                ]);
                
                if ($work['nomination'] !== 'constructor' && !empty($_FILES['files']['name'][0])) {
                    $files = []; $total_size = 0;
                    for ($i = 0; $i < count($_FILES['files']['name']); $i++) {
                        if ($_FILES['files']['error'][$i] === UPLOAD_ERR_OK) {
                            $files[] = [
                                'name' => $_FILES['files']['name'][$i],
                                'tmp_name' => $_FILES['files']['tmp_name'][$i],
                                'size' => $_FILES['files']['size'][$i]
                            ];
                            $total_size += $_FILES['files']['size'][$i];
                        }
                    }
                    if ($total_size > MAX_TOTAL_SIZE) {
                        throw new Exception("Общий размер файлов превышает " . (MAX_TOTAL_SIZE / 1024 / 1024) . " MB");
                    }
                    $temp_upload_dir = sys_get_temp_dir() . '/pweb_update_' . bin2hex(random_bytes(8));
                    $safe_files = [];
                    foreach ($files as $file) {
                        $safe_name = SecurityChecker::sanitizePath($file['name']);
                        $ext = strtolower(pathinfo($safe_name, PATHINFO_EXTENSION));
                        if (!in_array($ext, ALLOWED_EXTENSIONS)) throw new Exception("Недопустимый тип: '{$file['name']}'");
                        if ($file['size'] > MAX_FILE_SIZE) throw new Exception("Файл '{$file['name']}' слишком большой");
                        if (in_array($ext, IMAGE_EXTENSIONS)) {
                            if (!SecurityChecker::verifyImageFile($file['tmp_name'], $ext)) throw new Exception("Файл '{$file['name']}' повреждён или является программой");
                        }
                        $dest_path = $temp_upload_dir . '/' . $safe_name;
                        $dest_dir = dirname($dest_path);
                        if (!is_dir($dest_dir)) mkdir($dest_dir, 0755, true);
                        move_uploaded_file($file['tmp_name'], $dest_path);
                        $safe_files[] = ['name' => $safe_name, 'path' => $dest_path, 'ext' => $ext];
                    }
                    $all_errors = [];
                    foreach ($safe_files as $file) {
                        if ($file['ext'] === 'html') {
                            $errors = SecurityChecker::checkHTML($file['path']);
                            $all_errors = array_merge($all_errors, array_map(function($e) use ($file) { return "{$file['name']}: {$e}"; }, $errors));
                        } elseif ($file['ext'] === 'js') {
                            $errors = SecurityChecker::checkJS($file['path']);
                            $all_errors = array_merge($all_errors, array_map(function($e) use ($file) { return "{$file['name']}: {$e}"; }, $errors));
                        }
                    }
                    if (!empty($all_errors)) {
                        SecurityChecker::removeDirectory($temp_upload_dir);
                        throw new Exception("Проблемы в коде:\n" . implode("\n", $all_errors));
                    }
                    $has_index = false;
                    foreach ($safe_files as $file) {
                        if (strtolower($file['name']) === 'index.html') { $has_index = true; break; }
                    }
                    if (!$has_index) {
                        SecurityChecker::removeDirectory($temp_upload_dir);
                        throw new Exception("Должен быть файл index.html");
                    }
                    $github = new GitHubUploader();
                    $total_files = count($safe_files);
                    foreach ($safe_files as $index => $file) {
                        $repo_path = $work['directory_name'] . '/' . $file['name'];
                        $commit_message = "Обновление работы #{$work_id}: {$project_name}";
                        $github->uploadFile($file['path'], $repo_path, $commit_message);
                        if ($index < $total_files - 1) usleep(500000);
                    }
                    SecurityChecker::removeDirectory($temp_upload_dir);
                }
                $success = "Работа '{$project_name}' успешно обновлена!";
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
}

// ===== Обработка удаления работы =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    if (!CSRF::validateToken($_POST['csrf_token'] ?? '')) {
        $error = 'CSRF token недействителен';
    } else {
        $work_id = (int)$_POST['work_id'];

        // Админ может удалять любую работу, участник — только свою
        if ($is_admin) {
            $stmt_check = $pdo->prepare("SELECT date, name_game, user_id FROM pw_project WHERE id = ?");
            $stmt_check->execute([$work_id]);
        } else {
            $stmt_check = $pdo->prepare("SELECT date, name_game, user_id FROM pw_project WHERE id = ? AND user_id = ?");
            $stmt_check->execute([$work_id, $user_id]);
        }
        $work_to_delete = $stmt_check->fetch();

        if (!$work_to_delete) {
            $error = 'Работа не найдена или нет прав на удаление';
        } elseif ((int)$work_to_delete['date'] < $current_year) {
            $error = 'Удаление работ прошлых лет запрещено. Год работы: ' . $work_to_delete['date'];
        } else {
            $stmt = $pdo->prepare("UPDATE pw_project SET status = 'deleted' WHERE id = ?");
            $stmt->execute([$work_id]);

            // ===== ПОМЕТКА ПОСТА В VK =====
            require_once 'vk_publisher.php';
            try {
                $publisher = new VKPublisher();
                if ($publisher->isConfigured()) {
                    $vk_result = $publisher->deletePostByWorkId($work_id);
                    if ($vk_result['success']) {
                        $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)")
                            ->execute(['vk_delete_auto', "Пост VK для работы #{$work_id} помечен удалённым", $_SERVER['REMOTE_ADDR']]);
                    }
                }
            } catch (Throwable $e) {
                error_log('VK delete error: ' . $e->getMessage());
            }

            $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
            $stmt->execute(['user_delete', "Удалена работа #{$work_id} пользователем #{$user_id}", $_SERVER['REMOTE_ADDR']]);
            $success = "Работа удалена";
        }
    }
}

// ===== Загрузка списка работ =====
if ($is_admin) {
    $stmt = $pdo->query("
        SELECT p.*, u.user_name, u.user_lastname, u.user_email, u.privileges,
               vp.vk_post_id, vp.vk_owner_id
        FROM pw_project p
        LEFT JOIN users u ON p.user_id = u.id
        LEFT JOIN vk_publications vp ON vp.work_id = p.id
        WHERE p.status IN ('approved', 'quarantine', 'pending')
        ORDER BY p.id DESC
    ");
} else {
    $stmt = $pdo->prepare("
        SELECT p.*, u.user_name, u.user_lastname, u.user_email,
               vp.vk_post_id, vp.vk_owner_id
        FROM pw_project p
        LEFT JOIN users u ON p.user_id = u.id
        LEFT JOIN vk_publications vp ON vp.work_id = p.id
        WHERE p.user_id = ? AND p.status IN ('approved', 'quarantine', 'pending')
        ORDER BY p.id DESC
    ");
    $stmt->execute([$user_id]);
}
$user_works = $stmt->fetchAll();

// ===== Счётчики =====
$stats = ['site' => 0, 'drawing' => 0, 'constructor' => 0, 'quarantine' => 0, 'pending' => 0];
foreach ($user_works as $w) {
    $nom = $w['nomination'] ?? 'site';
    if (isset($stats[$nom])) $stats[$nom]++;
    if ($w['status'] === 'quarantine') $stats['quarantine']++;
    if ($w['status'] === 'pending') $stats['pending']++;
}

$nomination_labels = [
    'site' => '🌐 Сайт',
    'drawing' => '🎨 Рисунок сайта',
    'constructor' => '🛠️ Сайт на конструкторе'
];
$nomination_colors = [
    'site' => '#667eea',
    'drawing' => '#e94560',
    'constructor' => '#48bb78'
];
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Личный кабинет — Конкурс pweb.рф</title>
<link rel="stylesheet" href="style.css">
<style>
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
.works-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 20px; margin-top: 20px; }
.work-card { background: #f8f9ff; border: 2px solid #e0e0e0; border-radius: 12px; padding: 20px; transition: all 0.3s; }
.work-card:hover { border-color: #667eea; transform: translateY(-2px); box-shadow: 0 5px 15px rgba(102,126,234,0.2); }
.work-card.archive { opacity: 0.85; border-color: #ccc; background: #f5f5f5; }
.work-card.pending-card { border-left: 4px solid #17a2b8; background: #e8f4f8; }
.work-card h3 { color: #333; margin-bottom: 10px; font-size: 1.2em; word-break: break-word; }
.work-meta { color: #666; font-size: 0.9em; margin-bottom: 10px; line-height: 1.6; }
.work-meta strong { color: #333; }
.work-desc { color: #555; font-size: 0.95em; margin-bottom: 15px; line-height: 1.5; padding: 10px; background: white; border-radius: 6px; }
.work-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 15px; }
.btn-small { padding: 8px 14px; font-size: 0.9em; border-radius: 6px; text-decoration: none; display: inline-block; border: none; cursor: pointer; transition: all 0.3s; font-weight: 500; }
.btn-view { background: #28a745; color: white; } .btn-view:hover { background: #218838; }
.btn-github { background: #6c757d; color: white; } .btn-github:hover { background: #5a6268; }
.btn-update { background: #ffc107; color: #333; } .btn-update:hover { background: #ffb300; }
.btn-delete { background: #dc3545; color: white; } .btn-delete:hover { background: #c82333; }
.update-form { margin-top: 15px; padding: 25px; background: white; border-radius: 12px; border: 2px solid #ffc107; box-shadow: 0 4px 12px rgba(255,193,7,0.15); }
.update-form h4 { margin-bottom: 20px; color: #333; font-size: 1.3em; border-bottom: 2px solid #ffc107; padding-bottom: 10px; }
.update-form .form-group { margin-bottom: 20px; }
.update-form .form-group label { display: block; margin-bottom: 8px; font-weight: 600; color: #495057; font-size: 0.95em; }
.update-form .form-group input[type="text"],
.update-form .form-group input[type="url"],
.update-form .form-group textarea,
.update-form .form-group select { width: 100%; padding: 12px; border: 2px solid #e0e0e0; border-radius: 8px; font-size: 1em; font-family: inherit; transition: border-color 0.3s; box-sizing: border-box; }
.update-form .form-group input:focus,
.update-form .form-group textarea:focus,
.update-form .form-group select:focus { outline: none; border-color: #ffc107; }
.update-form .form-group textarea { min-height: 100px; resize: vertical; }
.update-form .form-group input[type="file"] { width: 100%; padding: 10px; border: 2px dashed #e0e0e0; border-radius: 8px; background: #f8f9ff; }
.update-form .form-section { margin-bottom: 25px; padding-bottom: 20px; border-bottom: 1px solid #e9ecef; }
.update-form .form-section:last-child { border-bottom: none; margin-bottom: 0; padding-bottom: 0; }
.update-form .form-section h5 { color: #667eea; margin-bottom: 15px; font-size: 1.1em; }
.update-form .btn-row { display: flex; gap: 10px; margin-top: 20px; }
.update-form .btn-row button { flex: 1; }
.author-info { background: #e3f2fd; padding: 8px 12px; border-radius: 6px; font-size: 0.85em; margin-bottom: 10px; }
.admin-badge-small { background: #ffc107; color: #333; padding: 2px 8px; border-radius: 10px; font-size: 0.75em; font-weight: bold; margin-left: 5px; }
.empty-state { text-align: center; padding: 60px 20px; background: #f8f9ff; border-radius: 12px; border: 2px dashed #667eea; }
.empty-state h3 { color: #667eea; margin-bottom: 15px; }
.stats-bar { display: flex; gap: 20px; margin-bottom: 30px; flex-wrap: wrap; }
.stat-item { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 15px 25px; border-radius: 10px; flex: 1; min-width: 150px; text-align: center; }
.stat-item .number { font-size: 2em; font-weight: bold; }
.stat-item .label { font-size: 0.9em; opacity: 0.9; }
.alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; }
.alert-error { background: #f8d7da; border: 2px solid #dc3545; color: #721c24; }
.alert-success { background: #d4edda; border: 2px solid #28a745; color: #155724; }
.section-title { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
.status-badge { display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 0.85em; font-weight: 600; margin-left: 8px; }
.status-approved { background: #d4edda; color: #155724; }
.status-quarantine { background: #fff3cd; color: #856404; }
.status-pending { background: #d1ecf1; color: #0c5460; }
.nomination-badge { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 0.8em; font-weight: 600; color: white; margin-bottom: 8px; }
.preview-img { width: 100%; max-height: 180px; object-fit: cover; border-radius: 8px; margin-bottom: 10px; background: #eee; }
.archive-badge { display: inline-block; padding: 4px 10px; background: #e9ecef; color: #6c757d; border-radius: 12px; font-size: 0.8em; font-weight: 600; margin-left: 8px; }
.archive-notice { background: #fff3cd; border-left: 3px solid #ffc107; padding: 8px 12px; border-radius: 6px; font-size: 0.85em; color: #856404; margin-top: 10px; }
@media (max-width: 768px) { 
    .works-grid { grid-template-columns: 1fr; } 
    .work-actions { flex-direction: column; } 
    .btn-small { width: 100%; text-align: center; }
    .update-form .btn-row { flex-direction: column; }
}
</style>
</head>
<body>
<div class="container">
    <header>
        <h1>Личный кабинет</h1>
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
            <a href="index.php" class="nav-btn">
                <svg class="nav-icon" viewBox="0 0 24 24">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="17 8 12 3 7 8"/>
                    <line x1="12" y1="3" x2="12" y2="15"/>
                </svg>
                Загрузить работу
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
        <?php if ($error): ?><div class="alert alert-error">❌ <?= htmlspecialchars($error) ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success">✅ <?= htmlspecialchars($success) ?></div><?php endif; ?>

        <div class="stats-bar">
            <div class="stat-item"><div class="number"><?= count($user_works) ?></div><div class="label"><?= $is_admin ? 'Всего работ' : 'Моих работ' ?></div></div>
            <div class="stat-item"><div class="number"><?= $stats['site'] ?></div><div class="label">🌐 Сайтов</div></div>
            <div class="stat-item"><div class="number"><?= $stats['drawing'] ?></div><div class="label">🎨 Рисунков</div></div>
            <div class="stat-item"><div class="number"><?= $stats['constructor'] ?></div><div class="label">🛠️ Конструкторов</div></div>
            <?php if ($stats['quarantine'] > 0): ?>
            <div class="stat-item" style="background:linear-gradient(135deg,#ffc107,#f0a500);"><div class="number"><?= $stats['quarantine'] ?></div><div class="label">⚠️ На проверке</div></div>
            <?php endif; ?>
            <?php if ($stats['pending'] > 0): ?>
            <div class="stat-item" style="background:linear-gradient(135deg,#17a2b8,#138496);"><div class="number"><?= $stats['pending'] ?></div><div class="label">⏳ Ожидают</div></div>
            <?php endif; ?>
        </div>

        <div class="form-section">
            <div class="section-title">
                <h2><?= $is_admin ? '🏆 Все работы' : '📁 Мои работы' ?></h2>
                <a href="index.php" class="btn btn-secondary" style="width:auto;padding:10px 20px;">+ Загрузить новую</a>
            </div>

            <?php if (empty($user_works)): ?>
            <div class="empty-state">
                <h3>📭 Пока нет работ</h3>
                <p><?= $is_admin ? 'На конкурсе ещё нет опубликованных работ.' : 'Вы ещё не загрузили ни одной работы.' ?></p>
                <a href="index.php" class="btn btn-primary" style="display:inline-block;width:auto;margin-top:20px;">📤 Загрузить первую работу</a>
            </div>
            <?php else: ?>
            <div class="works-grid">
                <?php foreach ($user_works as $work): 
                    $nom = $work['nomination'] ?? 'site';
                    $nom_label = $nomination_labels[$nom] ?? $nom;
                    $nom_color = $nomination_colors[$nom] ?? '#667eea';
                    $preview_url = $work['url_game'] ?? '';
                    if ($nom === 'constructor') $preview_url = $work['url_game'];
                    $preview_img = '';
                    if ($nom === 'drawing' && !empty($work['url_ico'])) $preview_img = htmlspecialchars($work['url_ico']);
                    $work_year = (int)($work['date'] ?? 0);
                    $is_archive = ($work_year < $current_year);
                    $fio = fio_parse($work['FIO_game']);
                ?>
                <div class="work-card <?= $is_archive ? 'archive' : '' ?> <?= $work['status'] === 'pending' ? 'pending-card' : '' ?>">
                    <?php if ($preview_img): ?>
                        <img src="<?= $preview_img ?>" alt="Превью" class="preview-img" onerror="this.style.display='none'">
                    <?php endif; ?>
                    <span class="nomination-badge" style="background:<?= $nom_color ?>"><?= $nom_label ?></span>
                    <?php if ($work['status'] === 'quarantine'): ?>
                        <span class="status-badge status-quarantine">⚠️ На проверке</span>
                    <?php elseif ($work['status'] === 'pending'): ?>
                        <span class="status-badge status-pending">⏳ Ожидает публикации</span>
                    <?php else: ?>
                        <span class="status-badge status-approved">✅ Опубликовано</span>
                    <?php endif; ?>
                    <?php if ($is_archive): ?>
                        <span class="archive-badge">📁 Архив <?= $work_year ?></span>
                    <?php endif; ?>
                    <h3><?= htmlspecialchars($work['name_game']) ?></h3>
                    <?php if ($is_admin): ?>
                    <div class="author-info">
                        👤 <strong><?= htmlspecialchars($work['user_lastname'] . ' ' . $work['user_name']) ?></strong>
                        <?php if (($work['privileges'] ?? '') === 'admin'): ?><span class="admin-badge-small">admin</span><?php endif; ?>
                        <br>📧 <?= htmlspecialchars($work['user_email']) ?><br>🔑 ID пользователя: #<?= $work['user_id'] ?>
                    </div>
                    <?php endif; ?>
                    <div class="work-meta">
                        📅 Загружено: <?= date('d.m.Y H:i', strtotime($work['date'] . '-01-01')) ?><br>
                        <?php if ($nom !== 'constructor' && !empty($work['directory_name'])): ?>
                        📁 <code style="font-size:0.85em;"><?= htmlspecialchars($work['directory_name']) ?></code>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($work['goal_game'])): ?>
                    <div class="work-desc"><?= htmlspecialchars(mb_substr($work['goal_game'], 0, 200)) ?><?= mb_strlen($work['goal_game']) > 200 ? '...' : '' ?></div>
                    <?php endif; ?>
                    <div class="work-actions">
                        <?php if ($work['status'] === 'quarantine' || $work['status'] === 'pending'): ?>
                            <?php if (!empty($work['github_url'])): ?>
                            <a href="<?= htmlspecialchars($work['github_url']) ?>" target="_blank" class="btn-small btn-github">📂 GitHub</a>
                            <?php endif; ?>
                            <span style="color:#856404;font-size:0.9em;">⏳ Ожидает проверки администратором</span>
                        <?php else: ?>
                            <?php if (!empty($preview_url)): ?>
                            <a href="<?= htmlspecialchars($preview_url) ?>" target="_blank" class="btn-small btn-view">👁 Открыть</a>
                            <?php endif; ?>
                            <?php if ($nom !== 'constructor' && !empty($work['github_url'])): ?>
                            <a href="<?= htmlspecialchars($work['github_url']) ?>" target="_blank" class="btn-small btn-github">📂 GitHub</a>
                            <?php endif; ?>
                            <?php if (!empty($work['vk_post_id']) && !empty($work['vk_owner_id'])): 
                                $vk_link = "https://vk.com/wall{$work['vk_owner_id']}_{$work['vk_post_id']}";
                            ?>
                            <a href="<?= htmlspecialchars($vk_link) ?>" target="_blank" class="btn-small" style="background:#4a76a8;color:white;">💬 Пост в VK</a>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php 
                        $can_update = ($nom === 'site' || $nom === 'drawing' || $nom === 'constructor') 
                                      && !$is_archive 
                                      && (!$is_admin || $work['user_id'] == $user_id);
                        ?>
                        <?php if ($can_update): ?>
                        <button onclick="toggleUpdateForm(<?= $work['id'] ?>)" class="btn-small btn-update">🔄 Обновить</button>
                        <?php elseif ($is_archive && ($nom === 'site' || $nom === 'drawing' || $nom === 'constructor')): ?>
                        <span style="color:#6c757d;font-size:0.85em;" title="Работы прошлых лет нельзя обновлять">🔒 Только просмотр</span>
                        <?php endif; ?>
                        <?php 
                        // Удалять может админ (любую неархивную) или участник (свою неархивную)
                        $can_delete = !$is_archive && (!$is_admin || $work['user_id'] == $user_id);
                        ?>
                        <?php if ($can_delete): ?>
                        <form method="post" style="display:inline;" onsubmit="return confirm('Удалить работу?');">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                            <button type="submit" class="btn-small btn-delete">🗑 Удалить</button>
                        </form>
                        <?php elseif ($is_archive): ?>
                        <span style="color:#6c757d;font-size:0.85em;" title="Работы прошлых лет нельзя удалять">🔒 Архив</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($is_archive): ?>
                    <div class="archive-notice">
                        ⚠️ Работа <?= $work_year ?> года. Обновление и удаление недоступны. 
                        Для изменений обратитесь к администратору.
                    </div>
                    <?php endif; ?>
                    <?php if ($can_update): ?>
                    <div id="update-form-<?= $work['id'] ?>" class="update-form" style="display: none;">
                        <h4>🔄 Редактировать работу "<?= htmlspecialchars($work['name_game']) ?>"</h4>
                        <form method="post" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                            <div class="form-section">
                                <h5>📋 Информация о работе</h5>
                                <div class="form-group">
                                    <label>ФИО участников *</label>
                                    <input type="text" name="participant_name" 
                                           value="<?= htmlspecialchars($fio['participants']) ?>" 
                                           required>
                                    <small style="color:#666;font-size:0.85em;">Если участников несколько — перечислите через запятую</small>
                                </div>
                                <div class="form-group">
                                    <label>Образовательное учреждение с населённым пунктом *</label>
                                    <input type="text" name="educational_institution" 
                                           value="<?= htmlspecialchars($fio['school']) ?>" 
                                           placeholder="МБОУ гимназия имени Ф.К. Салманова, г. Сургут"
                                           required>
                                </div>
                                <div class="form-group">
                                    <label>ФИО руководителя проекта *</label>
                                    <input type="text" name="teacher" 
                                           value="<?= htmlspecialchars($fio['teacher']) ?>" 
                                           placeholder="Иванов Иван Иванович"
                                           required>
                                </div>
                                <div class="form-group">
                                    <label>Название проекта *</label>
                                    <input type="text" name="project_name" 
                                           value="<?= htmlspecialchars($work['name_game']) ?>" 
                                           required>
                                </div>
                                <div class="form-group">
                                    <label>Уровень образования *</label>
                                    <select name="user_lvl" required>
                                        <option value="1" <?= $work['user_lvl'] == 1 ? 'selected' : '' ?>>🧸 Воспитанники детского сада</option>
                                        <option value="2" <?= $work['user_lvl'] == 2 ? 'selected' : '' ?>>🎒 Ученики 1-4 класса</option>
                                        <option value="3" <?= $work['user_lvl'] == 3 ? 'selected' : '' ?>>📚 Ученики 5-8 класса</option>
                                        <option value="4" <?= $work['user_lvl'] == 4 ? 'selected' : '' ?>>🎓 Ученики 9-11 класса</option>
                                        <option value="5" <?= $work['user_lvl'] == 5 ? 'selected' : '' ?>>🎓 Студенты</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label>Описание работы (цель проекта) *</label>
                                    <textarea name="description" rows="4" required><?= htmlspecialchars($work['goal_game']) ?></textarea>
                                </div>
                            </div>
                            <?php if ($nom === 'constructor'): ?>
                            <div class="form-section">
                                <h5>🔗 Ссылка на сайт</h5>
                                <div class="form-group">
                                    <label>URL сайта (конструктор)</label>
                                    <input type="url" name="constructor_url" 
                                           value="<?= htmlspecialchars($work['url_game']) ?>" 
                                           placeholder="https://example.tilda.ws">
                                    <small style="color:#666;font-size:0.85em;">Оставьте пустым, если не хотите менять ссылку</small>
                                </div>
                            </div>
                            <?php else: ?>
                            <div class="form-section">
                                <h5>🖼️ Иконка проекта</h5>
                                <div class="form-group">
                                    <label>URL иконки (необязательно)</label>
                                    <input type="url" name="url_ico" 
                                           value="<?= htmlspecialchars($work['url_ico'] ?? '') ?>" 
                                           placeholder="https://example.com/icon.png">
                                    <small style="color:#666;font-size:0.85em;">Оставьте пустым, если иконка не нужна</small>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php if ($nom !== 'constructor'): ?>
                            <div class="form-section">
                                <h5>📁 Обновить файлы (необязательно)</h5>
                                <div class="form-group">
                                    <label>Новые файлы</label>
                                    <input type="file" name="files[]" multiple
                                           accept=".html,.css,.js,.jpg,.jpeg,.png,.gif,.svg,.json,.mp3,.wav,.ogg,.webm,.mp4,.ttf,.otf,.woff,.woff2,.eot,.xml,.csv,.txt,.md,.zip">
                                    <small style="color:#666;font-size:0.85em;">
                                        Оставьте пустым, если не хотите менять файлы. 
                                        <?php if ($nom === 'site'): ?>Должен быть файл index.html.<?php endif; ?>
                                    </small>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div class="btn-row">
                                <button type="submit" class="btn btn-primary">💾 Сохранить изменения</button>
                                <button type="button" onclick="toggleUpdateForm(<?= $work['id'] ?>)" class="btn btn-secondary">Отмена</button>
                            </div>
                        </form>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function toggleUpdateForm(id) {
    const form = document.getElementById('update-form-' + id);
    if (form.style.display === 'none' || form.style.display === '') {
        document.querySelectorAll('.update-form').forEach(f => f.style.display = 'none');
        form.style.display = 'block';
        form.scrollIntoView({ behavior: 'smooth', block: 'center' });
    } else { 
        form.style.display = 'none'; 
    }
}
</script>

<!-- <?php require_once 'messenger_widget.php'; ?> -->

</body>
</html>