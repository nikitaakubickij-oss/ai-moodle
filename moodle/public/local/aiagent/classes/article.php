<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * Задача «написать статью»: план, утверждение, разделы, проверка, исправления, публикация.
 *
 * Каждый вызов step() делает один запрос к модели, чтобы HTTP-запрос панели укладывался
 * в таймауты и пользователь видел прогресс.
 *
 * Модель думает там, где это влияет на качество: при плане и при проверке (поле analysis
 * в схеме, его видно в панели). Разделы пишутся без размышлений по готовому плану.
 * Литература и ГОСТ-оформление собираются кодом из базы знаний, модель только ссылается
 * на номера фрагментов, а схема не даёт сослаться на несуществующий.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class article {

    const SIZES = [
        'short' => ['sections' => '3', 'words' => 250],
        'medium' => ['sections' => '4-5', 'words' => 400],
        'long' => ['sections' => '6-7', 'words' => 550],
    ];

    /** Типы документов; у структурированных разделы заданы заранее. */
    const DOCTYPES = [
        'article' => ['name' => 'учебная статья', 'words' => null, 'structure' => null],
        // У каждого раздела ТЗ своя форма ответа (см. form_schema): варианты, вопросы и шаги
        // задаются схемой, поэтому модель не может отделаться общими словами вместо них.
        'lab' => ['name' => 'техническое задание на лабораторную работу', 'words' => 160, 'structure' => [
            ['heading' => 'Цель и задачи работы', 'form' => 'goal'],
            ['heading' => 'Теоретические сведения', 'form' => 'theory'],
            ['heading' => 'Пример выполнения', 'form' => 'example'],
            ['heading' => 'Задание', 'form' => 'variants'],
            ['heading' => 'Требования к выполнению', 'form' => 'list'],
            ['heading' => 'Порядок выполнения работы', 'form' => 'steps'],
            ['heading' => 'Содержание отчёта', 'form' => 'list'],
            ['heading' => 'Критерии оценивания', 'form' => 'grades'],
            ['heading' => 'Контрольные вопросы', 'form' => 'questions'],
        ]],
    ];

    /** Пустые обороты, за которые раздел отправляется на переписывание. */
    const FILLER = ['цифров\\w* трансформац', 'профессиональн\\w* компетенц', 'современн\\w* информационн\\w* систем',
        'в современных условиях', 'играет ключевую роль', 'широкий спектр', 'всесторонн', 'комплексн\\w* подготовк',
        'дальнейш\\w* профессиональн', 'готовност\\w* к дальнейш'];

    public static function new_job(array $args): array {
        $args['size'] = isset(self::SIZES[$args['size'] ?? '']) ? $args['size'] : 'medium';
        $args['doctype'] = isset(self::DOCTYPES[$args['doctype'] ?? '']) ? $args['doctype'] : 'article';
        $args['format'] = ($args['format'] ?? '') === 'docx' ? 'docx' : 'page';
        $profile = profiles::for_course((int)$args['courseid'], $args['topic']);
        $job = [
            'type' => 'article',
            'status' => 'planning',
            'args' => $args,
            'profile' => $profile,
            'chunks' => [],
            'plan' => null,
            'parts' => [],
            'idx' => 0,
            'fixes' => [],
            'feedback' => '',
        ];
        $job['args']['attachments'] = self::own_attachments($args['attachments'] ?? []);
        self::add_chunks($job, $args['topic'] . ' ' . ($args['requirements'] ?? ''), 8);
        return $job;
    }

    /**
     * Один шаг задачи.
     *
     * @return array [job, событие для панели, результат для модели или null]
     */
    public static function step(array $job): array {
        switch ($job['status']) {
            case 'planning':
                return self::plan($job);
            case 'writing':
                return self::write($job);
            case 'checking':
                return self::check($job);
            case 'fixing':
                return self::fix($job);
            case 'publishing':
                return self::publish($job);
        }
        return [$job, null, ['error' => 'неожиданное состояние задачи ' . $job['status']]];
    }

    /** Пользователь утвердил план. */
    public static function approve(array $job): array {
        $job['status'] = 'writing';
        $job['idx'] = 0;
        return $job;
    }

    /** Пользователь прислал правки к плану: перестраиваем его с учётом замечаний. */
    public static function replan(array $job, string $feedback): array {
        $job['status'] = 'planning';
        $job['feedback'] = $feedback;
        self::add_chunks($job, $feedback, 4);
        return $job;
    }

    private static function plan(array $job): array {
        $a = $job['args'];
        $size = self::SIZES[$a['size']];
        $enum = array_keys($job['chunks']);
        $section = ['heading' => ['type' => 'string'], 'points' => ['type' => 'array', 'items' => ['type' => 'string']]];
        $required = ['heading', 'points'];
        if ($enum) {
            $section['chunks'] = ['type' => 'array', 'items' => ['type' => 'integer', 'enum' => $enum]];
            $required[] = 'chunks';
        }
        $schema = ['type' => 'object', 'properties' => [
            'analysis' => ['type' => 'string'],
            'title' => ['type' => 'string'],
            'sections' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $section, 'required' => $required]],
        ], 'required' => ['analysis', 'title', 'sections']];

        $type = self::DOCTYPES[$a['doctype']];
        $prompt = "Документ: {$type['name']}. Тема: {$a['topic']}\n"
            . (!empty($a['requirements']) ? "Пожелания: {$a['requirements']}\n" : '')
            . ($type['structure']
                ? "Разделы строго такие и в этом порядке: " . implode('; ', array_column($type['structure'], 'heading')) . ".\n"
                    . "title - только тема работы, без слов «техническое задание» и номера.\n"
                : "Объём: {$size['sections']} разделов примерно по {$size['words']} слов.\n")
            . ($job['plan'] && $job['feedback'] !== ''
                ? "\nПредыдущий план:\n" . self::plan_text($job['plan']) . "\nЗамечания пользователя к нему: {$job['feedback']}\n" : '')
            . "\n" . self::chunks_text($job['chunks'])
            . "\nСоставь план учебного текста. Сначала в поле analysis кратко (5-8 предложений) разбери: "
            . "для кого текст, что студент должен понять в итоге, какие фрагменты базы знаний что покрывают "
            . "и чего в базе нет. Затем title и sections: заголовки без номеров, 2-5 тезисов на раздел"
            . ($enum ? ', в chunks номера фрагментов, на которые раздел опирается.' : '.');
        $out = llm::json(self::messages($job, $prompt), $schema, 3000);
        if ($type['structure']) {
            // Заголовки и формы разделов задаёт код; от модели берём только тезисы по порядку.
            $sections = [];
            foreach ($type['structure'] as $k => $spec) {
                $sections[] = $spec + ['points' => $out['sections'][$k]['points'] ?? [], 'chunks' => $out['sections'][$k]['chunks'] ?? []];
            }
            $out['sections'] = $sections;
            $out['title'] = trim(preg_replace('/^(техническое\s+задание\s+)?(на\s+)?(лабораторн\w+\s+работ\w*\s*)?(№\s*\S+\s*)?/iu', '',
                $out['title']), " «»\"'.:");
        }
        $job['plan'] = ['title' => $out['title'], 'sections' => $out['sections'], 'analysis' => $out['analysis']];
        $job['feedback'] = '';
        $job['status'] = 'await_approval';
        return [$job, ['kind' => 'plan', 'plan' => $job['plan'], 'nochunks' => !$enum], null];
    }

    private static function write(array $job): array {
        $i = $job['idx'];
        $sec = $job['plan']['sections'][$i];
        self::add_chunks($job, $sec['heading'] . ' ' . implode(' ', $sec['points']), 4);
        $job['parts'][$i] = self::write_section($job, $i, '');
        $job['idx']++;
        $n = count($job['plan']['sections']);
        if ($job['idx'] >= $n) {
            $job['status'] = 'checking';
        }
        return [$job, ['kind' => 'progress', 'text' => "Написан раздел " . ($i + 1) . " из $n: {$sec['heading']}"], null];
    }

    private static function write_section(array $job, int $i, string $remarks): array {
        $sec = $job['plan']['sections'][$i];
        $parts = !empty($sec['form']) ? self::write_form($job, $i, $remarks) : self::write_prose($job, $i, $remarks);
        // Один повтор, если в тексте остались пустые обороты.
        if ($remarks === '' && ($found = self::filler($parts))) {
            $parts = self::write_section($job, $i, 'убери пустые общие фразы (' . implode(', ', $found)
                . ') и замени их конкретикой: что сделать, чем, что получить');
        }
        return $parts;
    }

    private static function filler(array $parts): array {
        $text = \core_text::strtolower(implode(' ', array_column($parts, 'text')));
        $found = [];
        foreach (self::FILLER as $re) {
            if (preg_match('/' . $re . '/u', $text, $m)) {
                $found[] = '«' . $m[0] . '»';
            }
        }
        return $found;
    }

    /**
     * Раздел структурированного документа: схема под форму раздела, ответ раскладывается в абзацы.
     */
    private static function write_form(array $job, int $i, string $remarks): array {
        $a = $job['args'];
        $sec = $job['plan']['sections'][$i];
        $str = ['type' => 'string'];
        $list = fn($min, $max) => ['type' => 'array', 'items' => $str, 'minItems' => $min, 'maxItems' => $max];
        $nvar = max(1, min(30, (int)($a['variants'] ?? 0) ?: (preg_match('/(\d+)\s*вариант/u', $a['requirements'] ?? '', $m) ? (int)$m[1] : 10)));
        [$props, $how] = match ($sec['form']) {
            'goal' => [['goal' => $str, 'tasks' => $list(3, 5)],
                'goal - одно предложение «Цель работы – ...»; tasks - 3-5 конкретных задач (что изучить, что написать, что проверить)'],
            'theory' => [['tools' => $str, 'topics' => ['type' => 'array', 'minItems' => 3, 'maxItems' => 5, 'items' => [
                    'type' => 'object', 'properties' => ['title' => $str, 'text' => $str, 'code' => $str],
                    'required' => ['title', 'text', 'code']]]],
                'tools - одно предложение: язык, среда разработки и средства, которыми выполняется работа; '
                . 'topics - 3-5 приёмов, нужных для заданий (создание, индексы и срезы, методы, обход, генераторы и т. п.): '
                . 'title - название приёма, text - 2-4 предложения как он работает, code - короткий рабочий пример до 12 строк '
                . 'с выводом в комментариях'],
            'example' => [['task' => $str, 'solution' => $list(2, 4), 'code' => $str, 'output' => $str],
                'разбор одной типовой задачи, не совпадающей с вариантами: task - условие; solution - 2-4 предложения о ходе '
                . 'решения; code - полный рабочий код программы до 40 строк с комментариями; output - что программа выводит'],
            'variants' => [['task' => $str, 'variants' => ['type' => 'array', 'minItems' => $nvar, 'maxItems' => $nvar,
                'items' => ['type' => 'object', 'properties' => ['text' => $str, 'figure' => self::figure_schema()],
                    'required' => ['text', 'figure']]]],
                "task - общая постановка задачи (2-4 предложения: что дано, что сделать, что вывести); variants - ровно $nvar "
                . 'вариантов, каждый - конкретная задача на программирование по теме работы, решаемая за одно занятие: '
                . 'явно заданы входные данные (сами значения, например a = [4, -2, 7, 0]), что вычислить и что вывести. '
                . 'Без «систем», «анализа предприятия», «оптимизации нагрузки» и прочих размытых постановок. '
                . 'Сложность у всех вариантов одинаковая. '
                . 'В 3-4 вариантах задание строится по рисунку, в тексте такого варианта пиши «по рисунку»: '
                . 'figure.kind=scheme - блок-схема алгоритма или схема структуры данных на Graphviz DOT в figure.dot '
                . '(digraph { ... }; начало и конец shape=oval, действие box, условие diamond, ввод-вывод parallelogram, '
                . 'подписи по-русски в кавычках, ветки условия с label="да"/"нет"); схема - полный алгоритм решения с циклом, '
                . 'условиями и конкретными операциями (например «s = s + a[i]», «i < len(a)?»), по ней студент пишет программу; '
                . 'figure.kind=plot - график или диаграмма по данным в figure.plot (type line|bar|scatter, подписи осей, '
                . '1-3 ряда по 4-12 точек; для bar x - подписи категорий); студент, например, восстанавливает данные или строит такой же. '
                . 'figure.caption - название рисунка без слова «Рисунок». У остальных вариантов figure.kind=none, '
                . 'dot пустая строка, plot с пустыми рядами'],
            'list' => [['intro' => $str, 'items' => $list(4, 8)],
                'intro - одна фраза, вводящая перечисление; items - 4-8 конкретных пунктов'],
            'steps' => [['steps' => ['type' => 'array', 'minItems' => 5, 'maxItems' => 8, 'items' => ['type' => 'object',
                'properties' => ['text' => $str, 'code' => $str], 'required' => ['text', 'code']]]],
                'steps - 5-8 шагов от создания файла программы до сдачи отчёта; text - одно действие студента; '
                . 'code - фрагмент кода или команда для этого шага, пустая строка если код не нужен'],
            'grades' => [['rows' => ['type' => 'array', 'minItems' => 3, 'maxItems' => 4, 'items' => ['type' => 'object',
                'properties' => ['grade' => $str, 'criteria' => $str], 'required' => ['grade', 'criteria']]]],
                'rows - оценки от «отлично» до «неудовлетворительно» и проверяемые условия получения каждой'],
            'questions' => [['questions' => $list(6, 10)],
                'questions - 6-10 контрольных вопросов по теории и заданию; каждый - вопрос, на который есть конкретный ответ'],
        };
        $schema = ['type' => 'object', 'properties' => $props, 'required' => array_keys($props)];
        $prompt = "Документ: " . self::DOCTYPES[$a['doctype']]['name'] . " «{$job['plan']['title']}»"
            . (!empty($a['requirements']) ? ". Пожелания: {$a['requirements']}" : '') . "\nПлан:\n" . self::plan_text($job['plan'])
            . "\n" . self::chunks_text($job['chunks'])
            . "\nНапиши раздел «{$sec['heading']}». $how. "
            . 'Пиши конкретно и коротко, как преподаватель для студента: что сделать, чем, что получить. '
            . 'Без общих слов о компетенциях, значимости и современных системах, без повторов других разделов.'
            . ($remarks !== '' ? "\nИсправь: $remarks" : '');
        $out = llm::json(self::messages($job, $prompt), $schema, $sec['form'] === 'variants' ? 7000 : 3500);
        $p = fn($kind, $text, $extra = []) => ['kind' => $kind, 'text' => trim((string)$text)] + $extra;
        $parts = [];
        switch ($sec['form']) {
            case 'goal':
                $parts[] = $p('p', $out['goal']);
                $parts[] = $p('p', 'Задачи работы');
                foreach ($out['tasks'] as $t) {
                    $parts[] = $p('li', $t);
                }
                break;
            case 'theory':
                $parts[] = $p('p', $out['tools']);
                foreach ($out['topics'] as $k => $t) {
                    $parts[] = $p('sub', ($i + 1) . '.' . ($k + 1) . ' ' . $t['title']);
                    $parts[] = $p('p', rtrim(trim($t['text']), ' :') . (trim($t['code']) !== '' ? ' Пример:' : ''));
                    $parts[] = $p('code', $t['code']);
                }
                break;
            case 'example':
                $parts[] = $p('p', 'Условие: ' . $out['task']);
                foreach ($out['solution'] as $t) {
                    $parts[] = $p('p', $t);
                }
                $parts[] = $p('p', 'Текст программы:');
                $parts[] = $p('code', $out['code']);
                $parts[] = $p('p', 'Результат работы программы:');
                $parts[] = $p('code', $out['output']);
                break;
            case 'variants':
                $parts[] = $p('p', $out['task']);
                $rows = [['Вариант', 'Задание']];
                $figs = [];
                $failed = [];
                foreach (array_values($out['variants']) as $k => $v) {
                    $text = trim($v['text']);
                    $f = $v['figure'] ?? [];
                    $png = match ($f['kind'] ?? 'none') {
                        'scheme' => figure::scheme((string)($f['dot'] ?? '')),
                        'plot' => figure::plot((array)($f['plot'] ?? [])),
                        default => false,
                    };
                    if ($png) {
                        // Номер рисунка известен только при сборке документа: в тексте ставится метка.
                        $ref = 'v' . ($k + 1);
                        $text = rtrim($text, ' .') . '. Рисунок к варианту – рисунок {{FIG:' . $ref . '}}.';
                        $figs[] = $p('fig', ($f['caption'] ?? '') ?: 'К варианту ' . ($k + 1),
                            ['png' => base64_encode($png), 'ref' => $ref]);
                    } else if ($png === null) {
                        $failed[] = $k + 1;
                    }
                    $rows[] = [(string)($k + 1), $text];
                }
                // Рисунок не отрисовался: один повтор с указанием, что исправить; со второго раза берём что вышло.
                if ($failed && $remarks === '') {
                    return self::write_form($job, $i, 'рисунки к вариантам ' . implode(', ', $failed) . ' не отрисовались. '
                        . 'Проверь DOT (digraph { ... }, все подписи в кавычках, без HTML-меток) и числа в рядах графиков.');
                }
                $parts[] = $p('table', 'Варианты заданий', ['rows' => $rows]);
                array_push($parts, ...$figs);
                break;
            case 'list':
                $parts[] = $p('p', $out['intro']);
                foreach ($out['items'] as $t) {
                    $parts[] = $p('li', $t);
                }
                break;
            case 'steps':
                // Шаг с кодом нельзя оформить пунктом перечисления: шаги идут абзацами «Шаг N.» с кодом под ними.
                foreach ($out['steps'] as $k => $st) {
                    $parts[] = $p('p', 'Шаг ' . ($k + 1) . '. ' . rtrim(trim($st['text']), ' .;') . (trim($st['code']) !== '' ? ':' : '.'));
                    $parts[] = $p('code', $st['code']);
                }
                break;
            case 'grades':
                $rows = [['Оценка', 'Условия']];
                foreach ($out['rows'] as $r) {
                    $rows[] = [trim($r['grade']), trim($r['criteria'])];
                }
                $parts[] = $p('table', 'Критерии оценивания', ['rows' => $rows]);
                break;
            case 'questions':
                foreach ($out['questions'] as $t) {
                    $parts[] = $p('q', $t);
                }
                break;
        }
        return array_values(array_filter($parts, fn($x) => $x['text'] !== ''));
    }

    private static function write_prose(array $job, int $i, string $remarks): array {
        $a = $job['args'];
        $sec = $job['plan']['sections'][$i];
        $words = self::DOCTYPES[$a['doctype']]['words'] ?? self::SIZES[$a['size']]['words'];
        $enum = array_keys($job['chunks']);
        $para = ['kind' => ['type' => 'string', 'enum' => ['p', 'li', 'code', 'table']], 'text' => ['type' => 'string'],
            'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]]];
        $req = ['kind', 'text'];
        if ($enum) {
            $para['chunks'] = ['type' => 'array', 'items' => ['type' => 'integer', 'enum' => $enum]];
            $req[] = 'chunks';
        }
        $schema = ['type' => 'object', 'properties' => [
            'paragraphs' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $para, 'required' => $req]],
        ], 'required' => ['paragraphs']];
        $prev = $i > 0 && !empty($job['parts'][$i - 1])
            ? "\nКонец предыдущего раздела:\n" . end($job['parts'][$i - 1])['text'] . "\n" : '';
        $use = array_intersect_key($job['chunks'], array_flip($sec['chunks'] ?? [])) ?: $job['chunks'];
        $prompt = "Статья «{$job['plan']['title']}». План:\n" . self::plan_text($job['plan'])
            . $prev
            . "\n" . self::chunks_text($use)
            . "\nНапиши раздел " . ($i + 1) . " «{$sec['heading']}», около $words слов, раскрыв тезисы плана. "
            . "Заголовок не повторяй. kind: p - абзац, li - пункт списка, code - блок кода, "
            . "table - таблица (text - её название, rows - строки, первая строка - шапка; например варианты заданий). "
            . "Не пиши оговорок о том, что факты требуют проверки, и не повторяй мысли предыдущих разделов. "
            . ($enum ? 'В chunks каждого абзаца номера фрагментов, на которых он основан; пустой список только для связок и выводов. ' : '')
            . ($remarks !== '' ? "\nИсправь замечания проверки: $remarks" : '');
        $out = llm::json(self::messages($job, $prompt), $schema, (int)($words * 4 + 600));
        return array_values(array_filter($out['paragraphs'], fn($p) => trim($p['text']) !== ''));
    }

    private static function check(array $job): array {
        $enum = range(1, count($job['plan']['sections']));
        $schema = ['type' => 'object', 'properties' => [
            'analysis' => ['type' => 'string'],
            'issues' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'section' => ['type' => 'integer', 'enum' => $enum],
                'problem' => ['type' => 'string'],
            ], 'required' => ['section', 'problem']]],
        ], 'required' => ['analysis', 'issues']];
        $text = '';
        foreach ($job['parts'] as $i => $paras) {
            $text .= "\n## Раздел " . ($i + 1) . ": {$job['plan']['sections'][$i]['heading']}\n";
            foreach ($paras as $p) {
                $text .= $p['text'] . (!empty($p['chunks']) ? ' [фр. ' . implode(',', $p['chunks']) . ']' : '') . "\n";
            }
        }
        $prompt = self::chunks_text($job['chunks']) . "\nТекст статьи:\n$text\n"
            . "Проверь статью как методист. В analysis кратко рассуждай. В issues только серьёзные проблемы: "
            . "факт, дата или цифра, которых нет в указанных фрагментах; противоречие фрагментам; нерусский текст; "
            . "отступление от плана или пожеланий («" . ($job['args']['requirements'] ?? '') . "»). Мелочи стиля не нужны. "
            . "Если всё хорошо, issues пустой.";
        $out = llm::json(self::messages($job, $prompt), $schema, 2500);
        $fixes = [];
        foreach ($out['issues'] ?? [] as $is) {
            $fixes[$is['section'] - 1][] = $is['problem'];
        }
        // Не больше двух переписываний, чтобы задача не тянулась бесконечно.
        $job['fixes'] = array_slice($fixes, 0, 2, true);
        $job['check'] = ['analysis' => $out['analysis'], 'issues' => $out['issues']];
        $job['status'] = $job['fixes'] ? 'fixing' : 'publishing';
        $msg = $out['issues'] ? 'Проверка нашла замечаний: ' . count($out['issues']) . '. Исправляю.' : 'Проверка замечаний не нашла.';
        return [$job, ['kind' => 'check', 'text' => $msg, 'analysis' => $out['analysis'], 'issues' => $out['issues']], null];
    }

    private static function fix(array $job): array {
        $i = array_key_first($job['fixes']);
        $remarks = implode('; ', $job['fixes'][$i]);
        unset($job['fixes'][$i]);
        $job['parts'][$i] = self::write_section($job, $i, $remarks);
        if (!$job['fixes']) {
            $job['status'] = 'publishing';
        }
        return [$job, ['kind' => 'progress', 'text' => 'Переписан раздел ' . ($i + 1)], null];
    }

    private static function publish(array $job): array {
        $fignum = self::fignums($job);
        $a = $job['args'];
        if ($a['format'] === 'docx') {
            return self::publish_docx($job);
        }
        // Номера источников в тексте по порядку первого упоминания, как в списке литературы.
        $srcnum = [];
        $chunksrc = array_map(fn($c) => $c['sourceid'], $job['chunks']);
        $html = '';
        foreach ($job['plan']['sections'] as $i => $sec) {
            $html .= '<h3>' . s($sec['heading']) . "</h3>\n";
            $list = false;
            foreach ($job['parts'][$i] ?? [] as $p) {
                $refs = [];
                foreach ($p['chunks'] ?? [] as $c) {
                    if (isset($chunksrc[$c])) {
                        $sid = $chunksrc[$c];
                        $srcnum[$sid] = $srcnum[$sid] ?? count($srcnum) + 1;
                        $refs[$srcnum[$sid]] = true;
                    }
                }
                ksort($refs);
                $cite = $refs ? ' [' . implode(', ', array_keys($refs)) . ']' : '';
                if (in_array($p['kind'], ['li', 'num', 'q'])) {
                    $tag = $p['kind'] === 'li' ? 'ul' : 'ol';
                    if ($list && $list !== $tag) {
                        $html .= "</$list>\n";
                        $list = false;
                    }
                    $html .= ($list ? '' : "<$tag>") . '<li>' . s($p['text']) . $cite . '</li>';
                    $list = $tag;
                    continue;
                }
                if ($list) {
                    $html .= "</$list>\n";
                    $list = false;
                }
                if ($p['kind'] === 'table') {
                    $html .= '<p><b>' . s($p['text']) . '</b></p><table class="table table-bordered">';
                    foreach ($p['rows'] ?? [] as $ri => $row) {
                        $tag = $ri ? 'td' : 'th';
                        $html .= '<tr>' . implode('', array_map(fn($c) => "<$tag>" . s(self::figrefs($c, $fignum)) . "</$tag>", $row))
                            . '</tr>';
                    }
                    $html .= "</table>\n";
                    continue;
                }
                if ($p['kind'] === 'fig') {
                    $html .= '<figure style="text-align:center"><img style="max-width:100%" alt="" src="data:image/png;base64,'
                        . $p['png'] . '"><figcaption>Рисунок ' . $fignum[$p['ref']] . ' – ' . s($p['text']) . "</figcaption></figure>\n";
                    continue;
                }
                $html .= $p['kind'] === 'code'
                    ? '<pre><code>' . s($p['text']) . "</code></pre>\n"
                    : '<p>' . s($p['text']) . $cite . "</p>\n";
            }
            if ($list) {
                $html .= "</$list>\n";
            }
        }
        if ($srcnum) {
            $sources = knowledge::sources(array_keys($srcnum));
            $html .= "<h3>Список использованных источников</h3>\n<ol>";
            foreach (array_keys($srcnum) as $sid) {
                $src = $sources[$sid] ?? null;
                $html .= '<li>' . s($src ? ($src->citation ?: $src->title) : "источник $sid") . '</li>';
            }
            $html .= "</ol>\n";
        }
        $res = tools::publish_page((int)$a['courseid'], (int)$a['section'], $a['name'] ?? $job['plan']['title'], $html);
        $job['status'] = 'done';
        $words = preg_match_all('/[\p{L}\p{N}]+/u', strip_tags($html));
        return [$job, ['kind' => 'progress', 'text' => 'Статья опубликована', 'url' => $res['url']],
            $res + ['title' => $job['plan']['title'], 'words' => $words, 'sources_cited' => count($srcnum),
                'check_issues' => count($job['check']['issues'] ?? [])]];
    }

    /**
     * Документ Word по шаблону вуза, прикреплённый к курсу файлом.
     */
    private static function publish_docx(array $job): array {
        $fignum = self::fignums($job);
        global $USER;
        $a = $job['args'];
        $course = get_course((int)$a['courseid']);
        $cfg = get_config('local_aiagent');
        $islab = $a['doctype'] === 'lab';
        $doc = new docx([
            'INSTITUTE' => $cfg->org_institute ?? '',
            'DEPARTMENT' => $cfg->org_department ?? '',
            'DOCTYPE' => $islab ? 'ТЕХНИЧЕСКОЕ ЗАДАНИЕ' : 'УЧЕБНЫЙ МАТЕРИАЛ',
            'SUBTITLE' => $islab ? 'на лабораторную работу' . (!empty($a['number']) ? ' № ' . $a['number'] : '') : '',
            'DISCIPLINE' => 'по дисциплине «' . ($a['discipline'] ?? '' ?: format_string($course->fullname)) . '»',
            'TITLE' => $job['plan']['title'],
            'SIGN1_ROLE' => 'Разработал',
            'SIGN1_POS' => 'преподаватель кафедры',
            'SIGN1_NAME' => self::initials($USER),
            'SIGN2_ROLE' => 'Согласовано',
            'SIGN2_NAME' => 'заведующий кафедрой',
            'CITY_YEAR' => trim(($cfg->org_city ?? '') . ' ' . date('Y')),
        ]);
        $srcnum = [];
        $chunksrc = array_map(fn($c) => $c['sourceid'], $job['chunks']);
        foreach ($job['plan']['sections'] as $i => $sec) {
            $doc->heading($i + 1, $sec['heading']);
            $items = [];
            $nums = [];
            $flush = function() use (&$items, &$nums, $doc) {
                if ($items) {
                    $doc->items($items);
                    $items = [];
                }
                foreach ($nums as $kind => $list) {
                    $doc->numbered($list, $kind === 'q');
                }
                $nums = [];
            };
            foreach ($job['parts'][$i] ?? [] as $p) {
                $refs = [];
                foreach ($p['chunks'] ?? [] as $c) {
                    if (isset($chunksrc[$c])) {
                        $sid = $chunksrc[$c];
                        $srcnum[$sid] = $srcnum[$sid] ?? count($srcnum) + 1;
                        $refs[$srcnum[$sid]] = true;
                    }
                }
                ksort($refs);
                $cite = $refs ? ' [' . implode(', ', array_keys($refs)) . ']' : '';
                if ($p['kind'] === 'li') {
                    $items[] = $p['text'] . $cite;
                    continue;
                }
                if ($p['kind'] === 'num' || $p['kind'] === 'q') {
                    $nums[$p['kind']][] = $p['text'];
                    continue;
                }
                $flush();
                if ($p['kind'] === 'table') {
                    $doc->table($p['text'], array_map(fn($r) => array_map(fn($c) => self::figrefs((string)$c, $fignum), $r),
                        $p['rows'] ?? []));
                } else if ($p['kind'] === 'fig') {
                    $doc->figure(base64_decode($p['png']), $p['text']);
                } else if ($p['kind'] === 'sub') {
                    $doc->subheading($p['text']);
                } else if ($p['kind'] === 'code') {
                    $doc->code($p['text']);
                } else {
                    $doc->paragraph($p['text'] . $cite);
                }
            }
            $flush();
        }
        if ($srcnum) {
            $doc->heading(0, 'Список использованных источников');
            $sources = knowledge::sources(array_keys($srcnum));
            foreach (array_keys($srcnum) as $n => $sid) {
                $src = $sources[$sid] ?? null;
                $doc->paragraph(($n + 1) . ' ' . ($src ? ($src->citation ?: $src->title) : "источник $sid"));
            }
        }
        $name = $a['name'] ?? ($islab ? 'ТЗ на лабораторную работу' . (!empty($a['number']) ? ' № ' . $a['number'] : '') . ': ' : '')
            . $job['plan']['title'];
        $filename = clean_filename(\core_text::substr($name, 0, 100)) . '.docx';
        $res = tools::publish_file((int)$a['courseid'], (int)$a['section'], $name, $filename, $doc->build());
        $job['status'] = 'done';
        return [$job, ['kind' => 'progress', 'text' => 'Документ Word прикреплён к курсу', 'url' => $res['fileurl']],
            $res + ['title' => $job['plan']['title'], 'sources_cited' => count($srcnum),
                'check_issues' => count($job['check']['issues'] ?? [])] + self::facts($job)];
    }

    /**
     * Что фактически вошло в документ, чтобы агент отчитывался по результату, а не по запросу.
     */
    private static function facts(array $job): array {
        $f = ['sections' => count($job['plan']['sections']), 'code_examples' => 0, 'variants' => 0, 'questions' => 0,
            'figures' => count(self::fignums($job))];
        foreach ($job['parts'] as $paras) {
            foreach ($paras as $p) {
                if ($p['kind'] === 'code') {
                    $f['code_examples']++;
                } else if ($p['kind'] === 'q') {
                    $f['questions']++;
                } else if ($p['kind'] === 'table' && ($p['text'] ?? '') === 'Варианты заданий') {
                    $f['variants'] = count($p['rows'] ?? []) - 1;
                }
            }
        }
        return $f;
    }

    private static function initials(\stdClass $user): string {
        $first = preg_split('/\s+/u', trim($user->firstname));
        $ini = implode('', array_map(fn($w) => \core_text::substr($w, 0, 1) . '.', array_filter($first)));
        return trim($ini . ' ' . $user->lastname);
    }

    private static function messages(array $job, string $prompt): array {
        $notes = !empty($job['notes']) ? "\nУказания пользователя, присланные по ходу работы (обязательно учти):\n- "
            . implode("\n- ", $job['notes']) . "\n" : '';
        return [
            ['role' => 'system', 'content' => "Ты автор учебных материалов университета.\n" . profiles::rules_text($job['profile']) . $notes],
            ['role' => 'user', 'content' => $prompt],
        ];
    }

    /** Схема ответа для рисунка к варианту. */
    private static function figure_schema(): array {
        $str = ['type' => 'string'];
        $nums = ['type' => 'array', 'items' => ['type' => ['number', 'string']]];
        return ['type' => 'object', 'properties' => [
            'kind' => ['type' => 'string', 'enum' => ['none', 'scheme', 'plot']],
            'caption' => $str,
            'dot' => $str,
            'plot' => ['type' => 'object', 'properties' => [
                'type' => ['type' => 'string', 'enum' => ['line', 'bar', 'scatter']],
                'xlabel' => $str, 'ylabel' => $str,
                'series' => ['type' => 'array', 'items' => ['type' => 'object',
                    'properties' => ['name' => $str, 'x' => $nums, 'y' => $nums], 'required' => ['name', 'x', 'y']]],
            ], 'required' => ['type', 'xlabel', 'ylabel', 'series']],
        ], 'required' => ['kind', 'caption', 'dot', 'plot']];
    }

    /** Номера рисунков по порядку в документе: ref => N. */
    private static function fignums(array $job): array {
        $nums = [];
        foreach ($job['parts'] as $paras) {
            foreach ($paras as $p) {
                if ($p['kind'] === 'fig') {
                    $nums[$p['ref']] = count($nums) + 1;
                }
            }
        }
        return $nums;
    }

    /** Метки {{FIG:ref}} в тексте заменяются номерами рисунков. */
    private static function figrefs(string $text, array $fignum): string {
        return preg_replace_callback('/\{\{FIG:(\w+)\}\}/', fn($m) => (string)($fignum[$m[1]] ?? '?'), $text);
    }

    /**
     * Только личные файлы самого пользователя: id из чужого диалога не пройдут.
     */
    private static function own_attachments(array $ids): array {
        global $DB, $USER;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        return array_map('intval', $DB->get_fieldset_select('local_aiagent_source', 'id',
            "id $in AND userid = :uid AND private = 1", $params + ['uid' => $USER->id]));
    }

    /**
     * Добавить в пул задачи найденные фрагменты под сквозными номерами.
     */
    private static function add_chunks(array &$job, string $query, int $k): void {
        $known = array_column($job['chunks'], 'id');
        $hits = [];
        if (!empty($job['args']['attachments'])) {
            // Прикреплённый файл - главный источник: его фрагменты идут первыми и с более низким порогом.
            $hits = array_map(fn($h) => $h + ['personal' => true], knowledge::search($query,
                knowledge::scope_for_course((int)$job['args']['courseid']), $k, $job['args']['attachments'], 0.2));
        }
        $hits = array_merge($hits, knowledge::search($query, knowledge::scope_for_course((int)$job['args']['courseid']), $k));
        foreach ($hits as $h) {
            if (!in_array($h['id'], $known) && count($job['chunks']) < 20) {
                $job['chunks'][count($job['chunks']) + 1] = $h;
            }
        }
    }

    private static function chunks_text(array $chunks): string {
        if (!$chunks) {
            return "Фрагментов базы знаний по теме нет: пиши осторожно, без конкретных дат, цифр и цитат.\n";
        }
        $out = "Фрагменты базы знаний:\n";
        if (array_filter($chunks, fn($c) => !empty($c['personal']))) {
            $out = "Фрагменты источников. Помеченные «файл пользователя» - из файла, который прикрепил пользователь: он главный "
                . "источник, содержание, факты и примеры бери прежде всего из него.\n";
        }
        foreach ($chunks as $n => $c) {
            $out .= "[$n] (" . (!empty($c['personal']) ? 'файл пользователя ' : '') . "{$c['title']}) {$c['content']}\n";
        }
        return $out;
    }

    public static function plan_text(array $plan): string {
        $out = '';
        foreach ($plan['sections'] as $i => $s) {
            $out .= ($i + 1) . ". {$s['heading']}: " . implode('; ', $s['points']) . "\n";
        }
        return $out;
    }
}
