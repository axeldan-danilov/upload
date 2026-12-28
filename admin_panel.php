<?php
/**
 * Панель администратора
 * Поддержка трёх номинаций: site, drawing, constructor
 * Фильтрация по номинации и статусу
 * Поддержка pending работ (заявки через чат-бота)
 * Мессенджер с участниками
 */
session_start();
require_once 'config.php';
require_once 'security.php';
require_once 'csrf.php';
require_once 'ratelimit.php';

$user_id = getUserId();
if (!$user_id) { header('Location: /'); exit; }
$user = getUserData($user_id);
if (!$user) die('Пользователь не найден');

if (!isAdmin()) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Доступ запрещён</title>';
    echo '<link rel="stylesheet" href="style.css"></head><body>';
    echo '<div class="container"><div style="padding:60px;text-align:center;">';
    echo '<h1 style="color:#dc3545;">🚫 Доступ запрещён</h1>';
    echo '<p>У вас нет прав администратора.</p>';
    echo '<p>Ваш privileges: <code>' . htmlspecialchars($user['privileges']) . '</code></p>';
    echo '<a href="/" class="btn btn-primary" style="display:inline-block;width:auto;margin-top:20px;">На главную</a>';
    echo '</div></div></body></html>';
    exit;
}

$csrf_token = CSRF::generateToken();
$error = '';
$success = '';

