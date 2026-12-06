(function () {
    'use strict';
    var activeEditor;
    var config;
    var timer;
    var dirty = false;
    var saving = false;
    var revision = 0;
    var boundTarget;
    var submitted = false;

    function fieldValue(name) {
        var field = document.querySelector('[name="' + name + '"]');
        return field ? field.value : '';
    }

    function setState(message, state) {
        var label = document.getElementById('draftSaveState');
        if (!label || label.textContent === message) return;
        label.textContent = message;
        label.setAttribute('data-state', state || '');
    }

    function save() {
        if (submitted || saving) return;
        var title = fieldValue('yctitle').trim();
        var content = activeEditor.getData();
        if (!title || !content.replace(/<[^>]*>|&(?:nbsp|#0*160|#x0*a0);/gi, '').trim()) {
            setState('填写标题和正文后自动保存');
            return;
        }
        setState('正在保存…', 'saving');
        saving = true;
        var savedRevision = revision;
        var body = new URLSearchParams();
        body.set('author_csrf_token', config.token);
        body.set('book_id', config.bookId);
        body.set('draft_xid', config.xid || '');
        body.set('draft_id', config.draftId || '');
        body.set('title', title);
        body.set('content', content);
        body.set('author_say', fieldValue('author_say'));
        return fetch(config.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: body.toString()
        }).then(function (response) {
            return response.json().then(function (result) {
                if (!response.ok || result.code !== 1 || !result.data || !result.data.id) {
                    throw new Error(typeof result.data === 'string' ? result.data : '');
                }
                saving = false;
                config.draftId = result.data.id;
                var draftIdField = document.getElementById('authorDraftId');
                if (draftIdField) draftIdField.value = config.draftId;
                if (submitted) return;
                if (revision === savedRevision) {
                    dirty = false;
                    var time = new Date().toTimeString().slice(0, 5);
                    setState('已保存 ' + time, 'saved');
                } else {
                    timer = window.setTimeout(save, 3000);
                }
            });
        }).catch(function (error) {
            saving = false;
            if (submitted) return;
            setState(error.name === 'Error' && error.message ? error.message : '保存失败，请重试', 'error');
            if (revision !== savedRevision) timer = window.setTimeout(save, 3000);
        });
    }

    function schedule() {
        if (submitted) return;
        revision += 1;
        dirty = true;
        setState('有未保存的改动', 'dirty');
        window.clearTimeout(timer);
        if (!saving) timer = window.setTimeout(save, 3000);
    }

    function bindEditorInput() {
        // CKEditor 3 的正文位于 iframe，普通输入不会触发 editor.change。
        var target = activeEditor.document && activeEditor.document.$;
        if (boundTarget === target) return;
        if (boundTarget) {
            boundTarget.removeEventListener('input', schedule);
            boundTarget.removeEventListener('compositionend', schedule);
        }
        boundTarget = target;
        if (target) {
            target.addEventListener('input', schedule);
            target.addEventListener('compositionend', schedule);
        }
    }

    window.AuthorDrafts = {
        init: function (editor, draftConfig) {
            if (!draftConfig.enabled) return;
            activeEditor = editor;
            config = draftConfig;
            var form = editor.element.$.form;
            var saveButton = document.getElementById('saveDraftButton');
            if (saveButton) saveButton.addEventListener('click', function () { window.clearTimeout(timer); save(); });
            editor.on('change', schedule);
            editor.on('afterCommandExec', function (event) {
                if (event.data.name !== 'source' && event.data.name !== 'maximize') schedule();
            });
            editor.on('contentDom', bindEditorInput);
            bindEditorInput();
            // 源码模式的文本框在编辑器容器内，切换时会被重新创建。
            var container = editor.container.$;
            function onSourceInput(event) {
                if (event.target.classList.contains('cke_source')) schedule();
            }
            container.addEventListener('input', onSourceInput);
            container.addEventListener('compositionend', onSourceInput);
            ['yctitle', 'author_say'].forEach(function (name) {
                var field = form.querySelector('[name="' + name + '"]');
                if (field) field.addEventListener('input', schedule);
            });
            form.addEventListener('submit', function (event) {
                if (event.defaultPrevented) return;
                submitted = true;
                window.clearTimeout(timer);
                dirty = false;
            });
            window.addEventListener('pagehide', function () {
                if (dirty && !saving) save();
            });
            window.addEventListener('beforeunload', function (event) {
                if (dirty) { event.preventDefault(); event.returnValue = ''; }
            });
        }
    };
})();
