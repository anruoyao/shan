(function () {
    'use strict';
    if (window.ShSiteNotice) return;

    var storageKey = 'shbook:site-notice';
    var active = new Map();
    var toast, icon, message, login, hideTimer;

    function hide() {
        if (toast) toast.hidden = true;
    }

    function show(kind, text, loginUrl) {
        if (!text) return;
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'shSiteNotice';
            toast.className = 'sh-site-notice';
            icon = document.createElement('span');
            icon.className = 'sh-site-notice__icon';
            icon.setAttribute('aria-hidden', 'true');
            message = document.createElement('p');
            message.className = 'sh-site-notice__message';
            login = document.createElement('a');
            login.className = 'sh-site-notice__back';
            login.target = '_blank';
            login.rel = 'noopener noreferrer';
            login.textContent = '去登录';
            var close = document.createElement('button');
            close.type = 'button';
            close.className = 'sh-site-notice__close';
            close.setAttribute('aria-label', '关闭提示');
            close.textContent = '×';
            close.addEventListener('click', hide);
            toast.append(icon, message, login, close);
            document.body.appendChild(toast);
        }
        var error = kind === 'error';
        toast.dataset.kind = error ? 'error' : 'success';
        icon.textContent = error ? '!' : '✓';
        message.setAttribute('role', error ? 'alert' : 'status');
        var link = error && typeof loginUrl === 'string' && loginUrl && localUrl(loginUrl);
        login.hidden = !link;
        if (link) login.href = link.href;
        toast.hidden = false;
        message.textContent = text;
        window.clearTimeout(hideTimer);
        if (!link) hideTimer = window.setTimeout(hide, error ? 6500 : 3800);
    }

    function localUrl(value) {
        try {
            var url = new URL(value, window.location.href);
            return /^(http|https):$/.test(url.protocol) && url.origin === window.location.origin
                && !url.username && !url.password ? url : null;
        } catch (_) {
            return null;
        }
    }

    function pageKey(url) {
        return url.pathname + url.search;
    }

    function nextPage(notice) {
        var current = new URL(window.location.href);
        var next = (typeof notice.next === 'string' && notice.next && localUrl(notice.next)) || current;
        var samePage = pageKey(next) === pageKey(current);
        if (samePage && !next.hash) next.hash = current.hash;
        var go = function () {
            // 无片段的显式导航发 GET；reload 可能重发当前文档的原生 POST。
            window.location.replace(samePage ? next.origin + pageKey(next) : next.href);
        };
        try {
            sessionStorage.setItem(storageKey, JSON.stringify({
                target: pageKey(next), hash: samePage ? next.hash : '',
                notice: notice, expires: Date.now() + 30000
            }));
        } catch (_) {
            show('success', notice.message);
            window.setTimeout(go, 650);
            return;
        }
        go();
    }

    // 旧版 FormData 不接受 submitter 参数；只在无法采集时补上该按钮。
    function formData(form, submitter) {
        if (!submitter || !submitter.name) return new FormData(form);
        var probe = document.createElement('form');
        var button = document.createElement('button');
        button.name = 'shsubmitter';
        button.value = '1';
        probe.appendChild(button);
        if (new FormData(probe, button).get(button.name) === '1') return new FormData(form, submitter);
        var data = new FormData(form);
        data.append(submitter.name, submitter.value);
        return data;
    }

    function submit(form, submitter) {
        if (!window.fetch || !window.FormData || !window.URLSearchParams || !form.matches('form') || !('inert' in form) ||
            (!form.hasAttribute('data-sh-notice-form') && !(submitter && submitter.hasAttribute('data-sh-notice-submit')))) {
            return false;
        }
        if (active.has(form)) return true;
        var method = (submitter && submitter.getAttribute('formmethod')) || form.method;
        var target = (submitter && submitter.getAttribute('formtarget')) || form.target;
        var action = localUrl(submitter && submitter.hasAttribute('formaction') ? submitter.formAction : form.action);
        var encoding = (submitter && submitter.getAttribute('formenctype')) || form.enctype;
        if (method.toLowerCase() !== 'post' || (target && target.toLowerCase() !== '_self') || !action
            || (encoding !== 'multipart/form-data' && encoding !== 'application/x-www-form-urlencoded')
            || (submitter && submitter.type === 'image')) return false;

        var body = formData(form, submitter);
        if (encoding !== 'multipart/form-data') {
            var params = new URLSearchParams();
            body.forEach(function (value, name) {
                params.append(name, typeof value === 'string' ? value : value.name);
            });
            body = params;
        }
        // 序列化后才锁表单，避免请求进行中又写入会在成功跳转时丢失的内容。
        var focus = form.contains(document.activeElement) ? document.activeElement : null;
        form.inert = true;
        form.setAttribute('aria-busy', 'true');
        active.set(form, function (restoreFocus) {
            form.inert = false;
            form.removeAttribute('aria-busy');
            active.delete(form);
            if (restoreFocus && focus) focus.focus({ preventScroll: true });
        });

        function failure(text, loginUrl) {
            active.get(form)(true);
            form.dispatchEvent(new CustomEvent('sh-site-notice:failed'));
            show('error', text, loginUrl);
        }

        fetch(action.href, {
            method: 'POST', body: body, credentials: 'same-origin', mode: 'same-origin', redirect: 'error',
            headers: { 'X-Shbook-Notice': '1' }
        }).then(function (response) {
            if (!/^application\/json\b/i.test(response.headers.get('Content-Type') || '')) throw new Error();
            return response.json().then(function (data) {
                if (!data || data.shbookNotice !== 1 || typeof data.message !== 'string') throw new Error();
                if (data.kind === 'error') {
                    failure(data.message || '操作未完成，已保留输入。', data.login);
                } else if (data.kind === 'success' && response.ok) {
                    nextPage(data);
                } else {
                    throw new Error();
                }
            });
        }).catch(function () {
            if (active.has(form)) failure('未能确认操作结果，已保留输入。请核对后再试。');
        });
        return true;
    }

    document.addEventListener('submit', function (event) {
        // 老浏览器不能识别被点击的提交按钮，交回原生表单以保留按钮值。
        if (!event.defaultPrevented && 'submitter' in event && submit(event.target, event.submitter)) event.preventDefault();
    });
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            active.forEach(function (release) { release(); });
            hide();
        }
    });
    window.ShSiteNotice = { show: show, submit: submit };

    var server = document.querySelector('meta[name="sh-site-notice"]');
    try {
        if (server) {
            var flash = JSON.parse(server.content);
            show(flash.kind, flash.message);
            server.remove();
        }
        var saved = JSON.parse(sessionStorage.getItem(storageKey));
        if (saved && (saved.expires < Date.now() || saved.target === pageKey(window.location))) {
            sessionStorage.removeItem(storageKey);
            if (saved.target === pageKey(window.location) && saved.expires >= Date.now()) {
                show(saved.notice.kind, saved.notice.message);
                if (typeof saved.hash === 'string' && saved.hash[0] === '#') {
                    history.replaceState(history.state, '', window.location.pathname + window.location.search + saved.hash);
                    var anchor = document.getElementById(decodeURIComponent(saved.hash.slice(1)));
                    if (anchor) anchor.scrollIntoView();
                    window.dispatchEvent(new CustomEvent('sh-site-notice:anchor', { detail: { hash: saved.hash } }));
                }
            }
        }
    } catch (_) {
        // Flash isn't required for navigation if the browser blocks storage.
    }
})();
