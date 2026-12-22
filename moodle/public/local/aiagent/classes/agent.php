<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * Цикл агента. Панель вызывает step() раз за разом, пока статус running: каждый шаг - один
 * запрос к модели плюс выполнение её инструментов. Так запросы не упираются в таймауты,
 * а пользователь видит, что агент делает.
 *
 * Диалоги лежат в moodledata/local_aiagent/u<userid>/s<id>.json (список в index.json), а не в сессии,
 * чтобы долгий шаг не блокировал остальные страницы Moodle. Шаг у пользователя идёт один за раз
 * (файл lock хранит id диалога, который его ведёт). Рядом лежат флаг stop, живой текст модели live.json,
 * прикреплённые файлы files.json и сообщения, присланные во время шага, inbox-s<id>.json.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class agent {

    /** Шагов модели подряд без участия пользователя. */
    const MAX_AUTO_STEPS = 25;
    const MAX_MESSAGES = 40;
    /** Сколько раз за один запрос пользователя можно вызывать инструменты чтения. */
    const READ_LIMITS = ['search_sources' => 3, 'find_courses' => 3, 'list_categories' => 2, 'get_course' => 6];

    private string $dir;
    private string $sid;
    private string $file;
    private array $state;
    /** @var array события текущего вызова для панели */
    private array $events = [];

    /**
     * Может ли пользователь открыть агента в этом контексте. Вне курса (личный кабинет, главная) агент
     * доступен тому, у кого есть право хотя бы в одном курсе; сами действия всё равно проверяют права по курсу.
     */
    public static function allowed(\context $context): bool {
        if (has_capability('local/aiagent:use', $context)) {
            return true;
        }
        return $context->contextlevel == CONTEXT_SYSTEM
            && (bool)get_user_capability_course('local/aiagent:use', null, true, '', '', 1);
    }

    public function __construct(int $userid, string $sid = '') {
        global $CFG;
        $base = make_writable_directory($CFG->dataroot . '/local_aiagent');
        $this->dir = make_writable_directory("$base/u$userid");
        // Диалог из версии без сессий становится первым диалогом.
        if (is_file("$base/$userid.json") && !is_file("{$this->dir}/index.json")) {
            rename("$base/$userid.json", "{$this->dir}/s1.json");
            $this->write_index(['current' => '1', 'sessions' => ['1' => ['title' => 'Первый диалог', 'updated' => time()]]]);
        }
        $index = $this->index();
        $sid = preg_replace('/\D/', '', $sid);
        if ($sid === '' || !isset($index['sessions'][$sid])) {
            $sid = (string)($index['current'] ?? '');
        }
        if ($sid === '' || !isset($index['sessions'][$sid])) {
            $sid = $this->create_session();
        }
        $this->use_session($sid);
    }

    private function use_session(string $sid): void {
        $this->sid = $sid;
        $this->file = "{$this->dir}/s$sid.json";
        $this->state = $this->read_state();
    }

    private function read_state(): array {
        return (is_readable($this->file) ? json_decode(file_get_contents($this->file), true) : null) ?: self::fresh();
    }

    private function index(): array {
        $f = "{$this->dir}/index.json";
        return (is_readable($f) ? json_decode(file_get_contents($f), true) : null) ?: ['current' => '', 'sessions' => []];
    }

    private function write_index(array $index): void {
        file_put_contents("{$this->dir}/index.json", json_encode($index, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private function create_session(): string {
        $index = $this->index();
        $sid = (string)(max(array_merge([0], array_map('intval', array_keys($index['sessions'])))) + 1);
        $index['sessions'][$sid] = ['title' => 'Новый диалог', 'updated' => time()];
        $index['current'] = $sid;
        $this->write_index($index);
        return $sid;
    }

    /** Диалоги пользователя, свежие сверху. */
    private function sessions(): array {
        $out = [];
        foreach ($this->index()['sessions'] as $sid => $s) {
            $out[] = ['id' => (string)$sid, 'title' => $s['title'], 'updated' => $s['updated']];
        }
        usort($out, fn($a, $b) => $b['updated'] <=> $a['updated']);
        return $out;
    }

    /** id диалога, который сейчас ведёт шаг, или пустая строка. */
    private function busy_session(): string {
        $lock = fopen("{$this->dir}/lock", 'c+');
        $free = flock($lock, LOCK_EX | LOCK_NB);
        $sid = $free ? '' : trim((string)stream_get_contents($lock));
        if ($free) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);
        return $sid;
    }

    /** Список в файле рядом с диалогом: дописать или забрать целиком (под своей блокировкой, не под lock шага). */
    private function list_file(string $name, mixed $add = null): array {
        $fh = fopen("{$this->dir}/$name", 'c+');
        flock($fh, LOCK_EX);
        $list = json_decode(stream_get_contents($fh), true) ?: [];
        ftruncate($fh, 0);
        rewind($fh);
        if ($add !== null) {
            $list[] = $add;
            fwrite($fh, json_encode($list, JSON_UNESCAPED_UNICODE));
        }
        flock($fh, LOCK_UN);
        fclose($fh);
        return $list;
    }

    /**
     * Файл из панели. Хранится отдельно от состояния диалога и без его блокировки: загрузка не ждёт,
     * пока агент закончит шаг. С диалогом файл связывается при следующем сообщении пользователя.
     */
    public function add_attachment(int $sourceid, string $name, int $chars, string $preview): array {
        $att = ['sourceid' => $sourceid, 'name' => $name, 'chars' => $chars, 'preview' => $preview];
        $this->list_file('files.json', $att);
        return $att;
    }

    private static function fresh(): array {
        return ['messages' => [], 'ui' => [], 'job' => null, 'page' => [], 'auto' => 0, 'navigate' => null];
    }

    public function handle(array $in): array {
        $this->events = [];
        $action = $in['action'] ?? 'history';
        // Эти действия не ждут шага: они работают, пока другой запрос ведёт модель.
        switch ($action) {
            case 'stop':
                touch("{$this->dir}/stop");
                return ['status' => 'stopping', 'events' => []];
            case 'live':
                $live = json_decode((string)@file_get_contents("{$this->dir}/live.json"), true);
                return ['status' => 'live', 'live' => $live, 'busy' => $this->busy_session()];
            case 'provider':
                // Переключатель модели в панели. Идёт без блокировки: новая модель подхватится со следующего запроса к ней.
                $want = (string)($in['provider'] ?? '');
                if (isset(llm::providers()[$want])) {
                    set_user_preference('local_aiagent_provider', $want);
                }
                return ['status' => 'provider', 'provider' => llm::provider(), 'events' => []];
            case 'sessions':
                return ['status' => 'sessions', 'sessions' => $this->sessions(), 'current' => $this->sid];
            case 'new':
                // Пустой текущий диалог не плодим: новый создаётся, только если в этом уже что-то есть.
                if ($this->state['ui'] || $this->busy_session() === $this->sid) {
                    $this->use_session($this->create_session());
                }
                return $this->out('idle', true);
            case 'delete':
                $target = preg_replace('/\D/', '', (string)($in['target'] ?? ''));
                if ($target !== '' && $target !== $this->busy_session()) {
                    @unlink("{$this->dir}/s$target.json");
                    $index = $this->index();
                    unset($index['sessions'][$target]);
                    $this->write_index($index);
                }
                return ['status' => 'sessions', 'sessions' => $this->sessions(), 'current' => $this->sid];
            case 'open':
                $index = $this->index();
                $index['current'] = $this->sid;
                $this->write_index($index);
                $action = 'history';
                break;
        }
        // Один шаг на пользователя одновременно: вторая вкладка или повторный клик ждут.
        $lock = fopen("{$this->dir}/lock", 'c+');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $busy = $this->busy_session();
            // Сообщение во время работы агента в этом же диалоге: он учтёт его на следующем шаге.
            if ($action === 'send' && $busy === $this->sid && trim((string)($in['message'] ?? '')) !== '') {
                $this->list_file("inbox-s{$this->sid}.json", trim((string)$in['message']));
                return ['status' => 'queued', 'events' => [], 'job' => null];
            }
            // История только читается: показываем её сразу, а продолжать шаги будет та вкладка, что их ведёт.
            if ($action === 'history') {
                return ['busy' => $busy] + $this->out($busy === $this->sid ? 'locked' : 'busy', true);
            }
            return ['status' => $busy === $this->sid ? 'locked' : 'busy', 'busy' => $busy, 'events' => [], 'job' => null];
        }
        ftruncate($lock, 0);
        fwrite($lock, $this->sid);
        fflush($lock);
        try {
            // Состояние перечитываем под блокировкой: его мог изменить шаг из другой вкладки.
            $this->state = $this->read_state();
            llm::$livefile = "{$this->dir}/live.json";
            llm::$stopfile = "{$this->dir}/stop";
            return $this->dispatch($action, $in);
        } finally {
            llm::$livefile = llm::$stopfile = null;
            ftruncate($lock, 0);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function dispatch(string $action, array $in): array {
        if (!empty($in['page']) && is_array($in['page'])) {
            $this->state['page'] = $in['page'];
        }
        $job = $this->state['job'];
        switch ($action) {
            case 'history':
                return $this->out($job && $job['status'] !== 'await_approval' ? 'running' : ($job ? 'await' : 'idle'), true);
            case 'reset':
                $this->state = self::fresh();
                $this->save();
                return $this->out('idle', true);
            case 'send':
                @unlink("{$this->dir}/stop");
                if (!empty($in['tasks']) && is_array($in['tasks']) && !$job && ($queue = self::make_queue($in['tasks']))) {
                    $this->state['queue'] = $queue;
                    unset($this->state['pending_call']);
                }
                if (!$this->accept_user(trim((string)($in['message'] ?? '')))) {
                    return $this->out('idle');
                }
                return $this->step();
            case 'resume':
                @unlink("{$this->dir}/stop");
                if ($job && !empty($job['paused'])) {
                    unset($this->state['job']['paused']);
                    $this->ui(['kind' => 'progress', 'text' => 'Продолжаю']);
                }
                return $this->step();
            case 'approve':
                @unlink("{$this->dir}/stop");
                if ($job && $job['status'] === 'await_approval') {
                    $this->state['job'] = article::approve($job);
                    $this->ui(['kind' => 'progress', 'text' => 'План утверждён, пишу разделы']);
                }
                return $this->step();
            case 'cancel':
                if ($job) {
                    $this->ui(['kind' => 'progress', 'text' => 'Задача отменена']);
                    $this->finish_job(['cancelled' => true, 'note' => 'пользователь отменил написание']);
                }
                return $this->step();
            case 'step':
                return $this->step();
        }
        return $this->out('idle');
    }

    private function step(): array {
        foreach ($this->list_file("inbox-s{$this->sid}.json") as $text) {
            $this->accept_user($text);
        }
        if (is_file("{$this->dir}/stop")) {
            return $this->stopped();
        }
        $job = $this->state['job'];
        if ($job) {
            if (!empty($job['paused'])) {
                $this->save();
                return $this->out('paused');
            }
            if ($job['status'] === 'await_approval' && !empty($job['queued'])) {
                $this->state['job'] = $job = article::approve($job);
                $this->ui(['kind' => 'progress', 'text' => 'План «' . ($job['plan']['title'] ?? '') . '» входит в согласованный пакет, пишу разделы']);
            }
            if ($job['status'] === 'await_approval') {
                $this->save();
                return $this->out('await');
            }
            llm::$label = self::job_label($job);
            try {
                [$job, $event, $result] = article::step($job);
                $this->state['job'] = $job;
                // В пакете план статьи утверждается автоматически: карточка с кнопками утверждения не нужна.
                if ($event && ($event['kind'] ?? '') === 'plan' && !empty($job['queued'])) {
                    $event = null;
                }
                if ($event) {
                    $this->ui($event);
                }
            } catch (stopped_exception $e) {
                return $this->stopped();
            } catch (\Throwable $e) {
                $this->ui(['kind' => 'error', 'text' => $e->getMessage()]);
                $result = ['error' => $e->getMessage()];
            }
            if ($result !== null) {
                $this->finish_job($result);
            }
            // Статья или документ из согласованного пакета: план готов, утверждаем сразу и пишем дальше.
            if ($this->state['job'] && $this->state['job']['status'] === 'await_approval' && !empty($this->state['job']['queued'])) {
                $this->state['job'] = article::approve($this->state['job']);
                $this->ui(['kind' => 'progress', 'text' => 'План «' . ($this->state['job']['plan']['title'] ?? '') . '» входит в согласованный пакет, пишу разделы']);
            }
            $this->save();
            return $this->out($this->state['job'] && $this->state['job']['status'] === 'await_approval' ? 'await' : 'running');
        }

        $last = end($this->state['messages']);
        if (!$last || $last['role'] === 'assistant') {
            $this->save();
            return $this->out('idle');
        }
        if (++$this->state['auto'] > self::MAX_AUTO_STEPS) {
            $this->ui(['kind' => 'error', 'text' => 'Слишком много шагов подряд, остановился. Напишите, продолжать ли.']);
            $this->state['messages'][] = ['role' => 'assistant', 'content' => 'Остановился: слишком много шагов подряд.'];
            $this->save();
            return $this->out('done');
        }

        if (!empty($this->state['pending_call']['format'])) {
            return $this->run_pending_call();
        }
        $queue = $this->state['queue'] ?? null;
        if ($queue && $queue['phase'] === 'plan') {
            return $this->queue_plan();
        }
        $forced = null;
        if ($queue && $queue['phase'] === 'run') {
            $forced = $this->queue_next();
            if (isset($forced['out'])) {
                return $forced['out'];
            }
        }

        // Думает модель только над свежим запросом пользователя: там решается, что и как делать.
        // Ходы после результатов инструментов механические и идут без размышлений.
        $think = $last['role'] === 'user';
        llm::$label = $think ? 'Обдумываю запрос' : 'Решаю, что делать дальше';
        // Инструмент отказал с просьбой спросить пользователя: этот ход только вопрос с кнопками,
        // иначе модель без размышлений идёт делать что-то постороннее.
        $askonly = !empty($this->state['force_ask']);
        unset($this->state['force_ask']);
        $opts = ['tools' => tools::definitions(), 'think' => $think, 'max_tokens' => $think ? 6000 : 3000];
        if ($askonly) {
            $opts = ['tools' => self::ask_tool(), 'tool_choice' => 'required', 'max_tokens' => 800];
            llm::$label = 'Готовлю варианты ответа';
        }
        if ($forced) {
            // Шаг пакета: модели доступен ровно один инструмент, остальное решает код.
            $opts = ['tools' => array_values(array_filter(tools::definitions(), fn($t) => $t['function']['name'] === $forced['tool'])),
                'tool_choice' => 'required', 'max_tokens' => 7000];
            llm::$label = $forced['label'];
        }
        try {
            $msg = llm::chat(array_merge([['role' => 'system', 'content' => $this->system_prompt()]], $this->state['messages'],
                $forced ? [['role' => 'user', 'content' => $forced['instruction']]] : []), $opts);
        } catch (stopped_exception $e) {
            return $this->stopped();
        } catch (\Throwable $e) {
            $this->ui(['kind' => 'error', 'text' => $e->getMessage()]);
            $this->save();
            return $this->out('done');
        }
        if (!empty($msg['reasoning_content'])) {
            $this->ui(['kind' => 'thought', 'text' => trim($msg['reasoning_content'])]);
        }
        $calls = $msg['tool_calls'] ?? [];
        $content = trim((string)($msg['content'] ?? ''));
        if ($forced) {
            $calls = array_slice(array_values(array_filter($calls, fn($c) => ($c['function']['name'] ?? '') === $forced['tool'])), 0, 1);
            if ($calls) {
                $a = json_decode($calls[0]['function']['arguments'] ?? '{}', true) ?: [];
                $calls[0]['function']['arguments'] = json_encode($forced['args'] + $a, JSON_UNESCAPED_UNICODE);
                $content = '';
            } else {
                // Модель не вызвала инструмент: попробуем ещё раз на следующем шаге (queue_next считает попытки).
                $this->save();
                return $this->out('running');
            }
        }
        // Вопрос через ask_user, но без вариантов: перезапросим с кнопками так же, как вопрос текстом.
        $bare = false;
        if (count($calls) === 1 && ($calls[0]['function']['name'] ?? '') === 'ask_user') {
            $a = json_decode($calls[0]['function']['arguments'] ?? '{}', true) ?: [];
            if (count(array_filter((array)($a['options'] ?? []), fn($o) => trim((string)$o) !== '')) < 2) {
                $bare = true;
                $content = trim($content . "\n" . trim((string)($a['question'] ?? '')));
                $calls = [];
            }
        }
        // Вопрос текстом вместо ask_user: у пользователя не будет кнопок. Просим модель задать его инструментом.
        // Итог со ссылками на сделанное с вопросом «что-то ещё?» не трогаем.
        // Пустой ответ без вызова (бывает у GigaChat после результата функции): тоже спрашиваем пользователя.
        $empty = !$calls && $content === '';
        if (!$calls && ($bare || $empty || self::asks_question($content)) && !preg_match('#https?://#', $content)) {
            llm::$label = 'Готовлю варианты ответа';
            try {
                $ask = self::ask_tool();
                $redo = llm::chat(array_merge([['role' => 'system', 'content' => $this->system_prompt()]], $this->state['messages'],
                    $empty ? [['role' => 'user', 'content' => '[Система] Ответ пустой. Спроси пользователя через ask_user '
                        . 'то, что нужно для продолжения задачи: в question коротко, в options 2-5 готовых ответов '
                        . 'из результатов функций выше (например, названия категорий или курсов).']] :
                    [['role' => 'assistant', 'content' => $content],
                     ['role' => 'user', 'content' => '[Система] Ты задал вопрос текстом, а у пользователя должны быть кнопки. '
                        . 'Вызови ask_user: в question коротко то, что нужно узнать (можно несколько пунктов), в options '
                        . '2-5 готовых ответов, которые можно просто нажать.']]),
                    ['tools' => $ask, 'tool_choice' => 'required', 'max_tokens' => 800]);
                if (!empty($redo['tool_calls'])) {
                    $calls = $redo['tool_calls'];
                    // Текст до вопроса (что агент выяснил) оставляем, сами вопросы уйдут в карточку с кнопками.
                    $content = trim((string)preg_replace('/\n[^\n]*(вопрос|выберите|уточните|подтвердите)[\s\S]*$/iu', '', $content));
                    $content = self::asks_question($content) ? '' : $content;
                }
            } catch (stopped_exception $e) {
                return $this->stopped();
            } catch (\Throwable $e) {
                // Не вышло: остаётся вопрос текстом, пользователь ответит словами.
                debugging('local_aiagent ask redo: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        // Модель пообещала действие («начинаю», «приступаю») и ничего не вызвала: ход бы закончился, а работа встала.
        // Один раз требуем вызвать инструмент (так останавливался пакет материалов на GigaChat).
        if (!$calls && $content !== '' && self::announces_action($content) && !self::asks_question($content)) {
            llm::$label = 'Продолжаю работу';
            try {
                $redo = llm::chat(array_merge([['role' => 'system', 'content' => $this->system_prompt()]], $this->state['messages'],
                    [['role' => 'assistant', 'content' => $content],
                     ['role' => 'user', 'content' => '[Система] Ты написал, что начинаешь, но не вызвал ни одного инструмента, '
                        . 'поэтому ничего не произошло. Вызови нужный инструмент сейчас, без пояснений текстом.']]),
                    ['tools' => tools::definitions(), 'max_tokens' => 3000]);
                if (!empty($redo['tool_calls'])) {
                    $calls = $redo['tool_calls'];
                }
            } catch (stopped_exception $e) {
                return $this->stopped();
            } catch (\Throwable $e) {
                debugging('local_aiagent announce redo: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        $assistant = ['role' => 'assistant', 'content' => $content];
        if ($calls) {
            $assistant['tool_calls'] = $calls;
        }
        $this->state['messages'][] = $assistant;

        if (!$calls) {
            $this->ui(['kind' => 'assistant', 'text' => $content !== '' ? $content : '(пустой ответ)']);
            $this->trim_history();
            $this->save();
            // Пока модель отвечала, пользователь мог дописать: тогда продолжаем, а не останавливаемся.
            $inbox = "{$this->dir}/inbox-s{$this->sid}.json";
            clearstatcache(true, $inbox);
            return $this->out(is_file($inbox) && filesize($inbox) > 2 ? 'running' : 'done');
        }
        if ($content !== '') {
            $this->ui(['kind' => 'assistant', 'text' => $content]);
        }
        $asked = false;
        // Вызовы с результатами с начала текущего запроса: одинаковый вызов не выполняем второй раз,
        // иначе модель без размышлений крутит один и тот же инструмент (так было с list_categories на GigaChat).
        $done = [];
        $count = [];
        foreach (array_reverse($this->state['messages']) as $m) {
            if ($m['role'] === 'user') {
                break;
            }
            foreach ($m['tool_calls'] ?? [] as $c) {
                $done[] = $c['function']['name'] . ' ' . self::canon_args($c['function']['arguments'] ?? '');
            }
        }
        // Вызовы этого хода уже лежат в последнем сообщении ассистента.
        $done = array_slice($done, count($calls));
        foreach ($done as $d) {
            $n = strtok($d, ' ');
            $count[$n] = ($count[$n] ?? 0) + 1;
        }
        // Четыре повтора за запрос: модель застряла, дальше только расход токенов. Останавливаемся и говорим об этом.
        $repeats = 0;
        foreach (array_reverse($this->state['messages']) as $m) {
            if ($m['role'] === 'user') {
                break;
            }
            $repeats += $m['role'] === 'tool' && str_contains((string)$m['content'], '"repeat":true') ? 1 : 0;
        }
        if ($repeats >= 4) {
            foreach ($calls as $call) {
                $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                    'content' => '{"stopped":"агент повторял одни и те же действия"}'];
            }
            $this->state['messages'][] = ['role' => 'assistant', 'content' => 'Остановился: повторял одни и те же действия.'];
            $this->ui(['kind' => 'error', 'text' => 'Модель зациклилась на одних и тех же действиях, остановил её. '
                . 'Уточните задачу или переключите модель.']);
            $this->save();
            return $this->out('done');
        }
        foreach ($calls as $call) {
            if ($asked) {
                // Вопрос пользователю заканчивает ход; на остальные вызовы нужен ответ, иначе история сломается.
                $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                    'content' => '{"skipped":"сначала нужен ответ пользователя на вопрос"}'];
                continue;
            }
            $name = $call['function']['name'] ?? '';
            // Чтения с чуть изменёнными аргументами (поиск с всё более длинным запросом) тоже ограничены.
            $limit = self::READ_LIMITS[$name] ?? 0;
            if ($name !== 'ask_user' && (in_array($name . ' ' . self::canon_args($call['function']['arguments'] ?? ''), $done, true)
                    || ($limit && ($count[$name] ?? 0) >= $limit))) {
                $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                    'content' => '{"repeat":true,"note":"этот вызов с теми же аргументами уже был, его результат выше. '
                        . 'Не повторяй его: сделай следующий шаг, ответь пользователю или спроси через ask_user"}'];
                continue;
            }
            $args = json_decode($call['function']['arguments'] ?? '{}', true) ?: [];
            // Word или страницу решает запрос пользователя, а не выбор модели.
            $want = in_array($name, ['write_article', 'write_document']) ? self::wanted_format($this->state['request'] ?? '') : null;
            if ($want === 'docx' && $name === 'write_article') {
                $name = 'write_document';
                $args += ['doctype' => 'article'];
            } else if ($want === 'page' && $name === 'write_document') {
                $name = 'write_article';
            }
            // Открывать страницы только по просьбе пользователя: иначе модель уводит его со страницы по своей инициативе.
            if ($name === 'open_url' && !preg_match('/откр|перейд|перейти|покаж|зайд|перекин/iu', (string)($this->state['request'] ?? ''))) {
                $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                    'content' => '{"skipped":"пользователь не просил открывать страницу, просто дай ссылку в ответе"}'];
                continue;
            }
            // Формат большого текста решает пользователь. Не назван - спрашиваем кнопками, вызов выполнится после ответа.
            if (in_array($name, ['write_article', 'write_document']) && empty($this->state['queue'])
                    && $want === null && !preg_match('/план\s+(учебного\s+)?курса/iu', (string)($args['topic'] ?? ''))) {
                $asked = true;
                $this->state['pending_call'] = ['name' => $name, 'args' => $args];
                $topic = trim((string)($args['topic'] ?? 'материал'));
                $this->ui(['kind' => 'ask', 'text' => "В каком виде подготовить «{$topic}»?",
                    'options' => ['Страница в Moodle', 'Документ Word']]);
                $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                    'content' => '{"asked":true,"note":"спросил формат: страница в Moodle или документ Word"}'];
                continue;
            }
            // План курса статьёй (простыня на странице) не нужен: это структура разделов, её вносит apply_course_plan.
            if (in_array($name, ['write_article', 'write_document'])
                    && preg_match('/план\s+(учебного\s+)?курса|структур\S* курса|план дисциплины/iu', (string)($args['topic'] ?? ''))) {
                $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                    'content' => '{"error":"план курса не оформляется статьёй или документом. Если план ещё не согласован, покажи его '
                        . 'в ответе (разделы, темы, занятия с часами, контроль) и спроси согласие; если согласован - вызови apply_course_plan"}'];
                continue;
            }
            // Файлы из панели передаются задаче кодом: модель не может их потерять или подменить чужими.
            if (in_array($name, ['write_article', 'write_document'])) {
                $fresh = array_filter($this->state['attachments'] ?? [], fn($f) => !$f['used']);
                $args['attachments'] = array_values(array_column($fresh, 'sourceid'));
                foreach ($this->state['attachments'] ?? [] as $k => $f) {
                    $this->state['attachments'][$k]['used'] = true;
                }
            }
            if ($name !== 'ask_user') {
                $this->ui(['kind' => 'tool', 'name' => $name, 'text' => self::describe($name, $args)]);
            }
            try {
                $res = tools::run($name, $args);
            } catch (\Throwable $e) {
                $res = ['error' => $e->getMessage()];
            }
            if (isset($res['ask'])) {
                $asked = true;
                $this->ui(['kind' => 'ask', 'text' => $res['ask']['question'], 'options' => $res['ask']['options']]);
                $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                    'content' => '{"asked":true,"note":"ответ пользователя придёт следующим сообщением"}'];
                continue;
            }
            if (isset($res['job'])) {
                $res['job']['tool_call_id'] = $call['id'] ?? '';
                if (!empty($this->state['queue']) && $this->state['queue']['phase'] === 'run') {
                    $res['job']['queued'] = true;
                }
                $this->state['job'] = $res['job'];
                continue;
            }
            if (!empty($res['navigate'])) {
                $this->state['navigate'] = $res['navigate'];
            }
            if (!empty($res['error']) && str_contains($res['error'], 'ask_user')) {
                // Это не сбой, а подсказка модели: пользователь увидит сам вопрос, а не служебный текст.
                $this->state['force_ask'] = true;
            } else if (!empty($res['error'])) {
                $this->ui(['kind' => 'error', 'text' => "$name: {$res['error']}"]);
            } else if (!empty($res['url']) && !in_array($name, ['get_course', 'find_courses', 'list_categories', 'search_sources'])) {
                // «Готово» только для созданного или изменённого; чтение структуры курса результатом не считается.
                $this->ui(['kind' => 'result', 'text' => 'Готово', 'url' => $res['url']]);
            }
            $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '',
                'content' => \core_text::substr(json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 6000)];
        }
        $this->save();
        if ($asked) {
            return $this->out('done');
        }
        $job = $this->state['job'];
        return $this->out($job && $job['status'] === 'await_approval' ? 'await' : 'running');
    }

    /**
     * Сообщение пользователя: в диалог, в замечания к плану или в указания для идущей задачи.
     */
    private function accept_user(string $text): bool {
        $files = $this->list_file('files.json');
        if ($text === '' && !$files) {
            return false;
        }
        if ($text === '') {
            $text = 'Прикрепляю файл.';
        }
        // Ответ на уточняющий вопрос продолжает исходный запрос: формат и прочее ищутся в обоих.
        $prev = end($this->state['ui']);
        $answer = $prev && $prev['kind'] === 'ask';
        $this->ui(['kind' => 'user', 'text' => $text, 'files' => array_column($files, 'name')]);
        $note = '';
        foreach ($files as $f) {
            $this->state['attachments'][] = $f + ['used' => false];
            $note .= "\n[Прикреплён файл «{$f['name']}», " . $f['chars'] . " знаков. Начало: " . $f['preview'] . ']';
        }
        $this->state['auto'] = 0;
        $this->state['request'] = $answer ? trim(($this->state['request'] ?? '') . "\n" . $text) : $text;
        $index = $this->index();
        if (($index['sessions'][$this->sid]['title'] ?? '') === 'Новый диалог') {
            $index['sessions'][$this->sid]['title'] = \core_text::substr(preg_replace('/\s+/u', ' ', $text), 0, 60);
            $this->write_index($index);
        }
        if (!empty($this->state['pending_call'])) {
            // Ответ на вопрос о формате: вызов выполнится кодом без нового решения модели.
            $fmt = self::wanted_format($text);
            if ($fmt) {
                $this->state['pending_call']['format'] = $fmt;
            } else {
                unset($this->state['pending_call']);
            }
        }
        $queue = $this->state['queue'] ?? null;
        if ($queue && $queue['phase'] === 'await') {
            if (preg_match('/^\W*(да|начать|начинай|начни|поехали|согласен|согласна|ок|окей|давай|делай|продолжай|верно|подходит|всё верно|go)\b/iu', $text)) {
                $this->state['queue']['phase'] = 'run';
                $this->state['messages'][] = ['role' => 'user', 'content' => $text];
                return true;
            }
            if (preg_match('/^\W*(отмен|не надо|стоп|хватит|не нужно)/iu', $text)) {
                unset($this->state['queue']);
                $this->ui(['kind' => 'progress', 'text' => 'Пакет материалов отменён']);
                $this->state['messages'][] = ['role' => 'user', 'content' => $text];
                $this->state['messages'][] = ['role' => 'assistant', 'content' => 'Хорошо, пакет отменён.'];
                return true;
            }
            if (preg_match('/^\W*изменить план\W*$/iu', $text)) {
                $this->state['messages'][] = ['role' => 'user', 'content' => $text];
                $this->state['messages'][] = ['role' => 'assistant', 'content' => 'Напишите, что изменить в плане.'];
                $this->ui(['kind' => 'assistant', 'text' => 'Напишите, что изменить в плане.']);
                return true;
            }
            // Любое другое сообщение - правка плана: строим его заново.
            $this->state['queue']['phase'] = 'plan';
            $this->state['queue']['notes'] = trim(($this->state['queue']['notes'] ?? '') . "\n" . $text);
        }
        $job = $this->state['job'];
        if ($job && $this->is_new_task($job, $text)) {
            // Не правка к текущему тексту, а другая задача: текущую закрываем, сообщение идёт агенту как обычный запрос.
            $this->ui(['kind' => 'progress', 'text' => 'Задача «' . ($job['plan']['title'] ?? $job['args']['topic'] ?? '')
                . '» отменена, перехожу к новой просьбе']);
            $this->finish_job(['cancelled' => true, 'note' => 'пользователь отказался от этого текста и попросил другое; '
                . 'уже опубликованные материалы остаются']);
            $this->state['messages'][] = ['role' => 'user', 'content' => $text . $note . $this->page_context()];
        } else if ($job && $job['status'] === 'await_approval') {
            $this->state['job'] = article::replan($job, $text);
            $this->ui(['kind' => 'progress', 'text' => 'Перестраиваю план с учётом замечаний']);
        } else if ($job) {
            // Задача уже идёт: указание учитывается в оставшихся разделах, без перезапуска.
            $this->state['job']['notes'][] = $text;
            unset($this->state['job']['paused']);
            $this->ui(['kind' => 'progress', 'text' => 'Учту это в оставшейся части работы']);
        } else {
            $this->state['messages'][] = ['role' => 'user', 'content' => $text . $note . $this->page_context()];
        }
        return true;
    }

    /**
     * «Стоп»: задача встаёт на паузу (написанное сохраняется), ответ модели в диалоге обрывается.
     */
    private function stopped(): array {
        @unlink("{$this->dir}/stop");
        if ($this->state['job']) {
            $this->state['job']['paused'] = true;
            $this->ui(['kind' => 'stopped', 'text' => 'Остановлено. Можно продолжить, отменить задачу или написать, что изменить.']);
            $this->save();
            return $this->out('paused');
        }
        $last = end($this->state['messages']);
        if ($last && $last['role'] !== 'assistant') {
            $this->state['messages'][] = ['role' => 'assistant', 'content' => '(остановлено пользователем)'];
        }
        $this->ui(['kind' => 'stopped', 'text' => 'Остановлено']);
        $this->save();
        return $this->out('done');
    }

    /** Ответ модели заканчивается вопросом пользователю (или просит его что-то выбрать). */
    const QUEUE_TASKS = ['plan', 'lecture', 'laboratory', 'quiz', 'assignment'];
    const QUEUE_TITLES = ['plan' => 'План курса', 'lecture' => 'Лекция', 'laboratory' => 'Лабораторная работа',
        'quiz' => 'Тест', 'assignment' => 'Практическое задание'];

    /** Пакет из конструктора: проверенная структура вместо текста, который модель могла бы понять по-своему. */
    private static function make_queue(array $in): ?array {
        $items = [];
        foreach ((array)($in['items'] ?? []) as $it) {
            $task = (string)($it['task'] ?? '');
            if (!in_array($task, self::QUEUE_TASKS, true)) {
                continue;
            }
            $items[] = ['task' => $task, 'amount' => max(1, min(100, (int)($it['amount'] ?? 1))),
                'format' => ($it['format'] ?? '') === 'docx' ? 'docx' : 'moodle', 'state' => 'todo', 'tries' => 0];
        }
        if (!$items) {
            return null;
        }
        // План курса первым: остальные материалы раскладываются по его разделам.
        usort($items, fn($a, $b) => array_search($a['task'], self::QUEUE_TASKS) <=> array_search($b['task'], self::QUEUE_TASKS));
        return ['phase' => 'plan', 'items' => $items, 'courseid' => (int)($in['courseid'] ?? 0),
            'topics' => \core_text::substr(trim((string)($in['topics'] ?? '')), 0, 4000),
            'section' => \core_text::substr(trim((string)($in['section'] ?? '')), 0, 200),
            'notes' => \core_text::substr(trim((string)($in['notes'] ?? '')), 0, 4000)];
    }

    /** Общий план пакета: модель пишет его без инструментов, вопрос «Начать?» задаёт код. */
    private function queue_plan(): array {
        $q = $this->state['queue'];
        $list = implode('; ', array_map(fn($i) => self::QUEUE_TITLES[$i['task']], $q['items']));
        llm::$label = 'Составляю общий план';
        try {
            $msg = llm::chat(array_merge([['role' => 'system', 'content' => $this->system_prompt()]], $this->state['messages'],
                [['role' => 'user', 'content' => "[Система] Покажи общий план пакета ($list). Для каждого материала 3-6 пунктов "
                    . 'содержания и параметры (объём, число вопросов или вариантов, формат). '
                    . (in_array('plan', array_column($q['items'], 'task')) ? 'План курса дай списком разделов с темами, занятиями с часами и контролем. ' : '')
                    . ($q['notes'] ? "Учти пожелания: {$q['notes']}. " : '')
                    . 'Только текст плана: ничего не создавай, инструменты не вызывай, вопросов в конце не задавай.']]),
                ['max_tokens' => 3000]);
        } catch (stopped_exception $e) {
            return $this->stopped();
        } catch (\Throwable $e) {
            $this->ui(['kind' => 'error', 'text' => $e->getMessage()]);
            $this->save();
            return $this->out('done');
        }
        $text = trim((string)($msg['content'] ?? '')) ?: 'План: ' . $list . '.';
        $this->state['messages'][] = ['role' => 'assistant', 'content' => $text];
        $this->ui(['kind' => 'assistant', 'text' => $text]);
        $this->ui(['kind' => 'ask', 'text' => 'Начать по этому плану? Материалы будут созданы по очереди, студентам ничего не откроется.',
            'options' => ['Начать', 'Изменить план', 'Отмена']]);
        $this->state['queue']['phase'] = 'await';
        $this->save();
        return $this->out('done');
    }

    /**
     * Следующий шаг пакета: проверяет результат предыдущего и готовит принудительный вызов одного инструмента.
     * Возвращает ['out' => ответ] когда пакет закончен, иначе описание вызова.
     */
    private function queue_next(): array {
        $q = &$this->state['queue'];
        foreach ($q['items'] as $k => &$it) {
            if ($it['state'] !== 'started') {
                continue;
            }
            // Модель не вызвала инструмент: после старта шага в истории ничего не добавилось.
            if (count($this->state['messages']) <= ($it['mark'] ?? 0)) {
                $it['state'] = $it['tries'] >= 3 ? 'failed' : 'todo';
                $it['error'] = 'модель не выполнила шаг';
                continue;
            }
            // Результат шага - последнее сообщение инструмента.
            $last = end($this->state['messages']);
            $res = ($last && $last['role'] === 'tool') ? (json_decode((string)$last['content'], true) ?: []) : [];
            if (!empty($res['error']) || !empty($res['cancelled'])) {
                $it['state'] = $it['tries'] >= 2 || !empty($res['cancelled']) ? 'failed' : 'todo';
                $it['error'] = (string)($res['error'] ?? 'отменено');
            } else {
                $it['state'] = 'done';
                $it['url'] = (string)($res['url'] ?? '');
            }
        }
        unset($it);
        $total = count($q['items']);
        foreach ($q['items'] as $k => &$it) {
            if ($it['state'] !== 'todo') {
                continue;
            }
            $it['state'] = 'started';
            $it['tries']++;
            $it['mark'] = count($this->state['messages']);
            $n = $k + 1;
            $title = self::QUEUE_TITLES[$it['task']];
            $course = $q['courseid'] ? ['courseid' => $q['courseid']] : [];
            $topics = $q['topics'] ? "Темы: {$q['topics']}." : '';
            $where = $q['section'] ? "Раздел: {$q['section']}." : 'Раздел выбери по плану курса и структуре курса (get_course не нужен, номера разделов из плана).';
            $notes = $q['notes'] ? "Пожелания: {$q['notes']}." : '';
            [$tool, $args, $what] = match ($it['task']) {
                'plan' => ['apply_course_plan', $course, 'Внеси согласованный план курса в курс: разделы с темами, занятиями с часами и контролем.'],
                'lecture' => $it['format'] === 'docx'
                    ? ['write_document', $course + ['doctype' => 'article'], "Лекция документом Word, около {$it['amount']} стр."]
                    : ['write_article', $course + ['size' => $it['amount'] <= 3 ? 'short' : ($it['amount'] <= 6 ? 'medium' : 'long')],
                        "Лекция страницей Moodle, около {$it['amount']} стр."],
                'laboratory' => ['write_document', $course + ['doctype' => 'lab', 'variants' => $it['amount']],
                    "Лабораторная работа документом Word, вариантов: {$it['amount']}."],
                'quiz' => ['add_quiz', $course, "Тест, вопросов ровно {$it['amount']}; у вопросов с выбором 4 варианта и один верный."],
                'assignment' => ['add_assignment', $course, "Практическое задание на {$it['amount']} ак. ч.: исходные данные, задача, результат, формат сдачи, критерии."],
            };
            unset($it);
            return ['tool' => $tool, 'args' => $args, 'label' => "Пакет: $title ($n из $total)",
                'instruction' => "[Система] Пакет материалов согласован, шаг $n из $total: $what $topics $where $notes "
                    . "Следуй согласованному плану выше. Вызови $tool сейчас."];
        }
        unset($it);
        // Всё сделано: итог собирает код, чтобы в нём были только подтверждённые результаты.
        $lines = [];
        foreach ($q['items'] as $it) {
            $title = self::QUEUE_TITLES[$it['task']];
            $lines[] = $it['state'] === 'done' ? "- $title: готово" . ($it['url'] ? " ({$it['url']})" : '')
                : "- $title: не получилось" . (!empty($it['error']) ? " ({$it['error']})" : '');
        }
        $text = "Пакет материалов готов:\n" . implode("\n", $lines) . "\nВсё скрыто от студентов, проверьте материалы в курсе.";
        unset($this->state['queue']);
        $this->state['messages'][] = ['role' => 'assistant', 'content' => $text];
        $this->ui(['kind' => 'assistant', 'text' => $text]);
        $this->save();
        return ['out' => $this->out('done')];
    }

    /** Пользователь выбрал формат: выполняем отложенный вызов статьи или документа. */
    private function run_pending_call(): array {
        $p = $this->state['pending_call'];
        unset($this->state['pending_call']);
        $name = $p['format'] === 'docx' ? 'write_document' : 'write_article';
        $args = $p['args'];
        if ($name === 'write_document') {
            $args += ['doctype' => 'article'];
        }
        $id = 'call_' . bin2hex(random_bytes(6));
        $this->state['messages'][] = ['role' => 'assistant', 'content' => '',
            'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE)]]]];
        $this->ui(['kind' => 'tool', 'name' => $name, 'text' => self::describe($name, $args)]);
        try {
            $res = tools::run($name, $args);
        } catch (\Throwable $e) {
            $res = ['error' => $e->getMessage()];
        }
        if (isset($res['job'])) {
            $res['job']['tool_call_id'] = $id;
            $this->state['job'] = $res['job'];
            $this->save();
            return $this->step();
        }
        $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => json_encode($res, JSON_UNESCAPED_UNICODE)];
        if (!empty($res['error'])) {
            $this->ui(['kind' => 'error', 'text' => "$name: {$res['error']}"]);
        }
        $this->save();
        return $this->out('running');
    }

    /** Текст обещает начать работу прямо сейчас. */
    private static function announces_action(string $text): bool {
        $tail = \core_text::substr(trim($text), -300);
        return (bool)preg_match('/(начинаю|приступаю|перехожу к|сейчас (создам|подготовлю|сделаю|напишу|добавлю)|'
            . 'займусь|запускаю|далее (создам|подготовлю))/iu', $tail);
    }

    private static function asks_question(string $text): bool {
        return (bool)preg_match('/\?(\s|$)|нужно знать|мне нужн[оа]|выберите|подтвердите|уточните,|какой (формат|вариант)|(^|[\s.!])(укажите|назовите|напишите,)\s/iu', $text);
    }

    private static function job_label(array $job): string {
        $n = count($job['plan']['sections'] ?? []);
        $i = (int)($job['idx'] ?? 0);
        return match ($job['status']) {
            'planning' => 'Составляю план',
            'writing' => 'Пишу раздел ' . ($i + 1) . " из $n: " . ($job['plan']['sections'][$i]['heading'] ?? ''),
            'checking' => 'Проверяю текст',
            'fixing' => 'Исправляю замечания проверки',
            'publishing' => 'Собираю и публикую',
            default => 'Работаю',
        };
    }

    /**
     * Этапы задачи и разделы с отметками для карточки прогресса.
     */
    private function progress(): ?array {
        $job = $this->state['job'];
        if (!$job) {
            return null;
        }
        $order = ['planning' => 0, 'await_approval' => 0, 'writing' => 1, 'checking' => 2, 'fixing' => 2, 'publishing' => 3, 'done' => 4];
        $cur = $order[$job['status']] ?? 0;
        $stages = [];
        foreach (['План', 'Разделы', 'Проверка', 'Публикация'] as $k => $name) {
            $stages[] = ['name' => $name, 'state' => $k < $cur ? 'done' : ($k === $cur ? 'active' : 'todo')];
        }
        $sections = [];
        foreach ($job['plan']['sections'] ?? [] as $k => $s) {
            $state = $cur > 1 ? 'done' : ($cur === 1 ? ($k < $job['idx'] ? 'done' : ($k === $job['idx'] ? 'active' : 'todo')) : 'todo');
            $sections[] = ['title' => $s['heading'], 'state' => $state];
        }
        return ['title' => $job['plan']['title'] ?? ($job['args']['topic'] ?? ''), 'label' => self::job_label($job),
            'format' => ($job['args']['format'] ?? '') === 'docx' ? 'Word' : 'страница Moodle',
            'stages' => $stages, 'sections' => $sections, 'paused' => !empty($job['paused']),
            'await' => $job['status'] === 'await_approval'];
    }

    /**
     * Формат, который пользователь назвал явно: 'docx', 'page' или null, если не назвал.
     */
    public static function wanted_format(string $text): ?string {
        $t = \core_text::strtolower($text);
        $w = '(?<!\p{L})';
        if (preg_match("/{$w}не\s+(в\s+)?(word|ворд|файл|docx)/u", $t)) {
            return 'page';
        }
        if (preg_match("/{$w}(word|ворд\p{L}*|docx|doc|файл\p{L}*|документ\p{L}*)(?!\p{L})/u", $t)) {
            return 'docx';
        }
        if (preg_match("/{$w}(страниц\p{L}*|в\s+(мудл\p{L}*|moodle)|на\s+сайт\p{L}*)/u", $t)) {
            return 'page';
        }
        return null;
    }

    /**
     * Сообщение, пришедшее во время задачи: правка к ней или просьба бросить её и сделать другое.
     * Раньше любое сообщение считалось правкой, и «хватит, сделай лабораторную» перестраивало план статьи.
     */
    private function is_new_task(array $job, string $text): bool {
        $title = $job['plan']['title'] ?? $job['args']['topic'] ?? '';
        $schema = ['type' => 'object', 'properties' => ['intent' => ['type' => 'string', 'enum' => ['edit', 'new_task']]],
            'required' => ['intent']];
        llm::$label = 'Разбираю сообщение';
        try {
            $out = llm::json([
                ['role' => 'system', 'content' => 'Агент пишет текст «' . $title . '» ('
                    . ($job['status'] === 'await_approval' ? 'план ждёт утверждения' : 'идёт написание') . '). '
                    . 'Пользователь прислал сообщение. Ответь intent=edit, если это замечание или пожелание к этому тексту '
                    . 'или его плану (что добавить, убрать, изменить, как писать). Ответь intent=new_task, если пользователь '
                    . 'просит прекратить этот текст, не продолжать его или сделать вместо него что-то другое '
                    . '(другой материал, тест, лабораторную, вопрос не про этот текст).'],
                ['role' => 'user', 'content' => $text],
            ], $schema, 50);
        } catch (\Throwable $e) {
            // Модель недоступна или стоп: по-старому считаем правкой, задача не теряется.
            return false;
        }
        return ($out['intent'] ?? '') === 'new_task';
    }

    private function finish_job(array $result): void {
        $job = $this->state['job'];
        $this->state['job'] = null;
        if (!empty($result['url'])) {
            $this->ui(['kind' => 'result', 'text' => $result['title'] ?? 'Готово', 'url' => $result['url']]);
        }
        $this->state['messages'][] = ['role' => 'tool', 'tool_call_id' => $job['tool_call_id'] ?? '',
            'content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    private function system_prompt(): string {
        global $USER;
        $page = $this->state['page'];
        $workflow = class_exists(platform_workflow::class) ? platform_workflow::prompt($page) : '';
        $profile = profiles::for_course((int)($page['courseid'] ?? 0));
        return $workflow . "Ты AI-агент внутри Moodle университета и работаешь от имени пользователя " . fullname($USER) . ". "
            . "Действуешь через инструменты, у них те же права, что у пользователя.\n"
            . "- Отвечай по-русски, коротко и по делу.\n"
            . "- id курсов, категорий и разделов бери из контекста страницы или из результатов инструментов, не выдумывай.\n"
            . "- Категорию для нового курса выбирай по list_categories; если подходящей нет или запрос неоднозначен, спроси.\n"
            . "- Формат решает пользователь: если в запросе есть Word, файл, docx или документ, любой текст (лекция, статья, "
            . "методичка, ТЗ на лабораторную) пиши через write_document. write_article - только когда просят страницу в Moodle "
            . "или формат не назван. add_page - для коротких готовых текстов.\n"
            . "- Если пользователь прикрепил файл и просит по нему лекцию, статью или ТЗ, сразу вызывай write_article или "
            . "write_document: файл система передаст сама как главный источник. Тему бери из запроса и начала файла.\n"
            . "- Прежде чем создавать материал, убедись, что ясно, куда его положить и в каком виде. Если пользователь не назвал "
            . "тему (раздел) курса, посмотри структуру через get_course и спроси, предложив названия разделов вариантами. "
            . "Если не сказано, нужен Word-файл или страница в Moodle, спроси и об этом. Не переспрашивай то, что уже сказано.\n"
            . "- Вопросы пользователю задавай только инструментом ask_user, не текстом ответа, и все сразу одним вызовом. "
            . "Варианты - готовые ответы, которые можно нажать (например «В тему „Основы Python“, Word»).\n"
            . "- План курса - это структура: разделы по темам, занятия с часами и контроль. Покажи его в ответе списком или "
            . "таблицей, после согласия внеси в курс одним вызовом apply_course_plan. Статьёй или Word план курса не оформляй.\n"
            . "- Перенести готовый элемент в другой раздел - move_module, а не новое описание раздела. Раздел, который "
            . "пользователь назвал по теме, ищи по названию в get_course.\n"
            . "- Не показывай пользователю служебные номера (id курса, section, cmid): называй курсы и темы по названиям.\n"
            . "- Тесты составляй по материалам курса и базе знаний (search_sources); в single 4 варианта и один верный.\n"
            . "- Новые курсы создаются скрытыми; не открывай их студентам без прямой просьбы.\n"
            . "- Искать и читать можно любые курсы, которые пользователь может открыть (find_courses, get_course). Создавать "
            . "и менять материалы - только в курсах с can_edit=true (пользователь редактор, в том числе вместе с другими "
            . "преподавателями). Если просят изменить курс без can_edit, объясни, что это чужой курс.\n"
            . "- Если просят ссылку на курс или материал, дай её из результата инструмента. Если просят открыть или перейти "
            . "(в том числе на только что созданный курс), вызови open_url: страница откроется после ответа.\n"
            . "- Если инструмент вернул ошибку системы (не ошибку в твоих аргументах), не повторяй его, а сообщи пользователю.\n"
            . "- В конце перечисли, что сделано, со ссылками. Описывай только то, что подтверждает результат инструмента "
            . "(например, число вариантов и вопросов бери из него), а не то, что просил пользователь.\n\n"
            . profiles::rules_text($profile);
    }

    /**
     * Что пользователь видит сейчас: передаётся с каждым сообщением.
     */
    private function page_context(): string {
        $p = $this->state['page'];
        if (!$p) {
            return '';
        }
        $out = "\n\n[Контекст страницы] {$p['title']} | {$p['url']}";
        if (!empty($p['courseid']) && $p['courseid'] != SITEID) {
            $out .= " | курс id={$p['courseid']}";
            if (!empty($p['coursename'])) {
                $out .= " «{$p['coursename']}»";
            }
        }
        if (!empty($p['cmid'])) {
            $out .= " | элемент cmid={$p['cmid']}";
        }
        if (!empty($p['text'])) {
            $out .= "\n[Текст на странице]\n" . \core_text::substr(trim($p['text']), 0, 1500);
        }
        return $out;
    }

    private static function describe(string $name, array $a): string {
        $q = fn($k) => isset($a[$k]) ? '«' . shorten_text((string)$a[$k], 80) . '»' : '';
        switch ($name) {
            case 'create_course':
                return 'Создаю курс ' . $q('fullname') . ', разделов: ' . count($a['sections'] ?? []);
            case 'write_article':
                return 'Готовлю статью ' . $q('topic');
            case 'write_document':
                return 'Готовлю документ Word ' . $q('topic');
            case 'add_quiz':
                return 'Создаю тест ' . $q('name') . ', вопросов: ' . count($a['questions'] ?? []);
            case 'add_page':
                return 'Добавляю страницу ' . $q('name');
            case 'add_assignment':
                return 'Создаю задание ' . $q('name');
            case 'move_module':
                return 'Переношу элемент в раздел ' . ($a['section'] ?? '');
            case 'apply_course_plan':
                return 'Вношу план в курс: разделов ' . count($a['sections'] ?? []);
            case 'update_section':
                return 'Обновляю раздел ' . ($a['section'] ?? '') . ' ' . $q('name');
            case 'search_sources':
                return 'Ищу в базе знаний ' . $q('query');
            case 'get_course':
                return 'Смотрю структуру курса ' . ($a['courseid'] ?? '');
            case 'find_courses':
                return 'Ищу курсы ' . $q('query');
            case 'list_categories':
                return 'Смотрю категории курсов';
            case 'open_url':
                return 'Открою страницу ' . ($a['url'] ?? '');
        }
        return $name;
    }

    private function ui(array $event): void {
        $event['time'] = time();
        $this->state['ui'][] = $event;
        $this->state['ui'] = array_slice($this->state['ui'], -200);
        $this->events[] = $event;
    }

    /**
     * Старые ходы отбрасываются целиком, начиная с сообщения пользователя, чтобы не оборвать пару
     * «вызов инструмента - результат».
     */
    private function trim_history(): void {
        $m = $this->state['messages'];
        // Последний запрос пользователя и всё после него остаются, даже если это длиннее лимита:
        // раньше длинная цепочка вызовов выбрасывала и сам запрос, и модель теряла задачу.
        $lastuser = 0;
        foreach ($m as $i => $msg) {
            if ($msg['role'] === 'user') {
                $lastuser = $i;
            }
        }
        while (count($m) > self::MAX_MESSAGES && $lastuser > 0) {
            array_shift($m);
            $lastuser--;
            while ($m && $m[0]['role'] !== 'user' && $lastuser > 0) {
                array_shift($m);
                $lastuser--;
            }
        }
        $this->state['messages'] = $m;
    }

    /**
     * ask_user для принудительного вопроса: варианты обязательны, иначе GigaChat присылает вопрос без кнопок.
     */
    private static function ask_tool(): array {
        $ask = array_values(array_filter(tools::definitions(), fn($t) => $t['function']['name'] === 'ask_user'));
        $ask[0]['function']['parameters']['required'] = ['question', 'options'];
        $ask[0]['function']['parameters']['properties']->options['minItems'] = 2;
        return $ask;
    }

    /** Аргументы вызова в одном виде, чтобы сравнивать повторы. */
    private static function canon_args(string $json): string {
        $a = json_decode($json, true);
        if (!is_array($a)) {
            return trim($json);
        }
        ksort($a);
        return json_encode($a, JSON_UNESCAPED_UNICODE);
    }

    private function save(): void {
        file_put_contents($this->file, json_encode($this->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        $index = $this->index();
        if (isset($index['sessions'][$this->sid])) {
            $index['sessions'][$this->sid]['updated'] = time();
            $this->write_index($index);
        }
    }

    private function out(string $status, bool $full = false): array {
        $job = $this->state['job'];
        $out = [
            'status' => $status,
            'events' => $full ? $this->state['ui'] : $this->events,
            'job' => $job ? ['status' => $job['status'], 'plan' => $job['plan']] : null,
            'progress' => $this->progress(),
            'session' => $this->sid,
            'title' => $this->index()['sessions'][$this->sid]['title'] ?? '',
        ];
        if ($status === 'done' && $this->state['navigate']) {
            $out['navigate'] = $this->state['navigate'];
            $this->state['navigate'] = null;
            $this->save();
        }
        return $out;
    }
}
