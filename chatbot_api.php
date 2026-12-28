<?php
/**
 * API для ИИ-агента — диалог с проверкой формы
 * Берёт index.html и иконку из загруженных файлов формы
 * Поддержка нечёткого поиска и предложений вариантов
 * Поддержка новых полей: educational_institution, teacher
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php_errors.log');

ob_start();

if (session_status() === PHP_SESSION_NONE) { session_start(); }

require_once 'config.php';
require_once 'security.php';
require_once 'github.php';
require_once 'chatbot_knowledge.php';
require_once 'fio_helper.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
$input = json_decode($raw, true);
if (!is_array($input)) $input = [];
$message = trim($input['message'] ?? '');
$action = $input['action'] ?? '';
$mode = $input['mode'] ?? '';
$form_data = $input['form_data'] ?? null;

$user_id = getUserId();
if (!$user_id) {
    echo json_encode(['success' => false, 'error' => 'Необходима авторизация']);
    exit;
}

// ===== GET-запросы (мессенджер) =====
$get_action = $_GET['action'] ?? '';

if ($get_action === 'load') {
    try {
        $stmt = $pdo->prepare("SELECT * FROM admin_messages WHERE user_id = ? ORDER BY created_at ASC");
        $stmt->execute([$user_id]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($messages as &$m) {
            $m['created_at'] = date('H:i', strtotime($m['created_at']));
        }
        echo json_encode(['success' => true, 'messages' => $messages]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => 'Ошибка загрузки']);
    }
    exit;
}

if ($get_action === 'check_new') {
    $last_seen = (int)($_GET['last_seen'] ?? 0);
    $last_seen_time = date('Y-m-d H:i:s', $last_seen);
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_messages WHERE user_id = ? AND is_admin = 1 AND created_at > ?");
        $stmt->execute([$user_id, $last_seen_time]);
        $count = (int)$stmt->fetchColumn();
        echo json_encode(['success' => true, 'new_count' => $count]);
    } catch (Exception $e) {
        echo json_encode(['success' => true, 'new_count' => 0]);
    }
    exit;
}

// ===== РЕЖИМ ПЕРЕПИСКИ (chat) =====
if ($mode === 'chat') {
    if ($message === '') {
        echo json_encode(['success' => false, 'error' => 'Пустое сообщение']);
        exit;
    }
    try {
        $pdo->prepare("INSERT INTO admin_messages (user_id, message, is_admin, status) VALUES (?, ?, 0, 'new')")
            ->execute([$user_id, $message]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        error_log('chat msg: '.$e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Ошибка отправки']);
    }
    exit;
}

// ===== РЕЖИМ БОТА =====
if (empty($_SESSION['chatbot_state']) || !is_array($_SESSION['chatbot_state'])) {
    $_SESSION['chatbot_state'] = ['step' => null, 'nomination' => null, 'form_data' => null];
}
$state = &$_SESSION['chatbot_state'];
$msg_lower = mb_strtolower($message);
$nom_names = ['site'=>'Сайт','drawing'=>'Рисунок','constructor'=>'Сайт на конструкторе'];

// Кнопка "Написать администратору"
if ($action === 'admin_message' || $action === 'switch_to_admin') {
    echo json_encode(['success' => true,
        'answer' => 'Переключаю на переписку с администратором...',
        'switch_to_chat' => true]);
    exit;
}

// Сообщение админу из режима бота
if ($state['step'] === 'admin_message') {
    if (preg_match('/^(отмена|cancel|стоп|выход)/iu', $msg_lower)) {
        $state['step'] = null;
        echo json_encode(['success' => true, 'answer' => 'Режим отменён. Чем ещё помочь?']);
        exit;
    }
    if ($message === '') {
        echo json_encode(['success' => true, 'answer' => 'Жду ваше сообщение.']);
        exit;
    }
    try {
        $pdo->prepare("INSERT INTO admin_messages (user_id, message, is_admin, status) VALUES (?, ?, 0, 'new')")
            ->execute([$user_id, $message]);
        $state['step'] = null;
        echo json_encode(['success' => true, 'answer' => '✅ Сообщение отправлено! Администратор ответит вам во вкладке «💬 Сообщения».']);
    } catch (Throwable $e) {
        error_log('bot msg: '.$e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Не удалось отправить.']);
    }
    exit;
}

// Получение ссылки → создание работы
if ($action === 'submit_link') {
    $link = trim($message);
    $fd = $form_data ?: $state['form_data'];
    $nomination = $input['nomination'] ?? ($fd['nomination'] ?? $state['nomination'] ?? 'site');
    if ($link === '' || !$fd) {
        echo json_encode(['success' => false, 'error' => 'Недостаточно данных.']);
        exit;
    }
    if (!preg_match('#^https?://#i', $link)) $link = 'https://' . $link;

    $temp_dir = null;
    try {
        $temp_dir = sys_get_temp_dir() . '/pweb_bot_' . bin2hex(random_bytes(6));
        mkdir($temp_dir, 0755, true);

        $index_src = $fd['index_html'] ?? '';
        $use_index = false;
        if (is_string($index_src) && $index_src !== '') {
            $tmp_idx = $temp_dir . '/index.html';
            file_put_contents($tmp_idx, $index_src);
            $errs = SecurityChecker::checkHTML($tmp_idx);
            if (empty($errs)) $use_index = true;
        }
        if (!$use_index) {
            $empty = "<!DOCTYPE html>\n<html lang=\"ru\">\n<head>\n<meta charset=\"UTF-8\">\n<title>"
                   . htmlspecialchars($fd['project_name'] ?: 'Работа') . "</title>\n</head>\n<body>\n"
                   . "<h1>Работа загружается</h1>\n<p>Файлы проекта добавит администратор.</p>\n</body>\n</html>\n";
            file_put_contents($temp_dir . '/index.html', $empty);
        }

        $icon_name = null;
        if (!empty($fd['icon_base64']) && preg_match('#^data:image/([a-zA-Z0-9.]+);base64,(.+)$#is', $fd['icon_base64'], $mm)) {
            $iext = strtolower($mm[1]);
            if ($iext === 'jpeg') $iext = 'jpg';
            $ibin = base64_decode($mm[2], true);
            if ($ibin !== false && strlen($ibin) > 100) {
                $icon_name = 'ico.' . $iext;
                $icon_path = $temp_dir . '/' . $icon_name;
                file_put_contents($icon_path, $ibin);
                if (!SecurityChecker::verifyImageFile($icon_path, $iext)) {
                    @unlink($icon_path);
                    $icon_name = null;
                }
            }
        }

        $directory_name = SecurityChecker::generateDirectoryName(($fd['project_name'] ?: 'work') . '_' . $user_id . '_' . time());
        $full_directory = CONTEST_YEAR . '/' . $user_id . '/' . $directory_name;
        $github = new GitHubUploader();
        $commit = "Заявка через бота (участник #{$user_id})";
        $github->uploadFile($temp_dir . '/index.html', $full_directory . '/index.html', $commit, true);
        if ($icon_name !== null) {
            $github->uploadFile($temp_dir . '/' . $icon_name, $full_directory . '/' . $icon_name, $commit, true);
        }
        $base_url = $github->getBasePageUrl($full_directory);
        $github_url = $github->getRepoUrl($full_directory);
        $icon_url = ($icon_name !== null) ? $base_url . '/' . $icon_name : '';

        SecurityChecker::removeDirectory($temp_dir);
        $temp_dir = null;

        $url_game = ($nomination === 'constructor') ? $link : $base_url;

        // Собираем FIO_game из трёх блоков
        $fio_game = fio_build(
            $fd['participant_name'] ?? '',
            $fd['educational_institution'] ?? '',
            $fd['teacher'] ?? ''
        );

        $stmt = $pdo->prepare("
            INSERT INTO pw_project
            (user_id, FIO_game, name_game, goal_game, url_game, url_ico, url, directory_name, github_url, date, status, user_lvl, nomination)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)
        ");
        $stmt->execute([
            $user_id,
            $fio_game,
            $fd['project_name'] ?? '',
            $fd['description'] ?? '',
            $url_game,
            $icon_url,
            $link,
            $full_directory,
            $github_url,
            CONTEST_YEAR,
            (int)($fd['user_lvl'] ?? 3),
            $nomination
        ]);
        $project_id = $pdo->lastInsertId();

        $msg_text = "🔧 Заявка через чат-бота (ошибка загрузки)\n"
                  . "Работа #{$project_id}\n"
                  . "Номинация: " . ($nom_names[$nomination] ?? $nomination) . "\n"
                  . "ФИО: " . ($fd['participant_name'] ?? '') . "\n"
                  . "Учреждение: " . ($fd['educational_institution'] ?? '') . "\n"
                  . "Руководитель: " . ($fd['teacher'] ?? '') . "\n"
                  . "Название: " . ($fd['project_name'] ?? '') . "\n"
                  . "Уровень: " . ($fd['user_lvl'] ?? '') . "\n"
                  . "Описание: " . ($fd['description'] ?? '') . "\n"
                  . "Ссылка (облако/сайт): {$link}\n"
                  . "Папка: {$full_directory}\n"
                  . ($icon_url ? "Иконка: {$icon_url}" : "Иконка: нет") . "\n\n"
                  . "⚠️ Администратор: скачайте файлы с облака, загрузите в репозиторий и нажмите «Опубликовать».";
        $meta = json_encode([
            'project_id' => $project_id, 'nomination' => $nomination,
            'link' => $link, 'directory' => $full_directory
        ], JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO admin_messages (user_id, message, meta, is_admin, status) VALUES (?, ?, ?, 0, 'new')")
            ->execute([$user_id, $msg_text, $meta]);

        $state = ['step'=>null,'nomination'=>null,'form_data'=>null];
        echo json_encode(['success' => true,
            'answer' => "✅ <b>Заявка принята!</b> Работа зарегистрирована (ID #{$project_id}). "
                      . "Администратор скачает файлы с облака и загрузит их в репозиторий. "
                      . "После публикации работа появится в личном кабинете. 🎉",
            'switch_to_chat' => true]);
        exit;

    } catch (Throwable $e) {
        if ($temp_dir && is_dir($temp_dir)) SecurityChecker::removeDirectory($temp_dir);
        error_log('bot submit_link: '.$e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Ошибка при создании заявки.']);
        exit;
    }
}

// ===== Шаг 0: определение намерения =====
if ($state['step'] === null) {
    $problem_keywords = ['ошибк','не получается','не загруж','проблем','не могу','помогите','помощь','не работает','не загрузил','не выходит','не отправ','написать админ'];
    $is_problem = false;
    $is_admin_msg = false;
    foreach ($problem_keywords as $kw) {
        if (mb_strpos($msg_lower, $kw) !== false) {
            if ($kw === 'написать админ') $is_admin_msg = true;
            else $is_problem = true;
            break;
        }
    }

    if ($is_admin_msg) {
        $state['step'] = 'admin_message';
        echo json_encode(['success' => true,
            'answer' => 'Напишите ваше сообщение — оно придёт администратору. Он ответит вам во вкладке «💬 Сообщения». 👇',
            'switch_to_chat' => true]);
        exit;
    }

    $answer_data = findAnswer($message, $knowledge_base);

    if ($is_problem) {
        $fd = $form_data;
        $nomination = $fd['nomination'] ?? '';
        if (!$nomination) {
            $state['step'] = 'ask_nomination';
            echo json_encode(['success' => true,
                'answer' => 'Понял, помогу. Какая у вас номинация? Напишите: «Сайт», «Рисунок» или «Конструктор».']);
            exit;
        }
        $state['nomination'] = $nomination;
        $state['form_data'] = $fd;

        $missing = [];
        if (empty(trim($fd['participant_name'] ?? ''))) $missing[] = 'ФИО участников';
        if (empty(trim($fd['educational_institution'] ?? ''))) $missing[] = 'образовательное учреждение';
        if (empty(trim($fd['teacher'] ?? ''))) $missing[] = 'ФИО руководителя';
        if (empty(trim($fd['project_name'] ?? ''))) $missing[] = 'название работы';
        if (empty(trim($fd['description'] ?? ''))) $missing[] = 'описание';
        if (empty($fd['user_lvl']) || $fd['user_lvl'] == '0') $missing[] = 'уровень образования';
        if (!empty($missing)) {
            $state['step'] = null;
            echo json_encode(['success' => true,
                'answer' => 'Заполните на странице: <b>' . implode(', ', $missing) . '</b>, затем напишите мне снова.']);
            exit;
        }

        $prompt = $nomination === 'constructor'
            ? 'Введите ссылку на ваш сайт в конструкторе:'
            : 'Загрузите материалы в облако (Mail.ru, Яндекс.Диск, Google Drive) и вставьте ссылку:';
        $state['step'] = 'ask_link';
        echo json_encode(['success' => true,
            'answer' => 'Хорошо, всё заполнено. Я отправлю вашу заявку администратору и создам работу. ' . $prompt,
            'ask_link' => true, 'link_prompt' => $prompt, 'nomination' => $nomination]);
        exit;
    }

    if ($answer_data) {
        $response = ['success' => true, 'answer' => $answer_data['answer']];
        if (isset($answer_data['suggestions']) && !empty($answer_data['suggestions'])) {
            $response['suggestions'] = $answer_data['suggestions'];
        }
        echo json_encode($response);
        exit;
    }

    $popular_topics = [
        'Какие есть номинации?',
        'Как загрузить файлы?',
        'Какие сроки конкурса?',
        'Как получить сертификат?',
        'Как написать администратору?'
    ];
    echo json_encode(['success' => true,
        'answer' => 'Не нашёл ответ на ваш вопрос. Попробуйте переформулировать или выберите одну из популярных тем:<br><br>• '
                  . implode('<br>• ', $popular_topics)
                  . '<br><br>Или нажмите «📩 Написать администратору» для личной консультации.']);
    exit;
}

// ===== Шаг: выбор номинации =====
if ($state['step'] === 'ask_nomination') {
    $nom = null;
    if (mb_strpos($msg_lower, 'конструктор') !== false) $nom = 'constructor';
    elseif (mb_strpos($msg_lower, 'рисунок') !== false || mb_strpos($msg_lower, 'рисун') !== false) $nom = 'drawing';
    elseif (mb_strpos($msg_lower, 'сайт') !== false) $nom = 'site';
    if ($nom) {
        $state['nomination'] = $nom;
        $state['step'] = 'ask_fields';
        echo json_encode(['success' => true,
            'answer' => "Номинация: <b>{$nom_names[$nom]}</b>. Заполнены ли на странице основные поля (ФИО участников, учреждение, руководитель, название, описание, уровень)? Напишите «да» или «нет»."]);
        exit;
    }
    echo json_encode(['success' => true, 'answer' => 'Напишите: «Сайт», «Рисунок» или «Конструктор».']);
    exit;
}

if ($state['step'] === 'ask_fields') {
    $is_yes = preg_match('/^(да|yes|заполнен)/iu', $msg_lower) === 1;
    $is_no = preg_match('/^(нет|no|не заполнен)/iu', $msg_lower) === 1;
    if ($is_yes) {
        $prompt = $state['nomination'] === 'constructor'
            ? 'Введите ссылку на ваш сайт в конструкторе:'
            : 'Загрузите материалы в облако и вставьте ссылку:';
        $state['step'] = 'ask_link';
        echo json_encode(['success' => true,
            'answer' => "Хорошо. {$prompt}", 'ask_link' => true, 'link_prompt' => $prompt, 'nomination' => $state['nomination']]);
        exit;
    }
    if ($is_no) {
        $state['step'] = null;
        echo json_encode(['success' => true, 'answer' => 'Заполните поля на странице загрузки, затем напишите мне снова.']);
        exit;
    }
    echo json_encode(['success' => true, 'answer' => 'Напишите «да» или «нет».']);
    exit;
}

if ($state['step'] === 'ask_link') {
    echo json_encode(['success' => true, 'answer' => 'Пожалуйста, введите ссылку в поле выше.']);
    exit;
}

$state = ['step'=>null,'nomination'=>null,'form_data'=>null];
echo json_encode(['success' => true, 'answer' => 'Начнём сначала. Опишите проблему или задайте вопрос.']);