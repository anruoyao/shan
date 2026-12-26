// 运行真实的草稿脚本，记录首次自动保存和后续手动保存发出的请求。
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');
const {test} = require('node:test');

test('新稿提交版本 0 和创建标识，续写使用返回的编号和版本', async () => {
    const window = new EventTarget();
    const document = new EventTarget();
    const form = new EventTarget();
    const fields = {};
    for (const name of ['yccontent', 'yctitle', 'author_say', 'draft_create_key', 'saveDraftButton', 'authorDraftId', 'authorDraftRevision']) {
        fields[name] = Object.assign(new EventTarget(), {name, form, value: ''});
    }
    fields.yccontent.hasAttribute = () => false;
    fields.yctitle.value = '新章节';
    fields.draft_create_key.value = 'a'.repeat(32);
    document.getElementById = id => fields[id];
    document.querySelector = form.querySelector = selector => fields[selector.split('"')[1]];
    document.querySelectorAll = () => [];
    let autosave;
    window.setTimeout = fn => { autosave = fn; };
    window.clearTimeout = () => { autosave = undefined; };
    const requests = [];
    const id = 4294967296;
    const fetch = async (url, options) => {
        requests.push(new URLSearchParams(options.body));
        return {ok: true, json: async () => ({code: 1, data: {id, revision: requests.length}})};
    };
    runInNewContext(readFileSync(require.resolve('../include/member/js/author-drafts.js'), 'utf8'),
        {window, document, fetch, URLSearchParams});
    window.AuthorDrafts.init(null, {enabled: true, bookId: 7, draftId: 0, draftRevision: 0});
    fields.yccontent.value = '第一行\n<原文> & 字符';
    fields.yccontent.dispatchEvent(new Event('input'));
    autosave();
    await new Promise(setImmediate);
    assert.equal(requests[0].get('draft_revision'), '0');
    assert.equal(requests[0].get('draft_create_key'), fields.draft_create_key.value);
    assert.equal(requests[0].get('content'), '第一行<br>&lt;原文&gt; &amp; 字符');
    assert.equal(fields.authorDraftId.value, id);
    assert.equal(fields.authorDraftRevision.value, 1);

    fields.saveDraftButton.dispatchEvent(new Event('click'));
    await new Promise(setImmediate);
    assert.equal(requests[1].get('draft_id'), String(id));
    assert.equal(requests[1].get('draft_revision'), '1');
    assert.equal(requests[1].has('draft_create_key'), false);
    assert.equal(fields.authorDraftRevision.value, 2);
});
