<?php
defined('MOODLE_INTERNAL') || die();

$capabilities = [
    // Пользоваться панелью агента. Сами действия дополнительно проверяют права ядра.
    'local/aiagent:use' => [
        'riskbitmask' => RISK_XSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'coursecreator' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Пополнять базу знаний.
    'local/aiagent:managekb' => [
        'riskbitmask' => RISK_XSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
];
