<?php
defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook' => \core_user\hook\extend_user_menu::class,
        'callback' => \local_aiagent\hook_callbacks::class . '::extend_user_menu',
        'priority' => 0,
    ],
    [
        'hook' => \core\hook\output\before_footer_html_generation::class,
        'callback' => \local_aiagent\hook_callbacks::class . '::before_footer_html_generation',
        'priority' => 0,
    ],
];
