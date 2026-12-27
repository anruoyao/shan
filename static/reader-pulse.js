// One page receipt per server render; the collector assigns every identifier and timestamp.
(function () {
  'use strict';
  var script = document.currentScript;
  if (!script || window.top !== window || navigator.doNotTrack === '1' || navigator.globalPrivacyControl || !window.fetch) return;
  var endpoint = new URL(script.dataset.endpoint, location.origin);
  if (endpoint.origin !== location.origin) return;
  var first = script.dataset.pulse, view = first;
  var firstReadable = script.dataset.reading === '1', reader = firstReadable;
  var root = document.querySelector('[data-reading-reader]');
  var seq = 0, started = 0, lastInput = 0, timer, scrollFrame;
  function allowed() {
    try { return localStorage.getItem('shan:pulse:off') !== '1'; } catch (_) { return false; }
  }
  function shown() {
    if (!view || document.visibilityState !== 'visible' || document.prerendering || !allowed()) return false;
    if (!reader) return true;
    return !!(root && root.dataset.locked === '0' && root.getClientRects().length);
  }
  function send(seconds, leaving) {
    fetch(endpoint.href, {
      keepalive: !!leaving,
      method: 'POST', credentials: 'same-origin', referrerPolicy: 'no-referrer', cache: 'no-store',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ view: view, seq: ++seq, seconds: seconds })
    }).catch(function () {});
  }
  function pause(flush) {
    clearTimeout(timer);
    if (flush === true && reader && started && allowed()) {
      var delta = performance.now() - started;
      if (delta >= 5000 && delta <= 45000 && performance.now() - lastInput <= 121000) {
        send(Math.min(30, Math.floor(delta / 1000)), true);
      }
    }
    started = 0;
  }
  // The legacy reader appends the next chapter before it is read. Switch only
  // when its text enters the reading line, not at pushState or at fetch time.
  function selectChapter() {
    scrollFrame = 0;
    if (!root || document.hidden || !allowed()) return;
    var body = document.getElementById('bodybox') || document.getElementById('shReadContent');
    if (!body) return;
    var initial = body.dataset.pulseView;
    var next = initial || first;
    var sections = body.querySelectorAll('[data-reading-chapter]');
    for (var i = sections.length - 1; i >= 0; i--) {
      var section = sections[i];
      var rect = section.getBoundingClientRect();
      if (!rect.height || rect.top > window.innerHeight * 0.3) continue;
      next = rect.bottom > 0 && !section.querySelector('#lastchapter,.tip_,#url2disk') ? section.dataset.pulseView : '';
      break;
    }
    if (!/^[a-f0-9]{32}$/.test(next || '')) next = '';
    if (next === view) return;
    pause(true);
    view = next;
    reader = firstReadable || next !== first;
    if (view) resume();
  }
  function scheduleChapter() {
    if (!scrollFrame) scrollFrame = requestAnimationFrame(selectChapter);
  }
  function tick() {
    var now = performance.now();
    if (!shown() || now - lastInput > 121000) return pause();
    var elapsed = now - started;
    send(reader && elapsed <= 45000 ? Math.min(30, Math.floor(elapsed / 1000)) : 0);
    started = now;
    timer = setTimeout(tick, 30000);
  }
  function resume() {
    if (!shown()) return pause();
    lastInput = performance.now();
    if (started) return;
    started = lastInput;
    send(0);
    timer = setTimeout(tick, 30000);
  }
  function activity(e) {
    if (!e.isTrusted) return;
    if (!started || performance.now() - lastInput > 120000) { pause(); resume(); }
    else lastInput = performance.now();
  }
  ['pointerdown', 'keydown', 'touchstart', 'wheel', 'scroll'].forEach(function (type) {
    window.addEventListener(type, activity, { passive: true });
  });
  if (root) {
    document.addEventListener('shbook-reader-body', scheduleChapter);
    document.addEventListener('shbook-reader-chapter', scheduleChapter);
    window.addEventListener('scroll', scheduleChapter, { passive: true });
  }
  window.addEventListener('pagehide', function () { pause(true); });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { selectChapter(); resume(); } });
  window.addEventListener('storage', function () { if (!allowed()) pause(); });
  document.addEventListener('visibilitychange', function () { if (document.hidden) pause(true); else { selectChapter(); resume(); } });
  document.addEventListener('prerenderingchange', resume);
  // Defer the initial hit past first paint, and don't count a prefetch or a hidden tab.
  requestAnimationFrame(function () { setTimeout(function () { if (!seq) { selectChapter(); resume(); } }, 1200); });
}());
