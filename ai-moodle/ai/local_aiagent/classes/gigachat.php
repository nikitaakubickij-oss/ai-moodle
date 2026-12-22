<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * Провайдер GigaChat (Сбер).
 *
 * Агент говорит в формате OpenAI (tools, tool_calls, role=tool), здесь он переводится в формат GigaChat:
 * functions/function_call, аргументы объектом, один вызов функции за ход, результат с role=function.
 * JSON-схему ответа GigaChat не поддерживает (response_format молча игнорируется), поэтому схема
 * отдаётся как единственная функция out, вызов которой обязателен.
 *
 * Сертификаты серверов GigaChat выданы НУЦ Минцифры, поэтому проверка идёт по certs/russian_trusted_ca_bundle.pem.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gigachat {

    const OAUTH_URL = 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth';
    const API_URL = 'https://gigachat.devices.sberbank.ru/api/v1';

    /**
     * Запрос chat/completions. Принимает и возвращает сообщения в формате OpenAI, как llm::chat.
     */
    public static function chat(array $messages, array $opts = []): array {
        $cfg = get_config('local_aiagent');
        $body = [
            'model' => $cfg->gigachat_model ?: 'GigaChat-2-Max',
            'messages' => self::convert_messages($messages),
            'max_tokens' => $opts['max_tokens'] ?? 2048,
        ];
        $schema = !empty($opts['schema']);
        if ($schema) {
            $body['functions'] = [[
                'name' => 'out',
                'description' => 'Верни результат строго в этой структуре.',
                'parameters' => self::clean_schema($opts['schema']),
            ]];
            $body['function_call'] = ['name' => 'out'];
            // Структурированный ответ: меньше случайности.
            $body['temperature'] = 0.3;
        } else {
            if (!empty($opts['tools'])) {
                $body['functions'] = array_map(fn($t) => self::convert_function($t['function']), $opts['tools']);
                $choice = $opts['tool_choice'] ?? 'auto';
                // Модель повторила вызов, на который уже есть результат: дальше она будет крутить его по кругу.
                // Убираем эту функцию на текущий ход, остальные доступны, чтобы задача шла дальше.
                $last = end($messages);
                if ($choice === 'auto' && ($last['role'] ?? '') === 'tool' && str_contains((string)$last['content'], '"repeat":true')) {
                    // Все функции, на которых модель застревала с начала запроса, а не только последняя:
                    // иначе она чередует две заблокированные.
                    $repeated = [];
                    foreach (array_reverse($messages) as $m) {
                        if (($m['role'] ?? '') === 'user') {
                            break;
                        }
                        if (($m['role'] ?? '') === 'tool' && str_contains((string)$m['content'], '"repeat":true')) {
                            $repeated[$m['tool_call_id'] ?? ''] = true;
                        }
                    }
                    $stuck = [];
                    foreach ($messages as $m) {
                        foreach ($m['tool_calls'] ?? [] as $c) {
                            if (isset($repeated[$c['id'] ?? ''])) {
                                $stuck[$c['function']['name'] ?? ''] = true;
                            }
                        }
                    }
                    $body['functions'] = array_values(array_filter($body['functions'], fn($f) => !isset($stuck[$f['name']])));
                    if (!$body['functions']) {
                        unset($body['functions']);
                        $choice = 'none';
                    }
                }
                if ($choice === 'required' && count($body['functions']) === 1) {
                    $body['function_call'] = ['name' => $body['functions'][0]['name']];
                } else if ($choice === 'none') {
                    $body['function_call'] = 'none';
                } else {
                    // У GigaChat нет «обязательно любую функцию»: при нескольких функциях остаётся auto.
                    $body['function_call'] = 'auto';
                }
            }
            // В режиме агента ниже случайность: меньше выдуманных значений в аргументах.
            $body['temperature'] = !empty($opts['tools']) ? 0.3 : 0.7;
        }

        $msg = self::request('/chat/completions', $body);
        // При явно заданной функции GigaChat иногда всё равно отвечает текстом: одна повторная попытка.
        if (is_array($body['function_call'] ?? null) && empty($msg['tool_calls'])) {
            $msg = self::request('/chat/completions', $body);
        }
        if ($schema) {
            if (empty($msg['tool_calls'][0])) {
                throw new \moodle_exception('llmerror', 'local_aiagent', '', 'GigaChat не вернул структурированный ответ');
            }
            $msg['content'] = $msg['tool_calls'][0]['function']['arguments'];
            unset($msg['tool_calls']);
        }
        return $msg;
    }

    /**
     * Потоковый запрос с токеном. 401 (токен отозван раньше срока) - новый токен и повтор,
     * 429 (лимит параллельных запросов) - пауза и повтор.
     */
    private static function request(string $path, array $body): array {
        $cainfo = self::cainfo();
        for ($attempt = 0; ; $attempt++) {
            $headers = ['Authorization: Bearer ' . self::token($attempt > 0)];
            try {
                return llm::stream(self::API_URL . $path, $body, 900, $headers, $cainfo);
            } catch (\moodle_exception $e) {
                $text = (string)$e->a;
                if ($attempt < 1 && str_starts_with($text, 'HTTP 401')) {
                    continue;
                }
                if ($attempt < 4 && str_starts_with($text, 'HTTP 429')) {
                    sleep(2 + 3 * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    /**
     * Токен доступа живёт 30 минут. Хранится в moodledata, обновляется за минуту до истечения.
     */
    public static function token(bool $force = false): string {
        global $CFG;
        $cfg = get_config('local_aiagent');
        $key = trim((string)($cfg->gigachat_authkey ?? ''));
        if ($key === '') {
            throw new \moodle_exception('llmerror', 'local_aiagent', '', 'не задан ключ авторизации GigaChat');
        }
        $scope = $cfg->gigachat_scope ?: 'GIGACHAT_API_PERS';
        $dir = $CFG->dataroot . '/local_aiagent';
        check_dir_exists($dir);
        $file = $dir . '/gigachat-token.json';
        // По хешу ключа и scope видно, что токен выдан на текущие настройки, а не на прежний ключ.
        $id = hash('sha256', $key . '|' . $scope);

        $fp = fopen($file . '.lock', 'c');
        flock($fp, LOCK_EX);
        try {
            $saved = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
            if (!$force && is_array($saved) && ($saved['id'] ?? '') === $id
                    && ($saved['expires_at'] ?? 0) / 1000 > time() + 60) {
                return $saved['access_token'];
            }
            $ch = curl_init(self::OAUTH_URL);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['scope' => $scope]),
                CURLOPT_HTTPHEADER => [
                    'Authorization: Basic ' . $key,
                    'RqUID: ' . \core\uuid::generate(),
                    'Content-Type: application/x-www-form-urlencoded',
                    'Accept: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_CAINFO => self::cainfo(),
                CURLOPT_PROXY => '',
            ]);
            $resp = curl_exec($ch);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $data = is_string($resp) ? json_decode($resp, true) : null;
            if ($errno || $code != 200 || empty($data['access_token'])) {
                $err = $errno ? $error : "HTTP $code " . \core_text::substr((string)$resp, 0, 300);
                throw new \moodle_exception('llmerror', 'local_aiagent', '', 'авторизация GigaChat: ' . $err);
            }
            $saved = ['id' => $id, 'access_token' => $data['access_token'], 'expires_at' => (int)$data['expires_at']];
            file_put_contents($file, json_encode($saved), LOCK_EX);
            @chmod($file, 0600);
            return $data['access_token'];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private static function cainfo(): string {
        return __DIR__ . '/../certs/russian_trusted_ca_bundle.pem';
    }

    /**
     * Сообщения OpenAI -> GigaChat.
     *
     * Ход ассистента с несколькими tool_calls раскладывается на пары «вызов - результат», потому что
     * GigaChat принимает один function_call на сообщение. Системное сообщение у GigaChat только первое,
     * остальные идут пользовательскими с пометкой.
     */
    public static function convert_messages(array $messages): array {
        $results = [];
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'tool') {
                $results[$m['tool_call_id'] ?? ''] = (string)($m['content'] ?? '');
            }
        }
        $out = [];
        foreach ($messages as $i => $m) {
            $role = $m['role'] ?? 'user';
            $content = is_string($m['content'] ?? null) ? $m['content'] : json_encode($m['content'] ?? '', JSON_UNESCAPED_UNICODE);
            if ($role === 'tool') {
                // Результаты уже стоят после своих вызовов.
                continue;
            }
            if ($role === 'system') {
                $out[] = $out ? ['role' => 'user', 'content' => "[Система] $content"] : ['role' => 'system', 'content' => $content];
                continue;
            }
            if ($role === 'assistant' && !empty($m['tool_calls'])) {
                foreach (array_values($m['tool_calls']) as $n => $call) {
                    $name = $call['function']['name'] ?? '';
                    $args = json_decode($call['function']['arguments'] ?? '{}');
                    $a = ['role' => 'assistant', 'content' => $n === 0 ? $content : '',
                        'function_call' => ['name' => $name, 'arguments' => is_object($args) ? $args : new \stdClass()]];
                    if (!empty($call['functions_state_id'])) {
                        $a['functions_state_id'] = $call['functions_state_id'];
                    }
                    $out[] = $a;
                    $res = $results[$call['id'] ?? ''] ?? '{"skipped":true}';
                    // Результат функции у GigaChat обязан быть JSON-объектом.
                    if (!is_object(json_decode($res))) {
                        $res = json_encode(['result' => $res], JSON_UNESCAPED_UNICODE);
                    }
                    $out[] = ['role' => 'function', 'name' => $name, 'content' => $res];
                }
                continue;
            }
            $out[] = ['role' => $role === 'assistant' ? 'assistant' : 'user', 'content' => $content];
        }
        return $out;
    }

    private static function convert_function(array $f): array {
        return [
            'name' => $f['name'],
            'description' => $f['description'] ?? '',
            'parameters' => self::clean_schema($f['parameters'] ?? ['type' => 'object', 'properties' => new \stdClass()]),
        ];
    }

    /**
     * Приводит JSON-схему к тому, что принимает GigaChat: объединение типов ["number","string"]
     * заменяется первым типом, пустой список свойств кодируется объектом, а не массивом.
     */
    public static function clean_schema($s) {
        if (is_object($s)) {
            $s = (array)$s;
            if (!$s) {
                return new \stdClass();
            }
        }
        if (!is_array($s)) {
            return $s;
        }
        if (isset($s['type']) && is_array($s['type'])) {
            $types = array_values(array_filter($s['type'], fn($t) => $t !== 'null'));
            $s['type'] = $types[0] ?? 'string';
        }
        foreach ($s as $k => $v) {
            if ($k === 'properties') {
                $props = [];
                foreach ((array)$v as $pk => $pv) {
                    $props[$pk] = self::clean_schema($pv);
                }
                $s[$k] = $props ? $props : new \stdClass();
            } else if (in_array($k, ['items', 'additionalProperties'], true) && (is_array($v) || is_object($v))) {
                $s[$k] = self::clean_schema($v);
            } else if (in_array($k, ['anyOf', 'oneOf', 'allOf'], true) && is_array($v)) {
                $s[$k] = array_map([self::class, 'clean_schema'], $v);
            }
        }
        return $s;
    }
}
