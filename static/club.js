(() => {
    'use strict';

    const toast = document.querySelector('[data-club-toast], #club-toast');
    let toastTimer = null;
    function showToast(message) {
        if (!toast || typeof message !== 'string' || !message) return;
        toast.textContent = message;
        toast.hidden = false;
        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(() => { toast.hidden = true; }, 2400);
    }
    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target.closest('button[data-club-coming-soon]') : null;
        if (!target) return;
        showToast(target.dataset.clubComingSoon || '该功能暂未开放');
    });

    if (typeof fetch === 'function' && typeof window.crypto?.getRandomValues === 'function') {
        for (const form of document.querySelectorAll('[data-club-like-form]')) {
            const button = form.querySelector('[data-club-like-toggle]');
            const key = form.elements.namedItem('request_key');
            let action;
            try {
                action = new URL(form.action, window.location.href);
            } catch {
                continue;
            }
            if (button && key instanceof HTMLInputElement && action.origin === window.location.origin) {
                button.disabled = false;
                button.dataset.clubLikeEnhanced = 'true';
            }
        }
        document.addEventListener('submit', async (event) => {
            const form = event.target;
            if (event.defaultPrevented || !(form instanceof HTMLFormElement) || !form.matches('[data-club-like-form]')) return;
            const button = form.querySelector('[data-club-like-toggle]');
            const counter = form.querySelector('[data-club-like-count]');
            const key = form.elements.namedItem('request_key');
            if (!button || !counter || !(key instanceof HTMLInputElement) || button.dataset.clubLikeEnhanced !== 'true') return;

            event.preventDefault();
            if (button.getAttribute('aria-disabled') === 'true') return;
            button.setAttribute('aria-disabled', 'true');
            button.setAttribute('aria-busy', 'true');
            try {
                const response = await fetch(form.action, {
                    method: 'POST', mode: 'same-origin', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                    headers: {'Accept': 'application/json'}, body: new URLSearchParams(new FormData(form)),
                    signal: window.AbortSignal?.timeout?.(12000),
                });
                const payload = await response.json();
                if (!response.ok) {
                    showToast(typeof payload?.error === 'string' ? payload.error : '暂时无法点赞，请稍后再试。');
                    return;
                }
                if (typeof payload?.liked !== 'boolean' || !Number.isSafeInteger(payload.count) || payload.count < 0) {
                    throw new Error('Invalid like response');
                }

                // Keep the same key until success, so a retry after a network error cannot double-toggle.
                key.value = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
                button.setAttribute('aria-pressed', String(payload.liked));
                button.setAttribute('aria-label', payload.liked ? `已点赞，${payload.count} 个赞，点击取消` : `点赞，${payload.count} 个赞`);
                const label = button.querySelector('[data-club-like-label]');
                if (label) label.textContent = payload.liked ? '已点赞' : '点赞';
                counter.textContent = String(payload.count);
                counter.hidden = payload.count === 0;
                showToast(payload.liked ? '已点赞' : '已取消点赞');
            } catch {
                showToast('暂时无法点赞，请稍后再试。');
            } finally {
                button.removeAttribute('aria-disabled');
                button.removeAttribute('aria-busy');
            }
        });
    }

    const picker = document.querySelector('[data-club-picker]');
    if (!picker || picker.disabled || typeof fetch !== 'function') return;

    const searchPanel = picker.querySelector('[data-club-search]');
    const searchBox = picker.querySelector('[data-club-query]');
    const searchButton = picker.querySelector('[data-club-search-button]');
    const searchStatus = picker.querySelector('[data-club-search-status]');
    const results = picker.querySelector('[data-club-results]');
    const selected = picker.querySelector('[data-club-selected]');
    const countLabel = picker.querySelector('[data-club-selected-count]');
    const template = picker.querySelector('[data-club-book-template]');
    const maxBooks = 3;
    const checkbox = 'input[name="book_ids[]"]';
    const rows = () => Array.from(selected.children);
    let searchVersion = 0;
    let searchRequest = null;

    function refreshSelection(message = '') {
        const books = rows();
        const ids = new Set(books.map((row) => row.querySelector(checkbox).value));
        for (const [index, row] of books.entries()) {
            const up = row.querySelector('[data-club-order="up"]');
            const down = row.querySelector('[data-club-order="down"]');
            const remove = row.querySelector('[data-club-order="remove"]');
            const title = row.querySelector('[data-club-book-title]').textContent;
            up.disabled = index === 0;
            down.disabled = index === books.length - 1;
            up.setAttribute('aria-label', `上移：${title}`);
            down.setAttribute('aria-label', `下移：${title}`);
            remove.setAttribute('aria-label', `移除：${title}`);
        }
        countLabel.textContent = `${message ? `${message}。` : ''}已选 ${books.length} / ${maxBooks} 本`;
        for (const button of results.querySelectorAll('[data-club-add]')) {
            const alreadySelected = ids.has(button.dataset.clubAdd);
            button.disabled = alreadySelected || books.length >= maxBooks;
            button.textContent = alreadySelected ? '已选' : (button.disabled ? '已满' : '添加');
        }
        for (const button of picker.querySelectorAll('[data-club-shelf-add]')) {
            const alreadySelected = ids.has(button.dataset.bookId);
            button.disabled = alreadySelected || books.length >= maxBooks;
            button.textContent = alreadySelected ? '已选' : (button.disabled ? '已满' : '添加');
        }
    }

    function enhanceRow(row) {
        row.querySelector('[data-club-fallback]').hidden = true;
        row.querySelector('[data-club-row-buttons]').hidden = false;
    }

    function coverImage(container, source) {
        if (typeof source !== 'string' || !source) return;
        let url;
        try {
            url = new URL(source, window.location.origin);
        } catch {
            return;
        }
        if (url.username || url.password || (url.origin !== window.location.origin && url.protocol !== 'https:')) return;
        const image = document.createElement('img');
        image.src = url.href;
        image.alt = '';
        image.loading = 'lazy';
        image.decoding = 'async';
        container.append(image);
    }

    function addBook(book) {
        const id = String(book.id);
        const books = rows();
        if (books.length >= maxBooks || books.some((row) => row.querySelector(checkbox).value === id)) return;
        const row = template.content.firstElementChild.cloneNode(true);
        row.querySelector(checkbox).value = id;
        row.querySelector('[data-club-book-title]').textContent = book.title;
        row.querySelector('[data-club-book-author]').textContent = book.author;
        coverImage(row.querySelector('[data-club-cover]'), book.cover_url);
        enhanceRow(row);
        selected.append(row);
        refreshSelection(`已添加《${book.title}》`);
        row.querySelector('[data-club-order="remove"]').focus();
    }

    function shelfBook(button) {
        return {
            id: Number(button.dataset.bookId),
            title: button.dataset.bookTitle || '',
            author: button.dataset.bookAuthor || '',
            cover_url: button.dataset.bookCover || '',
        };
    }

    function showResults(books) {
        for (const book of books) {
            const row = template.content.firstElementChild.cloneNode(true);
            row.removeAttribute('data-club-book');
            row.querySelector('[data-club-fallback]').remove();
            row.querySelector('[data-club-row-buttons]').remove();
            row.querySelector('[data-club-book-title]').textContent = book.title;
            row.querySelector('[data-club-book-author]').textContent = book.author;
            coverImage(row.querySelector('[data-club-cover]'), book.cover_url);

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'club-button club-button--quiet';
            button.dataset.clubAdd = String(book.id);
            button.setAttribute('aria-label', `添加《${book.title}》`);
            button.addEventListener('click', () => addBook(book));
            row.append(button);
            results.append(row);
        }
        results.hidden = books.length === 0;
        refreshSelection();
    }

    function invalidateSearch() {
        searchVersion += 1;
        searchRequest?.abort();
        searchRequest = null;
        results.replaceChildren();
        results.hidden = true;
        searchStatus.textContent = '';
        return searchVersion;
    }

    async function searchBooks() {
        const current = invalidateSearch();
        const query = searchBox.value.trim();
        if (!query || Array.from(query).length > 30) {
            searchStatus.textContent = '请输入 1～30 字的书名或作者名。';
            searchBox.focus();
            return;
        }
        searchStatus.textContent = '正在查找作品…';
        const request = typeof AbortController === 'function' ? new AbortController() : null;
        searchRequest = request;
        try {
            const params = new URLSearchParams({q: query});
            const response = await fetch(`/club/api/books?${params}`, {
                mode: 'same-origin', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: {'Accept': 'application/json'}, signal: request?.signal,
            });
            if (current !== searchVersion) return;
            if (response.status === 401 || response.status === 403) {
                searchStatus.textContent = '选书需要有效登录。请重新登录后再试。';
                return;
            }
            if (response.status === 429) {
                searchStatus.textContent = '搜索太频繁。请稍等，再点「搜索」。';
                return;
            }
            if (response.status === 422) {
                searchStatus.textContent = '请检查关键词，输入 1～30 字的书名或作者名后重试。';
                return;
            }
            if (!response.ok) throw new Error('Search failed');
            const payload = await response.json();
            if (current !== searchVersion) return;
            if (!Array.isArray(payload)) throw new Error('Invalid search response');
            const books = payload.filter((book) => book && Number.isSafeInteger(book.id) && book.id > 0
                && typeof book.title === 'string' && typeof book.author === 'string').slice(0, 10);
            showResults(books);
            searchStatus.textContent = books.length ? `找到 ${books.length} 本作品。` : '没有找到匹配的作品，换个关键词试试。';
        } catch {
            if (current === searchVersion) searchStatus.textContent = '暂时无法搜索。可再次点击「搜索」重试。';
        } finally {
            if (current === searchVersion) searchRequest = null;
        }
    }

    for (const row of rows()) {
        if (row.querySelector(checkbox).checked) enhanceRow(row);
        else row.remove();
    }
    refreshSelection();
    searchPanel.hidden = false;
    searchButton.addEventListener('click', searchBooks);
    searchBox.addEventListener('input', invalidateSearch);
    searchBox.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        if (!event.isComposing) searchBooks();
    });

    selected.addEventListener('click', (event) => {
        const button = event.target.closest('[data-club-order]');
        if (!button || button.disabled) return;
        const row = button.closest('[data-club-book]');
        const title = row.querySelector('[data-club-book-title]').textContent;
        const action = button.dataset.clubOrder;
        if (action === 'remove') {
            const adjacent = row.nextElementSibling || row.previousElementSibling;
            row.remove();
            refreshSelection(`已移除《${title}》`);
            (adjacent?.querySelector('[data-club-order="remove"]') || searchBox).focus();
        } else if (action === 'up' || action === 'down') {
            const adjacent = action === 'up' ? row.previousElementSibling : row.nextElementSibling;
            if (!adjacent) return;
            if (action === 'up') adjacent.before(row);
            else adjacent.after(row);
            refreshSelection(`已调整《${title}》的顺序`);
            (button.disabled ? row.querySelector('[data-club-order="remove"]') : button).focus();
        }
    });

    picker.addEventListener('click', (event) => {
        const button = event.target.closest('[data-club-shelf-add]');
        if (!button || button.disabled) return;
        addBook(shelfBook(button));
    });
})();
