<?php
require(__DIR__ . '/../../config.php');
require_login(null, false);
$context = context_system::instance();
if (!\local_aiagent\agent::allowed($context)) {
    require_capability('local/aiagent:use', $context);
}
$PAGE->set_context($context);
$PAGE->set_url('/local/aiagent/platform.php');
$courseid = optional_param('courseid', 0, PARAM_INT);
if ($courseid > SITEID) {
    $context = context_course::instance($courseid);
    require_capability('moodle/course:manageactivities', $context);
    $course = get_course($courseid);
}
$base = $CFG->wwwroot . '/local/aiagent';
$config = [
    'endpoint' => $base . '/chat.php?sesskey=' . sesskey(),
    'upload' => $base . '/upload.php?sesskey=' . sesskey() . '&courseid=' . $courseid,
    'filetypes' => implode(',', \local_aiagent\knowledge::FILE_TYPES),
    'courseid' => $courseid, 'coursename' => isset($course) ? $course->fullname : '',
    'cmid' => 0, 'pagetype' => 'local-aiagent-platform',
    'api' => $base . '/platform-api.php?sesskey=' . sesskey(),
    'base' => $base, 'wwwroot' => $CFG->wwwroot,
    'username' => fullname($USER),
    'canconfigure' => has_capability('moodle/site:config', context_system::instance()),
    // Переключатель модели в панели агента.
    'providers' => \local_aiagent\llm::providers(),
    'provider' => \local_aiagent\llm::provider(),
];
$manifest = __DIR__ . '/platform/.vite/manifest.json';
if (!is_file($manifest)) { throw new moodle_exception('Платформа ещё не собрана'); }
$entry = json_decode(file_get_contents($manifest), true)['index.html'];
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Конструктор учебных курсов</title>';
foreach ($entry['css'] ?? [] as $css) { echo '<link rel="stylesheet" href="' . s($base . '/platform/' . $css) . '">'; }
echo '</head><body><div id="root"></div><script>window.LOCAL_AIAGENT=' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
echo '<script type="module" src="' . s($base . '/platform/' . $entry['file']) . '"></script></body></html>';
