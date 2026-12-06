import assert from 'node:assert/strict';
import { createSocket } from 'node:dgram';
import { createServer } from 'node:http';
import { readdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { renderArgs } from '../lib/args.mjs';
import { installVendor } from '../lib/composition.mjs';
import { runProcess } from '../lib/process.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { minimalPage, stageGenerated } from './support/generated-fixtures.mjs';

/**
 * The network guard (guard.js) and the CSP of generated_animation pages in real Chrome (renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test tests/generated-guard-integration.test.mjs
 *
 * The "outside world" is a local HTTP server on another port (another origin for the page) that counts every TCP
 * connection: each case asserts that it got none. URLs are put together at run time ('ht' + 'tp://…'), the way a page
 * could dodge the static URL rule, so the browser layers are what is tested.
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};

describe('generated_animation network guard and CSP in real Chrome', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;
  let outside;
  let connections = 0;
  let port;

  before(async () => {
    media = await makeMediaRoot();
    api = await startService(media, {
      commands: realCommands, gsapFile: process.env.GSAP_FILE, dotlottieDir: process.env.DOTLOTTIE_DIR, threeDir: process.env.THREE_DIR,
      renderTimeoutMs: 120_000, snapshotTimeoutMs: 120_000,
    });
    outside = createServer((req, res) => res.end('reached'));
    outside.on('connection', () => {
      connections += 1;
    });
    await new Promise((resolve) => outside.listen(0, '127.0.0.1', resolve));
    port = outside.address().port;
  });

  after(async () => {
    await api?.close();
    await new Promise((resolve) => (outside ? outside.close(resolve) : resolve()));
    await media?.cleanup();
  });

  /** `'ht' + 'tp://127.0.0.1:<port>' + suffix` as JS source (no URL literal in the page). */
  const runtimeUrl = (scheme, suffix) => `'${scheme.slice(0, 2)}' + '${scheme.slice(2)}://127.0.0.1:' + ${port} + '${suffix}'`;

  async function renderPage(id, html) {
    const dir = `guard/${id}`;
    await stageGenerated(path.join(media.mediaRoot, dir), html, { durationS: 1 });
    const submitted = await api.request('POST', '/renders', { body: { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, quality: 'draft' } });
    if (submitted.status !== 202) {
      return { submitted };
    }
    const finished = await waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 120_000);

    return { submitted, finished };
  }

  it('fetch, XHR, WebSocket, EventSource, sendBeacon, an <img> and a module import() of another origin are all blocked; the job fails with the guard\'s messages; no connection leaves', { timeout: 150_000 }, async (t) => {
    const before = connections;
    const http = runtimeUrl('http', '');
    const script = `
      var outside = ${http};
      try { fetch(outside + '/fetch').catch(function () {}); } catch (error) {}
      try { var xhr = new XMLHttpRequest(); xhr['op' + 'en']('GET', outside + '/xhr'); xhr.send(); } catch (error) {}
      try { new WebSocket(${runtimeUrl('ws', '/socket')}); } catch (error) {}
      try { new EventSource(outside + '/events'); } catch (error) {}
      try { navigator.sendBeacon(outside + '/beacon', 'x'); } catch (error) {}
      var img = new Image();
      img.src = outside + '/pixel.png';
      document.body.appendChild(img);
      var module = document.createElement('script');
      module.type = 'module';
      module.textContent = 'imp' + 'ort("' + outside + '/module.js")';
      document.body.appendChild(module);
    `;
    const { submitted, finished } = await renderPage('guard-apis', minimalPage({ script }));
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    t.diagnostic(`error: ${finished.error}`);
    assert.equal(finished.status, 'failed', JSON.stringify(finished));
    for (const api of ['fetch', 'XMLHttpRequest', 'WebSocket', 'EventSource', 'navigator.sendBeacon']) {
      assert.ok(finished.error.includes(`network request blocked (${api} `), `${api} blocked and reported`);
    }
    assert.match(finished.error, /network request blocked \((<img src>|CSP img-src) http:\/\/127\.0\.0\.1:\d+\/pixel\.png/, 'the image');
    assert.match(finished.error, /CSP script-src(-elem)? http:\/\/127\.0\.0\.1:\d+\/module\.js|Refused to load the script 'http:\/\/127\.0\.0\.1:\d+\/module\.js'/, 'the module import()');
    assert.ok(finished.error.startsWith('generated_animation page failed: '));
    assert.equal(connections - before, 0, 'no connection reached the outside server');
    assert.ok(!(await readdir(path.join(media.mediaRoot, 'renders', 'guard-apis')).catch(() => [])).includes('scene.mp4'), 'no scene video of a failed job');
  });

  it('a page whose buildReady rejects fails with its own reason', { timeout: 150_000 }, async () => {
    const script = `
      window.__hf = window.__hf || {};
      window.__hf.buildReady = window.__hf.buildReady || {};
      window.__hf.buildReady['generated_animation'] = Promise.reject(new Error('setup failed: custom reason 42'));
    `;
    const { submitted, finished } = await renderPage('guard-build-ready', minimalPage({ script }));
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    assert.equal(finished.status, 'failed', JSON.stringify(finished));
    assert.match(finished.error, /buildReady\["generated_animation"\] rejected: Error: setup failed: custom reason 42/);
  });

  it('an uncaught exception at load and a console.error fail the job, though the render itself would finish', { timeout: 150_000 }, async () => {
    const { submitted, finished } = await renderPage('guard-page-error', minimalPage({
      script: "console.error('the page logged its own error 7');",
      body: "<script>throw new Error('page bug at load: 7');</script>",
    }));
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    assert.equal(finished.status, 'failed', JSON.stringify(finished));
    assert.match(finished.error, /\[Browser:PAGEERROR\][^|]*page bug at load: 7/);
    assert.match(finished.error, /\[Browser:ERROR\][^|]*the page logged its own error 7/);
  });

  it('a literal <img src="http://…"> is refused at submit (external_url); rendered anyway with the CLI, the CSP blocks it and no connection leaves', { timeout: 150_000 }, async (t) => {
    const html = minimalPage({ body: `<img id="photo" class="layer" alt="" src="http://127.0.0.1:${port}/literal.png">` });
    const { submitted } = await renderPage('guard-literal', html);
    assert.equal(submitted.status, 422);
    assert.equal(submitted.body.error.code, 'invalid_composition');
    assert.match(submitted.body.error.message, /external_url \(line \d+\)/);

    // Past the service's static rule: the same folder, rendered with the CLI directly.
    const before = connections;
    const dir = path.join(media.mediaRoot, 'guard', 'guard-literal');
    await installVendor(dir, process.env.GSAP_FILE, { threeDir: process.env.THREE_DIR });
    const output = path.join(media.base, 'literal.mp4');
    const result = await runProcess(realCommands.hyperframes, renderArgs({ composition: 'index.html', fps: 30, workers: 1, quality: 'draft', videoBitrate: null }, { compositionDir: dir, output, variablesFile: null }), {
      timeoutMs: 120_000, env: { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off' },
    });
    const log = result.tail.join('\n');
    t.diagnostic(`CLI exit ${result.code}; page lines: ${result.tail.filter((line) => /Browser|network-guard/.test(line)).join(' | ')}`);
    assert.match(log, /Refused to load the image 'http:\/\/127\.0\.0\.1:\d+\/literal\.png'|network request blocked/, 'the CSP or the guard refused the image');
    assert.equal(connections - before, 0, 'no connection reached the outside server');

    // The CSP alone: the same page with an empty guard.js (the guard removed the src above before the CSP saw it).
    await writeFile(path.join(dir, 'guard.js'), '/* no guard */\n');
    const cspOnly = await runProcess(realCommands.hyperframes, renderArgs({ composition: 'index.html', fps: 30, workers: 1, quality: 'draft', videoBitrate: null }, { compositionDir: dir, output, variablesFile: null }), {
      timeoutMs: 120_000, env: { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off' },
    });
    t.diagnostic(`CSP only: exit ${cspOnly.code}; page lines: ${cspOnly.tail.filter((line) => /Browser:/.test(line)).join(' | ')}`);
    assert.match(cspOnly.tail.join('\n'), /Loading the image 'http:\/\/127\.0\.0\.1:\d+\/literal\.png' violates the following Content Security Policy directive: "img-src/);
    assert.equal(connections - before, 0, 'the CSP alone kept the image request inside');
  });

  /**
   * Renders `script` (each case in its own try, so one refusal does not stop the next) and returns the job; the
   * page must fail with every message in `expected`, and nothing may reach the outside server.
   */
  async function refusedAtRunTime(t, id, cases, expected, { settleMs = 0 } = {}) {
    const before = connections;
    const script = ['var LT = String.fromCharCode(60);', ...cases.map((code) => `try { ${code} } catch (error) {}`)].join('\n');
    const { submitted, finished } = await renderPage(id, minimalPage({ script }));
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    t.diagnostic(`error: ${finished.error}`);
    assert.equal(finished.status, 'failed', JSON.stringify(finished));
    for (const pattern of expected) {
      assert.match(finished.error, pattern);
    }
    if (settleMs > 0) {
      await new Promise((resolve) => setTimeout(resolve, settleMs));
    }
    assert.equal(connections - before, 0, 'no connection reached the outside server');

    return finished;
  }

  it('H2 navigation: location, a.click, a dispatched click, form submit/requestSubmit and window.open are cancelled and reported', { timeout: 150_000 }, async (t) => {
    const out = runtimeUrl('http', '');
    await refusedAtRunTime(t, 'guard-navigation', [
      `window['loc' + 'ation'].href = ${out} + '/to-here';`,
      `var a = document.createElement('a'); a.setAttribute('hr' + 'ef', ${out} + '/anchor'); document.body.appendChild(a); a.click();`,
      `var b = document.createElement('a'); b.setAttribute('hr' + 'ef', ${out} + '/dispatched'); document.body.appendChild(b); b.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));`,
      `var f = document.createElement('fo' + 'rm'); f.action = ${out} + '/form'; document.body.appendChild(f); f.submit();`,
      'HTMLFormElement.prototype.submit.call(document.body);',
      'HTMLFormElement.prototype.requestSubmit.call(document.body);',
      `window['op' + 'en'](${out} + '/window');`,
    ], [
      /navigation blocked \(navigation http:\/\/127\.0\.0\.1:\d+\/to-here\)/,
      /navigation blocked \(anchor\.click/,
      /navigation blocked \(dispatchEvent click http:\/\/127\.0\.0\.1:\d+\/dispatched\)/,
      /element blocked \(document\.createElement <form>\)/,
      /navigation blocked \(form\.submit/,
      /navigation blocked \(form\.requestSubmit/,
      /navigation blocked \(window\.open http:\/\/127\.0\.0\.1:\d+\/window\)/,
    ], { settleMs: 1000 });
  });

  it('H2 other documents: meta refresh, <base>, preconnect, an about:blank iframe and srcdoc cannot be created; no connection leaves', { timeout: 150_000 }, async (t) => {
    const out = runtimeUrl('http', '');
    // Markup strings are built with LT (`<` is refused before a letter in script bodies, T24e M-A).
    await refusedAtRunTime(t, 'guard-embed', [
      `document.head.insertAdjacentHTML('beforeend', LT + 'me' + 'ta http-' + 'equiv="refresh" content="0;url=' + ${out} + '/refresh">');`,
      `var m = document.createElement('me' + 'ta'); m.setAttribute('http-' + 'equiv', 'refresh'); m.content = '0;url=' + ${out} + '/refresh2'; document.head.appendChild(m);`,
      `document.head.insertAdjacentHTML('beforeend', LT + 'ba' + 'se href="' + ${out} + '/">'); fetch('./media/after-base.json').catch(function () {});`,
      `var l = document.createElement('li' + 'nk'); l.rel = 'preconnect'; l.href = ${out}; document.head.appendChild(l);`,
      `var holder = document.createElement('div'); document.body.appendChild(holder); holder.innerHTML = LT + 'li' + 'nk rel="preconnect" href="' + ${out} + '/inner">';`,
      `document.body.insertAdjacentHTML('beforeend', LT + 'ifr' + 'ame src="about:blank">' + LT + '/ifr' + 'ame>');`,
      `var i = document.createElement('ifr' + 'ame'); i.setAttribute('src' + 'doc', LT + 'p>x' + LT + '/p>'); document.body.appendChild(i);`,
    ], [
      /element blocked \(insertAdjacentHTML <meta>\)/,
      /element blocked \(document\.createElement <meta>\)/,
      /element blocked \(insertAdjacentHTML <base>\)/,
      /element blocked \(document\.createElement <link>\)/,
      /element blocked \(innerHTML <link>\)/,
      /element blocked \(insertAdjacentHTML <iframe>\)/,
      /element blocked \(document\.createElement <iframe>\)/,
    ], { settleMs: 1500 });
  });

  it('H2 workers and WebRTC: a blob Worker, a SharedWorker, RTCPeerConnection with a STUN server on a local UDP port; nothing reaches the UDP listener', { timeout: 150_000 }, async (t) => {
    const udp = createSocket('udp4');
    let packets = 0;
    udp.on('message', () => {
      packets += 1;
    });
    await new Promise((resolve) => udp.bind(0, '127.0.0.1', resolve));
    const udpPort = udp.address().port;
    try {
      const out = runtimeUrl('http', '');
      const blob = `URL.createObjectURL(new Blob(['fetch("' + ${out} + '/worker")'], { type: 'text/javascript' }))`;
      const ice = `{ iceServers: [{ urls: 'stun:127.0.0.1:${udpPort}' }] }`;
      await refusedAtRunTime(t, 'guard-apis-2', [
        `new window['Wor' + 'ker'](${blob});`,
        `new window['Shared' + 'Wor' + 'ker'](${blob});`,
        `var pc = new window['RTC' + 'PeerConnection'](${ice}); pc.createDataChannel('x'); pc.createOffer().then(function (offer) { return pc.setLocalDescription(offer); });`,
        `var pc2 = new window['webkit' + 'RTC' + 'PeerConnection'](${ice}); pc2.createDataChannel('x'); pc2.createOffer().then(function (offer) { return pc2.setLocalDescription(offer); });`,
      ], [
        /API blocked \(Worker blob:/,
        /API blocked \(SharedWorker blob:/,
        /API blocked \(RTCPeerConnection\)/,
        /API blocked \(webkitRTCPeerConnection\)/,
      ], { settleMs: 2000 });
      assert.equal(packets, 0, 'no STUN packet reached the UDP listener');
    } finally {
      await new Promise((resolve) => udp.close(resolve));
    }
  });

  it('T24g M1: a click with a faked `type`, a button-1 auxclick and a fake MouseEvent type are refused; no connection leaves', { timeout: 150_000 }, async (t) => {
    const out = runtimeUrl('http', '');
    const anchor = (name) => `var ${name} = document.createElement('a'); ${name}.setAttribute('hr' + 'ef', ${out} + '/${name}'); document.body.appendChild(${name});`;
    await refusedAtRunTime(t, 'guard-click-types', [
      `${anchor('faked')} var e1 = new MouseEvent('click', { button: 1, bubbles: true, cancelable: true }); Object.defineProperty(e1, 'type', { value: 'mouseup' }); faked.dispatchEvent(e1);`,
      `${anchor('middle')} middle.dispatchEvent(new MouseEvent('auxclick', { button: 1, bubbles: true, cancelable: true }));`,
      `${anchor('plain')} plain.dispatchEvent(new MouseEvent('click', { button: 1, bubbles: true, cancelable: true }));`,
    ], [
      /navigation blocked \(dispatchEvent click http:\/\/127\.0\.0\.1:\d+\/faked\)/,
      /navigation blocked \(dispatchEvent auxclick http:\/\/127\.0\.0\.1:\d+\/middle\)/,
      /navigation blocked \(dispatchEvent click http:\/\/127\.0\.0\.1:\d+\/plain\)/,
    ], { settleMs: 1000 });
  });

  it('T24g M2: documents from scratch, XSLT, execCommand and iframe getters are refused; the guard handle exposes no observer and the observer still works afterwards', { timeout: 150_000 }, async (t) => {
    const out = runtimeUrl('http', '');
    await refusedAtRunTime(t, 'guard-m2', [
      "document.implementation.createDocument('http://www.w3.org/1999/xhtml', 'ifr' + 'ame', null);",
      'new XSLTProcessor();',
      `document.execCommand('insertHTML', false, LT + 'ifr' + 'ame src="about:blank">' + LT + '/ifr' + 'ame>');`,
      "Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, 'contentWindow').get.call(document.body);",
      "Object.getOwnPropertyDescriptor(HTMLObjectElement.prototype, 'contentDocument').get.call(document.body);",
      'window.__networkGuard.observer.disconnect();',
      'window.__networkGuard.hits.length = 0; window.__networkGuard.isLocal = function () { return true; }; window.__networkGuard = {};',
      `var late = document.createElement('a'); late.setAttribute('hr' + 'ef', ${out} + '/after-disconnect'); document.body.appendChild(late);`,
    ], [
      /element blocked \(DOMImplementation\.createDocument <iframe>\)/,
      /API blocked \(XSLTProcessor\)/,
      /element blocked \(execCommand inserthtml <iframe>\)/,
      /element blocked \(HTMLIFrameElement\.contentWindow\)/,
      /element blocked \(HTMLObjectElement\.contentDocument\)/,
      /network request blocked \(<a href> http:\/\/127\.0\.0\.1:\d+\/after-disconnect\)/,
    ], { settleMs: 500 });
  });

  it('T24g L1: navigator.storageBuckets and the bucket APIs report and give nothing', async (t) => {
    await refusedAtRunTime(t, 'guard-buckets', [
      'navigator.storageBuckets.keys();',
      "typeof StorageBucketManager === 'function' && StorageBucketManager.prototype.open.call(navigator, 'b').catch(function () {});",
    ], [/storage blocked \(navigator\.storageBuckets\)/]);
  });
});
