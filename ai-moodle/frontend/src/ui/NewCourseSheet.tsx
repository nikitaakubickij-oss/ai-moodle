import {useState} from 'react';
import {useNavigate} from 'react-router-dom';
import {Send} from 'lucide-react';
import Sheet from './Sheet';
import {useCourses} from './useCourses';
import {useCourse} from '../context/CourseContext';
import {sendToAgent} from '../integration/api';
import {buildNewCoursePrompt} from '../integration/templates';

/** Новый курс через агента: название, категория и, если есть, разделы из РПД. */
export default function NewCourseSheet({onClose}: {onClose: () => void}) {
  const {course: rpd} = useCourse();
  const {categories, loading, error: loadError} = useCourses(true);
  const navigate = useNavigate();
  const hasRpd = rpd.topics.length > 0;
  const [name, setName] = useState(rpd.discipline);
  const [cat, setCat] = useState('');
  const [useRpd, setUseRpd] = useState(hasRpd);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const category = categories.find(c => String(c.id) === cat);
  const ok = name.trim() !== '' && Boolean(category);

  async function submit() {
    if (!ok || !category) return;
    setBusy(true); setError('');
    try {
      navigate('/');
      await sendToAgent(buildNewCoursePrompt(name.trim(), category, useRpd ? rpd : null));
      onClose();
    } catch (e) { setError(e instanceof Error ? e.message : 'Не удалось отправить'); }
    finally { setBusy(false); }
  }

  return (
    <Sheet title="Новый курс" onClose={onClose} footer={<>
      <button className="btn sec" type="button" onClick={onClose}>Отмена</button>
      <button className="btn" type="button" disabled={!ok || busy} onClick={submit}>{busy ? <span className="spin"/> : <Send size={15}/>}Создать через агента</button>
    </>}>
      <label className="field"><span>Название</span>
        <input value={name} maxLength={254} onChange={e => setName(e.target.value)} placeholder="Например: Основы Linux"/></label>
      <label className="field"><span>Категория</span>
        {loading ? <span className="row muted"><span className="spin"/>Загрузка…</span> : (
          <select value={cat} onChange={e => setCat(e.target.value)}>
            <option value="">Выберите категорию</option>
            {categories.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>)}
        {!loading && !categories.length && !loadError && <small>Нет категорий, где вы можете создавать курсы. Обратитесь к администратору.</small>}
      </label>
      {hasRpd ? (
        <label className="row"><input type="checkbox" checked={useRpd} onChange={e => setUseRpd(e.target.checked)}/>
          Разделы из РПД «{rpd.discipline || rpd.sourceFileName}» ({rpd.topics.length})</label>
      ) : <p className="small muted">Без РПД агент предложит разделы по названию и согласует их с вами.</p>}
      {(error || loadError) && <p className="note err">{error || loadError}</p>}
      <p className="small muted">Курс создаётся скрытым. Открыть его студентам можно в настройках курса Moodle.</p>
    </Sheet>
  );
}
