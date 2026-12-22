<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'AI-агент';
$string['aiagent:use'] = 'Пользоваться панелью AI-агента';
$string['aiagent:managekb'] = 'Управлять базой знаний AI-агента';
$string['endpoint'] = 'Адрес LLM (OpenAI-совместимый)';
$string['endpoint_desc'] = 'Базовый адрес вместе с /v1.';
$string['model'] = 'Модель';
$string['embedendpoint'] = 'Адрес эмбеддингов (Ollama)';
$string['embedendpoint_desc'] = 'Если пусто, векторный поиск отключён и используется поиск по словам.';
$string['embedmodel'] = 'Модель эмбеддингов';
$string['profiles'] = 'Профили направлений (JSON)';
$string['profiles_desc'] = 'Подбираются по пути категории курса и названию курса.';
$string['kb'] = 'База знаний AI-агента';
$string['llmerror'] = 'Ошибка запроса к LLM: {$a}';
$string['privacy:metadata'] = 'Состояние диалога хранится в moodledata отдельно для каждого пользователя и удаляется при сбросе.';
$string['citation'] = 'Библиографическая запись';
$string['citation_help'] = 'Готовая запись по ГОСТ Р 7.0.100-2018, например: Анисимов, Е. В. Время петровских реформ / Е. В. Анисимов. – Ленинград : Лениздат, 1989. – 444 с.';

$string['platform'] = 'Конструктор учебных курсов';
$string['provider'] = 'Провайдер модели';
$string['provider_desc'] = 'Чем агент генерирует ответы. Эмбеддинги базы знаний в любом случае идут в Ollama.';
$string['provider_local'] = 'Локальная модель (OpenAI-совместимый сервер)';
$string['provider_gigachat'] = 'GigaChat (Сбер)';
$string['gigachat_heading_desc'] = 'Используется, если выбран провайдер GigaChat.';
$string['gigachat_authkey'] = 'Ключ авторизации GigaChat';
$string['gigachat_authkey_desc'] = 'Authorization key из личного кабинета developers.sber.ru (Base64 от Client ID и Client Secret).';
$string['gigachat_scope'] = 'Версия API (scope)';
$string['gigachat_model'] = 'Модель GigaChat';
$string['gigachat_model_desc'] = 'Например GigaChat-2, GigaChat-2-Pro, GigaChat-2-Max.';
