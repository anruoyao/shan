/* 作者端工作台交互：移动端侧栏开关 */
(function () {
    var toggle = document.getElementById('awMenuToggle');
    var sidebar = document.getElementById('awSidebar');
    var wordCount = document.getElementById('chapterWordCount');
    var chapterField = document.getElementById('yccontent');
    function updateWordCount(value, isHtml) {
        var text = value || '';
        if (isHtml) {
            var fragment = document.createElement('template');
            fragment.innerHTML = text.replace(/&lt;br\s*\/?\s*&gt;/gi, '<br>')
                .replace(/&(?:amp;)?(?:nbsp|#0*160|#x0*a0)(?:;|(?![a-z0-9]))/gi, '&nbsp;');
            var hidden = fragment.content.querySelectorAll('script,style,template,iframe');
            for (var i = 0; i < hidden.length; i++) hidden[i].remove();
            text = fragment.content.textContent;
        }
        var count = Array.from(text.replace(/[\s\u0085]/g, '')).length;
        var label = '本章字数：' + count.toLocaleString('zh-CN') + ' 字';
        if (wordCount.textContent !== label) wordCount.textContent = label;
    }
    if (chapterField && wordCount) {
        updateWordCount(chapterField.value, false);
        chapterField.addEventListener('input', function () { updateWordCount(chapterField.value, false); });
        var editor = window.CKEDITOR && window.CKEDITOR.instances.yccontent;
        if (editor) {
            var timer;
            var boundTarget;
            function refresh() {
                window.clearTimeout(timer);
                timer = window.setTimeout(function () { updateWordCount(editor.getData(), true); }, 80);
            }
            function bindEditable() {
                var target = editor.mode === 'source'
                    ? editor.container.$.querySelector('textarea.cke_source')
                    : editor.document && editor.document.$;
                if (target && boundTarget !== target) {
                    target.addEventListener('input', refresh);
                    target.addEventListener('compositionend', refresh);
                    boundTarget = target;
                }
                refresh();
            }
            // CKEditor 3 的正文在 iframe 内，普通输入不触发 editor.change。
            editor.on('contentDom', bindEditable);
            editor.on('mode', bindEditable);
            editor.on('instanceReady', bindEditable);
            editor.on('afterCommandExec', refresh);
            editor.on('saveSnapshot', refresh);
            if (editor.mode) bindEditable();
        }
    }
    if (!toggle || !sidebar) {
        return;
    }
    toggle.addEventListener('click', function () {
        var opened = sidebar.classList.toggle('is-open');
        toggle.setAttribute('aria-expanded', opened ? 'true' : 'false');
    });
    sidebar.addEventListener('click', function (event) {
        if (event.target.closest('a') && window.innerWidth <= 960) {
            sidebar.classList.remove('is-open');
            toggle.setAttribute('aria-expanded', 'false');
        }
    });
})();
