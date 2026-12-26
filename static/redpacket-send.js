(() => {
    'use strict';

    const byId = id => document.getElementById(id);
    const form = byId('rp-compose-form');
    if (!form) return;

    const {count, amount, message} = form.elements;
    const error = byId('rp-send-error');
    const login = byId('rp-send-login');
    const submit = byId('rp-send-submit');
    const confirm = byId('rp-send-confirm');
    const openWish = byId('rp-wish-open');
    const dialog = byId('rp-wishes');
    const {wish, custom} = byId('rp-wish-form').elements;
    const wishEditor = byId('rp-wish-editor');
    const wishLength = byId('rp-wish-length');

    if (typeof confirm.showModal !== 'function' || typeof fetch !== 'function') {
        error.textContent = '浏览器版本过低，请升级后再发红包。';
        return;
    }

    // 只有确认后才写回发放表单，取消和 Esc 不影响上次的选择。
    let selection = message.value;
    function showLength(validate = false) {
        const text = custom.value.trim();
        const size = Array.from(text).length;
        const empty = validate && !/[^\s\p{Cf}]/u.test(text);
        const invalid = size > 60 || empty || /\p{Cc}/u.test(text);
        wishLength.textContent = `${size} / 60 字`;
        if (invalid) wishLength.textContent = empty ? '请输入红包寄语' : size > 60 ? `${size} / 60 字，请缩短寄语` : '寄语中含有无效字符';
        wishLength.classList.toggle('rp-invalid', invalid);
        custom.setAttribute('aria-invalid', String(invalid));
        return !invalid;
    }
    openWish.addEventListener('click', () => {
        wish.value = selection;
        custom.value = selection ? '' : message.value;
        wishEditor.hidden = Boolean(selection);
        showLength();
        dialog.showModal();
        if (!selection) custom.focus();
    });
    dialog.addEventListener('change', event => {
        if (event.target.name !== 'wish') return;
        wishEditor.hidden = Boolean(wish.value);
        if (!wishEditor.hidden) custom.focus();
    });
    custom.addEventListener('input', () => showLength());
    byId('rp-wish-cancel').addEventListener('click', () => dialog.close());
    byId('rp-wish-form').addEventListener('submit', event => {
        event.preventDefault();
        if (!wish.value && !showLength(true)) {
            custom.focus();
            return;
        }
        selection = wish.value;
        message.value = selection || custom.value.trim();
        byId('rp-wish-preview').textContent = message.value;
        dialog.close();
    });

    const countHint = byId('rp-count-hint');
    const amountHint = byId('rp-amount-hint');
    const countHelp = countHint.textContent;
    const amountHelp = amountHint.textContent;
    const {bookTitle, listUrl} = form.dataset;
    const minEach = Number(form.dataset.minEach);
    const minTotal = Number(form.dataset.minTotal);
    const balance = Number(byId('rp-balance').textContent);
    let busy = false;

    function positiveInteger(input, maximum) {
        const value = input.value.trim();
        return /^\d+$/.test(value) && Number(value) <= maximum ? Number(value) : 0;
    }
    function hint(input, element, text, invalid) {
        input.setAttribute('aria-invalid', String(invalid));
        element.textContent = text;
        element.classList.toggle('rp-invalid', invalid);
    }
    function calculate(validate = false) {
        const quantity = positiveInteger(count, 10000);
        const total = positiveInteger(amount, 1000000);
        const minimum = Math.max(minTotal, quantity * minEach);
        const fee = Math.ceil(total / 5);
        const paid = total + fee;
        byId('rp-principal').textContent = total;
        byId('rp-fee').textContent = fee;
        byId('rp-payable').textContent = paid;
        const badCount = !quantity && (validate || count.value !== '');
        const badAmount = total < minimum && (validate || amount.value !== '');
        const amountError = total ? `红包总额不能低于 ${minimum} 金币` : '请输入 1～1000000 之间的整数';
        hint(count, countHint, badCount ? '请输入 1～10000 之间的整数' : countHelp, badCount);
        hint(amount, amountHint, badAmount ? amountError : amountHelp, badAmount);
        return {quantity, total, fee, paid, badCount, badAmount};
    }

    form.addEventListener('input', () => {
        error.textContent = '';
        calculate();
    });
    window.addEventListener('pageshow', () => calculate());
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (busy || confirm.open) return;
        error.textContent = '';
        const {quantity, total, fee, paid, badCount, badAmount} = calculate(true);
        if (badCount || badAmount) {
            (badCount ? count : amount).focus();
            return;
        }
        if (paid > balance) {
            error.textContent = `余额不足，还差 ${paid - balance} 金币。请先充值，充值后刷新本页。`;
            return;
        }
        count.value = quantity;
        amount.value = total;
        byId('rp-confirm-detail').textContent = `为《${bookTitle}》发放 ${quantity} 个${byId('rp-compose-title').textContent}，共需支付 ${paid} 金币，含手续费 ${fee} 金币。手续费不退。`;
        confirm.showModal();
    });
    byId('rp-send-cancel').addEventListener('click', () => confirm.close());
    byId('rp-send-pay').addEventListener('click', async () => {
        if (busy || !confirm.open) return;
        busy = true;
        confirm.close();
        submit.disabled = openWish.disabled = count.readOnly = amount.readOnly = true;
        submit.setAttribute('aria-busy', 'true');
        submit.textContent = '发放中…';
        login.hidden = true;
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), 15000);
        try {
            // 不更换服务端的请求号，超时后原样重试也只扣一次。
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST', body: new FormData(form), mode: 'same-origin', credentials: 'same-origin',
                headers: {Accept: 'application/json'}, redirect: 'error', signal: controller.signal,
            });
            const result = await response.json();
            if (!response.ok || result?.code !== 1) {
                login.hidden = response.status !== 401 && result?.code !== 401;
                error.textContent = typeof result?.msg === 'string' && result.msg ? result.msg : '暂时无法发放，请稍后重试。';
            } else {
                if (!Number.isSafeInteger(result.data?.packet_id) || result.data.packet_id <= 0) throw new Error('未收到红包编号');
                submit.textContent = '红包已发放';
                byId('rp-send-status').textContent = '发放成功，正在返回本书红包…';
                window.setTimeout(() => window.location.replace(listUrl), 1000);
                return;
            }
        } catch {
            error.textContent = '暂时无法确认发放结果，请保留原内容重试，或返回本书红包查看。';
        } finally {
            window.clearTimeout(timer);
            submit.removeAttribute('aria-busy');
        }
        busy = false;
        submit.disabled = openWish.disabled = count.readOnly = amount.readOnly = false;
        submit.textContent = '发红包';
    });
    calculate();
    openWish.disabled = submit.disabled = false;
})();
