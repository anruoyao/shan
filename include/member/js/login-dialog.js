(function () {
    'use strict';
    var body = document.body;
    if (!body.hasAttribute('data-login-dialog')) return;
    if (window.parent === window) {
        // 旧浏览器可能没有 Sec-Fetch-Dest；顶层访问也不显示独立表单。
        var home = body.querySelector('[data-auth-home]').getAttribute('data-auth-home');
        var params = new URLSearchParams(window.location.search);
        var context = new URLSearchParams();
        var returnUrl = params.get('auth_return') || params.get('backurl') || '';
        if (returnUrl) context.set('return', returnUrl);
        ['bu', 'w', 'wap'].forEach(function (key) {
            if (params.has(key)) context.set(key, params.get(key));
        });
        window.location.replace(home + '#sh-login' + (context.toString() ? ':' + context.toString() : ''));
        return;
    }
    body.hidden = false;
    var form = document.getElementById('shLoginForm');
    if (!form) return;
    var status = form.querySelector('[role="status"]');
    var submit = form.querySelector('[type="submit"]');
    var captcha = document.getElementById('codeimg');
    var checkcode = document.getElementById('checkcode');

    function refreshCode() {
        if (!captcha) return;
        var url = new URL(captcha.src);
        url.searchParams.set('t', Date.now());
        captcha.src = url.href;
        checkcode.value = '';
    }
    if (captcha) {
        captcha.addEventListener('click', refreshCode);
        captcha.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                refreshCode();
            }
        });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (submit.disabled) return;
        submit.disabled = true;
        status.hidden = true;
        var signedIn = false;
        fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest'},
            body: new URLSearchParams(new FormData(form))
        }).then(function (response) {
            if (!response.ok) throw new Error('返回数据异常，请稍后再试。');
            return response.json();
        }).then(function (response) {
            if (!response.code) throw new Error(response.data || '登录失败，请重试。');
            var targets = String(response.tourl || '').split('{697}');
            signedIn = true;
            window.shAuthPostMessage({type: 'sh-auth-login', url: targets[0], syncUrl: targets[1]});
        }).catch(function (error) {
            status.textContent = error instanceof SyntaxError ? '返回数据异常，请稍后再试。' : error.message;
            status.hidden = false;
            refreshCode();
        }).finally(function () {
            if (!signedIn) submit.disabled = false;
        });
    });
})();
