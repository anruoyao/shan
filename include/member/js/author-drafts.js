(function () {
    'use strict';
    var activeEditor = null;
    var timer = null;
    var dirty = false;
    var saving = false;
    var revision = 0;

    function fieldValue(name) {
        var field = document.querySelector('[name="' + name + '"]');
        return field ? field.value : '';
    }

    function setState(message, state) {
        var label = document.getElementById('draftSaveState');
        if (!label) return;
        label.textContent = message;
        label.setAttribute('data-state', state || '');
    }

    function save() {
        if (!authorDraftConfig || !authorDraftConfig.enabled || !activeEditor) return Promise.resolve(false);
        if (saving) return Promise.resolve(false);
        var title = fieldValue('yctitle').trim();
        var content = activeEditor.getData();
        if (!title || !content.replace(/<[^>]*>/g, '').trim()) {
            setState('填写标题和正文后自动保存', '');
            return Promise.resolve(false);
        }
        setState('正在保存…', 'saving');
        saving = true;
        var savedRevision = revision;
        var body = new URLSearchParams();
        body.set('author_csrf_token', authorDraftConfig.token);
        body.set('book_id', authorDraftConfig.bookId);
        body.set('draft_xid', authorDraftConfig.xid || '');
        body.set('draft_id', authorDraftConfig.draftId || '');
        body.set('title', title);
        body.set('content', content);
        body.set('author_say', fieldValue('author_say'));
        return fetch(authorDraftConfig.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        }).then(function (response) {
            return response.json().then(function (result) {
                if (!response.ok || result.code !== 1) throw new Error((result.data && result.data.message) || '保存失败');
                saving = false;
                authorDraftConfig.draftId = result.data.id || authorDraftConfig.draftId;
                var draftIdField = document.getElementById('authorDraftId');
                if (draftIdField) draftIdField.value = authorDraftConfig.draftId;
                if (revision === savedRevision) {
                    dirty = false;
                    setState('已保存 · ' + new Date().toLocaleTimeString('zh-CN', { hour: '2-digit', minute: '2-digit' }), 'saved');
                } else {
                    dirty = true;
                    setState('内容有更新', 'dirty');
                    timer = window.setTimeout(save, 3000);
                }
                return true;
            });
        }).catch(function () {
            saving = false;
            setState('保存失败，请检查网络后重试', 'error');
            return false;
        });
    }

    function schedule() {
        revision += 1;
        dirty = true;
        setState('内容有更新', 'dirty');
        window.clearTimeout(timer);
        if (saving) {
            return;
        }
        timer = window.setTimeout(save, 3000);
    }

    function bindEditorInput(editor) {
        var target = editor.mode === 'source'
            ? editor.container.$.querySelector('textarea.cke_source')
            : editor.document && editor.document.$;
        if (!target || target.getAttribute('data-author-draft-bound') === '1') return;
        target.setAttribute('data-author-draft-bound', '1');
        target.addEventListener('input', schedule);
        target.addEventListener('compositionend', schedule);
    }

    window.AuthorDrafts = {
        init: function (editor, config) {
            activeEditor = editor;
            authorDraftConfig = config;
            var form = editor.element.$.form;
            var saveButton = document.getElementById('saveDraftButton');
            if (saveButton) saveButton.addEventListener('click', function () { window.clearTimeout(timer); save(); });
            editor.on('change', schedule);
            editor.on('contentDom', function () { bindEditorInput(editor); });
            editor.on('mode', function () { window.setTimeout(function () { bindEditorInput(editor); }, 0); });
            editor.on('instanceReady', function () { bindEditorInput(editor); });
            ['yctitle', 'author_say'].forEach(function (name) {
                var field = form.querySelector('[name="' + name + '"]');
                if (field) field.addEventListener('input', schedule);
            });
            form.addEventListener('submit', function () {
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
