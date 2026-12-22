import {useState} from 'react';
import {config, setProvider} from '../integration/api';
import {applyTheme, initialTheme} from '../integration/theme';
import type {Theme} from '../integration/theme';

/** Модель агента, тема и сведения о подключении. */
export default function SettingsView() {
  const providers = config?.providers || {};
  const [provider, setP] = useState(config?.provider || '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [theme, setTheme] = useState<Theme>(initialTheme);
  async function choose(id: string) {
    setBusy(true); setError('');
    try { setP(await setProvider(id)); } catch (e) { setError(e instanceof Error ? e.message : 'Не удалось сменить модель'); }
    finally { setBusy(false); }
  }
  return (
    <div className="page-narrow" style={{maxWidth: 720}}>
      <div className="card stack">
        <div className="card-h"><h2>Модель агента</h2>{busy && <span className="spin"/>}</div>
        {Object.keys(providers).length > 1 ? (
          <div className="pick">
            {Object.entries(providers).map(([id, label]) => (
              <button key={id} type="button" aria-pressed={provider === id} disabled={busy} onClick={() => { void choose(id); }}>
                <span className="grow">{label}</span>{provider === id && <span className="badge ok">выбрана</span>}</button>
            ))}
          </div>
        ) : <p className="muted">{Object.values(providers)[0] || 'Модель задаёт администратор Moodle.'}</p>}
        <p className="small muted">Выбор действует для вашей учётной записи, в том числе в окне агента на страницах Moodle.</p>
        {error && <p className="note err">{error}</p>}
      </div>
      <div className="card stack">
        <div className="card-h"><h2>Оформление</h2></div>
        <div className="seg" role="group" aria-label="Тема">
          {(['light', 'dark'] as Theme[]).map(t => <button key={t} type="button" aria-pressed={theme === t} onClick={() => { setTheme(t); applyTheme(t); }}>{t === 'light' ? 'Светлая' : 'Тёмная'}</button>)}
        </div>
      </div>
      <div className="card stack">
        <div className="card-h"><h2>Подключение</h2><span className={`badge ${config ? 'ok' : 'warn'}`}>{config ? 'Moodle' : 'нет связи'}</span></div>
        <p>Пользователь: {config?.username || 'не авторизован'}</p>
        <p className="small muted">Права на курсы и базу знаний проверяются в Moodle при каждом действии. Ключи моделей в браузер не передаются.</p>
        <div className="row">
          {config && <a className="btn sec sm" href={config.base + '/kb.php'}>База знаний</a>}
          {config?.canconfigure && <a className="btn sec sm" href={config.wwwroot + '/admin/settings.php?section=local_aiagent'}>Настройки плагина</a>}
        </div>
      </div>
    </div>
  );
}
