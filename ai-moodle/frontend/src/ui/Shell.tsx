import {useEffect, useState} from 'react';
import {NavLink, Outlet, useLocation, useNavigate} from 'react-router-dom';
import {BookOpen, CircleHelp, ExternalLink, FileText, History, Menu, Moon, Settings, Sparkles, Sun} from 'lucide-react';
import Tour from './Tour';
import {TOURS} from './tours';
import {config} from '../integration/api';
import {applyTheme, initialTheme} from '../integration/theme';
import {useCourse} from '../context/CourseContext';
import {useUi} from './UiContext';

const NAV = [
  {to: '/', label: 'Агент', icon: Sparkles},
  {to: '/courses', label: 'Курсы', icon: BookOpen},
  {to: '/rpd', label: 'РПД', icon: FileText},
  {to: '/history', label: 'История', icon: History},
];
const TITLES: Record<string, string> = {'/': 'Агент', '/courses': 'Курсы', '/rpd': 'Рабочая программа (РПД)', '/history': 'История', '/settings': 'Настройки'};

export default function Shell() {
  const {target, ready, saving, error, recoverCourse} = useCourse();
  const {openPicker, tourRequest} = useUi();
  const [tour, setTour] = useState<string | null>(null);
  const [theme, setTheme] = useState(initialTheme);
  const [menu, setMenu] = useState(false);
  const {pathname} = useLocation();
  const navigate = useNavigate();
  // На разделах без своего обучения кнопка «?» ведёт в общий тур на главной.
  const help = () => { if (TOURS[pathname]) setTour(pathname); else { navigate('/'); setTour('/'); } };
  useEffect(() => setMenu(false), [pathname]);

  // Обучение показывается один раз для каждого раздела; кнопка «?» запускает его снова.
  const seenKey = (path: string) => `ai-moodle-tour:${config?.username || 'offline'}:${path}`;
  useEffect(() => {
    if (!ready || !TOURS[pathname]) return;
    let seen = false;
    try { seen = localStorage.getItem(seenKey(pathname)) === '1'; } catch { seen = true; }
    if (seen) return;
    const t = setTimeout(() => setTour(pathname), 900);
    return () => clearTimeout(t);
  }, [pathname, ready]);
  useEffect(() => { if (tourRequest) help(); }, [tourRequest]);
  const endTour = () => {
    try { if (tour) localStorage.setItem(seenKey(tour), '1'); } catch { /* Покажется снова при следующем входе. */ }
    setTour(null);
  };

  // Окно агента (agent.js) грузится один раз на всё приложение.
  useEffect(() => {
    if (!config || document.getElementById('platform-agent-script')) return;
    const script = document.createElement('script');
    script.id = 'platform-agent-script';
    script.src = config.base + '/agent.js?v=' + Date.now();
    document.body.appendChild(script);
  }, []);

  const toggleTheme = () => { const next = theme === 'dark' ? 'light' : 'dark'; setTheme(next); applyTheme(next); };

  return (
    <div className="shell">
      <aside className={`side${menu ? ' open' : ''}`}>
        <div className="brand"><span className="brand-mark"><Sparkles size={18}/></span><span>Конструктор курсов<small>AI-агент Moodle</small></span></div>
        <div className="ctx" data-tour="course">
          <span className="ctx-label">Курс</span>
          <span className="ctx-name">{target ? target.name : <span className="ctx-empty">не выбран</span>}</span>
          <button className="btn sec sm block" type="button" onClick={openPicker}>{target ? 'Сменить курс' : 'Выбрать курс'}</button>
        </div>
        <nav className="nav" aria-label="Разделы" data-tour="nav">
          {NAV.map(({to, label, icon: Icon}) => (
            <NavLink key={to} to={to} end={to === '/'} className={({isActive}) => isActive ? 'active' : ''}><Icon size={18}/>{label}</NavLink>
          ))}
        </nav>
        <div className="side-foot nav">
          <NavLink to="/settings" className={({isActive}) => isActive ? 'active' : ''}><Settings size={18}/>Настройки</NavLink>
          <a href={config?.wwwroot || '#'}><ExternalLink size={18}/>Открыть Moodle</a>
        </div>
      </aside>
      <div className="main">
        <header className="top">
          <button className="ib menu-btn" type="button" onClick={() => setMenu(m => !m)} aria-label="Меню"><Menu size={18}/></button>
          <h1>{TITLES[pathname] ?? 'Конструктор курсов'}</h1>
          <span className={`save hide-sm${error ? ' err' : ''}`} role="status">
            {!ready ? 'Загрузка…' : error ? 'Черновик РПД не сохранён' : saving ? 'Сохранение…' : ''}
          </span>
          <button className="ib" type="button" onClick={help} aria-label="Обучение" title="Обучение" data-tour="help"><CircleHelp size={18}/></button>
          <button className="ib" type="button" onClick={toggleTheme} aria-label={theme === 'dark' ? 'Светлая тема' : 'Тёмная тема'}
            title={theme === 'dark' ? 'Светлая тема' : 'Тёмная тема'}>{theme === 'dark' ? <Sun size={18}/> : <Moon size={18}/>}</button>
          <span className="small muted hide-sm">{config?.username}</span>
        </header>
        <div className="page">
          {error && <div className="note err" style={{marginBottom: 12}}><span className="grow">{error}</span>
            <button className="btn sec sm" type="button" onClick={() => { void recoverCourse(); }}>Загрузить версию с сервера</button></div>}
          {!config && <div className="note warn" style={{marginBottom: 12}}>Конструктор открыт без Moodle: агент и курсы недоступны. Откройте его из меню пользователя Moodle.</div>}
          {ready ? <Outlet/> : <p className="row muted"><span className="spin"/>Загрузка…</p>}
        </div>
        {tour && TOURS[tour] && pathname === tour && <Tour key={tour + tourRequest} steps={TOURS[tour]} onDone={endTour}/>}
      </div>
    </div>
  );
}
