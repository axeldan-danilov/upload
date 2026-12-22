<?php
/**
 * Помощник для сборки/разбора поля FIO_game.
 * Формат: "участники(через ,); учреждение; руководитель: ФИО"
 * 
 * Пример:
 *   Робиан Арсений Александрович; 
 *   Школа программирования «Алгоритм» г. Кургана; 
 *   руководитель: Перепяткин Павел Дмитриевич
 * 
 * Старый стиль (только запятые) — читается как "всё = участники".
 */

/** Собрать FIO_game из блоков. */
function fio_build($participants, $school = '', $teacher = '') {
    $clean = function ($s) {
        $s = trim((string)$s);
        $s = str_replace(';', ',', $s);          // не даём сломать формат
        $s = preg_replace('/\s+/u', ' ', $s);
        return $s;
    };
    $parts = [];
    if (($p = $clean($participants)) !== '') $parts[] = $p;
    if (($s = $clean($school))     !== '') $parts[] = $s;
    if (($t = $clean($teacher))    !== '') $parts[] = 'руководитель: ' . $t;
    return implode('; ', $parts);
}

/** Разобрать FIO_game на блоки (обратно совместимо). */
function fio_parse($fio) {
    $fio = (string)$fio;
    if (strpos($fio, ';') !== false) {
        $b = array_map('trim', explode(';', $fio));
        $teacher = $b[2] ?? '';
        // Убираем префикс "руководитель: " если есть
        if (stripos($teacher, 'руководитель:') === 0) {
            $teacher = trim(substr($teacher, strlen('руководитель:')));
        }
        return [
            'participants' => $b[0] ?? '',
            'school'       => $b[1] ?? '',
            'teacher'      => $teacher,
            'legacy'       => false,
        ];
    }
    return ['participants' => $fio, 'school' => '', 'teacher' => '', 'legacy' => true];
}

/** Только список участников (для грамот). */
function fio_participants($fio) {
    return fio_parse($fio)['participants'];
}