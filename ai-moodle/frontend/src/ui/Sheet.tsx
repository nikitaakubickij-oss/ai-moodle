import {useEffect, useRef} from 'react';
import type {ReactNode} from 'react';
import {X} from 'lucide-react';

/** Карточка поверх страницы в стиле окна агента. Esc и клик по фону закрывают только верхнюю карточку. */
export default function Sheet({title, onClose, children, footer}: {title: string; onClose: () => void; children: ReactNode; footer?: ReactNode}) {
  const box = useRef<HTMLDivElement>(null);
  const close = useRef(onClose);
  close.current = onClose;
  useEffect(() => {
    const prev = document.activeElement as HTMLElement | null;
    // Фокус ставится один раз при открытии, а не на каждой перерисовке.
    box.current?.querySelector<HTMLElement>('input,select,textarea,button:not(.ib)')?.focus();
    const key = (e: KeyboardEvent) => {
      const sheets = document.querySelectorAll('.sheet');
      if (e.key === 'Escape' && sheets[sheets.length - 1] === box.current) close.current();
    };
    window.addEventListener('keydown', key);
    return () => { window.removeEventListener('keydown', key); prev?.focus?.(); };
  }, []);
  return (
    <div className="sheet-bg" onMouseDown={e => { if (e.target === e.currentTarget) onClose(); }}>
      <div className="sheet" role="dialog" aria-modal="true" aria-label={title} ref={box}>
        <div className="sheet-h"><h2>{title}</h2><button className="ib" type="button" onClick={onClose} aria-label="Закрыть"><X size={18}/></button></div>
        <div className="sheet-b">{children}</div>
        {footer && <div className="sheet-f">{footer}</div>}
      </div>
    </div>
  );
}
