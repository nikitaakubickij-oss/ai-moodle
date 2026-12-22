import {useState} from 'react';
import {Send, X} from 'lucide-react';
import Sheet from './Sheet';
import {useCourse} from '../context/CourseContext';
import {sendToAgent} from '../integration/api';
import {TASKS, buildTaskPrompt} from '../integration/templates';
import type {Task, TaskParams} from '../integration/templates';

const ORDER: Task[] = ['plan', 'lecture', 'laboratory', 'quiz', 'assignment'];

/**
 * Карточка задачи на один или несколько материалов. Общее (курс, темы, раздел, пожелания) задаётся один раз,
 * у каждого материала только свои параметры. «Отправить» сразу пишет агенту; общий план он согласует в чате.
 */
export default function TaskSheet({tasks: initial, onClose, onPickCourse, presetTopics}: {
  tasks: Task[]; onClose: () => void; onPickCourse: () => void; presetTopics?: string[];
}) {
  const {course: rpd, target} = useCourse();
  const hasRpd = rpd.topics.length > 0;
  const [tasks, setTasks] = useState<Task[]>(() => ORDER.filter(t => initial.includes(t)));
  const [ids, setIds] = useState<string[]>(presetTopics ?? []);
  const [manual, setManual] = useState('');
  const [mode, setMode] = useState<'rpd' | 'manual'>(hasRpd ? 'rpd' : 'manual');
  const [section, setSection] = useState('');
  const [notes, setNotes] = useState('');
  const [params, setParams] = useState<Partial<Record<Task, TaskParams>>>(() =>
    Object.fromEntries(ORDER.map(t => [t, {amount: TASKS[t].amount ?? 1, format: 'moodle'}])));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [preview, setPreview] = useState(false);

  const onlyPlan = tasks.length === 1 && tasks[0] === 'plan';
  const topics = onlyPlan ? rpd.topics : rpd.topics.filter(t => ids.includes(t.id));
  const topicOk = onlyPlan || (mode === 'manual' ? manual.trim() !== '' : topics.length > 0);
  const paramsOk = tasks.every(t => !TASKS[t].amountLabel || ((params[t]?.amount ?? 0) >= 1 && (params[t]?.amount ?? 0) <= (TASKS[t].max ?? 100)));
  const ok = tasks.length > 0 && Boolean(target) && topicOk && paramsOk;
  const prompt = buildTaskPrompt(tasks, target, rpd,
    {topics: mode === 'rpd' || onlyPlan ? topics : [], manualTopic: mode === 'manual' && !onlyPlan ? manual : '', section, notes}, params);
  const setParam = (t: Task, patch: Partial<TaskParams>) => setParams(p => ({...p, [t]: {...p[t]!, ...patch}}));
  const title = tasks.length === 1 ? TASKS[tasks[0]].title : `Материалы: ${tasks.length}`;

  async function submit() {
    if (!ok) return;
    setBusy(true); setError('');
    // Структура пакета уходит вместе с текстом: очередь шагов на сервере ведёт код, а не модель.
    const topicsText = mode === 'manual' && !onlyPlan ? manual.trim()
      : topics.map(t => `${t.name} (лекции ${t.lectures} ч., практика ${t.practice} ч., самостоятельно ${t.selfStudy} ч.)`).join('; ');
    const meta = {
      items: tasks.map(t => ({task: t, amount: params[t]?.amount ?? 1, format: params[t]?.format ?? 'moodle'})),
      courseid: target?.id ?? 0, topics: topicsText, section, notes,
    };
    try { await sendToAgent(prompt, undefined, meta); onClose(); }
    catch (e) { setError(e instanceof Error ? e.message : 'Не удалось отправить задачу'); }
    finally { setBusy(false); }
  }

  return (
    <Sheet title={title} onClose={onClose} footer={<>
      <button className="btn ghost sm" type="button" onClick={() => setPreview(p => !p)}>{preview ? 'Скрыть запрос' : 'Показать запрос'}</button>
      <span className="grow"/>
      <button className="btn sec" type="button" onClick={onClose}>Отмена</button>
      <button className="btn" type="button" disabled={!ok || busy} onClick={submit} data-tour="task-send">{busy ? <span className="spin"/> : <Send size={15}/>}Отправить агенту</button>
    </>}>
      <div className="field"><span>Курс</span>
        <div className="row">
          {target ? <b className="grow">{target.name}</b> : <span className="grow note warn">Выберите курс, в который агент положит материалы</span>}
          <button className="btn sec sm" type="button" onClick={onPickCourse}>{target ? 'Сменить' : 'Выбрать'}</button>
        </div>
      </div>

      <div className="field"><span>Что подготовить</span>
        <div className="chips">
          {ORDER.map(t => (
            <button key={t} type="button" className="chip" aria-pressed={tasks.includes(t)}
              onClick={() => setTasks(p => p.includes(t) ? p.filter(x => x !== t) : ORDER.filter(x => x === t || p.includes(x)))}>{TASKS[t].title}</button>
          ))}
        </div>
        {!tasks.length && <small>Отметьте хотя бы один материал.</small>}
      </div>

      {onlyPlan ? (
        hasRpd ? <p className="muted">Агент построит план по всем {rpd.topics.length} темам РПД «{rpd.discipline || rpd.sourceFileName}».</p>
          : <p className="note warn">РПД не загружена: агент предложит план по названию курса.</p>
      ) : tasks.length > 0 && (
        <div className="field"><span>Тема</span>
          {hasRpd && <div className="seg" role="group" aria-label="Источник темы">
            <button type="button" aria-pressed={mode === 'rpd'} onClick={() => setMode('rpd')}>Из РПД</button>
            <button type="button" aria-pressed={mode === 'manual'} onClick={() => setMode('manual')}>Своя тема</button>
          </div>}
          {mode === 'rpd' ? (
            <>
              <div className="chips">
                {rpd.topics.map(t => (
                  <button key={t.id} type="button" className="chip" aria-pressed={ids.includes(t.id)}
                    onClick={() => setIds(p => p.includes(t.id) ? p.filter(x => x !== t.id) : [...p, t.id])}>{t.name || 'Без названия'}</button>
                ))}
              </div>
              <div className="row small muted">Выбрано тем: {topics.length}
                <button className="btn ghost sm" type="button" onClick={() => setIds(ids.length === rpd.topics.length ? [] : rpd.topics.map(t => t.id))}>
                  {ids.length === rpd.topics.length ? 'Снять все' : 'Выбрать все'}</button></div>
            </>
          ) : (
            <input value={manual} onChange={e => setManual(e.target.value)} placeholder="Например: управление службами через systemd"/>
          )}
        </div>
      )}

      {tasks.some(t => TASKS[t].amountLabel) && (
        <div className="field"><span>Параметры</span>
          <div className="params">
            {tasks.filter(t => TASKS[t].amountLabel).map(t => (
              <div className="param" key={t}>
                <b>{TASKS[t].title}</b>
                <label className="row small">{TASKS[t].amountLabel}
                  <input className="input" style={{width: 72}} type="number" min={1} max={TASKS[t].max} value={params[t]?.amount ?? 1}
                    onChange={e => setParam(t, {amount: Number(e.target.value)})}/></label>
                {t === 'lecture' && <div className="seg" role="group" aria-label="Формат лекции">
                  <button type="button" aria-pressed={params[t]?.format === 'moodle'} onClick={() => setParam(t, {format: 'moodle'})}>Moodle</button>
                  <button type="button" aria-pressed={params[t]?.format === 'docx'} onClick={() => setParam(t, {format: 'docx'})}>Word</button>
                </div>}
                {tasks.length > 1 && <button className="ib" type="button" aria-label={`Убрать: ${TASKS[t].title}`} onClick={() => setTasks(p => p.filter(x => x !== t))}><X size={15}/></button>}
              </div>
            ))}
          </div>
        </div>
      )}

      <div className="fields">
        {!onlyPlan && <label className="field"><span>Раздел курса <small>(необязательно)</small></span>
          <input value={section} onChange={e => setSection(e.target.value)} placeholder="Агент предложит сам"/></label>}
        <label className="field" style={onlyPlan ? {gridColumn: '1 / -1'} : undefined}><span>Пожелания <small>(необязательно)</small></span>
          <input value={notes} onChange={e => setNotes(e.target.value)} placeholder="Уровень студентов, программы, акценты" maxLength={4000}/></label>
      </div>

      {preview && <pre className="note small" style={{whiteSpace: 'pre-wrap', margin: 0}}>{prompt}</pre>}
      {error && <p className="note err">{error}</p>}
      <p className="small muted">{tasks.length > 1 ? 'Агент покажет общий план и сделает материалы по очереди.' : 'Агент сначала покажет план или задаст вопросы.'} Студентам ничего не открывается.</p>
    </Sheet>
  );
}
