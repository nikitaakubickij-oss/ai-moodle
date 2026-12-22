<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * Пользователь нажал «Стоп», и запрос к модели прерван посреди генерации.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stopped_exception extends \moodle_exception {
    public function __construct() {
        parent::__construct('llmerror', 'local_aiagent', '', 'остановлено пользователем');
    }
}
