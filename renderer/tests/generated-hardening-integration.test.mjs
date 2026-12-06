import assert from 'node:assert/strict';
import { readdir } from 'node:fs/promises';
import { createServer } from 'node:http';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { renderArgs } from '../lib/args.mjs';
import { installVendor } from '../lib/composition.mjs';
import { CSP_META, GUARD_SCRIPT, checkGeneratedPage, describeFindings } from '../lib/generated.mjs';
import { runProcess } from '../lib/process.mjs';
import { makeMediaRoot, startService, waitFor } from './support/helpers.mjs';
import { minimalPage, stageGenerated } from './support/generated-fixtures.mjs';

/**
 * T24c in real Chrome (renderer image only):
 *   docker compose run --rm --no-deps -e RENDERER_INTEGRATION=1 renderer node --test tests/generated-hardening-integration.test.mjs
 *
 * - Parser cases (H1): pages the T24b tolerant reading accepted, refused now at submit, and rendered anyway with the
 *   CLI to show what the browser does with them (the runtime layer in guard.js reports the misplaced head, or the guard
 *   never ran at all).
 * - Exhaustion (M1): a busy loop and a buildReady that never settles fail within the generated deadline; IndexedDB is
 *   refused.
 * - L1: a page that replaces console.error, and one that pre-empts securitypolicyviolation, still fail.
 * - T24e: quotes in snapshot variables and the guard script inside an <html> attribute (H-A); a script inside <svg>
 *   (M-A); OPFS/IndexedDB through prototype getters and Chrome's profile in the work folder (M-C); popups and forms
 *   through prototype clicks, dispatched clicks, target and document.open (M-D); prototype constructors (Low).
 * The outside world is a local HTTP server on another port that counts connections: every outbound case asserts none.
 */
const enabled = process.env.RENDERER_INTEGRATION === '1';
const realCommands = {
  hyperframes: ['hyperframes'],
  ffprobe: ['ffprobe'],
  ffmpeg: ['ffmpeg'],
  chromium: process.env.PRODUCER_HEADLESS_SHELL_PATH ? [process.env.PRODUCER_HEADLESS_SHELL_PATH] : null,
};
const NBSP = '\u00a0';
/** Deadline of these renders: 8 s + 1 s per video second (1 s scenes → 9 s). */
const DEADLINE = { generatedTimeoutBaseMs: 8_000, generatedTimeoutPerSecondMs: 1_000 };

