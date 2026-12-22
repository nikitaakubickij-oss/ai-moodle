// This file is part of Moodle - http://moodle.org/
//
// Панель AI-агента. Обычный скрипт без сборки AMD: подключается хуком в подвале страницы.
// Агент работает шагами: панель вызывает chat.php, пока статус running. Пока идёт шаг, панель
// раз в секунду читает живой вывод модели (action live), а «Стоп» и сообщения по ходу работы
// уходят отдельными запросами, которые не ждут шага.

(function() {
    'use strict';
    var cfg = window.LOCAL_AIAGENT;
    if (!cfg || document.getElementById('aiagent-root')) {
        return;
    }

    var ICON = {
        spark: '<path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"/><path d="M19 15l.8 2.2 2.2.8-2.2.8L19 21l-.8-2.2-2.2-.8 2.2-.8z"/>',
        history: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
        plus: '<path d="M12 5v14M5 12h14"/>',
        expand: '<path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/>',
        close: '<path d="M18 6L6 18M6 6l12 12"/>',
        clip: '<path d="M21.4 11.1l-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/>',
        send: '<path d="M12 19V5M5 12l7-7 7 7"/>',
        stop: '<rect x="7" y="7" width="10" height="10" rx="1.5" fill="currentColor" stroke="none"/>',
        trash: '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/>',
        tool: '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z"/>',
        check: '<path d="M5 12l5 5L20 7"/>',
        doc: '<path d="M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>',
        back: '<path d="M15 18l-6-6 6-6"/>',
        down: '<path d="M12 5v14M5 12l7 7 7-7"/>'
    };
    function icon(name, size) {
        return '<svg width="' + (size || 18) + '" height="' + (size || 18) + '" viewBox="0 0 24 24" fill="none" ' +
            'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
            ICON[name] + '</svg>';
    }

    var css = '' +
        '#aiagent-root{--a:#4f46e5;--a2:#eef2ff;--t:#1f2937;--m:#6b7280;--b:#e5e7eb;--bg:#fff;--s:#f9fafb;' +
        'font-family:inherit;font-size:14px;color:var(--t)}' +
        '#aiagent-root *{box-sizing:border-box}' +
        '#aiagent-fab{position:fixed;right:20px;bottom:20px;z-index:1050;display:flex;align-items:center;gap:8px;border:0;' +
        'border-radius:999px;padding:11px 18px;background:var(--a);color:#fff;font-weight:600;cursor:pointer;' +
        'box-shadow:0 8px 24px rgba(79,70,229,.35)}' +
        '#aiagent-fab:hover{filter:brightness(1.08)}' +
        '#aiagent-panel{position:fixed;right:16px;bottom:16px;top:16px;z-index:1051;width:460px;max-width:calc(100vw - 32px);' +
        'display:none;flex-direction:column;background:var(--bg);border:1px solid var(--b);border-radius:16px;overflow:hidden;' +
        'box-shadow:0 24px 60px rgba(15,23,42,.22);transition:width .2s}' +
        '#aiagent-panel.open{display:flex}' +
        '#aiagent-panel.wide{width:780px}' +
        '.aia-head{display:flex;align-items:center;gap:6px;padding:10px 10px 10px 14px;border-bottom:1px solid var(--b)}' +
        '.aia-logo{display:flex;color:var(--a)}' +
        '.aia-title{flex:1;min-width:0;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
        '.aia-ib{display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border:0;border-radius:8px;' +
        'background:none;color:var(--m);cursor:pointer}' +
        '.aia-ib:hover{background:var(--s);color:var(--t)}' +
        '.aia-model{max-width:170px;height:28px;border:1px solid var(--b);border-radius:999px;padding:0 8px;' +
        'background:var(--bg);color:var(--m);font-size:12px;cursor:pointer}' +
        '.aia-model:hover{color:var(--t)}' +
        '.aia-model:disabled{opacity:.6;cursor:wait}' +
        '.aia-body{position:relative;flex:1;min-height:0;display:flex;flex-direction:column}' +
        '#aiagent-log{flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:10px;scroll-behavior:smooth}' +
        '.aia-user{align-self:flex-end;max-width:85%;background:var(--a2);color:#1e1b4b;padding:9px 13px;border-radius:14px 14px 4px 14px;' +
        'white-space:pre-wrap;word-wrap:break-word;line-height:1.45}' +
        '.aia-user.pending{opacity:.6}' +
        '.aia-user small{display:block;font-size:11px;color:var(--m);margin-top:4px}' +
        '.aia-chip{display:inline-flex;align-items:center;gap:4px;font-size:12px;background:#fff;border:1px solid #c7d2fe;' +
        'color:#3730a3;border-radius:999px;padding:2px 9px;margin:6px 4px 0 0}' +
        '.aia-assistant{line-height:1.55;word-wrap:break-word}' +
        '.aia-assistant p{margin:0 0 8px}.aia-assistant p:last-child{margin:0}' +
        '.aia-assistant ul,.aia-assistant ol{margin:4px 0 8px 20px;padding:0}' +
        '.aia-assistant h4{font-size:15px;margin:10px 0 4px}' +
        '.aia-assistant code{background:var(--s);border:1px solid var(--b);border-radius:4px;padding:0 4px;font-size:12.5px}' +
        '.aia-assistant pre{background:#0f172a;color:#e2e8f0;border-radius:8px;padding:10px;overflow:auto;font-size:12.5px}' +
        '.aia-assistant a,.aia-link{color:var(--a);text-decoration:none;border-bottom:1px solid #c7d2fe}' +
        '.aia-step{display:flex;align-items:center;gap:8px;color:var(--m);font-size:13px}' +
        '.aia-step svg{flex:none}' +
        '.aia-step.ok{color:#15803d}' +
        '.aia-step.err{color:#b91c1c}' +
        '.aia-thought{font-size:12.5px;color:var(--m)}' +
        '.aia-thought summary{cursor:pointer;list-style:none;display:inline-flex;align-items:center;gap:6px}' +
        '.aia-thought summary::-webkit-details-marker{display:none}' +
        '.aia-thought summary:before{content:"\\25B8";font-size:10px}' +
        '.aia-thought[open] summary:before{content:"\\25BE"}' +
        '.aia-thought div{white-space:pre-wrap;margin:6px 0 0;padding:8px 10px;border-left:2px solid var(--b);max-height:260px;overflow:auto}' +
        '.aia-card{border:1px solid var(--b);border-radius:12px;padding:12px;background:var(--bg)}' +
        '.aia-card h4{font-size:14.5px;margin:0 0 8px}' +
        '.aia-plan{border-color:#c7d2fe;background:#f8f9ff}' +
        '.aia-plan ol{margin:4px 0 8px 18px;padding:0}.aia-plan li{margin-bottom:6px}' +
        '.aia-plan small{color:var(--m)}' +
        '.aia-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:center}' +
        '.aia-btn{border:0;border-radius:8px;padding:7px 13px;cursor:pointer;background:var(--a);color:#fff;font:inherit;font-weight:500}' +
        '.aia-btn.sec{background:var(--bg);color:var(--t);border:1px solid var(--b)}' +
        '.aia-btn:hover{filter:brightness(1.05)}' +
        '.aia-hint{font-size:12px;color:var(--m)}' +
        '.aia-ask{border-color:#fcd34d;background:#fffbeb}' +
        '.aia-opt{border:1px solid #fcd34d;background:#fff;border-radius:999px;padding:6px 12px;cursor:pointer;font:inherit;font-size:13px}' +
        '.aia-opt:hover{background:#fef3c7}' +
        '.aia-result{display:flex;align-items:center;gap:10px;border:1px solid #bbf7d0;background:#f0fdf4;border-radius:12px;' +
        'padding:10px 12px;color:#14532d;text-decoration:none}' +
        '.aia-result span{flex:1;min-width:0}.aia-result b{display:block;overflow:hidden;text-overflow:ellipsis}' +
        '.aia-result small{color:#15803d}' +
        '.aia-error{border:1px solid #fecaca;background:#fef2f2;color:#991b1b;border-radius:10px;padding:8px 12px;font-size:13px}' +
        '.aia-stopped{font-size:13px;color:#92400e;background:#fffbeb;border-radius:10px;padding:8px 12px}' +
        '.aia-live{border:1px dashed #c7d2fe;border-radius:12px;padding:10px 12px;background:#fafaff}' +
        '.aia-live-h{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:500}' +
        '.aia-live-h span{flex:1}.aia-live-h small{color:var(--m);font-weight:400}' +
        '.aia-live pre{margin:8px 0 0;white-space:pre-wrap;font:inherit;font-size:12.5px;line-height:1.5;color:var(--m);' +
        'max-height:150px;overflow:hidden;-webkit-mask-image:linear-gradient(to bottom,transparent,#000 30%)}' +
        '.aia-live.writing pre{color:var(--t)}' +
        '.aia-spin{display:inline-block;width:14px;height:14px;border:2px solid #c7d2fe;border-top-color:var(--a);border-radius:50%;' +
        'animation:aia-spin .8s linear infinite;flex:none!important}' +
        '@keyframes aia-spin{to{transform:rotate(360deg)}}' +
        '#aiagent-job{border-top:1px solid var(--b);padding:10px 14px;background:var(--s);max-height:38%;overflow:auto;display:none}' +
        '#aiagent-job.on{display:block}' +
        '.aia-job-h{display:flex;align-items:center;gap:8px;font-weight:600;font-size:13px}' +
        '.aia-job-t{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
        '.aia-badge{font-size:11px;font-weight:500;background:var(--a2);color:#3730a3;border-radius:999px;padding:1px 8px}' +
        '.aia-stages{display:flex;gap:4px;margin:8px 0}' +
        '.aia-stage{flex:1;text-align:center;font-size:11px;padding:3px 0;border-radius:6px;background:#e5e7eb;color:var(--m)}' +
        '.aia-stage.done{background:#dcfce7;color:#166534}' +
        '.aia-stage.active{background:var(--a);color:#fff}' +
        '.aia-secs{list-style:none;margin:0;padding:0;font-size:12.5px}' +
        '.aia-secs li{display:flex;align-items:center;gap:7px;padding:2px 0;color:var(--m)}' +
        '.aia-secs li.done{color:var(--t)}.aia-secs li.done i{color:#16a34a}' +
        '.aia-secs li.active{color:var(--t);font-weight:500}' +
        '.aia-secs i{display:inline-flex;width:14px;justify-content:center;font-style:normal}' +
        '.aia-dot{width:8px;height:8px;border-radius:50%;border:1.5px solid #cbd5e1}' +
        '.aia-composer{padding:10px 12px 12px}' +
        '.aia-box{border:1px solid var(--b);border-radius:14px;background:var(--bg);padding:8px 8px 6px 12px;' +
        'box-shadow:0 1px 2px rgba(0,0,0,.04)}' +
        '.aia-box:focus-within{border-color:#a5b4fc;box-shadow:0 0 0 3px rgba(79,70,229,.12)}' +
        '#aiagent-input{width:100%;border:0;outline:0;resize:none;font:inherit;line-height:1.45;max-height:180px;min-height:22px;' +
        'padding:4px 0;background:transparent;color:var(--t)}' +
        '#aiagent-files{display:flex;flex-wrap:wrap}' +
        '#aiagent-files .aia-chip{margin:0 6px 6px 0}' +
        '.aia-row{display:flex;align-items:center;gap:6px;margin-top:2px}' +
        '.aia-row .aia-hint{flex:1}' +
        '#aiagent-go{width:34px;height:34px;border:0;border-radius:10px;background:var(--a);color:#fff;display:inline-flex;' +
        'align-items:center;justify-content:center;cursor:pointer}' +
        '#aiagent-go:disabled{background:#c7d2fe;cursor:default}' +
        '#aiagent-go.stop{background:#111827}' +
        '.aia-empty{margin:auto;text-align:center;color:var(--m);max-width:340px}' +
        '.aia-empty h3{color:var(--t);font-size:17px;margin:10px 0 4px}' +
        '.aia-sugg{display:flex;flex-direction:column;gap:6px;margin-top:14px}' +
        '.aia-sugg button{border:1px solid var(--b);background:var(--bg);border-radius:10px;padding:8px 12px;text-align:left;' +
        'cursor:pointer;font:inherit;font-size:13px;color:var(--t)}' +
        '.aia-sugg button:hover{border-color:#a5b4fc;background:#fafaff}' +
        '#aiagent-sessions{position:absolute;inset:0;background:var(--bg);z-index:2;display:none;flex-direction:column}' +
        '#aiagent-sessions.on{display:flex}' +
        '.aia-sl{flex:1;overflow:auto;padding:8px}' +
        '.aia-si{display:flex;align-items:center;gap:8px;padding:9px 10px;border-radius:10px;cursor:pointer}' +
        '.aia-si:hover{background:var(--s)}.aia-si.cur{background:var(--a2)}' +
        '.aia-si span{flex:1;min-width:0}.aia-si b{display:block;font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
        '.aia-si small{color:var(--m)}' +
        '.aia-si .aia-ib{width:28px;height:28px;opacity:.5}.aia-si .aia-ib:hover{opacity:1;color:#b91c1c}' +
        '.aia-banner{margin:0 12px;font-size:12.5px;color:#92400e;background:#fffbeb;border-radius:8px;padding:6px 10px;display:none}' +
        '.aia-banner.on{display:block}' +
        '#aiagent-down{position:absolute;right:14px;bottom:12px;z-index:1;width:36px;height:36px;border-radius:50%;' +
        'border:1px solid var(--b);background:var(--bg);color:var(--t);display:none;align-items:center;justify-content:center;' +
        'cursor:pointer;box-shadow:0 4px 14px rgba(15,23,42,.15)}' +
        '#aiagent-down.on{display:inline-flex}' +
        '#aiagent-down:hover{background:var(--s)}' +
        // Телефон: панель на весь экран, крупные нажимаемые элементы, шрифт ввода 16px (иначе iOS зумит страницу).
        '@media (max-width:640px){' +
        '#aiagent-fab{right:12px;bottom:calc(12px + env(safe-area-inset-bottom));width:52px;height:52px;padding:0;' +
        'justify-content:center}' +
        '.aia-fab-t{display:none}' +
        '#aiagent-panel{inset:0;top:0;right:0;bottom:auto;left:0;width:100%;max-width:none;height:100dvh;border:0;border-radius:0;' +
        'box-shadow:none;transition:none}' +
        '#aiagent-panel.wide{width:100%}' +
        '#aiagent-panel [data-act="wide"]{display:none}' +
        '.aia-head{padding:calc(6px + env(safe-area-inset-top)) 6px 6px 12px}' +
        '.aia-ib{width:40px;height:40px}' +
        '#aiagent-log{padding:12px;overscroll-behavior:contain}' +
        '.aia-user{max-width:92%}' +
        '.aia-btn{padding:10px 14px}' +
        '.aia-opt{padding:9px 14px}' +
        '.aia-sugg button{padding:11px 12px}' +
        '.aia-si{padding:11px 10px}.aia-si .aia-ib{width:36px;height:36px;opacity:.7}' +
        '.aia-stage{font-size:10.5px}' +
        '#aiagent-job{max-height:30%;padding:8px 12px}' +
        '.aia-composer{padding:8px 8px calc(8px + env(safe-area-inset-bottom))}' +
        '#aiagent-input{font-size:16px;max-height:120px}' +
        '#aiagent-go{width:40px;height:40px}' +
        '#aiagent-down{width:42px;height:42px}' +
        '.aia-assistant pre,.aia-assistant table{max-width:100%;overflow-x:auto}' +
        '}' +
        'html.aia-lock,html.aia-lock body{overflow:hidden}';
    var style = document.createElement('style');
    style.textContent = css;
    document.head.appendChild(style);

    var root = document.createElement('div');
    root.id = 'aiagent-root';
    root.innerHTML = '<button id="aiagent-fab" type="button" aria-label="AI-агент">' + icon('spark', 18) + '<span class="aia-fab-t">AI-агент</span></button>' +
        '<section id="aiagent-panel" aria-label="AI-агент">' +
        '<div class="aia-head"><span class="aia-logo">' + icon('spark', 20) + '</span>' +
        '<div class="aia-title" id="aiagent-title">AI-агент</div>' +
        '<button class="aia-ib" type="button" data-act="sessions" title="Диалоги">' + icon('history') + '</button>' +
        '<button class="aia-ib" type="button" data-act="new" title="Новый диалог">' + icon('plus') + '</button>' +
        '<button class="aia-ib" type="button" data-act="wide" title="Развернуть">' + icon('expand') + '</button>' +
        '<button class="aia-ib" type="button" data-act="close" title="Свернуть">' + icon('close') + '</button></div>' +
        '<div class="aia-body">' +
        '<div id="aiagent-log" aria-live="polite"></div>' +
        '<button id="aiagent-down" type="button" title="В конец диалога" aria-label="В конец диалога">' + icon('down') +
        '</button>' +
        '<div id="aiagent-sessions"><div class="aia-head"><button class="aia-ib" type="button" data-act="sessions-close">' +
        icon('back') + '</button><div class="aia-title">Диалоги</div>' +
        '<button class="aia-btn sec" type="button" data-act="new">Новый диалог</button></div>' +
        '<div class="aia-sl" id="aiagent-slist"></div></div>' +
        '</div>' +
        '<div id="aiagent-job"></div>' +
        '<div class="aia-banner" id="aiagent-banner"></div>' +
        '<form class="aia-composer" id="aiagent-form"><div class="aia-box">' +
        '<div id="aiagent-files"></div>' +
        '<textarea id="aiagent-input" rows="1" placeholder="Напишите задачу или прикрепите файл"></textarea>' +
        '<div class="aia-row"><input type="file" id="aiagent-file" hidden accept="' + cfg.filetypes + '">' +
        '<button class="aia-ib" type="button" data-act="attach" title="Прикрепить файл (' + cfg.filetypes + ')">' +
        icon('clip') + '</button><select id="aiagent-model" class="aia-model" title="Модель" aria-label="Модель" hidden></select>' +
        '<span class="aia-hint" id="aiagent-hint"></span>' +
        '<button id="aiagent-go" type="submit" title="Отправить">' + icon('send') + '</button></div></div></form>' +
        '</section>';
    document.body.appendChild(root);

    var $ = function(id) {
        return document.getElementById(id);
    };
    var panel = $('aiagent-panel'), log = $('aiagent-log'), input = $('aiagent-input'), go = $('aiagent-go');
    var hint = $('aiagent-hint'), jobEl = $('aiagent-job'), banner = $('aiagent-banner'), filesEl = $('aiagent-files');
    var fileInput = $('aiagent-file');
    var modelSel = $('aiagent-model');
    var sid = '';
    var busy = false;
    var lastJob = null;
    var watching = false;
    var liveTimer = null;
    var liveEl = null;
    var uploading = 0;

    function store(key, val) {
        try {
            if (val === undefined) {
                return window.localStorage.getItem(key);
            }
            window.localStorage.setItem(key, val);
        } catch (e) {
            // Хранилище может быть недоступно (приватный режим): панель работает и без него.
        }
        return null;
    }

    function esc(s) {
        return String(s === undefined || s === null ? '' : s).replace(/[&<>"']/g, function(c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    // Подпись к ссылке: для файлов Moodle - имя файла, для страниц - короткий путь.
    function linkLabel(url) {
        try {
            var u = new URL(url);
            var m = u.pathname.match(/\/pluginfile\.php\/.*\/([^/]+)$/);
            if (m) {
                return decodeURIComponent(m[1]);
            }
            var path = u.pathname.replace(/^\/(public\/)?/, '') + (u.search || '');
            return path.length > 42 ? path.slice(0, 40) + '…' : path;
        } catch (e) {
            return url;
        }
    }

    function inline(s) {
        var out = esc(s);
        out = out.replace(/`([^`]+)`/g, '<code>$1</code>');
        out = out.replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
        out = out.replace(/\[([^\]]+)\]\((https?:[^)\s]+)\)/g, function(m, t, u) {
            return '<a href="' + u + '" target="_blank">' + t + '</a>';
        });
        out = out.replace(/(^|[\s(])(https?:\/\/[^\s<)]+)/g, function(m, pre, u) {
            return pre + '<a href="' + u + '" target="_blank">' + esc(linkLabel(u.replace(/&amp;/g, '&'))) + '</a>';
        });
        return out;
    }

    // Небольшой Markdown: абзацы, списки, заголовки, код.
    function md(text) {
        var html = '';
        var parts = String(text || '').split(/```/);
        parts.forEach(function(part, i) {
            if (i % 2) {
                html += '<pre>' + esc(part.replace(/^\w*\n/, '')) + '</pre>';
                return;
            }
            var list = null;
            var para = [];
            var flush = function() {
                if (para.length) {
                    html += '<p>' + para.join('<br>') + '</p>';
                    para = [];
                }
                if (list) {
                    html += '</' + list + '>';
                    list = null;
                }
            };
            part.split('\n').forEach(function(line) {
                var m;
                if (!line.trim()) {
                    flush();
                } else if ((m = line.match(/^#{1,4}\s+(.*)/))) {
                    flush();
                    html += '<h4>' + inline(m[1]) + '</h4>';
                } else if ((m = line.match(/^\s*(?:[-*•]|(\d+)[.)])\s+(.*)/))) {
                    var type = m[1] ? 'ol' : 'ul';
                    if (para.length) {
                        html += '<p>' + para.join('<br>') + '</p>';
                        para = [];
                    }
                    if (list !== type) {
                        if (list) {
                            html += '</' + list + '>';
                        }
                        html += '<' + type + '>';
                        list = type;
                    }
                    html += '<li>' + inline(m[2]) + '</li>';
                } else {
                    if (list) {
                        html += '</' + list + '>';
                        list = null;
                    }
                    para.push(inline(line));
                }
            });
            flush();
        });
        return html;
    }

    function add(cls, html) {
        var empty = log.querySelector('.aia-empty');
        if (empty) {
            empty.remove();
        }
        var stick = nearBottom();
        var el = document.createElement('div');
        el.className = cls;
        el.innerHTML = html;
        if (liveEl && liveEl.parentNode === log) {
            log.insertBefore(el, liveEl);
        } else {
            log.appendChild(el);
        }
        scrollDown(stick || /aia-user/.test(cls));
        return el;
    }

    function step(cls, ic, text) {
        return add('aia-step ' + cls, icon(ic, 15) + '<span>' + text + '</span>');
    }

    function emptyState() {
        log.innerHTML = '<div class="aia-empty">' + icon('spark', 34) + '<h3>Чем помочь?</h3>' +
            '<div>Агент создаёт курсы, лекции, ТЗ на лабораторные и тесты в ваших курсах. Можно прикрепить файл, ' +
            'и агент напишет материал по нему.</div><div class="aia-sugg">' +
            ['Подготовь лекцию по прикреплённому файлу в Word',
             'Сделай ТЗ на лабораторную работу с 10 вариантами',
             'Составь тест на 10 вопросов по теме курса'].map(function(s) {
                return '<button type="button" data-sugg="' + esc(s) + '">' + esc(s) + '</button>';
            }).join('') + '</div></div>';
    }

    function renderPlan(plan, interactive) {
        var html = '<h4>' + esc(plan.title) + '</h4><ol>' + plan.sections.map(function(s) {
            return '<li><b>' + esc(s.heading) + '</b>' + (s.points && s.points.length ?
                '<br><small>' + esc(s.points.map(function(t) {
                    return t.trim().replace(/[.;]+$/, '');
                }).join('; ')) + '</small>' : '') + '</li>';
        }).join('') + '</ol>';
        if (interactive) {
            html += '<div class="aia-actions"><button class="aia-btn" data-act="approve" type="button">Писать по плану</button>' +
                '<button class="aia-btn sec" data-act="cancel" type="button">Отменить</button>' +
                '<span class="aia-hint">или напишите, что поправить</span></div>';
        }
        add('aia-card aia-plan', html);
    }

    function removePending(text) {
        var p = log.querySelectorAll('.aia-user.pending');
        for (var i = 0; i < p.length; i++) {
            if (p[i].getAttribute('data-text') === text) {
                p[i].remove();
                return;
            }
        }
    }

    function render(ev, last) {
        switch (ev.kind) {
            case 'user':
                removePending(ev.text);
                add('aia-user', esc(ev.text) + (ev.files || []).map(function(f) {
                    return '<br><span class="aia-chip">' + icon('doc', 12) + esc(f) + '</span>';
                }).join(''));
                break;
            case 'assistant':
                add('aia-assistant', md(ev.text));
                break;
            case 'thought':
                add('aia-thought', '<details><summary>Ход рассуждений</summary><div>' + esc(ev.text) + '</div></details>');
                break;
            case 'tool':
                step('', 'tool', esc(ev.text));
                break;
            case 'progress':
                step(ev.url ? 'ok' : '', ev.url ? 'check' : 'tool', esc(ev.text) +
                    (ev.url ? ' · <a class="aia-link" href="' + esc(ev.url) + '" target="_blank">открыть</a>' : ''));
                break;
            case 'result':
                add('', '<a class="aia-result" href="' + esc(ev.url) + '" target="_blank">' + icon('doc', 22) +
                    '<span><b>' + esc(ev.text) + '</b><small>Открыть в курсе</small></span>' + icon('check', 16) + '</a>');
                break;
            case 'check':
                add('aia-thought', '<details><summary>' + esc(ev.text) + '</summary><div>' + esc(ev.analysis || '') +
                    (ev.issues || []).map(function(i) {
                        return '\n• раздел ' + i.section + ': ' + esc(i.problem);
                    }).join('') + '</div></details>');
                break;
            case 'plan':
                renderPlan(ev.plan, last);
                if (ev.nochunks) {
                    step('', 'doc', 'В базе знаний нет материалов по теме: текст будет без конкретных дат и цифр. ' +
                        'Прикрепите файл с материалом, и агент будет опираться на него.');
                }
                break;
            case 'ask':
                add('aia-card aia-ask', '<div>' + md(ev.text) + '</div>' + (last && ev.options && ev.options.length ?
                    '<div class="aia-actions">' + ev.options.map(function(o) {
                        return '<button class="aia-opt" type="button" data-answer="' + esc(o) + '">' + esc(o) + '</button>';
                    }).join('') + '</div>' : ''));
                break;
            case 'stopped':
                add('aia-stopped', esc(ev.text));
                break;
            case 'error':
                add('aia-error', esc(ev.text));
                break;
        }
    }

    function renderAll(res) {
        log.innerHTML = '';
        if (!res.events.length) {
            emptyState();
        }
        res.events.forEach(function(ev, i) {
            render(ev, i === res.events.length - 1 && res.status !== 'running');
        });
    }

    function renderJob(p) {
        // Пока план ждёт подтверждения, он с кнопками стоит в ленте: карточка повторяла бы его и закрывала собой.
        lastJob = p;
        if (!p || p.await) {
            jobEl.classList.remove('on');
            jobEl.innerHTML = '';
            return;
        }
        var html = '<div class="aia-job-h">' + icon('doc', 15) + '<span class="aia-job-t">' + esc(p.title) + '</span>' +
            '<span class="aia-badge">' + esc(p.format) + '</span></div><div class="aia-stages">' +
            p.stages.map(function(s) {
                return '<div class="aia-stage ' + s.state + '">' + esc(s.name) + '</div>';
            }).join('') + '</div>';
        if (p.sections.length) {
            html += '<ul class="aia-secs">' + p.sections.map(function(s) {
                var mark = s.state === 'done' ? icon('check', 13) : (s.state === 'active' && !p.paused ?
                    '<i class="aia-spin" style="width:11px;height:11px"></i>' : '<span class="aia-dot"></span>');
                return '<li class="' + s.state + '"><i>' + mark + '</i>' + esc(s.title) + '</li>';
            }).join('') + '</ul>';
        }
        if (p.paused) {
            html += '<div class="aia-actions"><button class="aia-btn" type="button" data-act="resume">Продолжить</button>' +
                '<button class="aia-btn sec" type="button" data-act="cancel">Отменить задачу</button>' +
                '<span class="aia-hint">или напишите, что изменить</span></div>';
        }
        jobEl.innerHTML = html;
        jobEl.classList.add('on');
    }

    function setTitle(t) {
        $('aiagent-title').textContent = t && t !== 'Новый диалог' ? t : 'AI-агент';
    }

    // Живая карточка: что агент делает сейчас и текст, который модель пишет в эту секунду.
    function showLive(l) {
        var stick = nearBottom();
        if (!liveEl) {
            liveEl = document.createElement('div');
            liveEl.className = 'aia-live';
            log.appendChild(liveEl);
        }
        var label = (l && l.label) || 'Агент работает';
        var secs = l && l.started ? Math.max(0, Math.round(Date.now() / 1000 - l.started)) : 0;
        var text = l && l.text ? l.text.slice(-600) : '';
        liveEl.className = 'aia-live' + (l && l.phase === 'writing' ? ' writing' : '');
        liveEl.innerHTML = '<div class="aia-live-h"><i class="aia-spin"></i><span>' + esc(label) + '</span><small>' +
            (l && l.phase === 'thinking' && text ? 'размышляет · ' : '') + (secs ? secs + ' с' : '') + '</small></div>' +
            (text ? '<pre>' + esc(text) + '</pre>' : '');
        scrollDown(stick);
    }

    // Лента прокручивается за новым только если человек и так внизу: иначе живая карточка раз в секунду
    // утаскивала бы его вниз, пока он читает выше. Вернуться вниз можно кнопкой со стрелкой.
    function nearBottom() {
        return log.scrollHeight - log.scrollTop - log.clientHeight < 80;
    }

    function scrollDown(stick) {
        if (stick) {
            log.scrollTop = log.scrollHeight;
        }
        updateDown();
    }

    function updateDown() {
        $('aiagent-down').classList.toggle('on', !nearBottom());
    }

    function hideLive() {
        if (liveEl) {
            liveEl.remove();
            liveEl = null;
        }
    }

    function pollLive() {
        clearTimeout(liveTimer);
        liveTimer = setTimeout(function() {
            if (!busy && !watching) {
                return;
            }
            call('live').then(function(res) {
                if (busy || watching) {
                    showLive(res.live);
                    pollLive();
                }
            }).catch(pollLive);
        }, 1000);
    }

    function setBusy(on) {
        busy = on;
        updateGo();
        if (on) {
            showLive({label: 'Отправляю'});
            pollLive();
        } else if (!watching) {
            clearTimeout(liveTimer);
            hideLive();
        }
    }

    function updateGo() {
        var working = busy || watching;
        go.classList.toggle('stop', working && !input.value.trim());
        go.innerHTML = working && !input.value.trim() ? icon('stop') : icon('send');
        go.title = working && !input.value.trim() ? 'Остановить' : 'Отправить';
        go.disabled = !working && !input.value.trim() && !filesEl.children.length;
        hint.textContent = working ? (input.value.trim() ? 'Агент учтёт это по ходу работы' : '') : '';
    }

    function call(action, extra) {
        var body = Object.assign({action: action, page: pageInfo(), session: sid}, extra || {});
        return fetch(cfg.endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(body)
        }).then(function(r) {
            return r.text().then(function(t) {
                try {
                    return JSON.parse(t);
                } catch (e) {
                    throw new Error('Сервер ответил не JSON (HTTP ' + r.status + '): ' + t.slice(0, 200));
                }
            });
        }).then(function(res) {
            if (res.error) {
                throw new Error(res.error);
            }
            if (res.session) {
                sid = res.session;
                store('aiagent-session', sid);
            }
            if (res.title !== undefined) {
                setTitle(res.title);
            }
            if (res.progress !== undefined) {
                renderJob(res.progress);
            }
            return res;
        });
    }

    function pageInfo() {
        var main = document.querySelector('#region-main') || document.querySelector('[role="main"]') || document.body;
        return {
            url: location.href,
            title: document.title,
            courseid: cfg.courseid,
            coursename: cfg.coursename,
            cmid: cfg.cmid,
            pagetype: cfg.pagetype,
            text: (main.innerText || '').replace(/\n{3,}/g, '\n\n').slice(0, 3000)
        };
    }

    function disableInteractive() {
        log.querySelectorAll('.aia-plan .aia-actions, .aia-ask .aia-actions').forEach(function(a) {
            a.remove();
        });
        // Карточка задачи обновится только с ответом шага, а он идёт минутами: кнопки паузы убираем сразу.
        jobEl.querySelectorAll('.aia-actions').forEach(function(a) {
            a.remove();
        });
    }

    function busyBanner(res) {
        if (res.status === 'busy') {
            banner.innerHTML = 'Агент сейчас работает в другом диалоге. Дождитесь окончания или ' +
                '<a href="#" data-act="stop" class="aia-link">остановите его</a>.';
            banner.classList.add('on');
            return true;
        }
        banner.classList.remove('on');
        return false;
    }

    function run(action, extra) {
        if (busy) {
            return Promise.resolve();
        }
        setBusy(true);
        disableInteractive();
        var loop = function(res) {
            if (busyBanner(res)) {
                return null;
            }
            // Шаг уже ведёт другая вкладка: переходим в режим наблюдения.
            if (res.status === 'locked') {
                watch();
                return null;
            }
            res.events.forEach(function(ev, i) {
                render(ev, i === res.events.length - 1 && res.status !== 'running');
            });
            if (res.status === 'running') {
                return call('step').then(loop);
            }
            if (res.navigate) {
                location.href = res.navigate;
            }
            return null;
        };
        return call(action, extra).then(loop).catch(function(e) {
            add('aia-error', esc(e.message));
        }).then(function() {
            setBusy(false);
        });
    }

    // Задачу ведёт другая вкладка: показываем её ход, сами шаги не запускаем.
    function watch() {
        if (watching) {
            return;
        }
        watching = true;
        updateGo();
        pollLive();
        var tick = function() {
            call('history').then(function(res) {
                if (res.status === 'locked') {
                    setTimeout(tick, 3000);
                    return;
                }
                watching = false;
                hideLive();
                renderAll(res);
                updateGo();
                if (res.status === 'running') {
                    run('step');
                }
            }).catch(function() {
                setTimeout(tick, 5000);
            });
        };
        setTimeout(tick, 3000);
    }

    function load(action, extra) {
        hideLive();
        return call(action || 'history', extra).then(function(res) {
            busyBanner(res);
            renderAll(res);
            if (res.status === 'running') {
                run('step');
            } else if (res.status === 'locked') {
                watch();
            }
        }).catch(function(e) {
            add('aia-error', esc(e.message));
        });
    }

    function showSessions() {
        var box = $('aiagent-sessions');
        box.classList.add('on');
        var list = $('aiagent-slist');
        list.innerHTML = '<div class="aia-hint" style="padding:10px">Загружаю…</div>';
        call('sessions').then(function(res) {
            if (!res.sessions.length) {
                list.innerHTML = '<div class="aia-hint" style="padding:10px">Диалогов пока нет</div>';
                return;
            }
            list.innerHTML = res.sessions.map(function(s) {
                var d = new Date(s.updated * 1000);
                return '<div class="aia-si' + (s.id === sid ? ' cur' : '') + '" data-open="' + esc(s.id) + '">' +
                    icon('history', 15) + '<span><b>' + esc(s.title) + '</b><small>' +
                    d.toLocaleDateString('ru-RU', {day: 'numeric', month: 'short'}) + ', ' +
                    d.toLocaleTimeString('ru-RU', {hour: '2-digit', minute: '2-digit'}) + '</small></span>' +
                    '<button class="aia-ib" type="button" data-del="' + esc(s.id) + '" title="Удалить">' + icon('trash', 15) +
                    '</button></div>';
            }).join('');
        });
    }

    var phone = window.matchMedia('(max-width:640px)');

    function setOpen(open) {
        panel.classList.toggle('open', open);
        $('aiagent-fab').style.display = open ? 'none' : '';
        // На телефоне панель закрывает весь экран: страницу под ней не прокручиваем.
        document.documentElement.classList.toggle('aia-lock', open && phone.matches);
        store('aiagent-open', open ? '1' : '0');
        fitViewport();
        // На телефоне фокус сразу открыл бы клавиатуру поверх диалога.
        if (open && !phone.matches) {
            input.focus();
        }
    }

    // Экранная клавиатура на телефоне уменьшает видимую область, а fixed-панель этого не замечает (iOS):
    // подгоняем высоту под visualViewport, чтобы поле ввода оставалось над клавиатурой.
    function fitViewport() {
        var vv = window.visualViewport;
        if (!vv || !phone.matches || !panel.classList.contains('open')) {
            panel.style.height = '';
            panel.style.top = '';
            return;
        }
        panel.style.height = vv.height + 'px';
        panel.style.top = vv.offsetTop + 'px';
    }
    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', fitViewport);
        window.visualViewport.addEventListener('scroll', fitViewport);
    }
    if (phone.addEventListener) {
        phone.addEventListener('change', function() {
            setOpen(panel.classList.contains('open'));
        });
    }

    function send(text) {
        if (busy || watching) {
            // Агент работает: сообщение уходит в очередь этого диалога и учитывается на следующем шаге.
            var el = add('aia-user pending', esc(text) + '<small>Учту на следующем шаге…</small>');
            el.setAttribute('data-text', text);
            call('send', {message: text}).then(function(res) {
                if (res.status !== 'queued') {
                    el.remove();
                    res.events.forEach(function(ev) {
                        render(ev, false);
                    });
                }
            }).catch(function(e) {
                el.remove();
                add('aia-error', esc(e.message));
            });
            return;
        }
        // Сообщение видно сразу; когда сервер вернёт его событием, черновик заменится.
        var mine = add('aia-user pending', esc(text || 'Прикрепляю файл.'));
        mine.setAttribute('data-text', text || 'Прикрепляю файл.');
        // Конструктор передаёт пакет материалов структурой: очередь шагов ведёт сервер, а не модель.
        var extra = {message: text};
        if (pendingTasks && text === pendingTasks.prompt) {
            extra.tasks = pendingTasks.tasks;
        }
        pendingTasks = null;
        run('send', extra);
    }

    root.addEventListener('click', function(e) {
        var t = e.target.closest('[data-act],[data-answer],[data-sugg],[data-open],[data-del]');
        if (!t) {
            return;
        }
        if (t.hasAttribute('data-answer')) {
            disableInteractive();
            send(t.getAttribute('data-answer'));
            return;
        }
        if (t.hasAttribute('data-sugg')) {
            input.value = t.getAttribute('data-sugg');
            input.focus();
            autosize();
            return;
        }
        if (t.hasAttribute('data-del')) {
            e.stopPropagation();
            var id = t.getAttribute('data-del');
            if (t.getAttribute('data-confirm') !== '1') {
                t.setAttribute('data-confirm', '1');
                t.style.opacity = 1;
                t.style.color = '#b91c1c';
                t.title = 'Нажмите ещё раз, чтобы удалить';
                return;
            }
            call('delete', {target: id}).then(function() {
                if (id === sid) {
                    sid = '';
                    load('new');
                }
                showSessions();
            });
            return;
        }
        if (t.hasAttribute('data-open')) {
            sid = t.getAttribute('data-open');
            $('aiagent-sessions').classList.remove('on');
            load('open');
            return;
        }
        var act = t.getAttribute('data-act');
        e.preventDefault();
        if (act === 'close') {
            setOpen(false);
        } else if (act === 'wide') {
            panel.classList.toggle('wide');
            store('aiagent-wide', panel.classList.contains('wide') ? '1' : '0');
        } else if (act === 'new') {
            $('aiagent-sessions').classList.remove('on');
            renderJob(null);
            load('new');
        } else if (act === 'sessions') {
            showSessions();
        } else if (act === 'sessions-close') {
            $('aiagent-sessions').classList.remove('on');
        } else if (act === 'approve' || act === 'cancel' || act === 'resume') {
            // Ответ на «Писать по плану» придёт только с готовым первым разделом: карточку показываем сразу.
            if (act === 'approve' && lastJob && lastJob.await) {
                renderJob(Object.assign({}, lastJob, {
                    await: false,
                    stages: lastJob.stages.map(function(st, k) {
                        return Object.assign({}, st, {state: k === 0 ? 'done' : (k === 1 ? 'active' : 'todo')});
                    }),
                    sections: lastJob.sections.map(function(sec, k) {
                        return Object.assign({}, sec, {state: k === 0 ? 'active' : 'todo'});
                    })
                }));
            }
            run(act);
        } else if (act === 'attach') {
            fileInput.click();
        } else if (act === 'stop') {
            call('stop');
            hint.textContent = 'Останавливаю…';
        }
    });
    // Переключатель модели: виден, только если доступно больше одной. Выбор хранится у пользователя на сервере.
    var providers = cfg.providers || {};
    if (Object.keys(providers).length > 1) {
        modelSel.innerHTML = Object.keys(providers).map(function(id) {
            return '<option value="' + esc(id) + '">' + esc(providers[id]) + '</option>';
        }).join('');
        modelSel.value = cfg.provider;
        modelSel.hidden = false;
        modelSel.addEventListener('change', function() {
            var want = modelSel.value;
            modelSel.disabled = true;
            call('provider', {provider: want}).then(function(res) {
                cfg.provider = res.provider;
                modelSel.value = res.provider;
            }).catch(function(err) {
                modelSel.value = cfg.provider;
                add('aia-error', esc(err.message));
            }).then(function() {
                modelSel.disabled = false;
            });
        });
    }

    $('aiagent-fab').addEventListener('click', function() {
        setOpen(true);
    });

    // Файл загружается сразу и уходит в личную базу знаний, к диалогу привязывается со следующим сообщением.
    log.addEventListener('scroll', updateDown, {passive: true});
    $('aiagent-down').addEventListener('click', function() {
        log.scrollTop = log.scrollHeight;
    });

    function uploadFile(file) {
        var chip = document.createElement('span');
        chip.className = 'aia-chip';
        chip.innerHTML = '<i class="aia-spin" style="width:10px;height:10px"></i>' + esc(file.name);
        filesEl.appendChild(chip);
        uploading++;
        updateGo();
        var fd = new FormData();
        fd.append('file', file);
        return fetch(cfg.upload, {method: 'POST', credentials: 'same-origin', body: fd}).then(function(r) {
            return r.json();
        }).then(function(res) {
            if (res.error) {
                throw new Error(res.error);
            }
            chip.innerHTML = icon('doc', 12) + esc(file.name) + ' · ' + Math.max(1, Math.round(res.attachment.chars / 1000)) +
                ' тыс. знаков';
        }).catch(function(e) {
            chip.remove();
            add('aia-error', esc(file.name + ': ' + e.message));
            throw e;
        }).finally(function() {
            uploading--;
            updateGo();
        });
    }
    fileInput.addEventListener('change', function() {
        var file = fileInput.files[0];
        fileInput.value = '';
        if (file) { uploadFile(file).catch(function() {}); }
    });
    var pendingTasks = null;
    window.LOCAL_AIAGENT_BRIDGE = {
        prepare: async function(prompt, file) {
            if (busy || watching || uploading) { throw new Error('В агенте уже идёт работа. Дождитесь завершения или поставьте её на паузу.'); }
            if (input.value.trim() && input.value !== prompt) { throw new Error('В панели агента есть неотправленный текст. Отправьте или очистите его перед выбором новой задачи.'); }
            if (!$('aiagent-panel').classList.contains('open')) { $('aiagent-fab').click(); }
            if (file) { await uploadFile(file); }
            input.value = prompt || '';
            autosize(); input.focus();
        },
        // Конструктор курсов отправляет задачу из своей карточки сразу: сообщение уходит как от пользователя.
        send: async function(prompt, file, tasks) {
            await window.LOCAL_AIAGENT_BRIDGE.prepare(prompt, file);
            pendingTasks = tasks ? {prompt: (prompt || '').trim(), tasks: tasks} : null;
            $('aiagent-form').requestSubmit();
        }
    };

    function autosize() {
        input.style.height = 'auto';
        input.style.height = Math.min(180, input.scrollHeight) + 'px';
        updateGo();
    }
    input.addEventListener('input', autosize);

    $('aiagent-form').addEventListener('submit', function(e) {
        e.preventDefault();
        var text = input.value.trim();
        if ((busy || watching) && !text) {
            call('stop');
            hint.textContent = 'Останавливаю…';
            return;
        }
        if (!text && !filesEl.children.length) {
            return;
        }
        if (uploading) {
            hint.textContent = 'Дождитесь, пока файл загрузится';
            return;
        }
        input.value = '';
        filesEl.innerHTML = '';
        autosize();
        send(text);
    });
    input.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            $('aiagent-form').requestSubmit();
        }
    });

    if (store('aiagent-wide') === '1') {
        panel.classList.add('wide');
    }
    if (store('aiagent-open') === '1') {
        setOpen(true);
    }
    sid = store('aiagent-session') || '';
    updateGo();
    load('history');
})();
