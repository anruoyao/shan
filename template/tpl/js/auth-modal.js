(function () {
    'use strict';

    function authMode(url) {
        var value;
        try {
            value = decodeURIComponent(new URL(url, window.location.href).pathname + new URL(url, window.location.href).search);
        } catch (error) {
            value = String(url || '');
        }
        var match = value.match(/(?:^|[/?&=])(?:pbcode\/)?member\/(login|register)(?:\/|\.|[?&#]|$)/i);
        return match ? match[1].toLowerCase() : '';
    }

    function popupUrl(url, message, returnUrl) {
        var target = new URL(url, window.location.href);
        var params = target.search.slice(1).split('&').filter(function (entry) {
            if (!entry) return false;
            var name = entry.split('=', 1)[0];
            try {
                name = decodeURIComponent(name.replace(/\+/g, ' '));
            } catch (error) {}
            return name !== 'auth_modal' && name !== 'auth_parent_origin' && name !== 'auth_message' && name !== 'auth_return';
        });
        params.push('auth_modal=1');
        params.push('auth_parent_origin=' + encodeURIComponent(window.location.origin));
        if (message) params.push('auth_message=' + encodeURIComponent(message));
        if (returnUrl) params.push('auth_return=' + encodeURIComponent(returnUrl));
        target.search = params.length ? '?' + params.join('&') : '';
        return target.href;
    }

    var modal = document.getElementById('shAuthModal');
    if (!modal) {
        if (document.body && document.body.classList.contains('auth-popup') && window.parent !== window) {
            function notifyParent(message) {
                try {
                    var referrer = document.referrer ? new URL(document.referrer).origin : '';
                    var declared = new URLSearchParams(window.location.search).get('auth_parent_origin');
                    var targetOrigin = referrer || declared;
                    if (targetOrigin && (!declared || declared === targetOrigin)) window.parent.postMessage(message, targetOrigin);
                } catch (error) {}
            }

            window.shAuthPostMessage = notifyParent;

            document.addEventListener('click', function (event) {
                var link = event.target.closest('a[href]');
                if (!link) return;
                var mode = authMode(link.href);
                if (!mode) return;
                event.preventDefault();
                notifyParent({
                    type: 'sh-auth-switch',
                    mode: mode,
                    url: link.href
                });
            });

            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') notifyParent({type: 'sh-auth-close'});
            });

            function reportHeight() {
                notifyParent({
                    type: 'sh-auth-height',
                    height: Math.max(document.body.scrollHeight, document.documentElement.scrollHeight)
                });
            }

            window.addEventListener('load', reportHeight);
            window.addEventListener('resize', reportHeight);
            if (window.ResizeObserver) {
                new ResizeObserver(reportHeight).observe(document.body);
            }
        }
        return;
    }

    var frame = document.getElementById('shAuthModalFrame');
    var closeButtons = modal.querySelectorAll('[data-auth-modal-close]');
    var previousFocus = null;
    var returnUrl = '';
    var returnFocus = '';
    var mobileHome = new URL(modal.getAttribute('data-wap-home'), window.location.href);
    function isMobileModal() {
        return window.matchMedia('(max-width: 600px)').matches;
    }

    function mobileFrameHeight() {
        var viewportHeight = window.visualViewport ? window.visualViewport.height : window.innerHeight;
        return Math.max(180, Math.min(440, viewportHeight - 120));
    }

    function fitFrameToViewport() {
        if (modal.hidden) return;
        frame.style.height = isMobileModal() ? mobileFrameHeight() + 'px' : '';
    }

    var allowedAuthOrigins = [modal.getAttribute('data-login-url'), modal.getAttribute('data-register-url')].map(function (url) {
        try {
            return new URL(url, window.location.href).origin;
        } catch (error) {
            return '';
        }
    });

    function isAllowedAuthUrl(url) {
        try {
            return allowedAuthOrigins.indexOf(new URL(url, window.location.href).origin) !== -1;
        } catch (error) {
            return false;
        }
    }

    function readerUrl(url) {
        if (!url) return '';
        try {
            var target = new URL(url, window.location.href);
            var origins = [window.location.origin, mobileHome.origin].concat(allowedAuthOrigins);
            if ((target.protocol === 'http:' || target.protocol === 'https:') && origins.indexOf(target.origin) !== -1 &&
                !target.username && !target.password && !authMode(target.href) && !/^#sh-login(?::|$)/.test(target.hash)) {
                return target.href;
            }
        } catch (error) {
            // 目标地址无效时仍需正常打开弹窗。
        }
        return '';
    }

    function authLinkUrl(url, mode) {
        var target = new URL(modal.getAttribute('data-' + mode + '-url'), window.location.href);
        if (!url) return target.href;
        var source = new URL(url, window.location.href);
        if (source.origin !== window.location.origin && !isAllowedAuthUrl(source.href)) return '';
        var extraParams = [];
        // 旧路由使用 ?member/login/ 一类不带等号的查询段，保留原样。
        ['bu', 'w', 'wap'].forEach(function (name) {
            var value = source.searchParams.get(name) || new URL(frame.src).searchParams.get(name);
            if (value) extraParams.push(name + '=' + encodeURIComponent(value));
        });
        if (extraParams.length) {
            target.search = target.search + (target.search ? '&' : '?') + extraParams.join('&');
        }
        return target.href;
    }

    function setFrame(mode, url, message) {
        var fallback = modal.getAttribute('data-' + mode + '-url');
        var target = authLinkUrl(url || (!modal.hidden && frame.src !== 'about:blank' ? frame.src : ''), mode) || fallback;
        frame.title = mode === 'register' ? '注册账号' : '账号登录';
        frame.style.height = '';
        fitFrameToViewport();
        frame.src = popupUrl(target, message || '', returnUrl);
    }

    function openAuthModal(mode, url, message, nextUrl) {
        mode = mode === 'register' ? 'register' : 'login';
        if (modal.hidden) {
            previousFocus = document.activeElement;
            var backurl = url ? new URL(url, window.location.href).searchParams.get('backurl') : '';
            var authReturn = url ? new URL(url, window.location.href).searchParams.get('auth_return') : '';
            returnUrl = readerUrl(nextUrl) || readerUrl(backurl) || readerUrl(authReturn) || (nextUrl === '' ? '' : window.location.href);
            var requestedFocus = arguments.length > 4 && typeof arguments[4] === 'string' ? arguments[4] : '';
            returnFocus = /^(?:#)?(?:club-reply-box|replies)$/.test(requestedFocus)
                ? (requestedFocus.charAt(0) === '#' ? requestedFocus : '#' + requestedFocus) : '';
        }
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('sh-auth-open');
        document.documentElement.classList.add('sh-auth-open');
        setFrame(mode, url, message);
        var close = modal.querySelector('.sh-auth-modal__close');
        if (close) close.focus();
    }

    function closeAuthModal() {
        if (modal.hidden) return;
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('sh-auth-open');
        document.documentElement.classList.remove('sh-auth-open');
        frame.src = 'about:blank';
        frame.style.height = '';
        returnUrl = '';
        returnFocus = '';
        if (previousFocus && previousFocus.focus) previousFocus.focus();
    }

    window.openAuthModal = openAuthModal;
    window.closeAuthModal = closeAuthModal;

    closeButtons.forEach(function (button) {
        button.addEventListener('click', closeAuthModal);
    });

    window.addEventListener('resize', fitFrameToViewport);
    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', fitFrameToViewport);
    }

    function requireFormLogin(event, form) {
        if (!form || modal.contains(form) || !form.hasAttribute('data-auth-required')) return false;
        event.preventDefault();
        event.stopPropagation();
        openAuthModal('login', undefined, '登录后即可发表评论。');
        return true;
    }

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0) return;
        var submitControl = event.target.closest('button, input[type="submit"], input[type="image"]');
        if (submitControl && /^(submit|image)$/.test(submitControl.type) && requireFormLogin(event, submitControl.form)) return;
        var link = event.target.closest('a[href]');
        if (!link || modal.contains(link)) return;
        var requiresAuth = link.hasAttribute('data-auth-required');
        var mode = requiresAuth ? 'login' : authMode(link.href);
        if (!mode) return;
        if (!requiresAuth && !authLinkUrl(link.href, mode)) return;
        event.preventDefault();
        openAuthModal(mode, link.href, '', requiresAuth ? link.href : undefined, link.getAttribute('data-auth-focus') || '');
    });

    document.addEventListener('submit', function (event) {
        if (!event.defaultPrevented) requireFormLogin(event, event.target);
    }, true);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeAuthModal();
    });

    document.addEventListener('focusin', function (event) {
        if (!modal.hidden && !modal.contains(event.target)) {
            var close = modal.querySelector('.sh-auth-modal__close');
            if (close) close.focus();
        }
    });

    window.addEventListener('message', function (event) {
        if (modal.hidden || event.source !== frame.contentWindow || !event.data || !isAllowedAuthUrl(frame.src)) return;
        if (event.origin !== new URL(frame.src).origin) return;
        var message = event.data;
        if (message.type === 'sh-auth-close') {
            closeAuthModal();
        } else if (message.type === 'sh-auth-height' && !modal.hidden && Number.isFinite(message.height)) {
            if (isMobileModal()) {
                fitFrameToViewport();
            } else {
                var maxHeight = Math.max(280, window.innerHeight - 48);
                frame.style.height = Math.min(Math.max(message.height, 320), maxHeight) + 'px';
            }
        } else if (message.type === 'sh-auth-switch' && (message.mode === 'login' || message.mode === 'register')) {
            setFrame(message.mode, message.url, message.message);
        } else if (message.type === 'sh-auth-login') {
            var landing = readerUrl(message.url) || returnUrl || window.location.href;
            if (returnFocus && landing) {
                try {
                    var focusTarget = new URL(landing, window.location.href);
                    if (focusTarget.origin === window.location.origin) {
                        focusTarget.hash = returnFocus;
                        landing = focusTarget.href;
                    }
                } catch (error) {}
            }
            function completeLogin() {
                closeAuthModal();
                if (landing === window.location.href) window.location.reload();
                else window.location.assign(landing);
            }
            try {
                var sync = new URL(message.syncUrl, mobileHome.href);
                var route = sync.search.split('&', 1)[0];
                if (sync.origin === mobileHome.origin && sync.pathname === mobileHome.pathname &&
                    /^\?login\/\d+\/[^/]+\/\d+\/$/.test(route)) {
                    sync.search = route;
                    // 保留现有会话同步，但不运行同步响应中的顶层跳转。
                    var request = fetch(sync.href, {credentials: 'include', mode: 'no-cors', redirect: 'error'});
                    Promise.race([request, new Promise(function (resolve) { window.setTimeout(resolve, 1600); })])
                        .then(completeLogin, completeLogin);
                    return;
                }
            } catch (error) {}
            completeLogin();
        }
    });

    function openLegacyLogin() {
        var hash = window.location.hash;
        if (hash !== '#sh-login' && hash.indexOf('#sh-login:') !== 0) return;
        var context = new URLSearchParams(hash.slice('#sh-login:'.length));
        var landing = readerUrl(context.get('return'));
        var target = new URL(modal.getAttribute('data-login-url'), window.location.href);
        ['bu', 'w', 'wap'].forEach(function (name) {
            if (context.has(name)) target.search += '&' + name + '=' + encodeURIComponent(context.get(name));
        });
        window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
        openAuthModal('login', target.href, '', landing || (context.has('bu') ? '' : window.location.href));
    }
    openLegacyLogin();
    window.addEventListener('hashchange', openLegacyLogin);
})();
