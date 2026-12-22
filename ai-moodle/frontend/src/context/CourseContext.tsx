import {createContext, useContext, useEffect, useRef, useState} from 'react';
import type {ReactNode} from 'react';
import {api, config} from '../integration/api';
import type {CourseIR} from '../types/course';

const STORAGE_KEY = 'ai-moodle-course-draft:' + (config?.username || 'offline');
const TARGET_KEY = 'ai-moodle-target:' + (config?.username || 'offline');

/** Курс Moodle, с которым сейчас работает агент. */
export interface Target { id: number; name: string }

interface CourseContextType {
  course: CourseIR;
  updateCourse: (changes: Partial<CourseIR>) => void;
  resetCourse: () => void;
  saveCourse: () => Promise<void>;
  recoverCourse: () => Promise<void>;
  ready: boolean;
  saving: boolean;
  error: string;
  target: Target | null;
  setTarget: (target: Target | null) => void;
}

function createEmptyCourse(): CourseIR {
  return {
    id: crypto.randomUUID(), discipline: '', department: '', semester: 1, controlType: 'exam',
    topics: [], competencies: [], sourceFileName: null, updatedAt: new Date().toISOString(),
  };
}

function loadCourse(): CourseIR {
  try {
    const saved = localStorage.getItem(STORAGE_KEY);
    if (saved) {
      const parsed = JSON.parse(saved) as Partial<CourseIR> | null;
      if (parsed && typeof parsed.id === 'string' && Array.isArray(parsed.topics) && Array.isArray(parsed.competencies)) {
        return parsed as CourseIR;
      }
    }
  } catch { /* Хранилище браузера может быть недоступно. */ }
  return createEmptyCourse();
}

function loadTarget(): Target | null {
  // Ссылка «Агент для этого курса» (?courseid=N) важнее запомненного выбора.
  if (config?.courseid && config.courseid > 1) return {id: config.courseid, name: config.coursename};
  try {
    const saved = JSON.parse(localStorage.getItem(TARGET_KEY) || 'null') as Target | null;
    if (saved && typeof saved.id === 'number' && typeof saved.name === 'string') return saved;
  } catch { /* Нет сохранённого выбора. */ }
  return null;
}

/** Агент берёт курс из конфигурации страницы при каждом запросе: обновляем её и адрес загрузки файлов. */
function applyTarget(target: Target | null) {
  if (!config) return;
  config.courseid = target?.id || 0;
  config.coursename = target?.name || '';
  try {
    const upload = new URL(config.upload, location.href);
    upload.searchParams.set('courseid', String(config.courseid));
    config.upload = upload.toString();
  } catch { /* Адрес загрузки остаётся прежним. */ }
}

const CourseContext = createContext<CourseContextType | undefined>(undefined);

export function CourseProvider({children}: {children: ReactNode}) {
  const [course, setCourse] = useState<CourseIR>(loadCourse);
  const [target, setTargetState] = useState<Target | null>(() => { const t = loadTarget(); applyTarget(t); return t; });
  const [ready, setReady] = useState(!config);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const dirty = useRef(false);
  const revision = useRef(0);
  const queue = useRef<Promise<void>>(Promise.resolve());
  const blocked = useRef(false);
  const latest = useRef(course);
  useEffect(() => { latest.current = course; }, [course]);

  function persist(snapshot: CourseIR) {
    const task = queue.current.catch(() => {}).then(async () => {
      if (blocked.current) throw new Error('Обновите страницу: требуется восстановить серверный черновик.');
      setSaving(true);
      try {
        const result = await api<{revision: number}>('draft', {...snapshot, revision: revision.current});
        revision.current = result.revision; setError('');
      } catch (e) { blocked.current = true; setError(e instanceof Error ? e.message : 'Ошибка сохранения'); throw e; }
      finally { setSaving(false); }
    });
    queue.current = task;
    return task;
  }
  const saveCourse = () => persist(latest.current);
  const recoverCourse = async () => {
    try {
      localStorage.setItem(STORAGE_KEY + ':recovery', JSON.stringify(latest.current));
      const saved = await api<CourseIR | null>('draft');
      revision.current = saved?.revision || 0; blocked.current = false; dirty.current = false;
      setCourse(saved || createEmptyCourse()); setError('');
    } catch (e) { setError(e instanceof Error ? e.message : 'Ошибка восстановления'); }
  };

  useEffect(() => {
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(course)); } catch { /* Черновик есть на сервере. */ }
  }, [course]);

  useEffect(() => {
    if (!config) return;
    let active = true;
    api<CourseIR | null>('draft').then(saved => {
      if (!active) return;
      if (saved && Array.isArray(saved.topics) && Array.isArray(saved.competencies)) { revision.current = saved.revision || 0; setCourse(saved); }
      setReady(true);
    }).catch(e => { if (active) { blocked.current = true; setError(e.message); setReady(true); } });
    return () => { active = false; };
  }, []);

  useEffect(() => {
    if (!ready || !config || blocked.current || !dirty.current) return;
    const timer = setTimeout(() => { void persist(course).catch(() => {}); }, 1000);
    return () => clearTimeout(timer);
  }, [course, ready]);

  const updateCourse = (changes: Partial<CourseIR>) => {
    dirty.current = true;
    // Любая правка структуры снимает отметку проверки, если её не передали явно.
    setCourse(previous => ({...previous, ...changes, updatedAt: new Date().toISOString(), reviewedAt: changes.reviewedAt}));
  };
  const resetCourse = () => { dirty.current = true; setCourse(createEmptyCourse()); };
  const setTarget = (next: Target | null) => {
    applyTarget(next);
    setTargetState(next);
    try { localStorage.setItem(TARGET_KEY, JSON.stringify(next)); } catch { /* Выбор действует до перезагрузки. */ }
  };

  return (
    <CourseContext.Provider value={{course, updateCourse, resetCourse, saveCourse, recoverCourse, ready, saving, error, target, setTarget}}>
      {children}
    </CourseContext.Provider>
  );
}

export function useCourse() {
  const context = useContext(CourseContext);
  if (!context) throw new Error('useCourse должен использоваться внутри CourseProvider');
  return context;
}
