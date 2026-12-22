<?php
// This file is part of Moodle - http://moodle.org/
defined('MOODLE_INTERNAL') || die();

/** Add the constructor to Moodle navigation for permitted staff. */
function local_aiagent_extend_navigation(global_navigation $navigation): void {
    if (!isloggedin() || isguestuser() || !\local_aiagent\agent::allowed(context_system::instance())) {
        return;
    }
    $navigation->add(get_string('platform', 'local_aiagent'),
        new moodle_url('/local/aiagent/platform.php'), navigation_node::TYPE_CUSTOM, null,
        'local_aiagent_platform', new pix_icon('i/course', ''));
}