// ===== Обработка действий =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validateToken($_POST['csrf_token'] ?? '')) {
        $error = 'CSRF token недействителен';
    } else {
        $action = $_POST['action'] ?? '';

        // --- Ответ участнику (не требует work_id) ---
        if ($action === 'send_message') {
            $recipient = (int)($_POST['recipient_id'] ?? 0);
            $txt = trim($_POST['message'] ?? '');
            if ($recipient > 0 && $txt !== '') {
                $pdo->prepare("INSERT INTO admin_messages (user_id, message, is_admin, status) VALUES (?, ?, 1, 'handled')")
                    ->execute([$recipient, $txt]);
                $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)")
                    ->execute(['admin_reply', "Админ #{$user_id} ответил пользователю #{$recipient}", $_SERVER['REMOTE_ADDR']]);
                $success = "Ответ отправлен пользователю #{$recipient}";
            } else {
                $error = 'Введите текст ответа';
            }
        }

        $work_id = (int)($_POST['work_id'] ?? 0);
        if ($work_id > 0) {
            switch ($action) {
                case 'delete':
                    $stmt = $pdo->prepare("UPDATE pw_project SET status = 'deleted' WHERE id = ?");
                    $stmt->execute([$work_id]);
                    $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
                    $stmt->execute(['admin_delete', "Админ #{$user_id} удалил работу #{$work_id}", $_SERVER['REMOTE_ADDR']]);
                    $success = "Работа #{$work_id} удалена";

                    // ===== АВТОУДАЛЕНИЕ ПОСТА В VK =====
                    require_once 'vk_publisher.php';
                    try {
                        $publisher = new VKPublisher();
                        if ($publisher->isConfigured()) {
                            $vk_result = $publisher->deletePostByWorkId($work_id);
                            if ($vk_result['success']) {
                                $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)")
                                    ->execute(['vk_delete_auto', "Пост VK для работы #{$work_id} удалён", $_SERVER['REMOTE_ADDR']]);
                                $success .= " + пост в VK удалён";
                            }
                        }
                    } catch (Throwable $e) {
                        error_log('VK delete error: ' . $e->getMessage());
                    }
                    break;

                case 'restore':
                    $stmt = $pdo->prepare("UPDATE pw_project SET status = 'approved' WHERE id = ?");
                    $stmt->execute([$work_id]);
                    $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
                    $stmt->execute(['admin_restore', "Админ #{$user_id} восстановил работу #{$work_id}", $_SERVER['REMOTE_ADDR']]);
                    $success = "Работа #{$work_id} восстановлена";
                    break;

                case 'publish_from_quarantine':
                    $stmt = $pdo->prepare("SELECT * FROM pw_project WHERE id = ? AND status = 'quarantine'");
                    $stmt->execute([$work_id]);
                    $work = $stmt->fetch();
                    if (!$work) {
                        $error = "Работа #{$work_id} не найдена или не в карантине";
                    } else {
                        // ===== АВТООПРЕДЕЛЕНИЕ ИКОНКИ =====
                        if (empty($work['url_ico']) && !empty($work['directory_name'])) {
                            require_once 'github.php';
                            $github = new GitHubUploader();
                            $icon_url = $github->findIconInDirectory($work['directory_name']);
                            if (!empty($icon_url)) {
                                $pdo->prepare("UPDATE pw_project SET url_ico = ? WHERE id = ?")
                                    ->execute([$icon_url, $work_id]);
                                $work['url_ico'] = $icon_url; // обновляем для последующего использования
                                $success = "Иконка определена автоматически: " . basename(parse_url($icon_url, PHP_URL_PATH)) . " | ";
                            }
                        }
                        // ===== /АВТООПРЕДЕЛЕНИЕ ИКОНКИ =====

                        $stmt = $pdo->prepare("UPDATE pw_project SET status = 'approved' WHERE id = ?");
                        $stmt->execute([$work_id]);

                        $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
                        $stmt->execute(['admin_publish_pending', "Админ #{$user_id} опубликовал работу #{$work_id} из pending: {$work['name_game']}", $_SERVER['REMOTE_ADDR']]);
                        $success .= "Работа #{$work_id} «{$work['name_game']}» опубликована";
                        
                        // ===== АВТОПУБЛИКАЦИЯ В VK =====
                        require_once 'vk_publisher.php';
                        try {
                            $publisher = new VKPublisher();
                            if ($publisher->isConfigured()) {
                                $vk_result = $publisher->publishWork($work);
                                if ($vk_result['success']) {
                                    $post_url = "https://vk.com/wall-" . VK_GROUP_ID . "_" . $vk_result['post_id'];
                                    $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)")
                                        ->execute(['vk_publish_auto', "Работа #{$work_id} опубликована в VK (post #{$vk_result['post_id']}): {$post_url}", $_SERVER['REMOTE_ADDR']]);
                                    $success = "Работа #{$work_id} «{$work['name_game']}» опубликована из карантина + <a href='{$post_url}' target='_blank'>пост в VK создан</a>";
                                } else {
                                    error_log("VK publish failed for work #{$work_id}: {$vk_result['error']}");
                                    $success = "Работа #{$work_id} опубликована из карантина (ошибка VK: {$vk_result['error']})";
                                }
                            } else {
                                $success = "Работа #{$work_id} «{$work['name_game']}» опубликована из карантина (VK не настроен)";
                            }
                        } catch (Throwable $e) {
                            error_log('VK publish error: ' . $e->getMessage());
                            $success = "Работа #{$work_id} опубликована из карантина (ошибка VK: {$e->getMessage()})";
                        }
                        
                        $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
                        $stmt->execute(['admin_publish_quarantine', "Админ #{$user_id} опубликовал работу #{$work_id} из карантина: {$work['name_game']}", $_SERVER['REMOTE_ADDR']]);
                    }
                    break;
                
                case 'publish_from_pending':
                    $stmt = $pdo->prepare("SELECT * FROM pw_project WHERE id = ? AND status = 'pending'");
                    $stmt->execute([$work_id]);
                    $work = $stmt->fetch();
                    if (!$work) {
                        $error = "Работа #{$work_id} не найдена или не в статусе pending";
                    } else {
                        // ===== АВТООПРЕДЕЛЕНИЕ ИКОНКИ =====
                        if (empty($work['url_ico']) && !empty($work['directory_name'])) {
                            require_once 'github.php';
                            $github = new GitHubUploader();
                            $icon_url = $github->findIconInDirectory($work['directory_name']);
                            if (!empty($icon_url)) {
                                $pdo->prepare("UPDATE pw_project SET url_ico = ? WHERE id = ?")
                                    ->execute([$icon_url, $work_id]);
                                $work['url_ico'] = $icon_url; // обновляем для последующего использования
                                $success = "Иконка определена автоматически: " . basename(parse_url($icon_url, PHP_URL_PATH)) . " | ";
                            }
                        }
                        // ===== /АВТООПРЕДЕЛЕНИЕ ИКОНКИ =====

                        $stmt = $pdo->prepare("UPDATE pw_project SET status = 'approved' WHERE id = ?");
                        $stmt->execute([$work_id]);

                        $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
                        $stmt->execute(['admin_publish_pending', "Админ #{$user_id} опубликовал работу #{$work_id} из pending: {$work['name_game']}", $_SERVER['REMOTE_ADDR']]);
                        $success .= "Работа #{$work_id} «{$work['name_game']}» опубликована";

                        // ===== АВТОПУБЛИКАЦИЯ В VK =====
                        require_once 'vk_publisher.php';
                        try {
                            $publisher = new VKPublisher();
                            if ($publisher->isConfigured()) {
                                $vk_result = $publisher->publishWork($work);
                                if ($vk_result['success']) {
                                    $post_url = "https://vk.com/wall-" . VK_GROUP_ID . "_" . $vk_result['post_id'];
                                    $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)")
                                        ->execute(['vk_publish_auto', "Пост VK #{$vk_result['post_id']} для работы #{$work_id}: {$post_url}", $_SERVER['REMOTE_ADDR']]);
                                    $success .= " + <a href='{$post_url}' target='_blank'>пост в VK создан</a>";
                                } else {
                                    $success .= " (VK: {$vk_result['error']})";
                                }
                            } else {
                                $success .= " (VK не настроен)";
                            }
                        } catch (Throwable $e) {
                            error_log('VK publish error: ' . $e->getMessage());
                            $success .= " (VK error: {$e->getMessage()})";
                        }
                    }
                    break;

                case 'reset_limit':
                    $ip = $_POST['ip_address'] ?? '';
                    if (!empty($ip)) {
                        $limiter = new RateLimiter($pdo);
                        $limiter->reset($ip);
                        $stmt = $pdo->prepare("INSERT INTO audit_log (action, details, ip_address) VALUES (?, ?, ?)");
                        $stmt->execute(['admin_reset_limit', "Админ #{$user_id} сбросил лимит для IP: {$ip}", $_SERVER['REMOTE_ADDR']]);
                        $success = "Лимит для IP {$ip} сброшен";
                    }
                    break;
            }
        }
    }
}

// ===== Статистика =====
$stats = [
    'total' => $pdo->query("SELECT COUNT(*) FROM pw_project")->fetchColumn(),
    'approved' => $pdo->query("SELECT COUNT(*) FROM pw_project WHERE status = 'approved'")->fetchColumn(),
    'deleted' => $pdo->query("SELECT COUNT(*) FROM pw_project WHERE status = 'deleted'")->fetchColumn(),
    'quarantine' => $pdo->query("SELECT COUNT(*) FROM pw_project WHERE status = 'quarantine'")->fetchColumn(),
    'pending' => $pdo->query("SELECT COUNT(*) FROM pw_project WHERE status = 'pending'")->fetchColumn(),
    'authors' => $pdo->query("SELECT COUNT(DISTINCT user_id) FROM pw_project")->fetchColumn(),
    'site' => $pdo->query("SELECT COUNT(*) FROM pw_project WHERE nomination = 'site'")->fetchColumn(),
    'drawing' => $pdo->query("SELECT COUNT(*) FROM pw_project WHERE nomination = 'drawing'")->fetchColumn(),
    'constructor' => $pdo->query("SELECT COUNT(*) FROM pw_project WHERE nomination = 'constructor'")->fetchColumn(),
];

