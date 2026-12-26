(function () {
    'use strict';
    var readContent;
    var config;
    var timer;
    var dirty = false;
    var saving = false;
    var revision = 0;
    var submitted = false;
    var pendingSave;
    var waitingToSubmit = false;

    function fieldValue(name) {
        var field = document.querySelector('[name="' + name + '"]');
        return field ? field.value : '';
    }

    function setState(message, state) {
        document.querySelectorAll('[data-draft-save-state]').forEach(function (label) {
            if (label.textContent !== message) label.textContent = message;
            label.setAttribute('data-state', state || '');
        });
    }

    function save() {
        if (submitted || saving) return;
        var title = fieldValue('yctitle').trim();
        var content = readContent();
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
        body.set('draft_revision', config.draftRevision || 0);
        if (!config.draftId) body.set('draft_create_key', fieldValue('draft_create_key'));
        body.set('title', title);
        body.set('content', content);
        body.set('author_say', fieldValue('author_say'));
        pendingSave = fetch(config.url, {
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
                config.draftRevision = parseInt(result.data.revision, 10) || 0;
                var draftIdField = document.getElementById('authorDraftId');
                if (draftIdField) draftIdField.value = config.draftId;
                var revisionField = document.getElementById('authorDraftRevision');
                if (revisionField) revisionField.value = config.draftRevision;
                if (submitted) return;
                if (revision === savedRevision) {
                    dirty = false;
                    var time = result.data.saved_at ? result.data.saved_at.slice(11, 16) : new Date().toTimeString().slice(0, 5);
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

    // 部分手机不支持 CKEditor 3。正文未改时保留原排版，改过的纯文本按编辑器格式保存。
    function bindPlainEditor(field) {
        var original = field.value;
        if (field.hasAttribute('data-draft-text')) field.value = field.getAttribute('data-draft-text');
        var initial = field.value;
        function getData() {
            if (field.value === initial) return original;
            return field.value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\n/g, '<br>');
        }
        field.addEventListener('input', schedule);
        field.addEventListener('compositionend', schedule);
        field.form.addEventListener('formdata', function (event) { event.formData.set(field.name, getData()); });
        return getData;
    }

    function bindRichEditor(editor) {
        // CKEditor 3 的正文位于 iframe，普通输入不会触发 editor.change。
        var boundTarget;
        function bindEditorInput() {
            var target = editor.document && editor.document.$;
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
        editor.on('change', schedule);
        editor.on('afterCommandExec', function (event) {
            if (event.data.name !== 'source' && event.data.name !== 'maximize') schedule();
        });
        editor.on('contentDom', bindEditorInput);
        bindEditorInput();
        // 源码模式的文本框在编辑器容器内，切换时会被重新创建。
        function onSourceInput(event) {
            if (event.target.classList.contains('cke_source')) schedule();
        }
        editor.container.$.addEventListener('input', onSourceInput);
        editor.container.$.addEventListener('compositionend', onSourceInput);
        return function () { return editor.getData(); };
    }

    function openPicker() {
        var dialog = document.getElementById('chapterDraftPicker');
        if (!dialog || !dialog.showModal) return;
        var close = dialog.querySelector('[data-draft-picker-close]');
        var message = document.getElementById('draftPickerMessage');
        close.addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('close', function () { document.getElementById('yctitle').focus(); });
        dialog.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form.matches('[data-draft-mute]')) return;
            event.preventDefault();
            var button = form.querySelector('button');
            button.disabled = true;
            message.textContent = '';
            fetch(form.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new URLSearchParams(new FormData(form))
            }).then(function (response) {
                return response.json().then(function (result) {
                    if (!response.ok || result.code !== 1) throw new Error();
                    form.closest('.aw-draft-row').remove();
                    if (!dialog.open) return;
                    if (dialog.querySelector('.aw-draft-row')) {
                        close.focus();
                        message.textContent = '已关闭这份草稿的提醒。';
                    } else {
                        dialog.close();
                    }
                });
            }).catch(function () {
                message.textContent = '提醒设置保存失败，请重试。';
                button.disabled = false;
            });
        });
        dialog.showModal();
    }

    document.addEventListener('DOMContentLoaded', openPicker);

    window.AuthorDrafts = {
        init: function (editor, draftConfig) {
            if (!draftConfig.enabled) return;
            config = draftConfig;
            var contentField = document.getElementById('yccontent');
            var form = contentField.form;
            readContent = editor ? bindRichEditor(editor) : bindPlainEditor(contentField);
            var saveButton = document.getElementById('saveDraftButton');
            if (saveButton) saveButton.addEventListener('click', function () { window.clearTimeout(timer); save(); });
            ['yctitle', 'author_say'].forEach(function (name) {
                var field = form.querySelector('[name="' + name + '"]');
                if (field) field.addEventListener('input', schedule);
            });
            var dirtyBeforeSubmit = false;
            form.addEventListener('submit', function (event) {
                if (event.defaultPrevented) return;
                if (waitingToSubmit || (saving && !config.draftId)) {
                    event.preventDefault();
                    if (waitingToSubmit) return;
                    waitingToSubmit = true;
                    var submitter = event.submitter;
                    pendingSave.then(function () {
                        waitingToSubmit = false;
                        if (form.requestSubmit) form.requestSubmit(submitter || undefined);
                        else form.querySelector('[type="submit"]').click();
                    });
                    return;
                }
                if (!submitted) dirtyBeforeSubmit = dirty;
                submitted = true;
                window.clearTimeout(timer);
                dirty = false;
            });
            form.addEventListener('sh-site-notice:failed', function () {
                submitted = false;
                if (dirtyBeforeSubmit) schedule();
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
