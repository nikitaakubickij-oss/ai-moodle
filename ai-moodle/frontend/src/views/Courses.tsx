import {useState} from 'react';
import {useNavigate} from 'react-router-dom';
import {Archive, ExternalLink, Plus, RefreshCw, Search, Settings2, Sparkles} from 'lucide-react';
import {useCourses} from '../ui/useCourses';
import {useCourse} from '../context/CourseContext';
import {useUi} from '../ui/UiContext';

/** Курсы, которые пользователь может редактировать. Главное действие: работать с агентом в этом курсе. */
export default function Courses() {
  const {courses, loading, error, reload} = useCourses();
  const {target, setTarget} = useCourse();
  const {openNewCourse} = useUi();
  const navigate = useNavigate();
  const [q, setQ] = useState('');
  const list = courses.filter(c => c.name.toLowerCase().includes(q.trim().toLowerCase()));
  return (
    <div className="page-narrow">
      <div className="row">
        <label className="grow" style={{position: 'relative', maxWidth: 360}}>
          <Search size={15} className="muted" style={{position: 'absolute', left: 10, top: 10}}/>
          <input className="input" style={{paddingLeft: 32}} value={q} onChange={e => setQ(e.target.value)} placeholder="Поиск курса" aria-label="Поиск курса"/>
        </label>
        <span className="grow"/>
        <button className="ib" type="button" onClick={reload} title="Обновить" aria-label="Обновить"><RefreshCw size={16}/></button>
        <button className="btn" type="button" onClick={openNewCourse}><Plus size={16}/>Новый курс</button>
      </div>
      {loading && <p className="row muted"><span className="spin"/>Загрузка курсов…</p>}
      {error && <p className="note err">{error}</p>}
      {!loading && !error && (
        <div className="grid-cards">
          {list.map((c, n) => (
            <article key={c.id} className={`card course${target?.id === c.id ? ' current' : ''}`} data-tour={n === 0 ? 'course-card' : undefined}>
              <div className="row"><h3 className="grow">{c.name}</h3>
                <span className={`badge ${c.visible ? 'ok' : ''}`}>{c.visible ? 'Открыт' : 'Скрыт'}</span></div>
              <button className="btn" type="button" onClick={() => { setTarget({id: c.id, name: c.name}); navigate('/'); }}>
                <Sparkles size={15}/>{target?.id === c.id ? 'Продолжить с агентом' : 'Работать с агентом'}</button>
              <div className="row">
                <a className="btn ghost sm" href={c.url}><ExternalLink size={14}/>Открыть</a>
                <a className="btn ghost sm" href={c.editurl}><Settings2 size={14}/>Настройки</a>
                <a className="btn ghost sm" href={c.backupurl} title="Резервная копия курса (.mbz)"><Archive size={14}/>Копия</a>
              </div>
            </article>
          ))}
          {!q && <button className="course-new" type="button" onClick={openNewCourse} data-tour="course-new"><Plus size={22}/>Новый курс</button>}
        </div>
      )}
      {!loading && !error && q && !list.length && <p className="muted">Ничего не найдено.</p>}
    </div>
  );
}