// ===== Фильтры =====
$filter_status = $_GET['status'] ?? 'all';
$filter_nomination = $_GET['nomination'] ?? 'all';
$allowed_statuses = ['all', 'approved', 'deleted', 'quarantine', 'pending'];
$allowed_nominations = ['all', 'site', 'drawing', 'constructor'];
if (!in_array($filter_status, $allowed_statuses)) $filter_status = 'all';
if (!in_array($filter_nomination, $allowed_nominations)) $filter_nomination = 'all';

// ===== Список работ =====
$sql = "SELECT p.*, u.user_name, u.user_lastname, u.user_email, u.privileges,
               vp.vk_post_id, vp.vk_owner_id
        FROM pw_project p
        LEFT JOIN users u ON p.user_id = u.id
        LEFT JOIN vk_publications vp ON vp.work_id = p.id
        WHERE 1=1";
$params = [];
if ($filter_status !== 'all') {
    $sql .= " AND p.status = :status";
    $params[':status'] = $filter_status;
}
if ($filter_nomination !== 'all') {
    $sql .= " AND p.nomination = :nomination";
    $params[':nomination'] = $filter_nomination;
}
$sql .= " ORDER BY p.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$works = $stmt->fetchAll();

// ===== Лог =====
try {
    $log_stmt = $pdo->query("SELECT * FROM audit_log ORDER BY created_at DESC LIMIT 10");
    $recent_logs = $log_stmt->fetchAll();
} catch (PDOException $e) { $recent_logs = []; }

// ===== Мессенджер: пользователи с сообщениями =====
$user_cols = [];
try {
    $cols_stmt = $pdo->query("SHOW COLUMNS FROM users");
    foreach ($cols_stmt->fetchAll(PDO::FETCH_ASSOC) as $c) $user_cols[] = $c['Field'];
} catch (Exception $e) { $user_cols = ['id','user_name','user_lastname','user_email','privileges']; }

$has_phone = in_array('phone', $user_cols);
$has_school = in_array('school', $user_cols);

$extra_fields = '';
if ($has_phone) $extra_fields .= ', u.phone';
if ($has_school) $extra_fields .= ', u.school';

