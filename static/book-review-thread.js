(function () {
    'use strict';

    const endpoint = 'ajax.php?my=hf';
    const byId = (id) => document.getElementById(id);
    let view = 0;

    async function request(params, body) {
        const response = await fetch(endpoint + params, {
            method: body ? 'POST' : 'GET',
            mode: 'same-origin',
            credentials: 'same-origin',
            cache: 'no-store',
            body: body ? new URLSearchParams(body) : undefined,
        });
        if (!response.ok) {
            let data;
            try { data = await response.json(); } catch (_) { /* site/proxy errors may be HTML */ }
            const error = new Error(data && data.message || '书评服务暂不可用，请稍后重试');
            error.status = response.status;
            throw error;
        }
        return response;
    }

    function changeCaptcha() {
        const image = byId('review_captcha');
        if (!image) return;
        byId('review_checkcode').value = '';
        image.src = endpoint + '&book_review_captcha=1&t=' + Date.now();
    }

    async function openThread(container, id, notice) {
        const current = ++view;
        container.textContent = '正在加载书评…';
        try {
            const response = await request('&id=' + encodeURIComponent(id));
            const html = await response.text();
            if (current !== view) return;
            container.innerHTML = html;
            const captcha = byId('review_captcha_button');
            if (captcha) {
                captcha.addEventListener('click', changeCaptcha);
                changeCaptcha();
            }
        } catch (error) {
            if (current !== view) return;
            container.textContent = error.message || '书评加载失败，请重试';
            notice('error', container.textContent);
        }
    }

    async function submitReply(id, container, notice, login) {
        const submit = byId('recombtn');
        const draft = byId('recom');
        const csrf = byId('review_csrf');
        if (!submit || !draft || !csrf || submit.disabled) return;
        if (!csrf.value) {
            login();
            return;
        }
        const text = draft.value.trim();
        if (!text) {
            notice('error', '请先填写回复内容');
            return;
        }
        const code = byId('review_checkcode');
        if (code && !code.value.trim()) {
            notice('error', '请填写图片验证码');
            code.focus();
            return;
        }
        const body = {action: 'reply', id, text, csrf: csrf.value};
        const replyTo = byId('re_id').value;
        if (replyTo !== '0') body.reply_id = replyTo;
        if (code) body.checkcode = code.value;
        submit.disabled = true;
        submit.value = '提交中…';
        const current = view;
        try {
            const result = await (await request('', body)).json();
            notice('success', result.message || '回复已提交');
            if (current === view) openThread(container, id, notice);
        } catch (error) {
            if (current !== view) return;
            if (error.status === 401) login();
            else notice('error', error.message);
            if (code && error.status === 422) changeCaptcha();
        } finally {
            submit.disabled = false;
            submit.value = '提交回复';
        }
    }

    async function remove(id, re, isReply, container, notice, login) {
        // Top-level cards retain their existing control markup. In a reply
        // thread we use a separate ID, so equal review/reply IDs are unambiguous.
        const control = byId((isReply ? 'review_delete_' : 'redel') + re);
        if (!control || control.dataset.busy || (!isReply && String(id) !== String(re))) return;
        if (!window.confirm('确定要删除吗？')) return;
        control.dataset.busy = '1';
        control.textContent = '…';
        const current = view;
        try {
            const token = await (await request('&book_review_token=1')).json();
            if (!token.csrf) throw new Error('页面验证已过期，请刷新后重试');
            const body = {action: isReply ? 'delete_reply' : 'delete_review', id, csrf: token.csrf};
            if (isReply) body.reply_id = re;
            const result = await (await request('', body)).json();
            if (result.reload) window.location.reload();
            else if (current === view) openThread(container, id, notice);
        } catch (error) {
            if (error.status === 401) login();
            else notice('error', error.message);
        } finally {
            delete control.dataset.busy;
            control.textContent = 'x';
        }
    }

    window.ShBookReviewThread = function (id, re, action, notice, login) {
        const container = byId('recomment');
        const background = byId('recomment_bg');
        if (!container || !background) return false;
        if (!id) {
            ++view;
            container.style.display = background.style.display = 'none';
            document.documentElement.style.overflowY = document.body.style.overflowY = 'auto';
            return false;
        }
        if (action === 'del' || action === 'delete_reply') {
            remove(id, re, action === 'delete_reply', container, notice, login);
            return false;
        }
        if (action === 'go') {
            submitReply(id, container, notice, login);
            return false;
        }
        if (action === 'quote' || action === 'unquote') {
            const input = byId('recom');
            const target = byId('re_id');
            const cover = byId('ulc_bg');
            const quote = action === 'quote';
            const name = byId(quote ? 'review_reply_name_' + re : 'review_root_name');
            if (input && target && cover && name) {
                target.value = quote ? String(re) : '0';
                input.placeholder = '回复 ' + name.textContent;
                cover.style.display = quote ? 'block' : 'none';
                if (quote) input.focus();
            }
            return false;
        }
        container.style.display = background.style.display = 'block';
        document.documentElement.style.overflowY = document.body.style.overflowY = 'hidden';
        openThread(container, id, notice);
        return false;
    };
})();
