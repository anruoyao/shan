(function () {
    'use strict';

    var editor = document.querySelector('[data-character-editor]');
    if (!editor) return;
    var list = editor.querySelector('[data-character-list]');
    var template = editor.querySelector('[data-character-template]');
    var empty = editor.querySelector('[data-character-empty]');
    var add = editor.querySelector('[data-character-add]');
    var limit = Number(editor.dataset.limit);
    var avatarLimit = Number(editor.dataset.avatarLimit);
    var nextIndex = list.querySelectorAll('[data-character-row]').length;

    function refresh() {
        var rows = list.querySelectorAll('[data-character-row]');
        empty.hidden = rows.length > 0;
        add.disabled = rows.length >= limit;
        rows.forEach(function (row) {
            row.querySelector('[data-character-remove]').hidden = false;
        });
    }

    function releasePreview(image) {
        if (!image.dataset.previewUrl) return;
        URL.revokeObjectURL(image.dataset.previewUrl);
        delete image.dataset.previewUrl;
    }

    function updatePreview(row, file) {
        var image = row.querySelector('[data-character-preview]');
        if (image.dataset.savedUrl === undefined) {
            image.dataset.savedUrl = image.getAttribute('src') || '';
        }
        releasePreview(image);
        if (file) image.dataset.previewUrl = URL.createObjectURL(file);
        var clear = row.querySelector('[data-character-clear]');
        var src = image.dataset.previewUrl || (clear && clear.checked ? '' : image.dataset.savedUrl);
        if (src) image.src = src;
        else image.removeAttribute('src');
        image.hidden = !src;
    }

    if (template.content) {
        add.hidden = false;
        add.addEventListener('click', function () {
            if (add.disabled) return;
            var row = template.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name]').forEach(function (field) {
                field.name = field.name.replace(/\[\d+\]/, '[' + nextIndex + ']');
            });
            nextIndex += 1;
            list.appendChild(row);
            refresh();
            row.querySelector('input[required]').focus();
        });
    }

    list.addEventListener('click', function (event) {
        var remove = event.target.closest('[data-character-remove]');
        if (!remove) return;
        var row = remove.closest('[data-character-row]');
        releasePreview(row.querySelector('[data-character-preview]'));
        row.remove();
        refresh();
        add.focus();
    });

    list.addEventListener('change', function (event) {
        var field = event.target;
        var row = field.closest('[data-character-row]');
        if (!row) return;
        var input = row.querySelector('[data-character-file]');
        var clear = row.querySelector('[data-character-clear]');
        if (field === input) {
            var file = input.files[0];
            input.setCustomValidity(file && file.size > avatarLimit ? '请选用 2 MB 以内的角色头像。' : '');
            if (!input.reportValidity()) return;
            if (file && clear) clear.checked = false;
            updatePreview(row, file);
        } else if (field === clear) {
            if (clear.checked) {
                input.value = '';
                input.setCustomValidity('');
            }
            updatePreview(row, input.files[0]);
        }
    });

    refresh();
}());
