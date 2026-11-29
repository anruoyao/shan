(function () {
    'use strict';
    var modal = document.getElementById('ru-modal');
    var sheet = modal && modal.querySelector('.ru-modal__sheet');
    var toast = document.getElementById('ru-toast');
    var timer;
    var returnFocus;
    var previousOverflow;
    var panelTitles = { checkin: '每日签到', wallet: '我的钱包', recharge: '充值中心', tickets: '票券兑换', settings: '设置', 'shelf-menu': '书架选项' };

    function notice(message) {
        if (!toast) return;
        clearTimeout(timer);
        toast.textContent = message;
        toast.classList.add('is-visible');
        timer = setTimeout(function () { toast.classList.remove('is-visible'); }, 2700);
    }

    function openPanel(name, source) {
        if (!modal || !Object.prototype.hasOwnProperty.call(panelTitles, name)) return;
        if (modal.hidden) {
            returnFocus = source;
            previousOverflow = document.body.style.overflow;
        }
        var panels = modal.querySelectorAll('[data-ru-panel]');
        for (var i = 0; i < panels.length; i++) panels[i].hidden = panels[i].getAttribute('data-ru-panel') !== name;
        document.getElementById('ru-panel-title').textContent = panelTitles[name];
        modal.hidden = false;
        document.body.style.overflow = 'hidden';
        sheet.scrollTop = 0;
        sheet.focus();
    }

    function closePanel() {
        if (!modal || modal.hidden) return;
        modal.hidden = true;
        document.body.style.overflow = previousOverflow || '';
        if (returnFocus && document.contains(returnFocus)) returnFocus.focus();
    }

    document.addEventListener('click', function (event) {
        var target = event.target.closest('button, a, summary');
        if (!target) return;
        if (target.hasAttribute('data-ru-open')) openPanel(target.getAttribute('data-ru-open'), target);
        if (target.hasAttribute('data-ru-close')) closePanel();
        if (target.hasAttribute('data-ru-notice')) notice(target.getAttribute('data-ru-notice'));
        if (target.hasAttribute('data-ru-confirm') && !window.confirm(target.getAttribute('data-ru-confirm'))) event.preventDefault();
        if (target.hasAttribute('data-ru-amount')) {
            var options = modal.querySelectorAll('[data-ru-amount]');
            for (var i = 0; i < options.length; i++) options[i].setAttribute('aria-pressed', options[i] === target ? 'true' : 'false');
            document.getElementById('ru-recharge-submit').textContent = '¥' + target.getAttribute('data-ru-amount') + ' 充值 · 暂未开放';
        }
        if (target.hasAttribute('data-ru-delete') && !target.disabled) {
            if (!window.confirm(target.getAttribute('data-ru-delete') === 'DEL_fav' ? '确定将这本书移出书架吗？' : '确定删除这条阅读记录吗？')) return;
            if (typeof window.MissData !== 'function') { notice('操作暂不可用，请刷新后重试。'); return; }
            var id = parseInt(target.getAttribute('data-ru-book'), 10);
            if (id > 0) {
                target.disabled = true;
                var observer = new MutationObserver(function () {
                    if (target.textContent === '已删除') {
                        observer.disconnect();
                        notice('已删除');
                        window.setTimeout(function () { window.location.reload(); }, 400);
                    } else if (target.textContent === '失败...' || target.textContent === '删除记录') {
                        observer.disconnect();
                        target.disabled = false;
                        notice('删除失败，请重试。');
                    }
                });
                observer.observe(target, { childList: true, characterData: true, subtree: true });
                window.MissData(target.getAttribute('data-ru-delete'), id);
                window.setTimeout(function () {
                    observer.disconnect();
                    if (target.textContent === '删除中...') { target.disabled = false; target.textContent = '重试删除'; notice('请求未完成，请稍后重试。'); }
                }, 15000);
            }
        }
        if (target.hasAttribute('data-ru-back') && document.referrer && new URL(document.referrer).origin === window.location.origin) {
            event.preventDefault();
            window.history.back();
        }
        var menus = document.querySelectorAll('.ru-book-menu[open]');
        for (var j = 0; j < menus.length; j++) if (!menus[j].contains(target)) menus[j].removeAttribute('open');
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closePanel();
            var menus = document.querySelectorAll('.ru-book-menu[open]');
            for (var i = 0; i < menus.length; i++) menus[i].removeAttribute('open');
        }
        if (event.key !== 'Tab' || !modal || modal.hidden) return;
        var candidates = sheet.querySelectorAll('button, a[href], [tabindex="0"]');
        var focusable = [];
        for (var j = 0; j < candidates.length; j++) if (candidates[j].getClientRects().length && !candidates[j].disabled) focusable.push(candidates[j]);
        if (!focusable.length) { event.preventDefault(); sheet.focus(); return; }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && (document.activeElement === first || document.activeElement === sheet)) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && (document.activeElement === last || document.activeElement === sheet)) { event.preventDefault(); first.focus(); }
    });
}());
