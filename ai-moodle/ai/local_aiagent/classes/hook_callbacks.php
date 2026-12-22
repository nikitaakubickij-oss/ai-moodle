<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

use core\hook\output\before_footer_html_generation;

/**
 * Встраивание панели агента в страницы Moodle.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {

    /** Add the constructor without modifying the site's custom menu setting. */
    public static function extend_user_menu(\core_user\hook\extend_user_menu $hook): void {
        if (!isloggedin() || isguestuser() || !agent::allowed(\context_system::instance())) {
            return;
        }
        $title = get_string('platform', 'local_aiagent');
        $url = new \moodle_url('/local/aiagent/');
        if (method_exists($hook, 'add_menu_item')) {
            $hook->add_menu_item(new \core_user\output\user_action_menu\link($url, $title));
        } else {
            $hook->add_navitem((object)['itemtype'=>'link', 'title'=>$title, 'url'=>$url->out(false), 'pixicon'=>'i/course']);
        }
    }

    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        global $PAGE, $COURSE;
        if (during_initial_install() || !isloggedin() || isguestuser()) {
            return;
        }
        if (in_array($PAGE->pagelayout, ['maintenance', 'print', 'redirect', 'embedded', 'popup', 'login', 'secure'])) {
            return;
        }
        $context = $COURSE->id != SITEID ? \context_course::instance($COURSE->id) : \context_system::instance();
        if (!\local_aiagent\agent::allowed($context)) {
            return;
        }
        $cm = $PAGE->cm;
        $config = [
            'endpoint' => (new \moodle_url('/local/aiagent/chat.php', ['sesskey' => sesskey()]))->out(false),
            'upload' => (new \moodle_url('/local/aiagent/upload.php', ['sesskey' => sesskey(), 'courseid' => $COURSE->id]))->out(false),
            'filetypes' => implode(',', \local_aiagent\knowledge::FILE_TYPES),
            'courseid' => (int)$COURSE->id,
            'coursename' => $COURSE->id != SITEID ? format_string($COURSE->fullname) : '',
            'cmid' => $cm ? (int)$cm->id : 0,
            'pagetype' => $PAGE->pagetype,
            'providers' => \local_aiagent\llm::providers(),
            'provider' => \local_aiagent\llm::provider(),
        ];
        // Версия по дате файла: правка панели подхватывается без upgrade.php, который на время закрывает сайт.
        $js = (new \moodle_url('/local/aiagent/agent.js', ['v' => filemtime(__DIR__ . '/../agent.js')]))->out(false);
        $hook->add_html('<script>window.LOCAL_AIAGENT = ' . json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>'
            . '<script src="' . s($js) . '" defer></script>');
    }
}
