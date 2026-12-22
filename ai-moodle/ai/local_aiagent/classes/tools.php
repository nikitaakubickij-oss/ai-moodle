<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * Инструменты агента: действия в Moodle от имени текущего пользователя.
 *
 * Каждое действие проверяет обычные права Moodle, поэтому агент может только то,
 * что пользователь может сделать руками.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tools {

    /**
     * Описания инструментов для модели. Держим их короткими: они входят в каждый промпт.
     */
    public static function definitions(): array {
        $int = ['type' => 'integer'];
        $str = ['type' => 'string'];
        $course = ['courseid' => $int, 'section' => ['type' => 'integer', 'description' => 'Номер раздела, 0 - общий']];
        $defs = [
            ['list_categories', 'Список категорий курсов (id, путь).', [], []],
            ['find_courses', 'Найти курсы по названию среди тех, что пользователь может открыть; пустой запрос - все такие '
                . 'курсы. can_edit=true - пользователь редактор, курс можно менять; иначе только читать и давать ссылку.',
                ['query' => $str], []],
            ['get_course', 'Структура курса: разделы и элементы. Читать можно любой курс, доступный пользователю.',
                ['courseid' => $int], ['courseid']],
            ['create_course', 'Создать курс с разделами.', [
                'fullname' => $str, 'shortname' => $str, 'categoryid' => $int,
                'summary' => ['type' => 'string', 'description' => 'HTML'],
                'sections' => ['type' => 'array', 'items' => ['type' => 'object',
                    'properties' => ['name' => $str, 'summary' => $str], 'required' => ['name']]],
                'duplicate' => ['type' => 'boolean', 'description' => 'true, только если пользователь прямо просит второй курс с таким же названием'],
            ], ['fullname', 'categoryid', 'sections']],
            ['apply_course_plan', 'Внести согласованный план курса в курс одним вызовом: разделы 1..N получают названия и '
                . 'описания (темы, занятия с часами, контроль), недостающие разделы создаются. Материалы не удаляются. '
                . 'Вызывай только после согласия пользователя с планом.', [
                'courseid' => $int,
                'sections' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Название раздела'],
                    'topics' => ['type' => 'array', 'items' => $str, 'description' => 'Темы раздела'],
                    'classes' => ['type' => 'array', 'items' => $str, 'description' => 'Занятия с часами, например «Лекция, 2 ч»'],
                    'control' => ['type' => 'string', 'description' => 'Контроль по разделу'],
                ], 'required' => ['name', 'topics', 'classes', 'control']]],
            ], ['courseid', 'sections']],
            ['update_section', 'Переименовать раздел курса или задать его описание.',
                $course + ['name' => $str, 'summary' => $str], ['courseid', 'section']],
            ['move_module', 'Перенести элемент курса (лекцию, файл, тест) в другой раздел или поменять порядок. cmid бери из '
                . 'get_course. Лекцию ставь перед практикой и тестами этого раздела (before_cmid).',
                ['cmid' => $int, 'section' => ['type' => 'integer', 'description' => 'Номер раздела, куда перенести, 0 - общий'],
                    'before_cmid' => ['type' => 'integer', 'description' => 'Поставить перед этим элементом раздела; без него - в конец']],
                ['cmid', 'section']],
            ['add_page', 'Добавить в раздел страницу с коротким готовым HTML (объявление, памятка).',
                $course + ['name' => $str, 'html' => $str], ['courseid', 'section', 'name', 'html']],
            ['write_article', 'Написать по базе знаний большой текст (статья, лекция, методичка) и опубликовать '
                . 'его страницей Moodle, не файлом. Если просят Word или файл - не этот инструмент, а write_document. Сначала строится план, пользователь его утверждает, потом пишутся разделы.',
                $course + [
                    'topic' => $str,
                    'requirements' => ['type' => 'string', 'description' => 'Пожелания пользователя: объём, акценты, для кого'],
                    'size' => ['type' => 'string', 'enum' => ['short', 'medium', 'long']],
                ], ['courseid', 'section', 'topic']],
            ['write_document', 'Подготовить документ Word по шаблону вуза с титульным листом и рамками (лекция, ТЗ на лабораторную, '
                . 'методический материал) и прикрепить его файлом к разделу курса. Тот же порядок: план, утверждение, разделы.',
                $course + [
                    'doctype' => ['type' => 'string', 'enum' => ['lab', 'article'], 'description' => 'lab - ТЗ на лабораторную работу; article - лекция, статья, методичка'],
                    'topic' => $str,
                    'number' => ['type' => 'string', 'description' => 'Номер лабораторной, если известен'],
                    'discipline' => ['type' => 'string', 'description' => 'Дисциплина для титульного листа, по умолчанию название курса'],
                    'variants' => ['type' => 'integer', 'description' => 'Число вариантов заданий, по умолчанию 10'],
                    'requirements' => ['type' => 'string', 'description' => 'Пожелания: язык, инструменты, число вариантов, объём'],
                ], ['courseid', 'section', 'doctype', 'topic']],
            ['add_quiz', 'Создать тест с вопросами в разделе курса.', $course + [
                'name' => $str, 'intro' => $str,
                'questions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['single', 'multiple', 'truefalse', 'short']],
                    'text' => $str,
                    'options' => ['type' => 'array', 'description' => 'Для single/multiple',
                        'items' => ['type' => 'object', 'properties' => ['text' => $str, 'correct' => ['type' => 'boolean']],
                            'required' => ['text', 'correct']]],
                    'correct' => ['type' => 'boolean', 'description' => 'Для truefalse'],
                    'answers' => ['type' => 'array', 'items' => $str, 'description' => 'Для short: верные ответы'],
                ], 'required' => ['type', 'text']]],
            ], ['courseid', 'section', 'name', 'questions']],
            ['add_assignment', 'Создать задание с ответом текстом или файлом.', $course + [
                'name' => $str, 'intro' => ['type' => 'string', 'description' => 'HTML с формулировкой и критериями'],
                'duedays' => ['type' => 'integer', 'description' => 'Срок в днях от сегодня, 0 - без срока'],
            ], ['courseid', 'section', 'name', 'intro']],
            ['search_sources', 'Поиск по базе знаний направления курса.', ['query' => $str, 'courseid' => $int], ['query']],
            ['open_url', 'Открыть пользователю страницу Moodle после ответа.', ['url' => $str], ['url']],
            ['ask_user', 'Задать пользователю уточняющий вопрос и дождаться ответа (ход заканчивается). Варианты ответа '
                . 'показываются кнопками; пользователь может ответить и своими словами.', [
                'question' => $str,
                'options' => ['type' => 'array', 'items' => $str, 'description' => '2-5 коротких вариантов ответа'],
            ], ['question']],
        ];
        $out = [];
        foreach ($defs as [$name, $desc, $props, $req]) {
            $out[] = ['type' => 'function', 'function' => [
                'name' => $name,
                'description' => $desc,
                'parameters' => ['type' => 'object', 'properties' => (object)$props, 'required' => $req],
            ]];
        }
        return $out;
    }

    /**
     * Выполнить инструмент. Возвращает массив для модели; ключ 'job' запускает фоновую задачу агента,
     * ключ 'navigate' просит панель открыть страницу.
     */
    public static function run(string $name, array $a): array {
        $method = 'tool_' . $name;
        if (!method_exists(self::class, $method)) {
            return ['error' => "нет инструмента $name"];
        }
        return self::$method($a);
    }

    private static function tool_list_categories(array $a): array {
        $out = [];
        foreach (\core_course_category::make_categories_list('moodle/course:create') as $id => $path) {
            $out[] = ['id' => $id, 'path' => $path];
        }
        return ['categories' => $out, 'note' => $out ? '' : 'нет категорий, где у пользователя есть право создавать курсы'];
    }

    private static function tool_find_courses(array $a): array {
        global $DB;
        $q = trim($a['query'] ?? '');
        $params = ['site' => SITEID];
        $where = 'id <> :site';
        if ($q !== '') {
            $where .= ' AND (' . $DB->sql_like('fullname', ':q1', false) . ' OR ' . $DB->sql_like('shortname', ':q2', false) . ')';
            $params['q1'] = $params['q2'] = '%' . $DB->sql_like_escape($q) . '%';
        }
        $out = [];
        foreach ($DB->get_records_select('course', $where, $params, 'timemodified DESC') as $c) {
            // Найти и прочитать можно любой курс, который пользователь может открыть; менять - только свои.
            if (!can_access_course($c)) {
                continue;
            }
            $out[] = ['id' => (int)$c->id, 'fullname' => $c->fullname, 'shortname' => $c->shortname,
                'can_edit' => has_capability('moodle/course:manageactivities', \context_course::instance($c->id)),
                'url' => (new \moodle_url('/course/view.php', ['id' => $c->id]))->out(false)];
            if (count($out) >= 30) {
                break;
            }
        }
        return ['courses' => $out];
    }

    private static function tool_get_course(array $a): array {
        $course = get_course((int)$a['courseid']);
        $ctx = \context_course::instance($course->id);
        if (!can_access_course($course)) {
            return ['error' => 'у пользователя нет доступа к этому курсу, его нельзя ни читать, ни менять'];
        }
        $canedit = has_capability('moodle/course:manageactivities', $ctx);
        $modinfo = get_fast_modinfo($course);
        $sections = [];
        foreach ($modinfo->get_section_info_all() as $s) {
            $mods = [];
            foreach ($modinfo->sections[$s->section] ?? [] as $cmid) {
                $cm = $modinfo->cms[$cmid];
                // Читателю не показываем то, что скрыто от него в самом Moodle.
                if (!$cm->uservisible) {
                    continue;
                }
                $mods[] = ['cmid' => (int)$cmid, 'type' => $cm->modname, 'name' => $cm->name,
                    'url' => (new \moodle_url("/mod/{$cm->modname}/view.php", ['id' => $cmid]))->out(false)];
            }
            $sections[] = ['section' => (int)$s->section, 'name' => get_section_name($course, $s), 'modules' => $mods];
        }
        $cat = \core_course_category::get($course->category, IGNORE_MISSING, true);
        return ['id' => (int)$course->id, 'fullname' => $course->fullname, 'can_edit' => $canedit,
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            'category' => $cat ? $cat->get_nested_name(false) : '',
            'profile' => profiles::for_course($course->id)['name'], 'sections' => $sections];
    }

    private static function tool_create_course(array $a): array {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/course/lib.php');
        // Модель без размышлений (GigaChat) любит создать «Новый курс» вместо того, чтобы спросить название.
        $fullname = trim((string)($a['fullname'] ?? ''));
        if (preg_match('/^(новый |мой |тестовый )?(курс|course)( ?\d+)?$|^new course( ?\d+)?$/iu', $fullname)) {
            return ['error' => 'название курса не задано пользователем: спроси его через ask_user, '
                . 'предложи 2-3 названия по теме разговора'];
        }
        // Курс с тем же названием уже есть: модель без размышлений создаёт дубликат вместо работы в текущем курсе.
        if (empty($a['duplicate']) && ($same = $DB->get_record_select('course', 'LOWER(fullname) = LOWER(:n) AND id <> :site',
                ['n' => $fullname, 'site' => SITEID], 'id, fullname', IGNORE_MULTIPLE))) {
            return ['error' => 'курс «' . $same->fullname . '» уже есть: ' . (new \moodle_url('/course/view.php', ['id' => $same->id]))->out(false)
                . ' (courseid=' . $same->id . '). Работай в нём; новый с тем же названием создавай, только если пользователь '
                . 'прямо попросил, с duplicate=true'];
        }
        $catid = (int)$a['categoryid'];
        require_capability('moodle/course:create', \context_coursecat::instance($catid));
        $sections = array_values($a['sections'] ?? []);
        $short = trim($a['shortname'] ?? '') ?: \core_text::substr($a['fullname'], 0, 40);
        // Короткое имя должно быть уникальным.
        $base = $short;
        for ($i = 2; $DB->record_exists('course', ['shortname' => $short]); $i++) {
            $short = "$base ($i)";
        }
        $course = create_course((object)[
            'category' => $catid,
            'fullname' => $a['fullname'],
            'shortname' => $short,
            'summary' => self::unescape_html($a['summary'] ?? ''),
            'summaryformat' => FORMAT_HTML,
            'format' => 'topics',
            'numsections' => count($sections),
            'visible' => 0,
        ]);
        // Как при создании через форму: создатель становится преподавателем курса.
        if (!empty($CFG->creatornewroleid) && !is_enrolled(\context_course::instance($course->id), $USER)) {
            enrol_try_internal_enrol($course->id, $USER->id, $CFG->creatornewroleid);
        }
        self::own('course', $course->id, $course->id);
        foreach ($DB->get_records('course_sections', ['course' => $course->id], '', 'id') as $sec) {
            self::own('section', $course->id, $sec->id);
        }
        foreach ($sections as $i => $s) {
            self::tool_update_section(['courseid' => $course->id, 'section' => $i + 1] + $s);
        }
        return ['courseid' => (int)$course->id, 'shortname' => $short, 'visible' => false,
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            'note' => 'курс создан скрытым от студентов'];
    }

    /** План курса: названия и описания разделов 1..N одним вызовом. */
    private static function tool_apply_course_plan(array $a): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $course = get_course((int)$a['courseid']);
        require_capability('moodle/course:update', \context_course::instance($course->id));
        $sections = array_values(array_filter((array)($a['sections'] ?? []), fn($s) => trim((string)($s['name'] ?? '')) !== ''));
        if (!$sections) {
            return ['error' => 'нет разделов: передай sections с названиями'];
        }
        course_create_sections_if_missing($course, range(1, count($sections)));
        $list = fn($items) => $items ? '<ul>' . implode('', array_map(fn($x) => '<li>' . s(trim((string)$x)) . '</li>',
            array_filter((array)$items, fn($x) => trim((string)$x) !== ''))) . '</ul>' : '';
        $done = [];
        foreach ($sections as $i => $s) {
            $num = $i + 1;
            $html = '';
            if (!empty($s['topics'])) {
                $html .= '<p><strong>Темы</strong></p>' . $list($s['topics']);
            }
            if (!empty($s['classes'])) {
                $html .= '<p><strong>Занятия</strong></p>' . $list($s['classes']);
            }
            if (trim((string)($s['control'] ?? '')) !== '') {
                $html .= '<p><strong>Контроль:</strong> ' . s(trim($s['control'])) . '</p>';
            }
            $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => $num], '*', MUST_EXIST);
            course_update_section($course, $section, ['name' => \core_text::substr(trim($s['name']), 0, 255),
                'summary' => $html, 'summaryformat' => FORMAT_HTML]);
            self::own('section', $course->id, $section->id);
            $done[] = ['section' => $num, 'name' => trim($s['name'])];
        }
        rebuild_course_cache($course->id, true);
        return ['ok' => true, 'sections' => $done, 'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            'note' => 'разделы курса оформлены по плану; материалы клади в эти разделы по номерам'];
    }

    private static function tool_update_section(array $a): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $course = get_course((int)$a['courseid']);
        require_capability('moodle/course:update', \context_course::instance($course->id));
        $num = (int)$a['section'];
        course_create_sections_if_missing($course, $num);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => $num], '*', MUST_EXIST);
        $data = [];
        if (isset($a['name'])) {
            $data['name'] = \core_text::substr($a['name'], 0, 255);
        }
        if (isset($a['summary'])) {
            $data['summary'] = self::unescape_html($a['summary']);
            $data['summaryformat'] = FORMAT_HTML;
        }
        if ($data) {
            course_update_section($course, $section, $data);
            self::own('section', $course->id, $section->id);
        }
        return ['ok' => true, 'section' => $num];
    }

    private static function tool_move_module(array $a): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $cmid = (int)$a['cmid'];
        if (!self::can_edit('cm', $cmid)) {
            return ['error' => 'элемента нет или курс чужой: переносить в нём нельзя'];
        }
        $cm = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);
        $num = (int)$a['section'];
        $target = $DB->get_record('course_sections', ['course' => $cm->course, 'section' => $num]);
        if (!$target) {
            return ['error' => "в курсе нет раздела $num"];
        }
        $before = (int)($a['before_cmid'] ?? 0);
        $actions = \core_courseformat\formatactions::cm($cm->course);
        if ($before && $DB->get_field('course_modules', 'section', ['id' => $before]) == $target->id) {
            $actions->move_before($cmid, $before);
        } else {
            $actions->move_end_section($cmid, $target->id);
        }
        $course = get_course($cm->course);
        return ['ok' => true, 'cmid' => $cmid, 'name' => get_fast_modinfo($course)->get_cm($cmid)->name,
            'section' => $num, 'section_name' => get_section_name($course, $num)];
    }

    /**
     * Модель иногда присылает HTML уже экранированным (&lt;p&gt;), и на странице видны теги. Раскрываем,
     * только если настоящих тегов нет совсем.
     */
    private static function unescape_html(string $html): string {
        return (strpos($html, '<') === false && strpos($html, '&lt;') !== false) ? html_entity_decode($html, ENT_QUOTES, 'UTF-8') : $html;
    }

    private static function tool_add_page(array $a): array {
        return self::add_module('page', $a, [
            'content' => $a['html'],
            'contentformat' => FORMAT_HTML,
            'display' => 5, // RESOURCELIB_DISPLAY_OPEN.
            'printintro' => 0,
            'printlastmodified' => 1,
        ]);
    }

    /**
     * Публикация готовой статьи (вызывается задачей article).
     */
    public static function publish_page(int $courseid, int $section, string $name, string $html): array {
        return self::add_module('page', ['courseid' => $courseid, 'section' => $section, 'name' => $name],
            ['content' => $html, 'contentformat' => FORMAT_HTML, 'display' => 5, 'printintro' => 0, 'printlastmodified' => 1]);
    }

    private static function tool_write_article(array $a): array {
        $course = get_course((int)$a['courseid']);
        require_capability('moodle/course:manageactivities', \context_course::instance($course->id));
        return ['job' => article::new_job($a)];
    }

    private static function tool_write_document(array $a): array {
        $course = get_course((int)$a['courseid']);
        require_capability('moodle/course:manageactivities', \context_course::instance($course->id));
        return ['job' => article::new_job($a + ['format' => 'docx', 'size' => 'short'])];
    }

    /**
     * Прикрепить файл к разделу курса элементом «Файл» (вызывается задачей article).
     */
    public static function publish_file(int $courseid, int $section, string $name, string $filename, string $content): array {
        global $USER;
        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draft, 'filepath' => '/', 'filename' => $filename,
        ], $content);
        $res = self::add_module('resource', ['courseid' => $courseid, 'section' => $section, 'name' => $name], [
            'files' => $draft, 'display' => 0, 'printintro' => 0, 'showsize' => 1, 'showtype' => 1, 'showdate' => 0,
            'filterfiles' => 0, 'revision' => 1,
        ]);
        $ctx = \context_module::instance($res['cmid']);
        $res['fileurl'] = \moodle_url::make_pluginfile_url($ctx->id, 'mod_resource', 'content', 0, '/', $filename, true)->out(false);
        return $res;
    }

    private static function tool_add_assignment(array $a): array {
        $due = !empty($a['duedays']) ? strtotime('+' . (int)$a['duedays'] . ' days 23:59') : 0;
        return self::add_module('assign', $a + ['intro' => ''], [
            'alwaysshowdescription' => 1, 'submissiondrafts' => 0, 'requiresubmissionstatement' => 0,
            'sendnotifications' => 0, 'sendlatenotifications' => 0, 'sendstudentnotifications' => 1,
            'duedate' => $due, 'allowsubmissionsfromdate' => 0, 'cutoffdate' => 0, 'gradingduedate' => 0,
            'grade' => 100, 'teamsubmission' => 0, 'requireallteammemberssubmit' => 0, 'teamsubmissiongroupingid' => 0,
            'blindmarking' => 0, 'attemptreopenmethod' => 'untilpass', 'maxattempts' => 1, 'markingworkflow' => 0,
            'markingallocation' => 0, 'markinganonymous' => 0, 'activityformat' => 0, 'timelimit' => 0,
            'submissionattachments' => 0, 'markercount' => 0, 'optionalmarkercount' => 0,
            'assignsubmission_onlinetext_enabled' => 1, 'assignsubmission_onlinetext_wordlimit' => 0,
            'assignsubmission_file_enabled' => 1, 'assignsubmission_file_maxfiles' => 5,
            'assignsubmission_file_maxsizebytes' => 0, 'assignsubmission_file_filetypes' => '',
            'assignfeedback_comments_enabled' => 1,
        ]);
    }

    /** Номера (с нуля) вопросов без вариантов, без верного варианта или без ответов для short. */
    private static function incomplete_questions(array $questions): array {
        $bad = [];
        foreach ($questions as $i => $q) {
            $type = $q['type'] ?? '';
            $opts = array_filter((array)($q['options'] ?? []), fn($o) => trim((string)($o['text'] ?? '')) !== '');
            if (in_array($type, ['single', 'multiple'])
                    && (count($opts) < 2 || !array_filter($opts, fn($o) => !empty($o['correct'])))) {
                $bad[] = $i;
            } else if ($type === 'short' && !array_filter((array)($q['answers'] ?? []), fn($x) => trim((string)$x) !== '')) {
                $bad[] = $i;
            }
        }
        return $bad;
    }

    /** Дописывает варианты и ответы неполным вопросам. */
    private static function complete_questions(string $name, array $questions, array $bad): array {
        $part = array_map(fn($i) => $questions[$i], $bad);
        $choice = (bool)array_filter($part, fn($q) => in_array($q['type'] ?? '', ['single', 'multiple']));
        $short = (bool)array_filter($part, fn($q) => ($q['type'] ?? '') === 'short');
        $str = ['type' => 'string'];
        $item = ['type' => 'object', 'properties' => [
            'type' => ['type' => 'string', 'enum' => ['single', 'multiple', 'truefalse', 'short']],
            'text' => $str,
            'options' => ['type' => 'array', 'items' => ['type' => 'object',
                'properties' => ['text' => $str, 'correct' => ['type' => 'boolean']], 'required' => ['text', 'correct']]],
            'answers' => ['type' => 'array', 'items' => $str],
        ], 'required' => array_merge(['type', 'text'], $choice ? ['options'] : [], $short ? ['answers'] : [])];
        if ($choice && !$short) {
            $item['properties']['options']['minItems'] = 2;
        }
        $schema = ['type' => 'object', 'properties' => ['questions' => ['type' => 'array', 'items' => $item]],
            'required' => ['questions']];
        $out = llm::json([
            ['role' => 'system', 'content' => 'Ты составляешь вопросы тестов Moodle. У single 4 варианта в options, ровно '
                . 'один correct=true; у multiple 4-5 вариантов, верных два или больше; у short - список верных ответов '
                . 'в answers. Текст и тип вопроса не меняй, порядок вопросов сохраняй.'],
            ['role' => 'user', 'content' => "Тест «{$name}». Дополни эти вопросы:\n"
                . json_encode($part, JSON_UNESCAPED_UNICODE)],
        ], $schema, 3000);
        $done = array_values($out['questions'] ?? []);
        if (count($done) !== count($bad)) {
            return $questions;
        }
        foreach ($bad as $k => $i) {
            $questions[$i] = $done[$k] + $questions[$i];
        }
        return $questions;
    }

    private static function tool_add_quiz(array $a): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        if (empty($a['questions'])) {
            return ['error' => 'нет вопросов: передай questions'];
        }
        // GigaChat присылает вопросы single/multiple без вариантов, и получался тест с пустыми вопросами.
        // Недостающее дописывает отдельный запрос со строгой схемой, там модель варианты составляет.
        $a['questions'] = array_values($a['questions']);
        $bad = self::incomplete_questions($a['questions']);
        if ($bad) {
            llm::$label = 'Составляю варианты ответов';
            try {
                $a['questions'] = self::complete_questions((string)($a['name'] ?? ''), $a['questions'], $bad);
            } catch (\moodle_exception $e) {
                debugging('local_aiagent complete_questions: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
            $bad = self::incomplete_questions($a['questions']);
        }
        if ($bad) {
            $bad = array_map(fn($i) => $i + 1, $bad);
            return ['error' => 'вопросы ' . implode(', ', $bad) . ' неполные: у single и multiple нужны options '
                . '(4 варианта, у верного correct=true), у short - answers. Тест не создан, вызови add_quiz заново '
                . 'с полными вопросами'];
        }
        $res = self::add_module('quiz', $a + ['intro' => ''], [
            'timeopen' => 0, 'timeclose' => 0, 'preferredbehaviour' => 'deferredfeedback', 'attempts' => 0,
            'attemptonlast' => 0, 'grademethod' => QUIZ_GRADEHIGHEST, 'decimalpoints' => 2, 'questiondecimalpoints' => -1,
            'attemptduring' => 1, 'correctnessduring' => 1, 'maxmarksduring' => 1, 'marksduring' => 1,
            'specificfeedbackduring' => 1, 'generalfeedbackduring' => 1, 'rightanswerduring' => 1, 'overallfeedbackduring' => 0,
            'attemptimmediately' => 1, 'correctnessimmediately' => 1, 'maxmarksimmediately' => 1, 'marksimmediately' => 1,
            'specificfeedbackimmediately' => 1, 'generalfeedbackimmediately' => 1, 'rightanswerimmediately' => 1,
            'overallfeedbackimmediately' => 1, 'attemptopen' => 1, 'correctnessopen' => 1, 'maxmarksopen' => 1,
            'marksopen' => 1, 'specificfeedbackopen' => 1, 'generalfeedbackopen' => 1, 'rightansweropen' => 1,
            'overallfeedbackopen' => 1, 'attemptclosed' => 1, 'correctnessclosed' => 1, 'maxmarksclosed' => 1,
            'marksclosed' => 1, 'specificfeedbackclosed' => 1, 'generalfeedbackclosed' => 1, 'rightanswerclosed' => 1,
            'overallfeedbackclosed' => 1, 'questionsperpage' => 1, 'shuffleanswers' => 1, 'sumgrades' => 0, 'grade' => 10,
            'timelimit' => 0, 'overduehandling' => 'autosubmit', 'graceperiod' => 0, 'quizpassword' => '', 'subnet' => '',
            'browsersecurity' => '-', 'delay1' => 0, 'delay2' => 0, 'showuserpicture' => 0, 'showblocks' => 0,
            'navmethod' => QUIZ_NAVMETHOD_FREE,
        ]);
        $quiz = $DB->get_record('quiz', ['id' => $res['instance']], '*', MUST_EXIST);
        $quiz->cmid = $res['cmid'];
        $ctx = \context_module::instance($res['cmid']);
        $cat = question_get_default_category($ctx->id, true);
        $added = 0;
        $errors = [];
        foreach (array_values($a['questions'] ?? []) as $i => $q) {
            try {
                $qid = self::save_question($q, $i + 1, "{$cat->id},{$ctx->id}");
                quiz_add_quiz_question($qid, $quiz, 0);
                $added++;
            } catch (\Throwable $e) {
                $errors[] = 'вопрос ' . ($i + 1) . ': ' . $e->getMessage();
            }
        }
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        return $res + ['questions_added' => $added, 'errors' => $errors];
    }

    private static function tool_search_sources(array $a): array {
        $hits = knowledge::search($a['query'], knowledge::scope_for_course($a['courseid'] ?? null), 5);
        return ['results' => array_map(fn($h) => ['source' => $h['title'],
            'text' => \core_text::substr($h['content'], 0, 700)], $hits),
            'note' => $hits ? '' : 'в базе знаний ничего не найдено'];
    }

    private static function tool_ask_user(array $a): array {
        $options = array_values(array_filter(array_map(fn($o) => trim((string)$o), $a['options'] ?? []), 'strlen'));
        return ['ask' => ['question' => trim((string)($a['question'] ?? '')), 'options' => array_slice($options, 0, 5)]];
    }

    private static function tool_open_url(array $a): array {
        $url = new \moodle_url($a['url']);
        if (strpos($url->out(false), (new \moodle_url('/'))->out(false)) !== 0) {
            return ['error' => 'открывать можно только страницы этого Moodle'];
        }
        return ['ok' => true, 'navigate' => $url->out(false)];
    }

    /**
     * Записать, кто через агента создал курс, раздел или элемент. Это журнал авторства, а не запрет:
     * менять может любой редактор курса (см. can_edit).
     */
    private static function own(string $type, int $courseid, int $itemid): void {
        global $DB, $USER;
        if (!$DB->record_exists('local_aiagent_item', ['itemtype' => $type, 'itemid' => $itemid])) {
            $DB->insert_record('local_aiagent_item', ['userid' => $USER->id, 'courseid' => $courseid,
                'itemtype' => $type, 'itemid' => $itemid, 'timecreated' => time()]);
        }
    }

    /**
     * Может ли пользователь менять это через агента: только если он редактор курса, где оно лежит.
     * Соредакторы одного курса правят материалы друг друга, чужие курсы недоступны. Любой инструмент,
     * который меняет или удаляет существующее, проверяет это по id самого объекта, а не по courseid от модели.
     */
    public static function can_edit(string $type, int $itemid): bool {
        global $DB;
        $courseid = match ($type) {
            'course' => $itemid,
            'section' => (int)$DB->get_field('course_sections', 'course', ['id' => $itemid]),
            'cm' => (int)$DB->get_field('course_modules', 'course', ['id' => $itemid]),
        };
        $ctx = $courseid ? \context_course::instance($courseid, IGNORE_MISSING) : null;
        return $ctx && has_capability('moodle/course:manageactivities', $ctx);
    }

    /**
     * Создать элемент курса через add_moduleinfo, как это делает форма редактирования.
     */
    private static function add_module(string $modname, array $a, array $fields): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $course = get_course((int)$a['courseid']);
        require_capability('moodle/course:manageactivities', \context_course::instance($course->id));
        $section = max(0, (int)($a['section'] ?? 0));
        course_create_sections_if_missing($course, $section);
        $info = (object)array_merge([
            'modulename' => $modname,
            'module' => $DB->get_field('modules', 'id', ['name' => $modname], MUST_EXIST),
            'course' => $course->id,
            'section' => $section,
            'name' => \core_text::substr($a['name'], 0, 255),
            'visible' => 1,
            'visibleoncoursepage' => 1,
            'cmidnumber' => '',
            'groupmode' => 0,
            'groupingid' => 0,
            'availability' => null,
            'completion' => 0,
            'introeditor' => ['text' => $a['intro'] ?? '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
        ], $fields);
        $info = add_moduleinfo($info, $course);
        self::own('cm', $course->id, $info->coursemodule);
        return [
            'cmid' => (int)$info->coursemodule,
            'instance' => (int)$info->instance,
            'url' => (new \moodle_url("/mod/$modname/view.php", ['id' => $info->coursemodule]))->out(false),
        ];
    }

    private static function save_question(array $q, int $n, string $category): int {
        $html = fn($t) => ['text' => (string)$t, 'format' => FORMAT_HTML];
        $form = (object)[
            'category' => $category,
            'name' => 'Вопрос ' . $n . ': ' . shorten_text(strip_tags($q['text']), 60),
            'questiontext' => $html($q['text']),
            'generalfeedback' => $html(''),
            'defaultmark' => 1,
            'status' => \core_question\local\bank\question_version_status::QUESTION_STATUS_READY,
        ];
        $type = $q['type'];
        if ($type === 'single' || $type === 'multiple') {
            $opts = array_values(array_filter($q['options'] ?? [], fn($o) => trim($o['text'] ?? '') !== ''));
            $ncorrect = count(array_filter($opts, fn($o) => !empty($o['correct'])));
            if (count($opts) < 2 || $ncorrect < 1) {
                throw new \moodle_exception('error', 'moodle', '', null, 'нужно минимум 2 варианта и 1 верный');
            }
            $single = $type === 'single' || $ncorrect === 1;
            if ($single && $ncorrect > 1) {
                throw new \moodle_exception('error', 'moodle', '', null, 'у single должен быть один верный вариант');
            }
            $form->penalty = 0.3333333;
            $form->single = $single ? 1 : 0;
            $form->shuffleanswers = 1;
            $form->answernumbering = 'abc';
            $form->showstandardinstruction = 0;
            $form->shownumcorrect = 1;
            $form->correctfeedback = $html('Верно.');
            $form->partiallycorrectfeedback = $html('Частично верно.');
            $form->incorrectfeedback = $html('Неверно.');
            $form->answer = $form->fraction = $form->feedback = [];
            foreach ($opts as $o) {
                $form->answer[] = $html($o['text']);
                $form->fraction[] = !empty($o['correct']) ? (string)round(1 / $ncorrect, 7) : ($single ? '0.0' : '-' . round(1 / $ncorrect, 7));
                $form->feedback[] = $html('');
            }
            $qtype = 'multichoice';
        } else if ($type === 'truefalse') {
            $form->penalty = 1;
            $form->correctanswer = !empty($q['correct']) ? '1' : '0';
            $form->feedbacktrue = $html('');
            $form->feedbackfalse = $html('');
            $qtype = 'truefalse';
        } else if ($type === 'short') {
            $answers = array_values(array_filter(array_map('trim', $q['answers'] ?? []), 'strlen'));
            if (!$answers) {
                throw new \moodle_exception('error', 'moodle', '', null, 'нет верных ответов');
            }
            $form->penalty = 0.3333333;
            $form->usecase = 0;
            $form->answer = $answers;
            $form->fraction = array_fill(0, count($answers), '1.0');
            $form->feedback = array_fill(0, count($answers), $html(''));
            $qtype = 'shortanswer';
        } else {
            throw new \moodle_exception('error', 'moodle', '', null, "неизвестный тип $type");
        }
        $question = (object)['qtype' => $qtype, 'createdby' => 0, 'idnumber' => null,
            'status' => \core_question\local\bank\question_version_status::QUESTION_STATUS_READY];
        $saved = \question_bank::get_qtype($qtype)->save_question($question, $form);
        return (int)$saved->id;
    }
}
