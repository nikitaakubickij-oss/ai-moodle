<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'AI agent';
$string['aiagent:use'] = 'Use the AI agent panel';
$string['aiagent:managekb'] = 'Manage the AI agent knowledge base';
$string['endpoint'] = 'LLM endpoint (OpenAI-compatible)';
$string['endpoint_desc'] = 'Base URL including /v1.';
$string['model'] = 'Model';
$string['embedendpoint'] = 'Embeddings endpoint (Ollama)';
$string['embedendpoint_desc'] = 'Empty disables vector search, keyword search is used instead.';
$string['embedmodel'] = 'Embeddings model';
$string['profiles'] = 'Discipline profiles (JSON)';
$string['profiles_desc'] = 'Matched against the course category path and course name.';
$string['kb'] = 'AI agent knowledge base';
$string['llmerror'] = 'LLM request failed: {$a}';
$string['privacy:metadata'] = 'Conversation state is stored in moodledata per user and removed on reset.';
$string['citation'] = 'Bibliographic record';
$string['citation_help'] = 'Ready GOST R 7.0.100-2018 record, e.g.: Anisimov, E. V. Peter the Great\'s time of reforms. Saint Petersburg : Lenizdat, 1989. 444 p.';

$string['platform'] = 'AI course constructor';
$string['provider'] = 'Model provider';
$string['provider_desc'] = 'What generates agent responses. Knowledge base embeddings always use Ollama.';
$string['provider_local'] = 'Local model (OpenAI-compatible server)';
$string['provider_gigachat'] = 'GigaChat (Sber)';
$string['gigachat_heading_desc'] = 'Used when the GigaChat provider is selected.';
$string['gigachat_authkey'] = 'GigaChat authorization key';
$string['gigachat_authkey_desc'] = 'Authorization key from developers.sber.ru (Base64 of Client ID and Client Secret).';
$string['gigachat_scope'] = 'API scope';
$string['gigachat_model'] = 'GigaChat model';
$string['gigachat_model_desc'] = 'For example GigaChat-2, GigaChat-2-Pro, GigaChat-2-Max.';