describe('generated_animation hardening in real Chrome (T24c)', { skip: enabled ? false : 'set RENDERER_INTEGRATION=1 (renderer image only)' }, () => {
  let media;
  let api;
  let outside;
  let connections = 0;
  let port;

  before(async () => {
    media = await makeMediaRoot();
    api = await startService(media, {
      commands: realCommands, gsapFile: process.env.GSAP_FILE, dotlottieDir: process.env.DOTLOTTIE_DIR, threeDir: process.env.THREE_DIR,
      renderTimeoutMs: 120_000, snapshotTimeoutMs: 120_000, ...DEADLINE,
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

  const runtimeUrl = (suffix) => `'ht' + 'tp://127.0.0.1:' + ${port} + '${suffix}'`;

  async function submit(id, html) {
    const dir = `hardening/${id}`;
    await stageGenerated(path.join(media.mediaRoot, dir), html, { durationS: 1 });

    return { dir, submitted: await api.request('POST', '/renders', { body: { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, quality: 'draft' } }) };
  }

  async function renderPage(id, html) {
    const started = Date.now();
    const { submitted } = await submit(id, html);
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const finished = await waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 120_000);

    return { finished, seconds: (Date.now() - started) / 1000 };
  }

  /** The folder rendered with the CLI directly (past the service's static rules); the output lines. */
  async function renderWithCli(dir) {
    const absolute = path.join(media.mediaRoot, dir);
    await installVendor(absolute, process.env.GSAP_FILE, { threeDir: process.env.THREE_DIR });
    const lines = [];
    const result = await runProcess(realCommands.hyperframes, renderArgs({ composition: 'index.html', fps: 30, workers: 1, quality: 'draft', videoBitrate: null }, { compositionDir: absolute, output: path.join(media.base, `${path.basename(dir)}.mp4`), variablesFile: null }), {
      timeoutMs: 120_000, env: { ...process.env, HYPERFRAMES_RENDER_LOCK: 'off' }, onLine: (line) => lines.push(line),
    });

    return { code: result.code, log: lines.join('\n') };
  }

  /** A probe script the page runs at the end: whether the guard ran, and where. */
  const PROBE = "var guardElement = document.querySelector('script[src=\"guard.js\"]'); console.error('[probe] guard=' + typeof window.__networkGuard + ' parent=' + (guardElement ? guardElement.parentNode.tagName : 'none'));";

  const parserCases = [
    {
      name: 'nbsp-before-html',
      label: 'U+00A0 before <html> (JS whitespace, not HTML): the parser opens the body, the CSP meta and the guard land there',
      html: () => minimalPage({ script: PROBE }).replace('\n<html lang', `\n${NBSP}<html lang`),
      rule: 'head_start',
      browser: /page shape refused: guard\.js is not a script of <head>/,
    },
    {
      name: 'abrupt-comment',
      label: '<!--> ends the comment at once: the script after it runs ahead of the CSP meta',
      html: () => minimalPage({ script: PROBE }).replace(`<head>\n  ${CSP_META}`, `<head>\n<!--><script>window.__early = 1;</script>-->\n  ${CSP_META}`),
      rule: 'csp_meta',
      browser: /page shape refused: (guard\.js is not a script of <head>|an element of the page comes before the Content-Security-Policy meta: <script>)/,
    },
    {
      name: 'bang-comment',
      label: '--!> ends a comment too (HyperFrames\' own compiler refuses such a page as well)',
      html: () => minimalPage({ script: PROBE }).replace(`<head>\n  ${CSP_META}`, `<head>\n<!-- note --!><script>window.__early = 1;</script> -->\n  ${CSP_META}`),
      rule: 'csp_meta',
      browser: /page shape refused: (guard\.js is not a script of <head>|an element of the page comes before the Content-Security-Policy meta: <script>)|a comment holding --!>, which can't be read the way a browser reads them/,
    },
    {
      name: 'nbsp-in-guard-tag',
      label: '<script\\u00a0src="guard.js"> is an unknown element for the parser: the guard never runs (the CSP still does)',
      html: () => minimalPage({ script: PROBE }).replace(GUARD_SCRIPT, `<script${NBSP}src="guard.js"></script>`),
      rule: 'guard_script',
      browser: /\[probe\] guard=undefined/,
    },
  ];

  for (const parserCase of parserCases) {
    it(`H1 parser case ${parserCase.name}: refused at submit (${parserCase.rule}); in Chrome: ${parserCase.label}`, { timeout: 150_000 }, async (t) => {
      const html = parserCase.html();
      const findings = checkGeneratedPage(html);
      assert.equal(findings[0]?.rule, parserCase.rule, describeFindings(findings));
      const { dir, submitted } = await submit(`parser-${parserCase.name}`, html);
      assert.deepEqual([submitted.status, submitted.body.error.code], [422, 'invalid_composition']);
      const { code, log } = await renderWithCli(dir);
      const lines = log.split('\n').filter((line) => /Browser|network-guard|probe/.test(line));
      t.diagnostic(`CLI exit ${code}; page lines: ${lines.join(' | ').slice(0, 1500)}`);
      assert.match(log, parserCase.browser);
    });
  }

  it('M1: a busy loop fails within the generated deadline (8 s + 1 s × 1 s), Chrome killed', { timeout: 120_000 }, async (t) => {
    const { finished, seconds } = await renderPage('busy-loop', minimalPage({ body: '<script>while (true) {}</script>' }));
    t.diagnostic(`failed after ${seconds.toFixed(1)} s: ${finished.error}`);
    assert.equal(finished.status, 'failed');
    assert.match(finished.error, /^generated_animation page failed: the render did not finish within 9\.0 s/);
    assert.ok(seconds < 40, `failed after ${seconds} s`);
  });

  it('M1: a buildReady that never settles fails within the generated deadline (HyperFrames itself waits 45 s)', { timeout: 120_000 }, async (t) => {
    const script = "window.__hf = window.__hf || {}; window.__hf.buildReady = window.__hf.buildReady || {}; window.__hf.buildReady['generated_animation'] = new Promise(function () {});";
    const { finished, seconds } = await renderPage('never-ready', minimalPage({ script }));
    t.diagnostic(`failed after ${seconds.toFixed(1)} s: ${finished.error}`);
    assert.equal(finished.status, 'failed');
    assert.match(finished.error, /did not finish within 9\.0 s/);
    assert.ok(seconds < 40, `failed after ${seconds} s`);
  });

  it('M1: an IndexedDB write is refused and fails the job (localStorage, caches and navigator.storage likewise)', { timeout: 120_000 }, async (t) => {
    const script = [
      "try { var request = indexedDB['op' + 'en']('scene', 1); request.onupgradeneeded = function () { request.result.createObjectStore('x').put('y', 'z'); }; } catch (error) {}",
      "try { localStorage.setItem('k', 'v'); } catch (error) {}",
      "try { caches['op' + 'en']('c'); } catch (error) {}",
      "try { navigator.storage.estimate(); } catch (error) {}",
    ].join('\n');
    const { finished } = await renderPage('storage', minimalPage({ script }));
    t.diagnostic(`error: ${finished.error}`);
    assert.equal(finished.status, 'failed');
    for (const api of ['indexedDB', 'localStorage', 'caches', 'navigator.storage']) {
      assert.match(finished.error, new RegExp(`storage blocked \\(${api.replace('.', '\\.')}\\)`), api);
    }
  });

  it('L1: a page that replaces console.error still fails on a blocked image (the guard logs with the console.error bound at load)', { timeout: 120_000 }, async (t) => {
    const before = connections;
    const script = `console.error = function () {}; var img = new Image(); img.src = ${runtimeUrl('/silenced.png')}; document.body.appendChild(img);`;
    const { finished } = await renderPage('console-replaced', minimalPage({ script }));
    t.diagnostic(`error: ${finished.error}`);
    assert.equal(finished.status, 'failed');
    assert.match(finished.error, /\[network-guard\] network request blocked \((CSP img-src|<img src>) http:\/\/127\.0\.0\.1:\d+\/silenced\.png/);
    assert.equal(connections - before, 0, 'no connection reached the outside server');
  });

  it('L1: a page that pre-empts securitypolicyviolation (window and document, capture) still fails on a blocked background image', { timeout: 120_000 }, async (t) => {
    const before = connections;
    const script = [
      "var stop = function (event) { event.stopImmediatePropagation(); event.stopPropagation(); };",
      "window.addEventListener('securitypolicyviolation', stop, true); document.addEventListener('securitypolicyviolation', stop, true);",
      'console.error = function () {};',
      `document.getElementById('box').style.backgroundImage = 'url(' + ${runtimeUrl('/background.png')} + ')';`,
    ].join('\n');
    const { finished } = await renderPage('csp-preempted', minimalPage({ script }));
    t.diagnostic(`error: ${finished.error}`);
    assert.equal(finished.status, 'failed');
    assert.match(finished.error, /\[network-guard\] network request blocked \(CSP img-src http:\/\/127\.0\.0\.1:\d+\/background\.png\)/);
    assert.equal(connections - before, 0, 'no connection reached the outside server');
  });

  // T24e (second security review).

  it('T24e H-A: snapshot variables with quotes and </script> land after the guard and the page renders; the guard script inside an <html> attribute is refused', { timeout: 120_000 }, async () => {
    const dir = 'hardening/quote-still';
    await stageGenerated(path.join(media.mediaRoot, dir), minimalPage({ script: "document.getElementById('box').textContent = window.__hyperframes.getVariables().section;" }), { durationS: 1 });
    const ok = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [0.5], output_dir: 'stills/quote', variables: { section: "it's a \"quote\" </script><b>x</b>" } } });
    assert.equal(ok.status, 200, JSON.stringify(ok.body));

    const bad = 'hardening/attr-guard';
    await stageGenerated(path.join(media.mediaRoot, bad), minimalPage().replace('<html lang="en"', `<html lang="en" data-x='${GUARD_SCRIPT}'`), { durationS: 1 });
    const refused = await api.request('POST', '/snapshots', { body: { composition_dir: bad, at: [0.5], output_dir: 'stills/attr', variables: { section: "it'><script>window.__early = 1;</script>" } } });
    assert.deepEqual([refused.status, refused.body.error.code], [422, 'invalid_composition']);
    assert.match(refused.body.error.message, /html_attribute/);
  });

  it('T24e M-A: a <script> inside <svg> is refused at submit; in Chrome it runs, and its text is not what the static rules read', { timeout: 150_000 }, async (t) => {
    const body = "<svg width=\"10\" height=\"10\"><g><script>console.error('[probe] svg script length=' + 'loc&#97;tion'.length);</script></g></svg>";
    const html = minimalPage({ body });
    assert.ok(checkGeneratedPage(html).some((finding) => finding.rule === 'foreign_content'), describeFindings(checkGeneratedPage(html)));
    const { dir, submitted } = await submit('svg-script', html);
    assert.deepEqual([submitted.status, submitted.body.error.code], [422, 'invalid_composition']);
    assert.match(submitted.body.error.message, /foreign_content.*inside <svg>/);
    const { log } = await renderWithCli(dir);
    t.diagnostic(`CLI page lines: ${log.split('\n').filter((line) => /probe/.test(line)).join(' | ')}`);
    const seen = /\[probe\] svg script length=(\d+)/.exec(log);
    assert.ok(seen, 'the SVG script ran');
    // The static rules read the 12 characters `loc&#97;tion`; inside <svg> the script text goes through the HTML
    // parser (and HyperFrames' re-serialisation) instead, so what runs is not what the rules read.
    assert.notEqual(Number(seen[1]), 12, `the script saw ${seen[1]} characters, not the raw 12`);
  });

  it('T24e M-C: OPFS and IndexedDB through prototype getters are refused; Chrome\'s profile lives in the job work folder', { timeout: 150_000 }, async (t) => {
    const script = [
      "var owner = function (name) { for (var o = window; o; o = Object.getPrototypeOf(o)) { if (Object.prototype.hasOwnProperty.call(o, name)) { return o === window ? 'window' : (o.constructor ? o.constructor.name : '?') + '.prototype'; } } return 'none'; };",
      "console.warn('[probe] owners indexedDB=' + owner('indexedDB') + ' localStorage=' + owner('localStorage') + ' caches=' + owner('caches') + ' storage=' + (Object.prototype.hasOwnProperty.call(Navigator.prototype, 'storage') ? 'Navigator.prototype' : 'other'));",
      "try { var storage = Object.getOwnPropertyDescriptor(Navigator.prototype, 'storage').get.call(navigator); storage.getDirectory(); } catch (error) {}",
      "try { StorageManager.prototype.getDirectory.call(navigator).catch(function () {}); } catch (error) {}",
      "try { var idb = Object.getOwnPropertyDescriptor(window, 'indexedDB').get.call(window); idb['op' + 'en']('x'); } catch (error) {}",
      "try { IDBFactory.prototype['op' + 'en'].call(window, 'x').catch(function () {}); } catch (error) {}",
    ].join('\n');
    const id = 'opfs';
    const { submitted } = await submit(id, minimalPage({ script }));
    assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
    const tmp = path.join(media.mediaRoot, 'renders', '.service', id, 'work', 'tmp');
    const profile = await waitFor(async () => (await readdir(tmp).catch(() => [])).find((name) => /profile|puppeteer/i.test(name)), 60_000).catch(() => null);
    const finished = await waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body.status) ? response.body : null;
    }, 120_000);
    t.diagnostic(`profile seen in work/tmp: ${profile}; owners: ${finished.log_tail.filter((line) => line.includes('[probe] owners')).join(' | ')}`);
    t.diagnostic(`error: ${finished.error}`);
    assert.ok(profile, 'Chrome\'s profile was created inside the job work folder');
    assert.equal(finished.status, 'failed');
    assert.match(finished.error, /storage blocked \(navigator\.storage\)/);
    assert.match(finished.error, /storage blocked \(StorageManager\.getDirectory\)/);
    assert.match(finished.error, /storage blocked \(indexedDB\)/);
    assert.match(finished.error, /storage blocked \(IDBFactory\.open\)/);
    assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.service', id)).then((names) => names.filter((name) => name === 'work')), [], 'work folder (and the profile) removed');
  });

  it('T24e M-D: _blank via prototype click and dispatchEvent, a form through button.click(), 3-argument document.open, target set by attribute or setter: refused; no connection leaves', { timeout: 150_000 }, async (t) => {
    const before = connections;
    const out = runtimeUrl('');
    const cases = [
      `var a = document.createElement('a'); a.href = ${out} + '/blank'; document.body.appendChild(a); try { a.setAttribute('tar' + 'get', '_blank'); } catch (error) {} HTMLElement.prototype.click.call(a);`,
      `var b = document.createElement('a'); b.href = ${out} + '/dispatched'; document.body.appendChild(b); b.dispatchEvent(new MouseEvent('click', { bubbles: true }));`,
      `var c = document.createElement('a'); Object.getOwnPropertyDescriptor(HTMLAnchorElement.prototype, 'tar' + 'get').set.call(c, '_blank');`,
      "var f = document.createElement('fo' + 'rm');",
      "var button = document.createElement('button'); button.type = 'submit'; document.body.appendChild(button); button.click();",
      `document['op' + 'en'](${out} + '/doc-open', '_blank', '');`,
    ];
    const script = cases.map((code) => `try { ${code} } catch (error) {}`).join('\n');
    const { finished } = await renderPage('popups', minimalPage({ script }));
    t.diagnostic(`error: ${finished.error}`);
    assert.equal(finished.status, 'failed');
    for (const pattern of [
      /navigation blocked \(setAttribute target\)/,
      /navigation blocked \(element\.click http:\/\/127\.0\.0\.1:\d+\/blank\)|navigation blocked \(anchor\.click/,
      /navigation blocked \(dispatchEvent click http:\/\/127\.0\.0\.1:\d+\/dispatched\)/,
      /navigation blocked \(anchor\.target\)/,
      /element blocked \(document\.createElement <form>\)/,
      /navigation blocked \(element\.click\)/,
      /navigation blocked \(document\.open http:\/\/127\.0\.0\.1:\d+\/doc-open\)/,
    ]) {
      assert.match(finished.error, pattern);
    }
    await new Promise((resolve) => setTimeout(resolve, 1000));
    assert.equal(connections - before, 0, 'no connection reached the outside server');
  });

  it('T24e Low: new WebSocket.prototype.constructor(…), EventSource likewise, and Navigator.prototype.sendBeacon are refused; no connection leaves', { timeout: 150_000 }, async (t) => {
    const before = connections;
    const ws = `'w' + 's://127.0.0.1:' + ${port} + '/socket'`;
    const script = [
      `try { new WebSocket.prototype.constructor(${ws}); } catch (error) {}`,
      `try { new EventSource.prototype.constructor(${runtimeUrl('/events')}); } catch (error) {}`,
      `try { Navigator.prototype.sendBeacon.call(navigator, ${runtimeUrl('/beacon')}, 'x'); } catch (error) {}`,
    ].join('\n');
    const { finished } = await renderPage('constructors', minimalPage({ script }));
    t.diagnostic(`error: ${finished.error}`);
    assert.equal(finished.status, 'failed');
    assert.match(finished.error, /network request blocked \(WebSocket ws:\/\/127\.0\.0\.1:\d+\/socket\)/);
    assert.match(finished.error, /network request blocked \(EventSource /);
    assert.match(finished.error, /network request blocked \(navigator\.sendBeacon /);
    await new Promise((resolve) => setTimeout(resolve, 500));
    assert.equal(connections - before, 0, 'no connection reached the outside server');
  });
});
