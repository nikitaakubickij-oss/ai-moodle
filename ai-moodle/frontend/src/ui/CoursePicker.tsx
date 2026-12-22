import {useState} from 'react';
import {BookOpen, Check, Search} from 'lucide-react';
import Sheet from './Sheet';
import {useCourses} from './useCourses';
import {useCourse} from '../context/CourseContext';

/** Выбор курса, с которым работает агент. */
export default function CoursePicker({onClose, onNew}: {onClose: () => void; onNew?: () => void}) {
  const {courses, loading, error} = useCourses();
  const {target, setTarget} = useCourse();
  const [q, setQ] = useState('');
  const list = courses.filter(c => c.name.toLowerCase().includes(q.trim().toLowerCase()));
  return (
    <Sheet title="Курс для работы" onClose={onClose}
      footer={<>{onNew && <button className="btn ghost" type="button" onClick={onNew}>Создать новый курс</button>}<span className="grow"/>
        {target && <button className="btn sec" type="button" onClick={() => { setTarget(null); onClose(); }}>Без курса</button>}</>}>
      <label className="field"><span className="row"><Search size={14}/>Поиск</span>
        <input value={q} onChange={e => setQ(e.target.value)} placeholder="Название курса"/></label>
      {loading && <p className="row muted"><span className="spin"/>Загрузка курсов…</p>}
      {error && <p className="note err">{error}</p>}
      {!loading && !error && !courses.length && <p className="muted">Нет курсов, которые вы можете редактировать.</p>}
      <div className="pick">
        {list.map(c => (
          <button key={c.id} type="button" aria-pressed={target?.id === c.id} onClick={() => { setTarget({id: c.id, name: c.name}); onClose(); }}>
            <BookOpen size={16} className="muted"/>
            <span className="grow">{c.name}<br/><small className="muted">{c.visible ? 'Открыт студентам' : 'Скрыт от студентов'}</small></span>
            {target?.id === c.id && <Check size={16}/>}
          </button>
        ))}
      </div>
    </Sheet>
  );
}
