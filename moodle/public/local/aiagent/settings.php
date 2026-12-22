<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_aiagent', get_string('pluginname', 'local_aiagent'));
    $ADMIN->add('localplugins', $settings);
    $ADMIN->add('localplugins', new admin_externalpage('local_aiagent_kb', get_string('kb', 'local_aiagent'),
        new moodle_url('/local/aiagent/kb.php'), 'local/aiagent:managekb'));

    $ADMIN->add('localplugins', new admin_externalpage('local_aiagent_platform', get_string('platform', 'local_aiagent'),
        new moodle_url('/local/aiagent/platform.php'), 'local/aiagent:use'));

    $settings->add(new admin_setting_configselect('local_aiagent/provider', get_string('provider', 'local_aiagent'),
        get_string('provider_desc', 'local_aiagent'), 'local', [
            'local' => get_string('provider_local', 'local_aiagent'),
            'gigachat' => get_string('provider_gigachat', 'local_aiagent'),
        ]));
    $settings->add(new admin_setting_configtext('local_aiagent/endpoint', get_string('endpoint', 'local_aiagent'),
        get_string('endpoint_desc', 'local_aiagent'), 'http://127.0.0.1:8095/v1', PARAM_URL));
    $settings->add(new admin_setting_configtext('local_aiagent/model', get_string('model', 'local_aiagent'),
        '', 'qwen3.5-35b-a3b-abl-iq4xs', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_heading('local_aiagent/gigachat_heading', 'GigaChat',
        get_string('gigachat_heading_desc', 'local_aiagent')));
    $settings->add(new admin_setting_configpasswordunmask('local_aiagent/gigachat_authkey',
        get_string('gigachat_authkey', 'local_aiagent'), get_string('gigachat_authkey_desc', 'local_aiagent'), ''));
    $settings->add(new admin_setting_configselect('local_aiagent/gigachat_scope', get_string('gigachat_scope', 'local_aiagent'),
        '', 'GIGACHAT_API_PERS', [
            'GIGACHAT_API_PERS' => 'GIGACHAT_API_PERS',
            'GIGACHAT_API_B2B' => 'GIGACHAT_API_B2B',
            'GIGACHAT_API_CORP' => 'GIGACHAT_API_CORP',
        ]));
    $settings->add(new admin_setting_configtext('local_aiagent/gigachat_model', get_string('gigachat_model', 'local_aiagent'),
        get_string('gigachat_model_desc', 'local_aiagent'), 'GigaChat-2-Max', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_configtext('local_aiagent/embedendpoint', get_string('embedendpoint', 'local_aiagent'),
        get_string('embedendpoint_desc', 'local_aiagent'), 'http://127.0.0.1:11434', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_configtext('local_aiagent/embedmodel', get_string('embedmodel', 'local_aiagent'),
        '', 'bge-m3', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_configtext('local_aiagent/org_institute', 'Институт (титульный лист)',
        '', 'Институт математики и информационных технологий', PARAM_TEXT));
    $settings->add(new admin_setting_configtext('local_aiagent/org_department', 'Кафедра (титульный лист)',
        '', 'Кафедра вычислительной техники и защиты информации', PARAM_TEXT));
    $settings->add(new admin_setting_configtext('local_aiagent/org_city', 'Город (титульный лист)', '', 'Оренбург', PARAM_TEXT));
    $settings->add(new admin_setting_configtextarea('local_aiagent/profiles', get_string('profiles', 'local_aiagent'),
        get_string('profiles_desc', 'local_aiagent'), \local_aiagent\profiles::DEFAULT_JSON, PARAM_RAW, 80, 20));
}
