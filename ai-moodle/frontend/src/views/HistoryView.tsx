import {useEffect, useState} from 'react';
import {useNavigate} from 'react-router-dom';
import {MessagesSquare, RotateCcw} from 'lucide-react';
import {api, openAgentSessions} from '../integration/api';
import {useCourse} from '../context/CourseContext';
import type {CourseIR} from '../types/course';

/** Диалоги агента и прежние версии структуры РПД. */
export default function HistoryView() {
  const [versions, setVersions] = useState<CourseIR[]>([]);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const {updateCourse} = useCourse();
  const navigate = useNavigate();
  useEffect(() => {
    api<{versions: CourseIR[]}>('versions').then(r => setVersions(r.versions)).catch(e => setError(e.message)).finally(() => setLoading(false));
  }, []);
  return (
    <div className="page-narrow">
      <div className="card row">
        <span className="action-ic"><MessagesSquare size={16}/></span>
        <div className="grow"><b>Диалоги с агентом</b><p className="small muted">Все переписки, задачи и созданные материалы.</p></div>
        <button className="btn sec" type="button" onClick={() => { navigate('/'); setTimeout(openAgentSessions, 300); }}>Открыть</button>
      </div>
      <div className="card">
        <div className="card-h"><h2>Версии структуры РПД</h2></div>
        <p className="small muted" style={{marginBottom: 10}}>При правке тем и часов прежняя структура сохраняется. Восстановление меняет только черновик РПД, материалы в Moodle не трогает.</p>
        {loading && <p className="row muted"><span className="spin"/>Загрузка…</p>}
        {error && <p className="note err">{error}</p>}
        {!loading && !error && !versions.length && <p className="muted">Сохранённых версий пока нет.</p>}
        <div className="stack">
          {versions.map(v => (
            <div key={v.revision} className="row" style={{borderTop: '1px solid var(--b)', paddingTop: 10}}>
              <div className="grow"><b>{v.discipline || 'Без названия'}</b> <span className="badge">версия {v.revision}</span>
                <div className="small muted">{new Date(v.updatedAt).toLocaleString('ru')} · тем: {v.topics.length}</div></div>
              <button className="btn ghost sm" type="button" onClick={() => { updateCourse({...v, reviewedAt: undefined}); navigate('/rpd'); }}><RotateCcw size={14}/>Восстановить</button>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
