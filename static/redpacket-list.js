(() => {
    'use strict';

    for (const image of document.querySelectorAll('.rpl img')) {
        if (image.complete && !image.naturalWidth) image.hidden = true;
        image.addEventListener('error', () => { image.hidden = true; });
    }
    const dialog = document.getElementById('rpl-dialog');
    if (!dialog) return;

    const prompt = dialog.querySelector('#rpl-prompt');
    const detail = dialog.querySelector('#rpl-detail');
    const notice = dialog.querySelector('#rpl-notice');
    const confirm = dialog.querySelector('#rpl-confirm');
    const cancel = dialog.querySelector('#rpl-close');
    const link = dialog.querySelector('#rpl-link');
    const editor = dialog.querySelector('#rpl-share');
    const body = dialog.querySelector('#rpl-body');
    const drafts = new WeakMap();
    let source;
    let approval = '';
    let busy = false;

    function updateCount() {
        const length = Array.from(body.value.trim()).length;
        dialog.querySelector('#rpl-count').textContent = `${length} / 200`;
        notice.textContent = length > 200 ? '荐书正文最多 200 字。' : '';
        return length;
    }

    function show(title, message, action = '', url = '') {
        approval = action;
        prompt.textContent = title;
        detail.textContent = message;
        notice.textContent = '';
        editor.hidden = action !== 'share';
        if (!editor.hidden) {
            dialog.querySelector('#rpl-post-title').textContent = `推荐《${source.dataset.book}》`;
            body.value = drafts.get(source)?.text ?? '';
            updateCount();
        }
        link.hidden = !url;
        if (url) {
            link.href = url;
            link.textContent = url === dialog.dataset.login ? '重新登录' : '前往作品页';
        }
        cancel.textContent = action || url ? '取消' : '知道了';
        confirm.hidden = !action;
        confirm.textContent = action === 'vote' ? '确认投票并领取' : '公开发布并领取';
        if (!dialog.open) dialog.showModal();
    }

    function closePacket(label, amount = 0) {
        const receipt = document.createElement('span');
        receipt.className = 'rpl-pill';
        receipt.textContent = label;
        receipt.tabIndex = -1;
        const terms = source.closest('.rpl-entry').querySelector('.rpl-terms');
        if (amount > 0) {
            terms.textContent = `已到账 ${amount} 金币`;
        } else {
            terms.remove();
        }
        source.replaceWith(receipt);
        source = receipt;
    }

    async function claim() {
        if (busy) return;
        const form = new FormData();
        form.set('csrf', dialog.dataset.csrf);
        form.set('action', 'claim');
        form.set('packet_id', source.dataset.rplClaim);
        if (approval === 'vote') form.set('vote', '1');
        if (approval === 'share') {
            const length = updateCount();
            if (length < 1 || length > 200) {
                notice.textContent = '请填写 1–200 字的荐书正文。';
                body.focus();
                return;
            }
            // 网络中断后，同一条荐书帖重试必须使用原请求号，避免重复发布。
            const text = body.value.trim();
            if (drafts.get(source)?.text !== text) {
                const bytes = window.crypto.getRandomValues(new Uint8Array(16));
                const id = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
                drafts.set(source, {text, id});
            }
            form.set('share', text);
            form.set('request_id', drafts.get(source).id);
        }

        busy = true;
        const button = source;
        button.setAttribute('aria-busy', 'true');
        button.textContent = '领取中';
        cancel.disabled = confirm.disabled = body.disabled = true;
        notice.textContent = '正在处理，请稍候…';
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch('/redpacket.php', {
                method: 'POST', mode: 'same-origin', credentials: 'same-origin', redirect: 'error',
                headers: {Accept: 'application/json'}, body: form, signal: controller.signal,
            });
            const result = await response.json();
            if (response.ok && result?.code === 1) {
                const amount = Number(result.data?.amount);
                if (!Number.isSafeInteger(amount) || amount <= 0) throw new Error('领取金额无效');
                const balance = result.data.balance;
                closePacket('已领取', amount);
                show('领取成功', `${amount} 金币已到账。` + (Number.isSafeInteger(balance) ? `当前余额：${balance} 金币。` : ''));
                return;
            }
            const message = result?.msg || '暂时无法领取，请稍后再试。';
            const code = result?.code ?? response.status;
            const state = result?.data?.state;
            if ((code === 410 || code === 409) && (state === 'empty' || state === 'expired')) {
                const label = state === 'expired' ? '已过期' : '已领完';
                closePacket(label);
                show(`红包${label}`, message);
            } else if (code === 428 && !approval) {
                show('确认投推荐票', `需要给《${source.dataset.book}》投 1 张推荐票。确认后将投票并尝试领取红包。`, 'vote');
            } else if (code === 412 && !approval) {
                if (dialog.dataset.canShare !== '1' || !window.crypto?.getRandomValues) {
                    show('暂时无法分享', '此红包需要在书友圈公开荐书。当前暂时无法发布荐书帖，请稍后再试。');
                } else {
                    show('分享本书', '将以你的账号在书友圈公开发布以下荐书帖。发布成功后再尝试领取红包。', 'share');
                }
            } else if (code === 401) {
                show('请重新登录', message, '', dialog.dataset.login);
            } else if (code === 403 || code === 409) {
                show('暂未领取', message, '', source.dataset.url);
            } else if (approval === 'share' && code === 422) {
                notice.textContent = message;
            } else {
                show('暂未领取', message);
            }
        } catch {
            if (approval === 'share') {
                notice.textContent = '发布结果尚未确认。请保留原文重试，或刷新查看领取记录。';
            } else {
                show('暂时无法确认领取结果', '请检查网络，刷新页面查看领取记录。');
            }
        } finally {
            window.clearTimeout(timer);
            busy = false;
            button.removeAttribute('aria-busy');
            button.textContent = '领取';
            cancel.disabled = confirm.disabled = body.disabled = false;
            if (dialog.open) (editor.hidden ? cancel : body).focus();
        }
    }

    body.addEventListener('input', updateCount);
    cancel.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    dialog.addEventListener('close', () => source.focus());
    dialog.addEventListener('submit', event => {
        event.preventDefault();
        if (approval) claim();
    });
    for (const button of document.querySelectorAll('[data-rpl-claim]')) {
        button.disabled = false;
        button.addEventListener('click', () => {
            if (busy || dialog.open) return;
            if (!dialog.showModal || !window.fetch || !window.AbortController) {
                window.alert('请使用新版浏览器领取红包。');
                return;
            }
            source = button;
            approval = '';
            claim();
        });
    }
})();
