import {useRef, useState} from 'react';
import type {DragEvent} from 'react';
import {AlertTriangle, Check, FileText, Plus, Trash2, UploadCloud} from 'lucide-react';
import {apiUpload, config} from '../integration/api';
import {useCourse} from '../context/CourseContext';
import {useUi} from '../ui/UiContext';
import type {CourseIR, CourseTopic} from '../types/course';

const MAX_MB = 20;
const CONTROL: Record<CourseIR['controlType'], string> = {exam: 'Экзамен', credit: 'Зачёт', 'graded-credit': 'Зачёт с оценкой'};

/** Загрузка РПД -> разбор на сервере -> проверка и правка -> курс или материалы по темам. */
export default function Rpd() {
  const {course, updateCourse, saveCourse, target, saving} = useCourse();
  const {openNewCourse, openTask} = useUi();
  const input = useRef<HTMLInputElement>(null);
  const [over, setOver] = useState(false);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [replace, setReplace] = useState(false);
  const has = course.topics.length > 0 || Boolean(course.discipline);
  const hours = course.topics.reduce((s, t) => s + t.lectures + t.practice + t.selfStudy, 0);
  const step = !has || replace ? 0 : course.reviewedAt ? 2 : 1;

  async function upload(file: File) {
    setError('');
    if (!/\.(pdf|docx)$/i.test(file.name)) { setError('Нужен файл PDF или DOCX.'); return; }
    if (file.size > MAX_MB * 1024 * 1024) { setError(`Файл больше ${MAX_MB} МБ.`); return; }
    setBusy(`Разбираю «${file.name}»… Это может занять до нескольких минут.`);
    try {
      const data = await apiUpload<CourseIR>('analyse', file, target ? {courseid: String(target.id)} : {});
      updateCourse({...data, reviewedAt: undefined});
      setReplace(false);
    } catch (e) { setError(e instanceof Error ? e.message : 'Не удалось разобрать файл'); }
    finally { setBusy(''); }
  }

  const setTopic = (id: string, field: keyof Omit<CourseTopic, 'id'>, value: string) =>
    updateCourse({topics: course.topics.map(t => t.id === id ? {...t, [field]: field === 'name' ? value : Math.max(0, Number(value) || 0)} : t)});

  async function confirm() {
    setError('');
    if (!course.discipline.trim() || !course.topics.length || course.topics.some(t => !t.name.trim())) {
      setError('Заполните дисциплину и названия всех тем.'); return;
    }
    const at = new Date().toISOString();
    updateCourse({reviewedAt: at});
    try { await saveCourse(); } catch { /* Ошибка показана в шапке. */ }
  }

  const steps = ['Загрузка', 'Проверка', 'Готово'];
  return (
    <div className="page-narrow">
      <div className="steps" aria-label="Шаги" data-tour="rpd-steps">
        {steps.map((s, i) => <span key={s} className={`step${i === step ? ' on' : i < step ? ' done' : ''}`}>{i < step ? <Check size={13}/> : i + 1} {s}</span>)}
      </div>

      {step === 0 && (
        <div className="card stack">
          <div className="card-h"><h2>Рабочая программа дисциплины</h2>{replace && <button className="btn ghost sm" type="button" onClick={() => setReplace(false)}>Отмена</button>}</div>
          <p className="lead">Файл разберётся на сервере: дисциплина, темы, часы и компетенции появятся в таблице для проверки. Текст программы станет источником для агента.</p>
          {busy ? <p className="note row"><span className="spin"/>{busy}</p> : (
            <div className={`drop${over ? ' over' : ''}`} role="button" tabIndex={0} data-tour="rpd-drop"
              onClick={() => input.current?.click()} onKeyDown={e => { if (e.key === 'Enter' || e.key === ' ') input.current?.click(); }}
              onDragOver={(e: DragEvent) => { e.preventDefault(); setOver(true); }} onDragLeave={() => setOver(false)}
              onDrop={(e: DragEvent) => { e.preventDefault(); setOver(false); const f = e.dataTransfer.files?.[0]; if (f) void upload(f); }}>
              <UploadCloud size={30}/><b>Перетащите файл или нажмите, чтобы выбрать</b><span className="small muted">PDF или DOCX до {MAX_MB} МБ. Скану нужен текстовый слой.</span>
            </div>)}
          <input ref={input} type="file" accept=".pdf,.docx" hidden onChange={e => { const f = e.target.files?.[0]; if (f) void upload(f); e.target.value = ''; }}/>
          {!config && <p className="note warn">Разбор работает только при открытии через Moodle.</p>}
        </div>
      )}

      {error && <p className="note err"><AlertTriangle size={16}/>{error}</p>}

      {step > 0 && (
        <>
          <div className="card stack">
            <div className="card-h"><FileText size={16} className="muted"/><h2>{course.sourceFileName || 'Структура курса'}</h2>
              <button className="btn ghost sm" type="button" onClick={() => setReplace(true)}>Загрузить другую</button></div>
            {course.warnings?.length ? <div className="note warn"><AlertTriangle size={16}/><div>{course.warnings.map((w, i) => <div key={i}>{w}</div>)}</div></div> : null}
            <div className="fields">
              <label className="field"><span>Дисциплина</span><input value={course.discipline} onChange={e => updateCourse({discipline: e.target.value})}/></label>
              <label className="field"><span>Кафедра</span><input value={course.department} onChange={e => updateCourse({department: e.target.value})}/></label>
              <label className="field"><span>Семестр</span><input type="number" min={1} max={12} value={course.semester} onChange={e => updateCourse({semester: Number(e.target.value) || 1})}/></label>
              <label className="field"><span>Контроль</span><select value={course.controlType} onChange={e => updateCourse({controlType: e.target.value as CourseIR['controlType']})}>
                {Object.entries(CONTROL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></label>
            </div>
          </div>

          <div className="card" data-tour="rpd-topics">
            <div className="card-h"><h2>Темы</h2><span className="small muted">{course.topics.length} тем · {hours} ч.</span></div>
            <div style={{overflowX: 'auto'}}>
              <table className="tbl">
                <thead><tr><th>Тема</th><th className="num">Лекции</th><th className="num">Практика</th><th className="num">Самост.</th><th style={{width: 36}}/></tr></thead>
                <tbody>{course.topics.map(t => (
                  <tr key={t.id}>
                    <td><input value={t.name} onChange={e => setTopic(t.id, 'name', e.target.value)} placeholder="Название темы" aria-label="Тема"/></td>
                    <td className="num"><input type="number" min={0} value={t.lectures} onChange={e => setTopic(t.id, 'lectures', e.target.value)} aria-label="Лекции, ч"/></td>
                    <td className="num"><input type="number" min={0} value={t.practice} onChange={e => setTopic(t.id, 'practice', e.target.value)} aria-label="Практика, ч"/></td>
                    <td className="num"><input type="number" min={0} value={t.selfStudy} onChange={e => setTopic(t.id, 'selfStudy', e.target.value)} aria-label="Самостоятельно, ч"/></td>
                    <td><button className="ib" type="button" aria-label="Удалить тему" onClick={() => updateCourse({topics: course.topics.filter(x => x.id !== t.id)})}><Trash2 size={15}/></button></td>
                  </tr>))}</tbody>
              </table>
            </div>
            <button className="btn ghost sm" type="button" style={{marginTop: 8}}
              onClick={() => updateCourse({topics: [...course.topics, {id: crypto.randomUUID(), name: '', lectures: 0, practice: 0, selfStudy: 0}]})}><Plus size={14}/>Добавить тему</button>
          </div>

          <div className="card">
            <div className="card-h"><h2>Компетенции</h2><span className="small muted">{course.competencies.length}</span></div>
            <table className="tbl"><tbody>{course.competencies.map(c => (
              <tr key={c.id}>
                <td style={{width: 120}}><input value={c.code} onChange={e => updateCourse({competencies: course.competencies.map(x => x.id === c.id ? {...x, code: e.target.value} : x)})} aria-label="Код" placeholder="Код"/></td>
                <td><input value={c.description} onChange={e => updateCourse({competencies: course.competencies.map(x => x.id === c.id ? {...x, description: e.target.value} : x)})} aria-label="Описание" placeholder="Описание"/></td>
                <td style={{width: 36}}><button className="ib" type="button" aria-label="Удалить" onClick={() => updateCourse({competencies: course.competencies.filter(x => x.id !== c.id)})}><Trash2 size={15}/></button></td>
              </tr>))}</tbody></table>
            <button className="btn ghost sm" type="button" style={{marginTop: 8}}
              onClick={() => updateCourse({competencies: [...course.competencies, {id: crypto.randomUUID(), code: '', description: ''}]})}><Plus size={14}/>Добавить компетенцию</button>
          </div>

          <div className="sticky-bar" data-tour="rpd-bar">
            {step === 1 ? (
              <>
                <span className="grow small muted">Проверьте темы и часы: по ним агент будет строить курс и материалы.</span>
                <button className="btn" type="button" onClick={confirm} disabled={saving}><Check size={15}/>Структура верна</button>
              </>
            ) : (
              <>
                <span className="badge ok"><Check size={12}/>Проверена</span>
                <span className="grow"/>
                <button className="btn sec" type="button" onClick={() => openTask(['plan'])}>План курса</button>
                <button className="btn sec" type="button" onClick={() => openTask(['lecture'])}>Материалы по темам</button>
                <button className="btn" type="button" onClick={openNewCourse}><Plus size={15}/>Создать курс по РПД</button>
              </>
            )}
          </div>
        </>
      )}
    </div>
  );
}
