(function () {
    'use strict';

    const prefix = 'shbook:reading-progress:';
    const endpoint = '/api/v1/reading-progress.php';
    const retryDelays = [2000, 5000, 15000, 30000];
    const resumeHash = '#read-resume';
    const pendingResumeHash = '#read-resume-pending';
    const resolvedResumeHash = '#read-resume-resolved';
    const memory = new Map();
    const stores = new Map();
    const integer = (value) => {
        if (typeof value === 'string' && /^\d+$/.test(value)) value = Number(value);
        return Number.isSafeInteger(value) && value >= 0 ? value : null;
    };
    const samePosition = (a, b) => a && b && a.chapter_id === b.chapter_id && a.offset === b.offset;
    const sameRecord = (a, b) => a === b || (samePosition(a, b) && a.updated_at === b.updated_at);

    function chapterAddress(element, chapter) {
        const template = element.dataset.chapterUrl;
        return template?.includes('{chapter}') ? new URL(template.replace('{chapter}', chapter), document.baseURI) : null;
    }

    function readStorage(key) {
        try { return JSON.parse(localStorage.getItem(key)); }
        catch (_) { return memory.get(key); }
    }

    function writeStorage(key, state) {
        memory.set(key, state);
        try { localStorage.setItem(key, JSON.stringify(state)); }
        catch (_) { /* 浏览器禁用存储时仍保留当前页面的进度。 */ }
    }

    function progressOf(value, book) {
        if (!value || integer(value.book_id) !== book) return null;
        const chapter = integer(value.chapter_id);
        const offset = integer(value.offset);
        const updated = integer(value.updated_at);
        if (chapter === null || offset === null || updated === null) return null;
        return {book_id: book, chapter_id: chapter, offset, updated_at: updated};
    }

    function guestChapter(book) {
        const raw = typeof window.getcookie === 'function' ? window.getcookie('Readed') : '';
        for (const pair of (raw || '').split(',')) {
            const match = /^(\d+)-(\d+)$/.exec(pair);
            if (match && integer(match[1]) === book && integer(match[2])) return Number(match[2]);
        }
        return 0;
    }

    function rememberGuestChapter(book, chapter) {
        if (typeof window.getcookie !== 'function' || typeof window.setcookie !== 'function') return;
        const older = (window.getcookie('Readed') || '').split(',').filter((pair) => {
            const match = /^(\d+)-(\d+)$/.exec(pair);
            return match && integer(match[1]) && integer(match[1]) !== book && integer(match[2]);
        });
        if (chapter) older.unshift(`${book}-${chapter}`);
        window.setcookie('Readed', older.slice(0, 150).join(','), 30);
    }

    async function request(book, owner, pending, keepalive) {
        const query = new URLSearchParams({book_id: book, expected_owner: owner});
        const options = {credentials: 'same-origin', cache: 'no-store', redirect: 'error'};
        // 离开页面时让浏览器完成写入，普通请求超时后走重试。
        const controller = !keepalive && typeof AbortController === 'function' ? new AbortController() : null;
        let timeout;
        if (controller) {
            options.signal = controller.signal;
            timeout = setTimeout(() => controller.abort(), 5000);
        }
        if (pending) {
            options.method = 'POST';
            options.headers = {'Content-Type': 'application/json', 'X-Shbook-Progress': '1'};
            options.body = JSON.stringify(pending);
            options.keepalive = keepalive;
        }
        try {
            const response = await fetch(`${endpoint}?${query}`, options);
            if (response.status === 401 || response.status === 403 || response.status === 409) return {authChanged: true};
            if (pending && (response.status === 400 || response.status === 404)) return {rejected: true};
            if (!response.ok) throw new Error('progress response');
            const result = await response.json();
            if (result.code === 401 || result.code === 403 || result.code === 409) return {authChanged: true};
            if (pending && (result.code === 400 || result.code === 404)) return {rejected: true};
            if (result.code !== 0 || !result.data || !Object.prototype.hasOwnProperty.call(result.data, 'progress')) throw new Error('progress data');
            const progress = progressOf(result.data.progress, book);
            if (result.data.progress !== null && !progress) throw new Error('progress position');
            return {progress, deletedAt: integer(result.data.deleted_at) || 0};
        } finally {
            clearTimeout(timeout);
        }
    }

    function progressStore(book, owner) {
        const key = prefix + (owner ? `member:${owner}:` : 'guest:') + book;
        if (stores.has(key)) return stores.get(key);

        let sending;
        let refreshing;
        let retry;
        let attempt = 0;
        let authChanged = false;
        const listeners = new Set();

        function state() {
            const value = readStorage(key) || {};
            return {
                progress: progressOf(value.progress, book),
                pending: progressOf(value.pending, book),
                deletedAt: integer(value.deletedAt) || 0,
            };
        }

        function position() {
            if (authChanged) return null;
            const saved = state();
            if (saved.progress || owner) return saved.progress;
            const chapter = guestChapter(book);
            return chapter ? {book_id: book, chapter_id: chapter, offset: 0, updated_at: 0} : null;
        }

        function notify(synced = false) {
            listeners.forEach((listener) => listener(synced));
        }

        function reconcile(result, refreshStart) {
            if (result.authChanged) {
                authChanged = true;
                clearTimeout(retry);
                notify();
                return;
            }
            const saved = state();
            saved.deletedAt = Math.max(saved.deletedAt, result.deletedAt);
            if (saved.deletedAt) {
                if (saved.progress && saved.progress.updated_at <= saved.deletedAt) saved.progress = null;
                if (saved.pending && saved.pending.updated_at <= saved.deletedAt) saved.pending = null;
            }
            const remote = result.progress;
            const currentRemote = remote && (!saved.deletedAt || remote.updated_at > saved.deletedAt) ? remote : null;
            // 已同步的缓存只用于离线阅读。保留离线写入及请求期间的新位置。
            if (refreshStart && !saved.pending && sameRecord(saved.progress, refreshStart.progress)) {
                saved.progress = currentRemote;
            } else if (currentRemote && (!saved.progress || saved.progress.updated_at <= currentRemote.updated_at)) {
                saved.progress = currentRemote;
            }
            if (currentRemote && saved.pending?.updated_at <= currentRemote.updated_at) saved.pending = null;
            writeStorage(key, saved);
            notify(!!refreshStart);
        }

        function scheduleRetry() {
            if (retry || authChanged) return;
            const delay = retryDelays[Math.min(attempt++, retryDelays.length - 1)];
            retry = setTimeout(() => {
                retry = null;
                refresh();
            }, delay);
        }

        function flush(keepalive = false) {
            const pending = owner && !authChanged && state().pending;
            if (!pending || navigator.onLine === false) return Promise.resolve();
            if (sending && (!keepalive || (sending.keepalive && sending.timestamp === pending.updated_at))) return sending.promise;
            const active = {timestamp: pending.updated_at, keepalive};
            active.promise = request(book, owner, pending, keepalive).then((result) => {
                if (result.rejected) {
                    const saved = state();
                    if (saved.pending?.updated_at === pending.updated_at && samePosition(saved.pending, pending)) {
                        saved.pending = null;
                        if (saved.progress?.updated_at === pending.updated_at && samePosition(saved.progress, pending)) saved.progress = null;
                        writeStorage(key, saved);
                        notify();
                    }
                    return;
                }
                reconcile(result);
                if (!result.authChanged && state().pending?.updated_at === pending.updated_at) scheduleRetry();
                else attempt = 0;
            }).catch(scheduleRetry).finally(() => {
                if (sending !== active) return;
                sending = null;
                const next = state().pending;
                if (next && next.updated_at > pending.updated_at && !document.hidden) flush();
            });
            sending = active;
            return active.promise;
        }

        function refresh() {
            if (!owner || authChanged || navigator.onLine === false) return Promise.resolve(false);
            if (refreshing) return refreshing;
            const start = state();
            refreshing = request(book, owner).then((result) => {
                reconcile(result, start);
                flush();
                return !result.authChanged;
            }).catch(() => {
                scheduleRetry();
                return false;
            }).finally(() => { refreshing = null; });
            return refreshing;
        }

        function save(chapter, offset) {
            if (authChanged) return;
            const saved = state();
            const record = {
                book_id: book,
                chapter_id: chapter,
                offset,
                updated_at: Math.max(Date.now(), saved.deletedAt + 1, (saved.progress?.updated_at || 0) + 1),
            };
            if (samePosition(saved.progress, record)) return;
            saved.progress = record;
            saved.pending = owner ? record : null;
            writeStorage(key, saved);
            if (!owner) rememberGuestChapter(book, chapter);
            notify();
        }

        function discardGuest(expected) {
            const saved = position();
            if (owner || !samePosition(saved, expected) || saved.updated_at !== expected.updated_at) return;
            writeStorage(key, {});
            rememberGuestChapter(book, 0);
            notify();
        }

        const store = {position, save, refresh, flush, discardGuest, listen: (listener) => listeners.add(listener)};
        stores.set(key, store);
        window.addEventListener('online', refresh);
        window.addEventListener('storage', (event) => {
            if (event.key === key || event.key === null) notify();
        });
        return store;
    }

    function mountDetail(link) {
        const book = integer(link.dataset.bookId);
        if (!book) return;
        const owner = integer(link.dataset.owner);
        const store = progressStore(book, owner);
        const first = new URL(link.href);
        first.hash = owner ? pendingResumeHash : '';
        let refreshing;
        let checked = false;
        let navigating = false;
        function render() {
            const chapter = store.position()?.chapter_id;
            const target = chapter && (!owner || checked || navigator.onLine === false) && chapterAddress(link, chapter);
            if (target) target.hash = owner && !checked ? pendingResumeHash : resumeHash;
            // 未确认账号记录时，首章入口也需要等阅读器重新核实进度。
            link.href = (target || first).href;
            link.textContent = chapter ? '继续阅读' : '开始阅读';
        }
        function refresh() {
            if (refreshing) return refreshing;
            checked = false;
            refreshing = store.refresh().then((result) => {
                checked = result;
            }).finally(() => {
                refreshing = null;
                render();
            });
            render();
            return refreshing;
        }
        async function checkChapter(href) {
            const target = new URL(href);
            if (target.origin !== location.origin || navigator.onLine === false || typeof AbortController !== 'function') return;
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 800);
            try {
                const response = await fetch(target, {method: 'HEAD', credentials: 'same-origin', signal: controller.signal});
                return response.status === 404 || response.status === 410;
            } catch (_) {
                return false;
            } finally {
                clearTimeout(timer);
            }
        }
        link.addEventListener('click', async (event) => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const guestResume = !owner && store.position()?.chapter_id;
            if (!owner && !guestResume) return;
            event.preventDefault();
            if (navigating) return;
            navigating = true;
            if (owner) await refresh();
            if (guestResume) {
                const expected = store.position();
                if (expected && await checkChapter(link.href)) store.discardGuest(expected);
            }
            navigating = false;
            location.assign(link.href);
        });
        store.listen(render);
        refresh();
        window.addEventListener('pageshow', (event) => { if (event.persisted) refresh(); });
        window.addEventListener('popstate', refresh);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    }

    const blockElements = new Set(['P', 'DIV', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'LI', 'BLOCKQUOTE', 'SECTION', 'ARTICLE']);
    const ignored = 'script,style,template,.review,.sh-paracomment-btn,.arcaxd,#arcaxd,[data-progress-ignore]';

    function chapterText(root, initial) {
        const units = [];
        function add(node) {
            if (node.nodeType === Node.TEXT_NODE) {
                const text = node.data;
                for (let i = 0; i < text.length; i++) {
                    const char = text[i];
                    if (char === '\r' && text[i + 1] === '\n') continue;
                    units.push({char: char === ' ' ? ' ' : char, node, index: i});
                }
                return;
            }
            if (node.nodeType !== Node.ELEMENT_NODE || node.matches(ignored) || (initial && node !== root && node.hasAttribute('data-reading-chapter'))) return;
            if (node.tagName !== 'BR') node.childNodes.forEach(add);
            if (node.tagName === 'BR' || (blockElements.has(node.tagName) && !node.matches('.box,[data-reading-chapter]'))) {
                units.push({char: '\n'});
            }
        }
        add(root);

        // 与 App 正文 HTML 转纯文本一致，同时保留每个 UTF-16 代码单元的 DOM 位置。
        const normalized = [];
        for (const unit of units) {
            const previous = normalized[normalized.length - 1];
            if (unit.char === '\n') {
                while (/[ \t]/.test(normalized[normalized.length - 1]?.char || '')) normalized.pop();
                if (normalized[normalized.length - 1]?.char === '\n' && normalized[normalized.length - 2]?.char === '\n') continue;
            } else if (/[ \t]/.test(unit.char) && previous?.char === '\n') {
                continue;
            }
            normalized.push(unit);
        }
        const text = normalized.map(({char}) => char).join('');
        // Dart trim 使用 Unicode White_Space，并额外包含 BOM。
        const leading = text.match(/^[\p{White_Space}﻿]*/u)[0].length;
        const trailing = text.match(/[\p{White_Space}﻿]*$/u)[0].length;
        return normalized.slice(leading, text.length - trailing);
    }

    function rangeRect(range, unit) {
        const text = unit.node.data;
        let start = unit.index;
        if (start > 0 && /[\uDC00-\uDFFF]/.test(text[start]) && /[\uD800-\uDBFF]/.test(text[start - 1])) start--;
        range.setStart(unit.node, start);
        range.setEnd(unit.node, start + (text.codePointAt(start) > 0xffff ? 2 : 1));
        return range.getBoundingClientRect();
    }

    function mountReader(meta) {
        const book = integer(meta.dataset.bookId);
        const chapter = integer(meta.dataset.chapterId);
        if (!book || !chapter) return;
        const owner = integer(meta.dataset.owner);
        const store = progressStore(book, owner);
        const frame = document.getElementById('content-box');
        const pcBar = document.querySelector('.sh-readbar');
        const range = document.createRange();
        const navigation = window.performance?.getEntriesByType('navigation')[0]?.type;
        const historyEntry = navigation === 'back_forward' || navigation === 'reload';
        const canRedirectResume = location.hash === resumeHash || location.hash === pendingResumeHash;
        const resuming = canRedirectResume || location.hash === resolvedResumeHash;
        let checkingResume = !!owner && canRedirectResume && !historyEntry;
        let resumeInput = false;
        let resumeRetryScheduled = false;
        let redirecting = false;
        const initialAddress = location.pathname + location.search;
        let body;
        let sections = [];
        let rebuilding = true;
        let ready = false;
        let opened = false;
        let interacted = false;
        let observation;
        let saveTimer;
        let sendTimer;
        let last;
        let restoring = false;
        let canWriteOnOpen = !owner || !!store.position();

        function rebuild() {
            body = document.getElementById('bodybox') || document.getElementById('shReadContent');
            if (!body) return;
            if (observation) observation.disconnect();
            observation = new MutationObserver(changed);
            observation.observe(body, {childList: true, subtree: true, characterData: true});
            rebuilding = false;
            const locked = meta.dataset.locked === '1';
            const initial = locked || body.querySelector('#url2disk') ? [] : chapterText(body, true);
            sections = [{chapter, units: initial}];
            body.querySelectorAll('[data-reading-chapter]').forEach((element) => {
                const id = integer(element.dataset.readingChapter);
                if (id && !element.querySelector('#url2disk,#lastchapter,.tip_')) {
                    sections.push({chapter: id, units: chapterText(element, false)});
                }
            });
            for (const section of sections) {
                section.visible = [];
                section.units.forEach((unit, offset) => {
                    if (unit.node && !/^[\p{White_Space}﻿\uDC00-\uDFFF]$/u.test(unit.char)) section.visible.push({unit, offset});
                });
            }
        }

        function changed() {
            rebuilding = true;
            if (!opened) open();
        }

        function paged() {
            return frame && (frame.classList.contains('lr') || frame.classList.contains('ud'));
        }

        function lineTop() {
            return pcBar ? Math.max(0, pcBar.getBoundingClientRect().bottom) + 4 : 4;
        }

        function current() {
            if (rebuilding) rebuild();
            const top = lineTop();
            if (paged()) {
                const page = Math.max(0, (integer(document.getElementById('pg01')?.textContent) || 1) - 1);
                const element = body?.querySelectorAll(':scope > .box')[page];
                const first = sections[0]?.visible.find(({unit}) => element?.contains(unit.node));
                return first ? {chapter_id: chapter, offset: first.offset} : null;
            }
            for (const section of sections) {
                const items = section.visible;
                if (!items.length) continue;
                // 按正文顺序二分查找视口顶部的第一行，跨章滚动时记录实际可见章节。
                let low = 0;
                let high = items.length;
                while (low < high) {
                    const mid = (low + high) >>> 1;
                    if (rangeRect(range, items[mid].unit).bottom <= top) low = mid + 1;
                    else high = mid;
                }
                if (low < items.length) {
                    if (rangeRect(range, items[low].unit).top < window.innerHeight) {
                        return {chapter_id: section.chapter, offset: items[low].offset};
                    }
                    return null;
                }
            }
            for (let i = sections.length - 1; i >= 0; i--) {
                const section = sections[i];
                const end = section.visible[section.visible.length - 1];
                if (end) return {chapter_id: section.chapter, offset: end.offset};
            }
            return null;
        }

        function restore(offset, section) {
            if (!section?.visible.length) return;
            const item = section.visible.find((entry) => entry.offset >= offset) || section.visible[section.visible.length - 1];
            restoring = true;
            if (paged()) {
                const page = item.unit.node.parentElement.closest('#bodybox > .box');
                const pages = Array.from(body.querySelectorAll(':scope > .box'));
                const index = pages.indexOf(page);
                if (index >= 0) {
                    const side = frame.classList.contains('lr') ? 'left' : 'top';
                    const dimension = side === 'left' ? page.offsetWidth : page.offsetHeight;
                    body.style[side] = `${-index * dimension}px`;
                    document.getElementById('pg01').textContent = index + 1;
                }
            } else {
                window.scrollBy({top: rangeRect(range, item.unit).top - lineTop(), behavior: 'instant'});
            }
            requestAnimationFrame(() => requestAnimationFrame(() => { restoring = false; }));
        }

        function applyResume(saved) {
            if ((location.hash && ![resumeHash, pendingResumeHash, resolvedResumeHash].includes(location.hash)) ||
                interacted || saved?.chapter_id !== chapter || !saved.offset) return;
            restore(saved.offset, sections[0]);
        }

        function resolveResume() {
            if (!checkingResume || redirecting) return;
            if ((location.hash && location.hash !== resumeHash && location.hash !== pendingResumeHash) ||
                (resumeInput && address !== initialAddress)) {
                checkingResume = false;
                return;
            }
            const saved = store.position();
            if (saved?.chapter_id && saved.chapter_id !== chapter) {
                const target = chapterAddress(meta, saved.chapter_id);
                if (target && target.origin === location.origin) {
                    target.hash = resolvedResumeHash;
                    redirecting = true;
                    location.replace(target.href);
                    return;
                }
            }
            if (saved?.chapter_id) {
                checkingResume = false;
            } else if (!resumeRetryScheduled) {
                // 详页查询后另一个设备可能刚上传进度。主动阅读前仍可跟进新位置。
                resumeRetryScheduled = true;
                setTimeout(() => { if (checkingResume) store.refresh(); }, retryDelays[0]);
            }
            if (opened) {
                if (rebuilding) rebuild();
                applyResume(saved);
                last = current();
            }
        }

        function open() {
            if (!ready || opened || redirecting) return;
            if (rebuilding) rebuild();
            if (!sections[0]?.visible.length) return;
            opened = true;
            const saved = store.position();
            if (!checkingResume || navigator.onLine === false) applyResume(saved);
            last = current();
            // 继续阅读和历史导航保留已有锚点，主动选择章节则从该章开始记录。
            if (historyEntry || resuming || saved?.chapter_id === chapter) return;
            if (interacted) commit(last);
            else if (canWriteOnOpen) commit({chapter_id: chapter, offset: 0});
        }

        function commit(position) {
            if (!position) return;
            last = position;
            store.save(position.chapter_id, position.offset);
            clearTimeout(sendTimer);
            sendTimer = setTimeout(() => store.flush(), 750);
        }

        function capture() {
            clearTimeout(saveTimer);
            saveTimer = null;
            if (!opened || restoring || checkingResume) return;
            const position = current();
            if (position && !samePosition(position, last)) commit(position);
        }

        function moved() {
            if (restoring || document.hidden) return;
            if (checkingResume) {
                if (!resumeInput || (!resumeRetryScheduled && navigator.onLine !== false)) return;
                checkingResume = false;
            } else if (owner && resuming && !interacted && !resumeInput) {
                // 延迟布局和自动滚动不应替换已恢复的位置。
                return;
            }
            interacted = true;
            if (!ready) return;
            clearTimeout(saveTimer);
            saveTimer = setTimeout(capture, 200);
        }

        function repaginated() {
            rebuilding = true;
            if (!opened || !last || !paged()) return;
            rebuild();
            restore(last.offset, sections[0]);
            last = current();
        }

        function leave() {
            if (saveTimer) capture();
            clearTimeout(sendTimer);
            store.flush(true);
        }

        if (owner && resuming) {
            const input = (event) => { if (event.isTrusted) resumeInput = true; };
            for (const name of ['wheel', 'touchmove', 'pointerdown', 'keydown', 'click']) {
                window.addEventListener(name, input, {capture: true, passive: true});
            }
        }
        // WAP 翻页动画会调整正文位置，并同步更新页码。
        const pageNumber = document.getElementById('pg01');
        if (pageNumber) new MutationObserver(moved).observe(pageNumber, {childList: true, subtree: true, characterData: true});
        window.addEventListener('scroll', moved, {passive: true});
        window.addEventListener('pagehide', leave);
        window.addEventListener('pageshow', (event) => { if (event.persisted) store.refresh(); });
        document.addEventListener('visibilitychange', () => { if (document.hidden) leave(); else store.refresh(); });
        document.addEventListener('shbook-reader-body', (event) => {
            if (event.detail?.unlocked) meta.dataset.locked = '0';
            changed();
        });
        document.addEventListener('shbook-reader-layout', repaginated);
        let address = initialAddress;
        document.addEventListener('shbook-reader-chapter', () => { address = location.pathname + location.search; });
        window.addEventListener('popstate', () => {
            if (address !== location.pathname + location.search) location.reload();
        });
        const resume = () => { if (!ready) { ready = true; open(); } };
        if (checkingResume) {
            store.listen((synced) => {
                if (!synced) return;
                resolveResume();
                resume();
            });
            store.refresh();
            setTimeout(resume, 800);
            return;
        }
        const initialRequest = store.refresh();
        if (store.position() || !owner) {
            // 优先使用已缓存的锚点。网络结果更新本地缓存，无需打断继续阅读。
            requestAnimationFrame(resume);
        } else {
            setTimeout(resume, 800);
            initialRequest.then((synced) => {
                canWriteOnOpen = !!synced;
                if (opened && synced) {
                    if (rebuilding) rebuild();
                    applyResume(store.position());
                    if (!interacted) last = current();
                }
                resume();
            });
        }
    }

    function init() {
        const link = document.querySelector('[data-reading-cta]');
        const reader = document.querySelector('[data-reading-reader]');
        if (link) mountDetail(link);
        if (reader) mountReader(reader);
        const owner = integer((link || reader)?.dataset.owner);
        if (!owner) return;
        // 访问同一账号的其他作品时，也重试离线留下的写入。
        const memberPrefix = `${prefix}member:${owner}:`;
        function retryPending() {
            try {
                Object.keys(localStorage).forEach((key) => {
                    if (!key.startsWith(memberPrefix) || !readStorage(key)?.pending) return;
                    const book = integer(key.slice(memberPrefix.length));
                    if (book) progressStore(book, owner).refresh();
                });
            } catch (_) { /* 允许浏览器禁用存储。 */ }
        }
        retryPending();
        window.addEventListener('online', retryPending);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
