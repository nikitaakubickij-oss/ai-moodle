import {useEffect, useRef} from 'react';

/**
 * Встраивает штатное окно агента (agent.js) в страницу. Окно одно на всё приложение: при уходе со страницы
 * оно возвращается в body плавающей кнопкой, диалог и ход работы не теряются.
 */
export default function AgentWorkspace() {
  const host = useRef<HTMLDivElement>(null);
  useEffect(() => {
    let mounted: HTMLElement | null = null;
    function mount() {
      const root = document.getElementById('aiagent-root');
      if (!root || !host.current || mounted) return;
      mounted = root;
      host.current.appendChild(root);
      root.classList.add('agent-workspace');
      const panel = document.getElementById('aiagent-panel');
      if (panel && !panel.classList.contains('open')) document.querySelector<HTMLButtonElement>('#aiagent-fab')?.click();
    }
    mount();
    const observer = new MutationObserver(mount);
    observer.observe(document.body, {childList: true, subtree: true});
    return () => {
      observer.disconnect();
      if (mounted) {
        mounted.classList.remove('agent-workspace');
        document.body.appendChild(mounted);
        // Вне рабочей области окно свёрнуто в кнопку, чтобы не закрывать страницу.
        document.getElementById('aiagent-panel')?.classList.remove('open');
      }
    };
  }, []);
  return <div className="agent-host" ref={host} aria-label="Окно агента"><p className="agent-loading"><span className="spin"/>Загрузка агента…</p></div>;
}
