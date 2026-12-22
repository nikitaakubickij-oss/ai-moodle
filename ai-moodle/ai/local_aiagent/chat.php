<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Запросы панели агента: JSON на входе и на выходе.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
define('READ_ONLY_SESSION', true);

require(__DIR__ . '/../../config.php');

require_login(null, false);
require_sesskey();

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$courseid = (int)($in['page']['courseid'] ?? 0);
$context = ($courseid && $courseid != SITEID) ? context_course::instance($courseid, IGNORE_MISSING) : null;
$context = $context ?: context_system::instance();
if (!\local_aiagent\agent::allowed($context)) {
    require_capability('local/aiagent:use', $context);
}
// Без контекста страницы add_moduleinfo и форматирование текста падают в веб-запросе.
$PAGE->set_context($context);
$PAGE->set_url('/local/aiagent/chat.php');

// Шаг модели идёт минутами; сессию не держим, чтобы остальные вкладки Moodle не ждали.
\core\session\manager::write_close();
core_php_time_limit::raise(900);
ignore_user_abort(true);

$agent = new \local_aiagent\agent($USER->id, (string)($in['session'] ?? ''));
header('Content-Type: application/json; charset=utf-8');
echo json_encode($agent->handle($in), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
