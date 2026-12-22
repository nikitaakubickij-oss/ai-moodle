<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Файл, прикреплённый в панели агента: текст достаётся, режется на фрагменты и становится
 * личным источником преподавателя (виден только ему и только в этом диалоге).
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require(__DIR__ . '/../../config.php');

require_login(null, false);
require_sesskey();

$courseid = optional_param('courseid', 0, PARAM_INT);
$context = ($courseid && $courseid != SITEID) ? context_course::instance($courseid, IGNORE_MISSING) : null;
$context = $context ?: context_system::instance();
if (!\local_aiagent\agent::allowed($context)) {
    require_capability('local/aiagent:use', $context);
}
$PAGE->set_context($context);
$PAGE->set_url('/local/aiagent/upload.php');
\core\session\manager::write_close();
core_php_time_limit::raise(600);

header('Content-Type: application/json; charset=utf-8');
$fail = function(string $msg) {
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
};

$f = $_FILES['file'] ?? null;
if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    $fail('файл не загрузился');
}
$name = clean_param($f['name'], PARAM_FILE);
if (!preg_match('/(\.[a-z0-9]+)$/i', $name, $m) || !in_array(core_text::strtolower($m[1]), \local_aiagent\knowledge::FILE_TYPES)) {
    $fail('поддерживаются файлы ' . implode(', ', \local_aiagent\knowledge::FILE_TYPES));
}
if ($f['size'] > 20 * 1024 * 1024) {
    $fail('файл больше 20 МБ');
}
$text = \local_aiagent\knowledge::text_from_path($f['tmp_name'], $name);
if (core_text::strlen(trim($text)) < 200) {
    $fail('в файле почти нет текста; если это скан, нужен файл с текстовым слоем');
}
// Слишком длинный текст обрезаем: агенту нужен материал для лекции, а не целая книга.
$text = core_text::substr($text, 0, 300000);
// Файл остаётся в личной базе преподавателя в направлении курса, где его прикрепили: файл по Python
// не всплывёт, когда тот же преподаватель пишет по химии, а другим преподавателям он не виден вовсе.
$categoryid = ($courseid && $courseid != SITEID) ? (int)$DB->get_field('course', 'category', ['id' => $courseid]) : 0;
[$sourceid, $nchunks] = \local_aiagent\knowledge::add_source($categoryid, $name, $name . ' (материал преподавателя)', $text, true);
$att = (new \local_aiagent\agent($USER->id))->add_attachment($sourceid, $name, core_text::strlen($text), core_text::substr($text, 0, 600));
echo json_encode(['ok' => true, 'attachment' => $att + ['chunks' => $nchunks]], JSON_UNESCAPED_UNICODE);