$users_with_messages = [];
try {
    $users_with_messages = $pdo->query("
        SELECT DISTINCT u.id, u.user_name, u.user_lastname, u.user_email, u.privileges
        {$extra_fields},
        (SELECT COUNT(*) FROM admin_messages WHERE user_id=u.id AND is_admin=0 AND status='new') AS unread_count,
        (SELECT MAX(created_at) FROM admin_messages WHERE user_id=u.id) AS last_message_at
        FROM admin_messages m LEFT JOIN users u ON m.user_id=u.id WHERE u.id IS NOT NULL
        ORDER BY last_message_at DESC")->fetchAll();
} catch (Exception $e) { $users_with_messages = []; }

$nomination_labels = [
    'site' => '🌐 Сайт',
    'drawing' => '🎨 Рисунок',
    'constructor' => '🛠️ Конструктор'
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
<title>Админ-панель — Конкурс пвеб.рф</title>
<link rel="stylesheet" href="style.css">
<style>
.admin-header { background: linear-gradient(135deg, #dc3545 0%, #c82333 100%); color: white; padding: 40px; text-align: center; }
.admin-header h1 { font-size: 2.2em; margin-bottom: 0; }
.admin-header .subtitle { font-size: 1.1em; opacity: 0.9; margin-bottom: 12px; }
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
.stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 20px; margin: 30px 40px; }
.stat-card { background: white; border-radius: 12px; padding: 25px; text-align: center; box-shadow: 0 5px 15px rgba(0,0,0,0.08); border-top: 4px solid #667eea; }
.stat-card .number { font-size: 2.5em; font-weight: bold; margin-bottom: 5px; }
.stat-card .label { color: #666; font-size: 0.95em; }
.stat-card.total { border-top-color: #667eea; } .stat-card.total .number { color: #667eea; }
.stat-card.approved { border-top-color: #28a745; } .stat-card.approved .number { color: #28a745; }
.stat-card.quarantine { border-top-color: #ffc107; } .stat-card.quarantine .number { color: #f0a500; }
.stat-card.pending { border-top-color: #17a2b8; } .stat-card.pending .number { color: #17a2b8; }
.stat-card.deleted { border-top-color: #dc3545; } .stat-card.deleted .number { color: #dc3545; }
.stat-card.authors { border-top-color: #17a2b8; } .stat-card.authors .number { color: #17a2b8; }
.stat-card.site { border-top-color: #667eea; } .stat-card.site .number { color: #667eea; }
.stat-card.drawing { border-top-color: #e94560; } .stat-card.drawing .number { color: #e94560; }
.stat-card.constructor { border-top-color: #48bb78; } .stat-card.constructor .number { color: #48bb78; }
.content { padding: 20px 40px 40px; }
.filters { display: flex; gap: 10px; margin-bottom: 25px; flex-wrap: wrap; align-items: center; }
.filter-group { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.filter-label { font-weight: 600; color: #333; margin-right: 5px; font-size: 0.9em; }
.filter-btn { padding: 8px 16px; border: 2px solid #e0e0e0; border-radius: 25px; background: white; cursor: pointer; transition: all 0.3s; text-decoration: none; color: #333; font-weight: 500; font-size: 0.9em; }
.filter-btn:hover { border-color: #667eea; color: #667eea; }
.filter-btn.active { background: #667eea; border-color: #667eea; color: white; }
.filter-btn.active-nom-site { background: #667eea; border-color: #667eea; color: white; }
.filter-btn.active-nom-drawing { background: #e94560; border-color: #e94560; color: white; }
.filter-btn.active-nom-constructor { background: #48bb78; border-color: #48bb78; color: white; }
.filter-btn.active-nom-pending { background: #17a2b8; border-color: #17a2b8; color: white; }
.works-table { width: 100%; border-collapse: collapse; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 5px 15px rgba(0,0,0,0.08); }
.works-table th { background: #f8f9ff; padding: 15px; text-align: left; font-weight: 600; color: #333; border-bottom: 2px solid #e0e0e0; }
.works-table td { padding: 15px; border-bottom: 1px solid #f0f0f0; vertical-align: top; }
.works-table tr:hover { background: #f8f9ff; }
.works-table .project-name { font-weight: 600; color: #333; font-size: 1.05em; }
.works-table .author { color: #666; font-size: 0.9em; }
.works-table .email { color: #888; font-size: 0.85em; }
.works-table .directory { font-family: 'Courier New', monospace; font-size: 0.8em; color: #667eea; background: #f8f9ff; padding: 4px 8px; border-radius: 4px; display: inline-block; max-width: 250px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.status-badge { display: inline-block; padding: 4px 12px; border-radius: 12px; font-size: 0.85em; font-weight: 600; }
.status-approved { background: #d4edda; color: #155724; }
.status-deleted { background: #f8d7da; color: #721c24; }
.status-quarantine { background: #fff3cd; color: #856404; }
.status-pending { background: #d1ecf1; color: #0c5460; }
.nomination-badge { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 0.8em; font-weight: 600; color: white; margin-right: 5px; }
.action-btn { padding: 6px 12px; border: none; border-radius: 6px; cursor: pointer; font-size: 0.85em; transition: all 0.3s; text-decoration: none; display: inline-block; margin: 2px; }
.btn-view { background: #28a745; color: white; } .btn-view:hover { background: #218838; }
.btn-github { background: #6c757d; color: white; } .btn-github:hover { background: #5a6268; }
.btn-delete { background: #dc3545; color: white; } .btn-delete:hover { background: #c82333; }
.btn-restore { background: #17a2b8; color: white; } .btn-restore:hover { background: #138496; }
.btn-publish { background: #ffc107; color: #333; } .btn-publish:hover { background: #ffb300; }
.cloud-link-cell { padding: 8px; background: #e3f2fd; border-radius: 6px; border-left: 3px solid #1976d2; margin-top: 5px; }
.cloud-link-cell strong { color: #1976d2; font-size: 0.85em; }
.cloud-url { display: block; margin-top: 4px; word-break: break-all; color: #1976d2; font-size: 0.8em; }
.copy-btn { margin-top: 4px; padding: 3px 8px; background: #1976d2; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 0.75em; }
.copy-btn:hover { background: #1565c0; }
.log-section { margin-top: 40px; background: white; border-radius: 12px; padding: 25px; box-shadow: 0 5px 15px rgba(0,0,0,0.08); }
.log-section h2 { margin-bottom: 20px; color: #333; border-bottom: 2px solid #667eea; padding-bottom: 10px; }
.log-list { list-style: none; padding: 0; }
.log-item { padding: 12px; border-left: 4px solid #667eea; background: #f8f9ff; margin-bottom: 10px; border-radius: 6px; font-size: 0.9em; }
.log-item .time { color: #888; font-size: 0.85em; margin-bottom: 5px; }
.log-item .action { font-weight: 600; color: #667eea; }
.alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; }
.alert-error { background: #f8d7da; border: 2px solid #dc3545; color: #721c24; }
.alert-success { background: #d4edda; border: 2px solid #28a745; color: #155724; }
.table-wrapper { overflow-x: auto; }
.quarantine-warning { background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
.quarantine-warning strong { color: #856404; }
.pending-warning { background: #d1ecf1; border-left: 4px solid #17a2b8; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
.pending-warning strong { color: #0c5460; }
/* ===== Мессенджер ===== */
.messenger-section { margin-top: 40px; }
.messenger-section h2 { color: #333; border-bottom: 2px solid #667eea; padding-bottom: 10px; margin-bottom: 20px; }
.messenger-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 15px; }
.user-card { background: white; border: 2px solid #e0e0e0; border-radius: 12px; padding: 15px; cursor: pointer; transition: all 0.3s; position: relative; }
.user-card:hover { border-color: #667eea; }
.user-card.has-new { border-color: #dc3545; }
.unread-badge { position: absolute; top: 10px; right: 10px; background: #dc3545; color: white; width: 26px; height: 26px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.8em; font-weight: bold; }
.uc-head { display: flex; align-items: center; gap: 12px; margin-bottom: 10px; }
.uc-avatar { width: 48px; height: 48px; background: linear-gradient(135deg,#667eea,#764ba2); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 1.4em; font-weight: bold; flex-shrink: 0; }
.uc-name { font-weight: 600; color: #333; }
.uc-email { color: #666; font-size: 0.85em; }
.uc-date { font-size: 0.8em; color: #888; }
.uc-panel { display: none; grid-column: 1 / -1; background: #f8f9ff; border: 2px solid #667eea; border-radius: 12px; padding: 20px; margin-top: 10px; }
.info-box { background: white; border-radius: 8px; padding: 15px; margin-bottom: 15px; border-left: 4px solid #667eea; }
.info-box h3 { margin: 0 0 12px; font-size: 1.1em; color: #667eea; }
.info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 8px; font-size: 0.9em; }
.works-box { background: white; border-radius: 8px; padding: 15px; margin-bottom: 15px; border-left: 4px solid #28a745; }
.works-box h3 { margin: 0 0 12px; font-size: 1.1em; color: #28a745; }
.wb-item { padding: 10px; background: #f8f9ff; border-radius: 6px; margin-bottom: 8px; }
.msg-box { background: white; border-radius: 8px; padding: 15px; margin-bottom: 15px; }
.msg-box h3 { margin: 0 0 12px; font-size: 1.1em; }
.msg-scroll { max-height: 400px; overflow-y: auto; padding: 10px; background: #f8f9ff; border-radius: 6px; margin-bottom: 15px; }
.msg { margin-bottom: 10px; padding: 10px; border-radius: 8px; white-space: pre-wrap; word-wrap: break-word; }
.msg.from-user { background: #f0f2f5; margin-right: 20%; }
.msg.from-admin { background: #d4edda; margin-left: 20%; }
.msg-meta { font-size: 0.8em; color: #666; margin-bottom: 4px; }
.reply-row { display: flex; gap: 10px; }
.reply-row textarea { flex: 1; padding: 10px; border: 2px solid #e0e0e0; border-radius: 8px; min-height: 60px; font-family: inherit; }
.btn-msg { padding: 10px 20px; border-radius: 8px; border: none; cursor: pointer; font-weight: 600; }
.btn-msg-primary { background: #667eea; color: white; }
.btn-msg-close { background: #6c757d; color: white; padding: 8px 16px; border-radius: 6px; border: none; cursor: pointer; font-size: 0.9em; }
@media (max-width: 768px) {
    .admin-header { padding: 30px 20px; } .admin-header h1 { font-size: 1.6em; }
    .stats-grid { margin: 20px; grid-template-columns: 1fr 1fr; }
    .content { padding: 20px; }
    .works-table th, .works-table td { padding: 10px 8px; font-size: 0.9em; }
}
</style>
</head>
<body>
<div class="container" style="max-width: 1400px;">
    <div class="admin-header">
        <h1>Админ-панель</h1>
        <p class="subtitle">конкурс интерактивных страниц "Планета Web"</p>
        <div class="user-info">
            <span>
                <svg class="nav-icon" viewBox="0 0 24 24" style="width:18px;height:18px;vertical-align:middle;margin-right:4px;">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                <?= htmlspecialchars($user['user_lastname'] . ' ' . $user['user_name']) ?>
            </span>
            <span class="admin-badge">Администратор</span>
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
            <a href="user_panel.php" class="nav-btn">
                <svg class="nav-icon" viewBox="0 0 24 24">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                Личный кабинет
            </a>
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
    </div>

    <?php if ($error): ?><div style="padding: 0 40px;"><div class="alert alert-error">❌ <?= htmlspecialchars($error) ?></div></div><?php endif; ?>
    <?php if ($success): ?><div style="padding: 0 40px;"><div class="alert alert-success">✅ <?= htmlspecialchars($success) ?></div></div><?php endif; ?>

    <div class="stats-grid">
        <div class="stat-card total"><div class="number"><?= $stats['total'] ?></div><div class="label">Всего работ</div></div>
        <div class="stat-card approved"><div class="number"><?= $stats['approved'] ?></div><div class="label">Опубликовано</div></div>
        <div class="stat-card pending"><div class="number"><?= $stats['pending'] ?></div><div class="label">⏳ Ожидают</div></div>
        <div class="stat-card quarantine"><div class="number"><?= $stats['quarantine'] ?></div><div class="label">В карантине</div></div>
        <div class="stat-card deleted"><div class="number"><?= $stats['deleted'] ?></div><div class="label">Удалено</div></div>
        <div class="stat-card authors"><div class="number"><?= $stats['authors'] ?></div><div class="label">Участников</div></div>
        <div class="stat-card site"><div class="number"><?= $stats['site'] ?></div><div class="label">🌐 Сайтов</div></div>
        <div class="stat-card drawing"><div class="number"><?= $stats['drawing'] ?></div><div class="label">🎨 Рисунков</div></div>
        <div class="stat-card constructor"><div class="number"><?= $stats['constructor'] ?></div><div class="label">🛠️ Конструкторов</div></div>
    </div>

    <div style="padding: 0 40px; margin-bottom: 20px;">
        <form method="post" style="display:inline;" onsubmit="return confirm('Сбросить лимит попыток для вашего IP (<?= htmlspecialchars($_SERVER['REMOTE_ADDR']) ?>)?');">
            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
            <input type="hidden" name="action" value="reset_limit">
            <input type="hidden" name="ip_address" value="<?= htmlspecialchars($_SERVER['REMOTE_ADDR']) ?>">
            <button type="submit" class="filter-btn" style="background:#17a2b8;color:white;border-color:#17a2b8;">🔄 Сбросить мой лимит (<?= htmlspecialchars($_SERVER['REMOTE_ADDR']) ?>)</button>
        </form>
    </div>

    <div class="content">
        <!-- Фильтры -->
        <div class="filters">
            <div class="filter-group">
                <span class="filter-label">Статус:</span>
                <a href="?status=all&nomination=<?= $filter_nomination ?>" class="filter-btn <?= $filter_status === 'all' ? 'active' : '' ?>">📋 Все (<?= $stats['total'] ?>)</a>
                <a href="?status=approved&nomination=<?= $filter_nomination ?>" class="filter-btn <?= $filter_status === 'approved' ? 'active' : '' ?>">✅ Опубликованные (<?= $stats['approved'] ?>)</a>
                <a href="?status=pending&nomination=<?= $filter_nomination ?>" class="filter-btn <?= $filter_status === 'pending' ? 'active-nom-pending' : '' ?>" style="<?= $filter_status === 'pending' ? 'background:#17a2b8;color:white;border-color:#17a2b8;' : 'color:#17a2b8;border-color:#17a2b8;' ?>">⏳ Ожидают (<?= $stats['pending'] ?>)</a>
                <a href="?status=quarantine&nomination=<?= $filter_nomination ?>" class="filter-btn <?= $filter_status === 'quarantine' ? 'active' : '' ?>" style="<?= $filter_status === 'quarantine' ? 'background:#ffc107;color:#333;border-color:#ffc107;' : 'color:#f0a500;border-color:#ffc107;' ?>">⚠️ Карантин (<?= $stats['quarantine'] ?>)</a>
                <a href="?status=deleted&nomination=<?= $filter_nomination ?>" class="filter-btn <?= $filter_status === 'deleted' ? 'active' : '' ?>">🗑 Удалённые (<?= $stats['deleted'] ?>)</a>
            </div>
            <div class="filter-group">
                <span class="filter-label">Номинация:</span>
                <a href="?status=<?= $filter_status ?>&nomination=all" class="filter-btn <?= $filter_nomination === 'all' ? 'active' : '' ?>">Все</a>
                <a href="?status=<?= $filter_status ?>&nomination=site" class="filter-btn <?= $filter_nomination === 'site' ? 'active-nom-site' : '' ?>">🌐 Сайт (<?= $stats['site'] ?>)</a>
                <a href="?status=<?= $filter_status ?>&nomination=drawing" class="filter-btn <?= $filter_nomination === 'drawing' ? 'active-nom-drawing' : '' ?>">🎨 Рисунок (<?= $stats['drawing'] ?>)</a>
                <a href="?status=<?= $filter_status ?>&nomination=constructor" class="filter-btn <?= $filter_nomination === 'constructor' ? 'active-nom-constructor' : '' ?>">🛠️ Конструктор (<?= $stats['constructor'] ?>)</a>
            </div>
        </div>

        <?php if ($filter_status === 'quarantine'): ?>
        <div class="quarantine-warning">
            <strong>⚠️ Режим просмотра карантина</strong><br>
            <span>Работы в карантине содержат ошибки проверки безопасности или загружены через облако. Проверьте файлы через ссылку GitHub (📂), затем опубликуйте (✅) или удалите (🗑).</span>
        </div>
        <?php endif; ?>

        <?php if ($filter_status === 'pending'): ?>
        <div class="pending-warning">
            <strong>⏳ Работы, ожидающие публикации</strong><br>
            <span>Эти работы созданы через чат-бота. Скачайте файлы по ссылке на облако, загрузите в репозиторий GitHub, затем опубликуйте (✅).</span>
        </div>
        <?php endif; ?>

        <?php if (empty($works)): ?>
        <div style="text-align:center;padding:60px;background:#f8f9ff;border-radius:12px;border:2px dashed #667eea;">
            <h3 style="color:#667eea;">📭 Нет работ по выбранным фильтрам</h3>
        </div>
        <?php else: ?>
        <div class="table-wrapper">
            <table class="works-table">
                <thead>
                <tr>
                    <th>ID</th><th>Номинация</th><th>Проект</th><th>Автор</th><th>Год</th><th>Директория</th><th>Статус</th><th>Действия</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($works as $work):
                    $nom = $work['nomination'] ?? 'site';
                    $nom_label = $nomination_labels[$nom] ?? $nom;
                    $nom_color = $nomination_colors[$nom] ?? '#667eea';
                    $preview_url = $work['url_game'] ?? '';
                ?>
                <tr>
                    <td><strong>#<?= $work['id'] ?></strong></td>
                    <td><span class="nomination-badge" style="background:<?= $nom_color ?>"><?= $nom_label ?></span></td>
                    <td>
                        <div class="project-name"><?= htmlspecialchars($work['name_game']) ?></div>
                        <?php if (!empty($work['goal_game'])): ?>
                        <div style="color:#666;font-size:0.85em;margin-top:5px;max-width:250px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($work['goal_game']) ?>">
                            <?= htmlspecialchars(mb_substr($work['goal_game'], 0, 80)) ?><?= mb_strlen($work['goal_game']) > 80 ? '...' : '' ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($work['status'] === 'pending' && !empty($work['url'])): ?>
                        <div class="cloud-link-cell">
                            <strong>☁️ Ссылка на облако:</strong>
                            <a href="<?= htmlspecialchars($work['url']) ?>" target="_blank" class="cloud-url">
                                <?= htmlspecialchars($work['url']) ?>
                            </a>
                            <button onclick="navigator.clipboard.writeText('<?= htmlspecialchars($work['url']) ?>'); this.textContent='✓ Скопировано';"
                                    class="copy-btn">📋 Копировать</button>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="author">👤 <?= htmlspecialchars($work['user_lastname'] . ' ' . $work['user_name']) ?>
                            <?php if (($work['privileges'] ?? '') === 'admin'): ?><span style="background:#ffc107;color:#333;padding:2px 6px;border-radius:8px;font-size:0.7em;">admin</span><?php endif; ?>
                        </div>
                        <div class="email">📧 <?= htmlspecialchars($work['user_email']) ?></div>
                        <div class="email">🔑 ID: #<?= $work['user_id'] ?></div>
                    </td>
                    <td><strong><?= $work['date'] ?></strong></td>
                    <td>
                        <?php if (!empty($work['directory_name'])): ?>
                        <span class="directory" title="<?= htmlspecialchars($work['directory_name']) ?>"><?= htmlspecialchars($work['directory_name']) ?></span>
                        <?php else: ?>
                        <span style="color:#999;font-size:0.85em;">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($work['status'] === 'approved'): ?>
                            <span class="status-badge status-approved">✅ Опубл.</span>
                        <?php elseif ($work['status'] === 'pending'): ?>
                            <span class="status-badge status-pending">⏳ Ожидает</span>
                        <?php elseif ($work['status'] === 'quarantine'): ?>
                            <span class="status-badge status-quarantine">⚠️ Карантин</span>
                        <?php elseif ($work['status'] === 'deleted'): ?>
                            <span class="status-badge status-deleted">🗑 Удалена</span>
                        <?php else: ?>
                            <span class="status-badge"><?= htmlspecialchars($work['status']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($nom !== 'constructor' && !empty($work['github_url'])): ?>
                        <a href="<?= htmlspecialchars($work['github_url']) ?>" target="_blank" class="action-btn btn-github" title="GitHub">📂</a>
                        <?php endif; ?>

                        <?php if ($work['status'] === 'pending'): ?>
                        <form method="post" style="display:inline;" onsubmit="return confirm('Опубликовать работу #<?= $work['id'] ?>? Убедитесь, что файлы загружены в репозиторий.');">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                            <input type="hidden" name="action" value="publish_from_pending">
                            <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                            <button type="submit" class="action-btn btn-publish" title="Опубликовать">✅</button>
                        </form>
                        <form method="post" style="display:inline;" onsubmit="return confirm('Удалить работу #<?= $work['id'] ?>?');">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                            <button type="submit" class="action-btn btn-delete" title="Удалить">🗑</button>
                        </form>

                        <?php elseif ($work['status'] === 'approved'): ?>
                            <?php if (!empty($preview_url)): ?>
                            <a href="<?= htmlspecialchars($preview_url) ?>" target="_blank" class="action-btn btn-view" title="Смотреть">👁</a>
                            <?php endif; ?>
                            <?php if (!empty($work['vk_post_id']) && !empty($work['vk_owner_id'])): 
                                $vk_link = "https://vk.com/wall{$work['vk_owner_id']}_{$work['vk_post_id']}";
                            ?>
                            <a href="<?= htmlspecialchars($vk_link) ?>" target="_blank" class="action-btn" style="background:#4a76a8;color:white;" title="Пост в VK">💬</a>
                            <?php endif; ?>
                            <form method="post" style="display:inline;" onsubmit="return confirm('Удалить работу #<?= $work['id'] ?>?');">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                                <button type="submit" class="action-btn btn-delete" title="Удалить">🗑</button>
                            </form>

                        <?php elseif ($work['status'] === 'quarantine'): ?>
                            <?php if (!empty($preview_url)): ?>
                            <a href="<?= htmlspecialchars($preview_url) ?>" target="_blank" class="action-btn btn-view" title="Проверить превью">👁</a>
                            <?php endif; ?>
                            <form method="post" style="display:inline;" onsubmit="return confirm('Опубликовать работу #<?= $work['id'] ?> из карантина?');">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="action" value="publish_from_quarantine">
                                <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                                <button type="submit" class="action-btn btn-publish" title="Опубликовать">✅</button>
                            </form>
                            <form method="post" style="display:inline;" onsubmit="return confirm('Удалить работу #<?= $work['id'] ?> из карантина?');">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                                <button type="submit" class="action-btn btn-delete" title="Удалить">🗑</button>
                            </form>

                        <?php else: ?>
                            <form method="post" style="display:inline;">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="action" value="restore">
                                <input type="hidden" name="work_id" value="<?= $work['id'] ?>">
                                <button type="submit" class="action-btn btn-restore" title="Восстановить">♻️</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- ===== МЕССЕНДЖЕР ===== -->
        <div class="messenger-section">
            <h2>💬 Сообщения от участников
                <?php
                $unread_total = 0;
                foreach ($users_with_messages as $um) $unread_total += (int)$um['unread_count'];
                if ($unread_total > 0): ?>
                    <span style="background:#dc3545;color:white;padding:2px 10px;border-radius:12px;font-size:0.7em;margin-left:10px;"><?= $unread_total ?> новых</span>
                <?php endif; ?>
            </h2>

            <?php if (empty($users_with_messages)): ?>
                <div style="text-align:center;padding:40px;background:#f8f9ff;border-radius:12px;border:2px dashed #667eea;">
                    <h3 style="color:#667eea;">📭 Пока нет сообщений</h3>
                </div>
            <?php else: ?>
                <div class="messenger-grid">
                    <?php foreach ($users_with_messages as $um): ?>
                    <div class="user-card <?= ($um['unread_count'] > 0) ? 'has-new' : '' ?>" onclick="toggleUserMessages(<?= $um['id'] ?>)">
                        <?php if ($um['unread_count'] > 0): ?>
                        <div class="unread-badge"><?= $um['unread_count'] ?></div>
                        <?php endif; ?>
                        <div class="uc-head">
                            <div class="uc-avatar"><?= mb_strtoupper(mb_substr($um['user_lastname'] ?? '?', 0, 1)) ?></div>
                            <div style="flex:1;">
                                <div class="uc-name"><?= htmlspecialchars(($um['user_lastname'] ?? '') . ' ' . ($um['user_name'] ?? '')) ?></div>
                                <div class="uc-email">📧 <?= htmlspecialchars($um['user_email'] ?? '') ?></div>
                            </div>
                        </div>
                        <div class="uc-date">🕐 <?= date('d.m.Y H:i', strtotime($um['last_message_at'])) ?></div>
                    </div>

                    <div class="uc-panel" id="user-messages-<?= $um['id'] ?>">
                        <!-- Полная информация -->
                        <div class="info-box">
                            <h3>👤 Информация о пользователе</h3>
                            <div class="info-grid">
                                <div><strong>ФИО:</strong> <?= htmlspecialchars(($um['user_lastname'] ?? '') . ' ' . ($um['user_name'] ?? '')) ?></div>
                                <div><strong>Email:</strong> <?= htmlspecialchars($um['user_email'] ?? '—') ?></div>
                                <?php if ($has_phone): ?>
                                <div><strong>Телефон:</strong> <?= htmlspecialchars($um['phone'] ?? '—') ?></div>
                                <?php endif; ?>
                                <?php if ($has_school): ?>
                                <div><strong>Учреждение:</strong> <?= htmlspecialchars($um['school'] ?? '—') ?></div>
                                <?php endif; ?>
                                <div><strong>ID:</strong> #<?= $um['id'] ?></div>
                                <div><strong>Права:</strong> <?= htmlspecialchars($um['privileges'] ?? 'user') ?></div>
                            </div>
                        </div>

                        <!-- Работы пользователя -->
                        <?php
                        $uw = $pdo->prepare("SELECT * FROM pw_project WHERE user_id = ? ORDER BY id DESC");
                        $uw->execute([$um['id']]);
                        $uworks = $uw->fetchAll();
                        ?>
                        <?php if (!empty($uworks)): ?>
                        <div class="works-box">
                            <h3>📁 Работы пользователя (<?= count($uworks) ?>)</h3>
                            <?php foreach ($uworks as $w): ?>
                            <div class="wb-item" style="border-left:3px solid <?= $w['status']==='approved'?'#28a745':($w['status']==='pending'?'#17a2b8':'#ffc107') ?>;">
                                <div style="font-weight:600;margin-bottom:4px;">
                                    <?= htmlspecialchars($w['name_game']) ?>
                                    <span style="float:right;font-size:0.8em;padding:2px 8px;border-radius:12px;background:<?= $w['status']==='approved'?'#d4edda':($w['status']==='pending'?'#d1ecf1':'#fff3cd') ?>;"><?= $w['status'] ?></span>
                                </div>
                                <div style="font-size:0.85em;color:#666;">📅 <?= $w['date'] ?> · 🎯 <?= htmlspecialchars($nomination_labels[$w['nomination']] ?? $w['nomination']) ?></div>
                                <?php if (!empty($w['url'])): ?>
                                <div style="font-size:0.8em;margin-top:4px;">☁️ <a href="<?= htmlspecialchars($w['url']) ?>" target="_blank" style="color:#1976d2;word-break:break-all;"><?= htmlspecialchars($w['url']) ?></a></div>
                                <?php endif; ?>
                                <div style="margin-top:6px;display:flex;gap:5px;flex-wrap:wrap;">
                                    <?php if ($w['status'] === 'pending'): ?>
                                    <form method="post" style="display:inline;" onsubmit="return confirm('Опубликовать работу #<?= $w['id'] ?>?');">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                        <input type="hidden" name="action" value="publish_from_pending">
                                        <input type="hidden" name="work_id" value="<?= $w['id'] ?>">
                                        <button type="submit" class="action-btn btn-publish" style="font-size:0.8em;padding:4px 10px;">✅ Опубликовать</button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if (!empty($w['github_url'])): ?>
                                    <a href="<?= htmlspecialchars($w['github_url']) ?>" target="_blank" class="action-btn btn-github" style="font-size:0.8em;padding:4px 10px;">📂 GitHub</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <!-- Переписка -->
                        <div class="msg-box">
                            <h3>💬 Переписка</h3>
                            <div class="msg-scroll">
                                <?php
                                $ms = $pdo->prepare("SELECT * FROM admin_messages WHERE user_id = ? ORDER BY created_at ASC");
                                $ms->execute([$um['id']]);
                                foreach ($ms->fetchAll() as $m):
                                ?>
                                <div class="msg <?= ($m['is_admin'] ? 'from-admin' : 'from-user') ?>">
                                    <div class="msg-meta"><?= ($m['is_admin'] ? '👨‍💼 Админ' : '👤 Участник') ?> · <?= date('d.m.Y H:i', strtotime($m['created_at'])) ?></div>
                                    <?= htmlspecialchars($m['message']) ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <form method="post" class="reply-row">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="action" value="send_message">
                                <input type="hidden" name="recipient_id" value="<?= $um['id'] ?>">
                                <textarea name="message" placeholder="Ваш ответ..." required></textarea>
                                <button type="submit" class="btn-msg btn-msg-primary">📨 Отправить</button>
                            </form>
                        </div>

                        <button onclick="toggleUserMessages(<?= $um['id'] ?>)" class="btn-msg-close">✕ Закрыть</button>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($recent_logs)): ?>
        <div class="log-section">
            <h2>📜 Последние действия</h2>
            <ul class="log-list">
                <?php foreach ($recent_logs as $log): ?>
                <li class="log-item">
                    <div class="time">🕐 <?= date('d.m.Y H:i:s', strtotime($log['created_at'])) ?> | IP: <?= htmlspecialchars($log['ip_address']) ?></div>
                    <div class="action"><?= htmlspecialchars($log['action']) ?></div>
                    <div><?= htmlspecialchars($log['details']) ?></div>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
function toggleUserMessages(id) {
    const p = document.getElementById('user-messages-' + id);
    if (p.style.display === 'none' || p.style.display === '') {
        p.style.display = 'block';
        p.scrollIntoView({ behavior: 'smooth', block: 'start' });
        fetch('admin_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'mark_read', user_id: id })
        });
    } else {
        p.style.display = 'none';
    }
}
</script>
</body>
</html>