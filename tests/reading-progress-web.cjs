// Run with geckodriver listening on http://127.0.0.1:4461 (or WEBDRIVER_URL).
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {once} = require('node:events');
const http = require('node:http');
const path = require('node:path');

const root = path.join(__dirname, '..');
const driver = process.env.WEBDRIVER_URL || 'http://127.0.0.1:4461';
const memberKey = 'shbook:reading-progress:member:41:7';
const guestKey = 'shbook:reading-progress:guest:7';
const progress = (chapter, offset, updated = Date.now()) => ({book_id: 7, chapter_id: chapter, offset, updated_at: updated});
const requests = [];
const records = new Map();
let offline = false;
let getDelay = 0;
let failedGets = 0;
let rejectChapter;
let deletedAt = 0;

const script = (file) => readFileSync(path.join(root, file), 'utf8');
const assets = {
    '/progress.js': script('static/reading-progress.js'),
    '/wap-common.js': script('wap/style/js/common.js'),
    '/wap.css': script('wap/style/css/common.css'),
};
const footer = '<script src="/progress.js" defer></script>';
const first = '甲😀乙＆';
const second = '次段&amp;空&nbsp;格';
const secondPlain = '次段&空 格';
const offsetAtThird = first.length + 1 + secondPlain.length + 1;
const lines = ['甲😀乙＆', second, ...Array.from({length: 30}, (_, i) => `第${i + 3}段字词重复`.repeat(45))];
const body = `<div id="bodybox">${lines.map((line, i) => `<p>${line}${i === 0 ? '<span class="review">9</span>' : ''}</p>`).join('')}</div>`;

const server = http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    if (Object.hasOwn(assets, url.pathname)) {
        res.setHeader('Content-Type', url.pathname.endsWith('.css') ? 'text/css' : 'application/javascript');
        res.end(assets[url.pathname]);
        return;
    }
    if (url.pathname === '/api/v1/reading-progress.php') {
        const owner = Number(url.searchParams.get('expected_owner'));
        const chunks = [];
        for await (const chunk of req) chunks.push(chunk);
        const entry = {method: req.method, owner, headers: req.headers, body: chunks.length ? JSON.parse(Buffer.concat(chunks)) : null};
        requests.push(entry);
        if (req.method === 'GET' && getDelay) await new Promise((resolve) => setTimeout(resolve, getDelay));
        if (offline || (req.method === 'GET' && failedGets > 0)) {
            if (failedGets > 0 && req.method === 'GET') failedGets--;
            res.writeHead(503);
            res.end();
            return;
        }
        let previous = records.get(owner);
        let code = owner === 99 ? 401 : 0;
        if (entry.body) {
            if (entry.body.chapter_id === rejectChapter) code = 404;
            if (!code && entry.body.updated_at > Math.max(previous?.updated_at || 0, deletedAt)) {
                records.set(owner, entry.body);
                previous = entry.body;
            }
        }
        res.setHeader('Content-Type', 'application/json');
        res.end(JSON.stringify({code, data: {progress: previous || null, deleted_at: deletedAt}}));
        return;
    }
    res.setHeader('Content-Type', 'text/html; charset=utf-8');
    const owner = Number(url.searchParams.get('owner') || 0);
    const wap = url.searchParams.has('wap');
    const chapter = Number(url.searchParams.get('chapter') || 11);
    if (chapter === 999) { res.writeHead(404); res.end('Not found'); return; }
    const reader = `/chapter?owner=${owner}${wap ? '&wap=1' : ''}&chapter=`;
    const meta = `data-book-id="7" data-owner="${owner}" data-chapter-url="${reader}{chapter}"`;
    const title = `<a id="detail" href="/detail?owner=${owner}${wap ? '&wap=1' : ''}">回书页</a>`;
    if (url.pathname === '/detail') {
        res.end(`<a id="read" data-reading-cta ${meta} href="${reader}11${owner ? '#read-resume-pending' : ''}">开始阅读</a>${footer}<script src="/wap-common.js"></script>`);
    } else if (wap) {
        res.end(`<!doctype html><link rel="stylesheet" href="/wap.css"><script src="/wap-common.js"></script>
            <body id="Body"><div id="content-box" class="content-box ${url.searchParams.get('mode') || 'lr'}" data-reading-reader ${meta} data-chapter-id="${chapter}">
            <div style="height:30px"><span id="pg01">1</span>/<span id="pg02">1</span></div>
            <i id="jd-font"></i><i id="jd-mr"></i><div id="content-body">${body}</div>
            <button id="next" onclick="pg('go')">下一页</button>
            <a id="pre_page" href="${reader}11">上一章</a><a id="next_page" href="${reader}12">下一章</a>${title}</div>
            <script>bodybox()</script>${footer}`);
    } else {
        res.end(`<body id="Body"><script src="/wap-common.js"></script>
            <main data-reading-reader ${meta} data-chapter-id="${chapter}" data-locked="${url.searchParams.has('locked') ? 1 : 0}">
            <style>.sh-readbar{position:sticky;top:0;height:32px;z-index:3;background:white} p{font:18px/28px sans-serif;width:420px}</style>
            <div class="sh-readbar">${title}</div><article id="shReadContent">${body}</article></main>${footer}`);
    }
});

