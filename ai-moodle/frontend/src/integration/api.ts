export interface AgentConfig {
  canconfigure?: boolean; endpoint: string; upload: string; api: string; base: string; wwwroot: string;
  username: string; courseid: number; coursename: string;
  providers?: Record<string, string>; provider?: string;
}
interface Bridge { prepare: (prompt: string, file?: File) => Promise<void>; send?: (prompt: string, file?: File, tasks?: unknown) => Promise<void> }
declare global { interface Window { LOCAL_AIAGENT_BRIDGE?: Bridge; LOCAL_AIAGENT?: AgentConfig } }

export const config = window.LOCAL_AIAGENT;

export interface Course { id: number; name: string; visible: boolean; url: string; editurl: string; backupurl: string }
export interface Category { id: number; name: string }

async function parse<T>(response: Response): Promise<T> {
  const text = await response.text();
  let data: unknown = null;
  try { data = text ? JSON.parse(text) : null; } catch { throw new Error(`Moodle ответил не JSON (HTTP ${response.status})`); }
  const obj = data as {error?: string; message?: string; exception?: string} | null;
  if (!response.ok || (obj && typeof obj === 'object' && (obj.error || obj.exception))) {
    throw new Error(obj?.error || obj?.message || `Ошибка Moodle: HTTP ${response.status}`);
  }
  return data as T;
}

function need(): AgentConfig {
  if (!config) throw new Error('Откройте конструктор через Moodle: без входа агент недоступен.');
  return config;
}

export async function api<T>(action: string, body?: unknown): Promise<T> {
  const c = need();
  const response = await fetch(`${c.api}&action=${action}`, {
    credentials: 'same-origin', method: body === undefined ? 'GET' : 'POST',
    headers: {'Content-Type': 'application/json'}, body: body === undefined ? undefined : JSON.stringify(body),
  });
  return parse<T>(response);
}

/** Загрузка файла на сервер (разбор РПД). */
export async function apiUpload<T>(action: string, file: File, params: Record<string, string> = {}): Promise<T> {
  const c = need();
  const form = new FormData();
  form.append('file', file);
  const query = Object.entries(params).map(([k, v]) => `&${k}=${encodeURIComponent(v)}`).join('');
  return parse<T>(await fetch(`${c.api}&action=${action}${query}`, {credentials: 'same-origin', method: 'POST', body: form}));
}

/** Смена модели у пользователя: то же действие, что у переключателя в окне агента. */
export async function setProvider(provider: string): Promise<string> {
  const c = need();
  const response = await fetch(c.endpoint, {
    method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({action: 'provider', provider, page: {courseid: c.courseid}}),
  });
  const data = await parse<{provider: string}>(response);
  c.provider = data.provider;
  const select = document.querySelector<HTMLSelectElement>('#aiagent-model');
  if (select) select.value = data.provider;
  return data.provider;
}

async function bridge(): Promise<Bridge> {
  for (let n = 0; n < 100 && !window.LOCAL_AIAGENT_BRIDGE; n++) await new Promise(resolve => setTimeout(resolve, 100));
  if (!window.LOCAL_AIAGENT_BRIDGE) throw new Error('Окно агента не загрузилось. Обновите страницу.');
  return window.LOCAL_AIAGENT_BRIDGE;
}

/** Отправить задачу агенту сразу: сообщение появится в чате от имени пользователя. */
export async function sendToAgent(prompt: string, file?: File, tasks?: unknown) {
  const b = await bridge();
  if (b.send) await b.send(prompt, file, tasks);
  else await b.prepare(prompt, file);
}

export function openAgentSessions() {
  document.querySelector<HTMLButtonElement>('#aiagent-panel [data-act="sessions"]')?.click();
}
