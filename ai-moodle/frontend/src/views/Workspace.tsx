import {useState} from 'react';
import {Link} from 'react-router-dom';
import {BookOpen, Check, ClipboardList, ExternalLink, FileText, FlaskConical, ListChecks, NotebookPen, Upload} from 'lucide-react';
import AgentWorkspace from '../integration/AgentWorkspace';
import {config} from '../integration/api';
import {TASKS} from '../integration/templates';
import type {Task} from '../integration/templates';
import {useCourse} from '../context/CourseContext';
import {useUi} from '../ui/UiContext';

const ACTIONS: {task: Task; icon: typeof BookOpen}[] = [
  {task: 'lecture', icon: NotebookPen},
  {task: 'laboratory', icon: FlaskConical},
  {task: 'quiz', icon: ListChecks},
  {task: 'assignment', icon: ClipboardList},
  {task: 'plan', icon: BookOpen},
];

/** Главная: чат агента и рядом то, с чем он работает, и готовые задачи. */
export default function Workspace() {
  const {target, course: rpd} = useCourse();
  const {openTask, openPicker, openNewCourse} = useUi();
  const courseUrl = target && config ? `${config.wwwroot}/course/view.php?id=${target.id}` : '';
  // Несколько материалов отмечаются галочками и настраиваются одной карточкой.
  const [picked, setPicked] = useState<Task[]>([]);
  const toggle = (t: Task) => setPicked(p => p.includes(t) ? p.filter(x => x !== t) : [...p, t]);
  return (
    <div className="ws">
      <section className="ws-chat"><AgentWorkspace/></section>
      <aside className="ws-side">
        <div className="card">
          <div className="card-h"><h2>Курс</h2>{courseUrl && <a className="ib" href={courseUrl} title="Открыть курс в Moodle" aria-label="Открыть курс в Moodle"><ExternalLink size={16}/></a>}</div>
          {target ? <p style={{fontWeight: 600}}>{target.name}</p> : <p className="muted">Не выбран. Агент спросит, куда класть материалы.</p>}
          <div className="row" style={{marginTop: 10}}>
            <button className="btn sec sm" type="button" onClick={openPicker}>{target ? 'Сменить' : 'Выбрать курс'}</button>
            <button className="btn ghost sm" type="button" onClick={openNewCourse}>Новый курс</button>
          </div>
        </div>

        <div className="card" data-tour="create">
          <div className="card-h"><h2>Создать</h2>{picked.length > 0 && <button className="btn ghost sm" type="button" onClick={() => setPicked([])}>Сбросить</button>}</div>
          <p className="small muted" style={{marginBottom: 8}}>Отметьте один или несколько материалов</p>
          <div className="actions" role="group" aria-label="Материалы">
            {ACTIONS.map(({task, icon: Icon}) => (
              <button key={task} className="action" type="button" aria-pressed={picked.includes(task)} onClick={() => toggle(task)}>
                <span className="action-ic"><Icon size={16}/></span>
                <span className="grow"><b>{TASKS[task].title}</b><small>{TASKS[task].hint}</small></span>
                <span className="tick" aria-hidden="true">{picked.includes(task) && <Check size={13}/>}</span>
              </button>
            ))}
          </div>
          <button className="btn block" type="button" style={{marginTop: 10}} disabled={!picked.length} onClick={() => { openTask(picked); setPicked([]); }}>
            {picked.length ? `Настроить${picked.length > 1 ? `: ${picked.length} ${picked.length < 5 ? 'материала' : 'материалов'}` : ''}` : 'Выберите материалы'}</button>
        </div>

        <div className="card" data-tour="rpd-card">
          <div className="card-h"><h2>РПД</h2>{rpd.topics.length > 0 && <span className={`badge ${rpd.reviewedAt ? 'ok' : 'warn'}`}>{rpd.reviewedAt ? 'проверена' : 'не проверена'}</span>}</div>
          {rpd.topics.length ? (
            <>
              <p style={{fontWeight: 600}}>{rpd.discipline || rpd.sourceFileName}</p>
              <p className="small muted">Тем: {rpd.topics.length} · часов: {rpd.topics.reduce((s, t) => s + t.lectures + t.practice + t.selfStudy, 0)}</p>
              <Link className="btn sec sm" to="/rpd" style={{marginTop: 10}}><FileText size={14}/>Открыть структуру</Link>
            </>
          ) : (
            <>
              <p className="small muted">Загрузите рабочую программу: темы и часы подставятся в задачи, а агент будет опираться на её текст.</p>
              <Link className="btn sec sm" to="/rpd" style={{marginTop: 10}}><Upload size={14}/>Загрузить РПД</Link>
            </>
          )}
        </div>
      </aside>
    </div>
  );
}