async function command(method, route, body) {
    const response = await fetch(driver + route, {
        method, headers: {'Content-Type': 'application/json'}, body: body === undefined ? undefined : JSON.stringify(body),
    });
    const {value} = await response.json();
    if (!response.ok) throw new Error(`${route} ${JSON.stringify(value)}`);
    return value;
}

(async () => {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    const origin = `http://127.0.0.1:${server.address().port}`;
    const {sessionId} = await command('POST', '/session', {
        capabilities: {alwaysMatch: {browserName: 'firefox', 'moz:firefoxOptions': {args: ['-headless']}}},
    });
    const session = `/session/${sessionId}`;
    const exec = (script, args = []) => command('POST', `${session}/execute/sync`, {script, args});
    const go = (url) => command('POST', `${session}/url`, {url: origin + url});
    const eventually = async (predicate) => {
        for (let i = 0; i < 40; i++) {
            if (await predicate()) return;
            await new Promise((resolve) => setTimeout(resolve, 100));
        }
        assert.fail(`Timed out at ${await command('GET', `${session}/url`)} waiting for ${predicate}`);
    };
    const label = () => exec('return document.getElementById("read")?.textContent');
    const href = () => exec('return document.getElementById("read")?.href');
    const click = () => exec('document.getElementById("read").click()');
    const local = (key) => exec('return JSON.parse(localStorage.getItem(arguments[0]))', [key]);
    const put = (key, state) => exec('localStorage.setItem(arguments[0], JSON.stringify(arguments[1]))', [key, state]);
    const navigateBack = () => command('POST', `${session}/back`, {});

    try {
        await command('POST', `${session}/window/rect`, {width: 430, height: 750});
        await go('/detail');
        assert.equal(await label(), '开始阅读');
        await exec('setcookie("Readed", "17-22,7-,7-0,7-0012", 30)');
        await go('/detail');
        assert.equal(await label(), '继续阅读');
        assert.match(await href(), /chapter=12#read-resume$/);

        await put(guestKey, {progress: progress(999, 0)});
        await go('/detail');
        await click();
        await eventually(async () => (await command('GET', `${session}/url`)).endsWith('chapter=11'));
        await eventually(async () => (await local(guestKey))?.progress?.chapter_id === 11);
        await exec('window.scrollTo(0, document.querySelectorAll("#bodybox p")[2].offsetTop - 26)');
        await eventually(async () => (await local(guestKey))?.progress?.offset >= offsetAtThird);
        const savedGuest = (await local(guestKey)).progress;
        assert.ok(savedGuest.offset < offsetAtThird + 100);
        await navigateBack();
        await eventually(async () => (await label()) === '继续阅读');
        assert.match(await href(), /chapter=11#read-resume$/);
        await click();
        await eventually(async () => (await exec('return window.scrollY')) > 0);

        await go('/detail?owner=42');
        assert.equal(await label(), '开始阅读');
        await put('shbook:reading-progress:member:99:7', {progress: progress(12, 10)});
        await go('/detail?owner=99');
        await eventually(async () => (await label()) === '开始阅读');
        records.set(41, progress(0, 0, 10));
        await go('/detail?owner=41');
        await eventually(async () => (await local(memberKey))?.progress?.chapter_id === 0);
        assert.equal(await label(), '开始阅读');
        for (const wap of ['', '&wap=1']) {
            if (wap) await put(memberKey, {progress: progress(11, 10)});
            else await exec('localStorage.removeItem(arguments[0])', [memberKey]);
            records.set(41, progress(12, 400, 20));
            getDelay = 1600;
            const firstRequest = requests.length;
            await go(`/detail?owner=41${wap}`);
            await click();
            await eventually(async () => (await command('GET', `${session}/url`)).endsWith('chapter=12#read-resume'));
            await eventually(async () => Number(await exec('return window.scrollY || document.getElementById("pg01")?.textContent')) > (wap ? 1 : 100));
            assert.equal((await local(memberKey)).progress.chapter_id, 12);
            assert.deepEqual(requests.slice(firstRequest).filter(({method}) => method === 'POST'), []);
            getDelay = 0;
        }

        for (const initial of ['unavailable', 'empty', 'older-chapter']) {
            await exec('localStorage.removeItem(arguments[0])', [memberKey]);
            records.delete(41);
            if (initial === 'unavailable') failedGets = 1;
            if (initial === 'older-chapter') records.set(41, progress(11, 50, 10));
            const upload = progress(12, 400, 20);
            const firstRequest = requests.length;
            await go('/detail?owner=41');
            if (initial === 'older-chapter') {
                await eventually(async () => (await href()).endsWith('chapter=11#read-resume'));
                // Open the already rendered link as a new tab would, without the click handler's fresh GET.
                const renderedHref = await href();
                records.set(41, upload);
                await go(renderedHref.slice(origin.length));
            } else {
                await click();
                await eventually(async () => (await command('GET', `${session}/url`)).endsWith('chapter=11#read-resume-pending'));
                await eventually(async () => requests.length >= firstRequest + 2);
                await exec('window.scrollTo(0, 900)');
                records.set(41, upload);
            }
            await eventually(async () => (await command('GET', `${session}/url`)).endsWith('chapter=12#read-resume-resolved'));
            await eventually(async () => (await exec('return window.scrollY')) > 100);
            assert.deepEqual(records.get(41), upload);
            assert.deepEqual(requests.slice(firstRequest).filter(({method}) => method === 'POST'), []);
        }

        const newReader = '/chapter?owner=43&chapter=11#read-resume-pending';
        const firstRequest = requests.length;
        await go(newReader);
        await eventually(async () => requests.length > firstRequest);
        await command('POST', `${session}/actions`, {actions: [{type: 'key', id: 'reader', actions: [
            {type: 'keyDown', value: ''}, {type: 'keyUp', value: ''}, // PageDown
        ]}]});
        await eventually(async () => records.get(43)?.offset > 0);
        assert.equal(records.get(43).chapter_id, 11);
        assert.match(await command('GET', `${session}/url`), /chapter=11#read-resume-pending$/);

        await go('/detail?owner=41');
        offline = true;
        await go('/chapter?owner=41&chapter=12');
        await eventually(async () => (await exec('return window.scrollY')) > 100);
        await exec('requestAnimationFrame(() => requestAnimationFrame(() => requestAnimationFrame(() => window.scrollTo(0, 1400))))');
        await eventually(async () => (await local(memberKey))?.pending?.offset > 400);
        const pending = (await local(memberKey)).pending;
        await go('/detail?owner=41');
        assert.equal(await label(), '继续阅读');
        offline = false;
        await exec('window.dispatchEvent(new Event("online"))');
        await eventually(async () => (await local(memberKey))?.pending === null);
        assert.equal(records.get(41).offset, pending.offset);
        assert.ok(requests.some(({owner, method, headers, body}) => owner === 41 && method === 'POST' && headers['x-shbook-progress'] === '1' && headers['content-type'] === 'application/json' && body.offset === pending.offset));

        // A catalog click and paragraph deep link retain their own chapter and location.
        await go('/chapter?owner=41&chapter=11#xidcmt_11_2');
        await eventually(async () => (await local(memberKey))?.progress?.chapter_id === 11);
        assert.match(await command('GET', `${session}/url`), /chapter=11#xidcmt_11_2$/);
        await eventually(async () => records.get(41).chapter_id === 11);

        records.set(41, progress(11, 100, pending.updated_at));
        await go('/detail?owner=41');
        await eventually(async () => (await href()).includes('chapter=11#read-resume'));
        records.delete(41);
        deletedAt = Date.now();
        await go('/detail?owner=41');
        await eventually(async () => (await label()) === '开始阅读');
        assert.equal((await local(memberKey)).progress, null);
        assert.equal((await local(guestKey)).progress.chapter_id, 11);

        rejectChapter = 12;
        const rejected = progress(12, 8, deletedAt + 1);
        await put(memberKey, {progress: rejected, pending: rejected});
        await go('/detail?owner=41');
        await eventually(async () => (await local(memberKey))?.pending === null);
        assert.equal((await local(memberKey)).progress, null);
        rejectChapter = null;

        const locked = progress(11, 66, Date.now());
        await put(guestKey, {progress: locked});
        await go('/chapter?chapter=12&locked=1');
        await exec('window.scrollTo(0, 800)');
        await new Promise((resolve) => setTimeout(resolve, 300));
        assert.deepEqual((await local(guestKey)).progress, locked);

        for (const mode of ['lr', 'ud']) {
            await exec('localStorage.removeItem(arguments[0]); setcookie("Readed", "", 30)', [guestKey]);
            await go(`/chapter?wap=1&mode=${mode}`);
            await eventually(async () => (await local(guestKey))?.progress?.offset === 0);
            assert.ok((await exec('return Number(document.getElementById("pg02").textContent)')) > 2);
            await exec('document.getElementById("next").click()');
            await eventually(async () => (await local(guestKey))?.progress?.offset >= offsetAtThird);
            const page = await exec('return document.getElementById("pg01").textContent');
            const saved = (await local(guestKey)).progress;
            assert.equal(page, '2');
            await go(`/chapter?wap=1&mode=${mode}#read-resume`);
            await eventually(async () => (await exec('return document.getElementById("pg01").textContent')) === page);
            const displacement = await exec('return document.getElementById("bodybox").style[arguments[0]]', [mode === 'lr' ? 'left' : 'top']);
            assert.ok(parseInt(displacement, 10) < 0);
            assert.deepEqual((await local(guestKey)).progress, saved);
            await exec('bodybox()');
            assert.equal(await exec('return document.getElementById("pg01").textContent'), page);
            assert.deepEqual((await local(guestKey)).progress, saved);
        }
        process.stdout.write('PC and WAP reading progress browser checks passed\n');
    } finally {
        await command('DELETE', session);
    }
})().catch((error) => { process.stderr.write(`${error.stack}\n`); process.exitCode = 1; }).finally(() => server.close());
