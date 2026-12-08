(function () {
    'use strict';

    var page = document.querySelector('.page-book-detail');
    if (!page) return;

    var summary = document.getElementById('book-summary');
    var text = document.getElementById('book-summary-text');
    var toggle = document.getElementById('book-summary-toggle');
    var notice = document.getElementById('book-detail-notice');
    var noticeTimer;
    var resizeTimer;

    function measureSummary() {
        if (!summary || !text || !toggle) return;
        var lineHeight = parseFloat(window.getComputedStyle(text).lineHeight) || 21;
        var hasOverflow = text.scrollHeight > lineHeight * 2 + 2;
        toggle.hidden = !hasOverflow;
        if (!hasOverflow) {
            summary.classList.remove('is-expanded');
            toggle.setAttribute('aria-expanded', 'false');
            toggle.querySelector('span').textContent = '展开';
        }
    }

    if (summary && toggle) {
        // 无脚本时完整显示简介，脚本就绪后再启用收起状态。
        summary.classList.add('is-collapsible');
        toggle.addEventListener('click', function () {
            var expanded = toggle.getAttribute('aria-expanded') !== 'true';
            summary.classList.toggle('is-expanded', expanded);
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            toggle.querySelector('span').textContent = expanded ? '收起' : '展开';
        });
        measureSummary();
        window.addEventListener('resize', function () {
            window.clearTimeout(resizeTimer);
            resizeTimer = window.setTimeout(measureSummary, 100);
        });
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(measureSummary);
    }

    var characterDialog = page.querySelector('.book-character-dialog');
    var characterProfile = characterDialog && characterDialog.querySelector('[data-character-profile]');
    page.addEventListener('click', function (event) {
        var character = event.target.closest('[data-book-character]');
        if (character && characterDialog) {
            if (typeof characterDialog.showModal === 'function') {
                characterProfile.textContent = '';
                Array.prototype.forEach.call(character.children, function (part) {
                    characterProfile.appendChild(part.cloneNode(true));
                });
                characterDialog.showModal();
            } else {
                character.classList.toggle('is-expanded');
            }
            return;
        }
        var button = event.target.closest('[data-book-notice], [data-book-recommend]');
        if (!button || !page.contains(button)) return;
        if (button.hasAttribute('data-book-recommend')) {
            if (typeof window.vlof === 'function') window.vlof('l', button.getAttribute('data-book-recommend'));
            return;
        }
        if (!notice) return;
        window.clearTimeout(noticeTimer);
        notice.textContent = button.getAttribute('data-book-notice');
        notice.classList.add('is-visible');
        noticeTimer = window.setTimeout(function () {
            notice.classList.remove('is-visible');
            notice.textContent = '';
        }, 3000);
    });
}());
