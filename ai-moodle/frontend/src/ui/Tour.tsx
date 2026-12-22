import {useCallback, useEffect, useLayoutEffect, useRef, useState} from 'react';

export interface TourStep {
  /** CSS-селектор подсвечиваемого элемента; без него подсказка по центру экрана. */
  sel?: string;
  title: string;
  text: string;
}

type Rect = {top: number; left: number; width: number; height: number};
const PAD = 6;

function visibleRect(sel?: string): Rect | null {
  if (!sel) return null;
  const el = document.querySelector<HTMLElement>(sel);
  if (!el) return null;
  const r = el.getBoundingClientRect();
  // Скрытая боковая панель на телефоне и свёрнутые элементы пропускаются.
  if (r.width < 2 || r.height < 2 || r.right <= 0 || r.left >= window.innerWidth) return null;
  return {top: r.top, left: r.left, width: r.width, height: r.height};
}

/**
 * Обучение: фон затемняется, нужный элемент подсвечивается, рядом подсказка.
 * Шаги, чьих элементов нет на экране (ещё не загрузились или скрыты), пропускаются.
 */
export default function Tour({steps, onDone}: {steps: TourStep[]; onDone: () => void}) {
  const [i, setI] = useState(0);
  const [rect, setRect] = useState<Rect | null>(null);
  const [ready, setReady] = useState(false);
  const dir = useRef(1);
  const tip = useRef<HTMLDivElement>(null);
  const [tipPos, setTipPos] = useState<{top: number; left: number}>({top: 0, left: 0});
  const step = steps[i];

  const go = useCallback((next: number) => {
    if (next >= steps.length) { onDone(); return; }
    if (next < 0) return;
    dir.current = next >= i ? 1 : -1;
    setReady(false);
    setI(next);
  }, [i, steps.length, onDone]);

  // Ищем элемент шага: ждём до 2 секунд (окно агента грузится отдельно), потом пропускаем шаг.
  useEffect(() => {
    if (!step) return;
    if (!step.sel) { setRect(null); setReady(true); return; }
    let tries = 0;
    let timer = 0;
    const find = () => {
      const el = document.querySelector<HTMLElement>(step.sel!);
      if (el) el.scrollIntoView({block: 'nearest', inline: 'nearest'});
      const r = visibleRect(step.sel);
      if (r) { setRect(r); setReady(true); return; }
      if (++tries > 10) { go(i + dir.current); return; }
      timer = window.setTimeout(find, 200);
    };
    find();
    return () => clearTimeout(timer);
  }, [step, i, go]);

  // Следим за прокруткой и размером окна.
  useEffect(() => {
    if (!step?.sel) return;
    const update = () => { const r = visibleRect(step.sel); if (r) setRect(r); };
    window.addEventListener('resize', update);
    window.addEventListener('scroll', update, true);
    const t = window.setInterval(update, 400);
    return () => { window.removeEventListener('resize', update); window.removeEventListener('scroll', update, true); clearInterval(t); };
  }, [step]);

  // Подсказка под элементом, если есть место, иначе над ним, иначе сбоку; всегда в пределах экрана.
  useLayoutEffect(() => {
    const t = tip.current;
    if (!t) return;
    const w = t.offsetWidth, h = t.offsetHeight, vw = window.innerWidth, vh = window.innerHeight, m = 12;
    if (!rect) { setTipPos({top: (vh - h) / 2, left: (vw - w) / 2}); return; }
    let top: number, left: number;
    if (rect.top + rect.height + PAD + m + h < vh) top = rect.top + rect.height + PAD + m;
    else if (rect.top - PAD - m - h > 0) top = rect.top - PAD - m - h;
    else top = Math.max(m, Math.min(vh - h - m, rect.top));
    left = rect.left;
    if (top === rect.top || (top > rect.top && top < rect.top + rect.height)) {
      left = rect.left + rect.width + PAD + m + w < vw ? rect.left + rect.width + PAD + m : rect.left - PAD - m - w;
    }
    setTipPos({top: Math.max(m, Math.min(vh - h - m, top)), left: Math.max(m, Math.min(vw - w - m, left))});
  }, [rect, i, ready]);

  useEffect(() => {
    const key = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onDone();
      if (e.key === 'ArrowRight' || e.key === 'Enter') go(i + 1);
      if (e.key === 'ArrowLeft') go(i - 1);
    };
    window.addEventListener('keydown', key);
    return () => window.removeEventListener('keydown', key);
  }, [i, go, onDone]);

  if (!step) return null;
  const hole = rect ? {top: rect.top - PAD, left: rect.left - PAD, width: rect.width + PAD * 2, height: rect.height + PAD * 2} : null;
  return (
    <div className="tour" role="dialog" aria-modal="true" aria-label="Обучение">
      {/* Слой ловит клики: во время тура страница не нажимается. */}
      <div className="tour-block"/>
      {hole ? <div className="tour-hole" style={hole}/> : <div className="tour-dim"/>}
      <div className={`tour-tip${ready ? ' on' : ''}`} ref={tip} style={tipPos}>
        <div className="tour-count">{i + 1} из {steps.length}</div>
        <h3>{step.title}</h3>
        <p>{step.text}</p>
        <div className="row">
          <button className="btn ghost sm" type="button" onClick={onDone}>Пропустить</button>
          <span className="grow"/>
          {i > 0 && <button className="btn sec sm" type="button" onClick={() => go(i - 1)}>Назад</button>}
          <button className="btn sm" type="button" onClick={() => go(i + 1)} autoFocus>{i === steps.length - 1 ? 'Готово' : 'Далее'}</button>
        </div>
      </div>
    </div>
  );
}
