<?php
// This file is part of Moodle - http://moodle.org/

/**
 * База знаний агента: загрузка учебников, РПД, ФГОС по направлениям.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/formslib.php');

require_login(null, false);
$context = context_system::instance();
if (!has_capability('local/aiagent:managekb', $context)) {
    if (!\local_aiagent\agent::allowed($context)) {
        require_capability('local/aiagent:use', $context);
    }
    $PAGE->set_context($context);
    $PAGE->set_url('/local/aiagent/kb.php');
    $PAGE->set_pagelayout('standard');
    $PAGE->set_title(get_string('kb', 'local_aiagent'));
    $PAGE->set_heading(get_string('kb', 'local_aiagent'));
    // A teacher sees shared sources for editable course categories and ancestors,
    // as well as their own private sources. Management remains a separate right.
    $categories = [0];
    foreach (get_courses() as $course) {
        if ($course->id == SITEID || !has_capability('moodle/course:manageactivities', context_course::instance($course->id))) { continue; }
        $category = core_course_category::get($course->category, IGNORE_MISSING);
        if ($category) {
            $categories[] = (int)$category->id;
            $categories = array_merge($categories, $category->get_parents());
        }
    }
    [$insql, $params] = $DB->get_in_or_equal(array_unique($categories), SQL_PARAMS_NAMED, 'cat');
    $params['owner'] = $USER->id;
    $rows = $DB->get_records_sql("SELECT s.id, s.title, s.citation, s.categoryid, s.private,
        COUNT(c.id) AS chunks FROM {local_aiagent_source} s
        LEFT JOIN {local_aiagent_chunk} c ON c.sourceid=s.id
        WHERE (s.private=0 AND s.categoryid $insql) OR (s.private=1 AND s.userid=:owner)
        GROUP BY s.id,s.title,s.citation,s.categoryid,s.private ORDER BY s.id DESC", $params);
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('kb', 'local_aiagent'));
    echo html_writer::tag('p', 'Здесь показаны общие источники ваших направлений и ваши личные вложения. Наличие источника в списке не означает, что он автоматически включён в каждый диалог: личные файлы прикрепляйте к нужной задаче.');
    echo html_writer::link(new moodle_url('/local/aiagent/platform.php', ['courseid'=>optional_param('courseid',0,PARAM_INT)]), 'Вернуться в конструктор', ['class'=>'btn btn-primary mb-3']);
    echo html_writer::tag('p', 'Личные файлы можно добавить через скрепку в чате агента. Общей базой знаний управляет администратор.');
    $table = new html_table();
    $table->head=['Источник','Доступ','Фрагментов'];
    foreach ($rows as $row) {
        $table->data[]=[s($row->title) . ($row->citation ? html_writer::div(s($row->citation),'small text-muted') : ''), $row->private ? 'Личный' : 'Общий для направления', (int)$row->chunks];
    }
    echo $rows ? html_writer::table($table) : html_writer::tag('p','Доступных источников пока нет. Прикрепите РПД или учебник в чате агента.');
    echo $OUTPUT->footer();
    exit;
}
admin_externalpage_setup('local_aiagent_kb');
require_capability('local/aiagent:managekb', $context);

$delete = optional_param('delete', 0, PARAM_INT);
if ($delete && confirm_sesskey()) {
    \local_aiagent\knowledge::delete_source($delete);
    redirect($PAGE->url, 'Источник удалён');
}

/**
 * Форма добавления источника.
 */
class local_aiagent_kb_form extends moodleform {
    protected function definition() {
        $m = $this->_form;
        $m->addElement('text', 'title', 'Название', ['size' => 80]);
        $m->setType('title', PARAM_TEXT);
        $m->addRule('title', null, 'required');
        $m->addElement('textarea', 'citation', 'Библиографическая запись (ГОСТ Р 7.0.100-2018)', ['rows' => 2, 'cols' => 80]);
        $m->setType('citation', PARAM_TEXT);
        $m->addHelpButton('citation', 'citation', 'local_aiagent');
        $cats = [0 => 'Все направления'] + core_course_category::make_categories_list();
        $m->addElement('select', 'categoryid', 'Направление (категория курсов)', $cats);
        $m->addElement('filepicker', 'file', 'Файл (.txt, .md, .docx, .pdf)', null, ['accepted_types' => \local_aiagent\knowledge::FILE_TYPES]);
        $m->addElement('textarea', 'text', 'или текст', ['rows' => 10, 'cols' => 80]);
        $m->setType('text', PARAM_RAW);
        $this->add_action_buttons(false, 'Добавить и проиндексировать');
    }
}

$form = new local_aiagent_kb_form();
if ($data = $form->get_data()) {
    core_php_time_limit::raise(600);
    $text = trim($data->text ?? '');
    $files = get_file_storage()->get_area_files(context_user::instance($USER->id)->id, 'user', 'draft',
        $data->file, 'id DESC', false);
    foreach ($files as $f) {
        $text = trim(\local_aiagent\knowledge::extract_text($f) . "\n\n" . $text);
    }
    if ($text === '') {
        redirect($PAGE->url, 'Нужен файл или текст', null, \core\output\notification::NOTIFY_ERROR);
    }
    [$id, $n, $vec] = \local_aiagent\knowledge::add_source((int)$data->categoryid, $data->title, $data->citation ?? '', $text);
    redirect($PAGE->url, "Добавлено фрагментов: $n" . ($vec ? ', векторы bge-m3 построены' : ', без векторов (поиск по словам)'));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('kb', 'local_aiagent'));
echo html_writer::tag('p', 'Агент пишет статьи и тесты по этим материалам и ссылается на них; список литературы собирается из библиографических записей. Источник с направлением виден курсам этой категории и вложенных в неё.');
$form->display();

$rows = $DB->get_records_sql("SELECT s.id, s.title, s.citation, s.categoryid, COUNT(c.id) AS chunks,
                                     COUNT(c.embedding) AS vectors
                                FROM {local_aiagent_source} s
                           LEFT JOIN {local_aiagent_chunk} c ON c.sourceid = s.id
                               WHERE s.private = 0
                            GROUP BY s.id, s.title, s.citation, s.categoryid
                            ORDER BY s.id DESC");
$cats = core_course_category::make_categories_list();
$table = new html_table();
$table->head = ['Название', 'Направление', 'Фрагментов', 'Векторов', ''];
foreach ($rows as $r) {
    $del = html_writer::link(new moodle_url($PAGE->url, ['delete' => $r->id, 'sesskey' => sesskey()]), 'Удалить');
    $table->data[] = [s($r->title) . ($r->citation ? html_writer::div(s($r->citation), 'small text-muted') : ''),
        $r->categoryid ? s($cats[$r->categoryid] ?? $r->categoryid) : 'Все', $r->chunks, $r->vectors, $del];
}
echo $OUTPUT->heading('Источники', 3);
echo $rows ? html_writer::table($table) : html_writer::tag('p', 'Пока пусто.');
echo $OUTPUT->footer();
