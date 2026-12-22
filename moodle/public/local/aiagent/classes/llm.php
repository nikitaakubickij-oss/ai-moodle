<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/filelib.php');

/**
 * Клиент OpenAI-совместимого сервера (llama-server, vLLM), GigaChat и эмбеддингов Ollama.
 * Провайдер выбирается настройкой provider: local или gigachat.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class llm {

    /** @var string|null куда писать текст, который модель генерирует прямо сейчас (панель показывает его вживую) */
    public static ?string $livefile = null;
    /** @var string|null файл-флаг «Стоп»: если он появился, генерация обрывается */
    public static ?string $stopfile = null;
    /** @var string что агент сейчас делает, для живой карточки в панели */
    public static string $label = '';

    /**
     * Один запрос chat/completions.
     *
     * Опции: think (bool) включает размышления Qwen3.5, tools - список инструментов,
     * schema - JSON-схема ответа (размышления при ней не работают, сервер сразу ограничивает вывод),
     * max_tokens.
     *
     * @return array message: content, reasoning_content, tool_calls
     */
    public static function chat(array $messages, array $opts = []): array {
        $cfg = get_config('local_aiagent');
        if (self::provider() === 'gigachat') {
            return gigachat::chat($messages, $opts);
        }
        $think = !empty($opts['think']);
        // Рекомендованные параметры Qwen3.5 для режимов с размышлениями и без.
        $body = [
            'model' => $cfg->model,
            'messages' => $messages,
            'temperature' => $think ? 0.6 : 0.7,
            'top_p' => $think ? 0.95 : 0.8,
            'max_tokens' => $opts['max_tokens'] ?? 2048,
            // vLLM и llama-server берут переключатель из chat_template_kwargs, strata - из поля верхнего уровня.
            'chat_template_kwargs' => ['enable_thinking' => $think],
            'enable_thinking' => $think,
        ];
        if (!empty($opts['tools'])) {
            $body['tools'] = $opts['tools'];
            if (!empty($opts['tool_choice'])) {
                $body['tool_choice'] = $opts['tool_choice'];
            }
        }
        if (!empty($opts['schema'])) {
            $body['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'out', 'schema' => $opts['schema'], 'strict' => true],
            ];
        }
        if (self::$livefile) {
            return self::stream(rtrim($cfg->endpoint, '/') . '/chat/completions', $body, 900);
        }
        $data = self::post(rtrim($cfg->endpoint, '/') . '/chat/completions', $body, 900);
        if (empty($data['choices'][0]['message'])) {
            throw new \moodle_exception('llmerror', 'local_aiagent', '', 'пустой ответ');
        }
        return $data['choices'][0]['message'];
    }

    /**
     * Доступные провайдеры: локальный есть всегда, GigaChat - если задан ключ.
     *
     * @return array id => подпись для переключателя в панели
     */
    public static function providers(): array {
        $cfg = get_config('local_aiagent');
        $list = ['local' => ($cfg->model ?? '') !== '' ? $cfg->model . ' (локально)' : 'Локальная модель'];
        if (trim((string)($cfg->gigachat_authkey ?? '')) !== '') {
            $list['gigachat'] = $cfg->gigachat_model ?: 'GigaChat';
        }
        return $list;
    }

    /**
     * Провайдер текущего пользователя: его выбор в панели, если он ещё доступен, иначе провайдер сайта.
     */
    public static function provider(): string {
        $list = self::providers();
        $mine = isloggedin() ? get_user_preferences('local_aiagent_provider', '') : '';
        if ($mine !== '' && isset($list[$mine])) {
            return $mine;
        }
        $site = get_config('local_aiagent', 'provider') ?: 'local';
        return isset($list[$site]) ? $site : 'local';
    }

    /**
     * Запрос с JSON-схемой, возвращает разобранный объект.
     */
    public static function json(array $messages, array $schema, int $maxtokens = 4096): array {
        $msg = self::chat($messages, ['schema' => $schema, 'max_tokens' => $maxtokens]);
        $text = trim($msg['content'] ?? '');
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', $text);
        $out = json_decode($text, true);
        if (!is_array($out)) {
            throw new \moodle_exception('llmerror', 'local_aiagent', '', 'ответ не JSON (обрезан по max_tokens?)');
        }
        return $out;
    }

    /**
     * Эмбеддинги через Ollama /api/embed. Null, если сервис не настроен или недоступен.
     *
     * @param string[] $texts
     * @return array|null список векторов
     */
    public static function embed(array $texts): ?array {
        $cfg = get_config('local_aiagent');
        if (empty($cfg->embedendpoint) || !$texts) {
            return null;
        }
        try {
            $data = self::post(rtrim($cfg->embedendpoint, '/') . '/api/embed',
                // Эмбеддинги считаются на процессоре: видеопамять целиком нужна основной модели, иначе её буферы
                // уходят в оперативку и генерация падает вдвое.
                ['model' => $cfg->embedmodel, 'input' => array_values($texts), 'options' => ['num_gpu' => 0]], 120);
        } catch (\moodle_exception $e) {
            debugging('local_aiagent embed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
        return $data['embeddings'] ?? null;
    }

    /**
     * Потоковый запрос: куски ответа собираются в обычное сообщение, по ходу текст пишется в livefile,
     * а флаг stopfile обрывает генерацию (llama-server прекращает работу, когда соединение закрыто).
     * Понимает и вызов функции в формате GigaChat (delta.function_call), переводя его в tool_calls.
     *
     * @param string[] $headers дополнительные заголовки (авторизация)
     * @param string|null $cainfo свой файл корневых сертификатов
     */
    public static function stream(string $url, array $body, int $timeout, array $headers = [],
            ?string $cainfo = null): array {
        $body['stream'] = true;
        $msg = ['content' => '', 'reasoning_content' => '', 'tool_calls' => []];
        $buf = '';
        $raw = '';
        $last = 0.0;
        $stopped = false;
        $started = time();
        self::live($msg, $started);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROXY => '',
            // Колбэк записи вызывается только на новых данных; пока модель обрабатывает промпт, стоп ловит прогресс.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => function() use (&$stopped) {
                if (self::$stopfile && file_exists(self::$stopfile)) {
                    $stopped = true;
                    return 1;
                }
                return 0;
            },
            CURLOPT_WRITEFUNCTION => function($ch, $data) use (&$buf, &$raw, &$msg, &$last, $started) {
                if (strlen($raw) < 2000) {
                    $raw .= $data;
                }
                $buf .= $data;
                while (($p = strpos($buf, "\n")) !== false) {
                    $line = trim(substr($buf, 0, $p));
                    $buf = substr($buf, $p + 1);
                    if (!str_starts_with($line, 'data:') || ($json = trim(substr($line, 5))) === '[DONE]') {
                        continue;
                    }
                    $delta = json_decode($json, true)['choices'][0]['delta'] ?? [];
                    foreach (['content', 'reasoning_content'] as $k) {
                        if (isset($delta[$k])) {
                            $msg[$k] .= $delta[$k];
                        }
                    }
                    if (!empty($delta['function_call']['name'])) {
                        $args = $delta['function_call']['arguments'] ?? [];
                        $msg['tool_calls'][] = ['id' => 'call_' . bin2hex(random_bytes(6)), 'type' => 'function',
                            'function' => ['name' => $delta['function_call']['name'], 'arguments' => is_string($args)
                                ? $args : json_encode($args ?: new \stdClass(), JSON_UNESCAPED_UNICODE)],
                            // GigaChat связывает вызов и его результат по этому id, его надо вернуть в истории.
                            'functions_state_id' => (string)($delta['functions_state_id'] ?? '')];
                    }
                    foreach ($delta['tool_calls'] ?? [] as $tc) {
                        $i = $tc['index'] ?? 0;
                        $msg['tool_calls'][$i] = $msg['tool_calls'][$i] ?? ['id' => '', 'type' => 'function',
                            'function' => ['name' => '', 'arguments' => '']];
                        if (!empty($tc['id'])) {
                            $msg['tool_calls'][$i]['id'] = $tc['id'];
                        }
                        $msg['tool_calls'][$i]['function']['name'] .= $tc['function']['name'] ?? '';
                        $msg['tool_calls'][$i]['function']['arguments'] .= $tc['function']['arguments'] ?? '';
                    }
                }
                if (microtime(true) - $last > 0.7) {
                    self::live($msg, $started);
                    $last = microtime(true);
                }
                return strlen($data);
            },
        ]);
        if ($cainfo) {
            curl_setopt($ch, CURLOPT_CAINFO, $cainfo);
        }
        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($stopped) {
            throw new stopped_exception();
        }
        if ($errno || $code != 200) {
            throw new \moodle_exception('llmerror', 'local_aiagent', '', $errno ? $error : "HTTP $code " . \core_text::substr($raw, 0, 300));
        }
        $msg['tool_calls'] = array_values($msg['tool_calls']);
        if (!$msg['tool_calls']) {
            unset($msg['tool_calls']);
        }
        return $msg;
    }

    /**
     * Живая карточка для панели: что делается и хвост текста. JSON из схемы показываем как текст, без разметки.
     */
    private static function live(array $msg, int $started): void {
        if (!self::$livefile) {
            return;
        }
        $writing = $msg['content'] !== '' || !empty($msg['tool_calls']);
        $text = $writing ? $msg['content'] : $msg['reasoning_content'];
        // Разделы приходят абзацами {"kind":"p","text":"…","chunks":[…]}: показываем только тексты,
        // иначе от служебных полей в просмотре оставались строки «p» и запятые.
        if ($writing && str_starts_with(ltrim($text), '{')
                && preg_match_all('/"text"\s*:\s*"((?:[^"\\\\]|\\\\.)*)/u', $text, $m)) {
            $text = implode("\n", array_map(function($s) {
                return json_decode('"' . preg_replace('/\\\\(u[0-9a-fA-F]{0,3})?$/', '', $s) . '"') ?? stripslashes($s);
            }, $m[1]));
        } else if ($writing && str_starts_with(ltrim($text), '{')) {
            $text = preg_replace('/"[a-z_]+"\s*:\s*/', '', $text);
            $text = str_replace(['\\n', '\\"'], ["\n", '"'], $text);
            $text = preg_replace('/[{}\[\]]|",\s*"|^\s*"|"\s*,?\s*$/m', "\n", $text);
            $text = preg_replace("/\n\s*\n+/", "\n", $text);
        }
        $data = ['label' => self::$label, 'phase' => $writing ? 'writing' : 'thinking', 'started' => $started,
            'chars' => \core_text::strlen($msg['content']) + \core_text::strlen($msg['reasoning_content']),
            'text' => \core_text::substr(trim($text), -1500)];
        @file_put_contents(self::$livefile, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private static function post(string $url, array $body, int $timeout): array {
        // Модель живёт на хосте во внутренней сети, а Moodle по умолчанию блокирует частные адреса.
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader(['Content-Type: application/json']);
        $resp = $curl->post($url, json_encode($body, JSON_UNESCAPED_UNICODE), [
            'CURLOPT_TIMEOUT' => $timeout,
            'CURLOPT_CONNECTTIMEOUT' => $timeout > 200 ? 10 : 3,
            'CURLOPT_PROXY' => '',
        ]);
        $info = $curl->get_info();
        if ($curl->get_errno() || ($info['http_code'] ?? 0) != 200) {
            $err = $curl->error ?: ('HTTP ' . ($info['http_code'] ?? '?') . ' ' . \core_text::substr((string)$resp, 0, 300));
            throw new \moodle_exception('llmerror', 'local_aiagent', '', $err);
        }
        $data = json_decode($resp, true);
        if (!is_array($data)) {
            throw new \moodle_exception('llmerror', 'local_aiagent', '', 'ответ сервера не JSON');
        }
        return $data;
    }
}
