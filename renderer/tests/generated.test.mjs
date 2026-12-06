import assert from 'node:assert/strict';
import { mkdir, readdir, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import vm from 'node:vm';
import { installVendor, variablesScript } from '../lib/composition.mjs';
import { loadConfig } from '../lib/config.mjs';
import {
  CSP_META, CSP_POLICY, GENERATED_TEMPLATE, GUARD_SCRIPT, GUARD_SOURCE, MAX_PAGE_BYTES, PAGE_MESSAGE_CHARS, PageErrors, ROOT_DURATION_PATTERN,
  checkGeneratedFolder, checkGeneratedPage, decodeAttributeValue, generatedTimeoutMs, insertAfterGuard, isGeneratedComposition, lintFindings, readStartTag,
  treeBytes, watchGeneratedTemp,
} from '../lib/generated.mjs';
import { MAX_ERROR_CHARS } from '../lib/queue.mjs';
import { setCompositionDuration } from '../lib/templates.mjs';
import { THREE_FILES, readVendorLock } from '../lib/vendor.mjs';
import { FAKE_THREE_FILES, FAKE_THREE_VERSION, RENDERER_ROOT, makeMediaRoot, makeThreeDir, readCalls, startService, waitFor } from './support/helpers.mjs';
import { minimalPage, samplePage, stageGenerated } from './support/generated-fixtures.mjs';

const rules = (findings) => findings.map((finding) => finding.rule);
const good = () => minimalPage({ duration: 2 });
/** The page with `from` replaced by `to` (the first occurrence); fails loudly when `from` is not in it. */
const edit = (html, from, to) => {
  assert.ok(html.includes(from), `fixture has ${from}`);
  return html.replace(from, to);
};
const NBSP = '\u00a0';

describe('generated page shape rules: the exact prefix (H1)', () => {
  it('accepts the two sample pages and the minimal page', async () => {
    for (const html of [await samplePage('svg'), await samplePage('three'), good()]) {
      assert.deepEqual(checkGeneratedPage(html), []);
    }
  });

  it('defines the CSP and guard elements once, as the task states them; guard.js carries the same policy', async () => {
    assert.equal(CSP_POLICY, "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:");
    assert.equal(CSP_META, `<meta http-equiv="Content-Security-Policy" content="${CSP_POLICY}">`);
    assert.equal(GUARD_SCRIPT, '<script src="guard.js"></script>');
    assert.ok((await readFile(GUARD_SOURCE, 'utf8')).includes(`var POLICY = "${CSP_POLICY}";`), 'guard.js checks the same policy at run time');
  });

  it('page_too_large: above 200 KiB (bytes, not characters)', () => {
    const padding = (bytes) => good().replace('</body>', `<!--${'x'.repeat(bytes)}--></body>`);
    const limit = padding(MAX_PAGE_BYTES - Buffer.byteLength(padding(0)));
    assert.equal(Buffer.byteLength(limit), MAX_PAGE_BYTES);
    assert.deepEqual(checkGeneratedPage(limit), []);
    assert.deepEqual(rules(checkGeneratedPage(padding(MAX_PAGE_BYTES))), ['page_too_large']);
    const accents = good().replace('</body>', `<!--${'é'.repeat(MAX_PAGE_BYTES / 2)}--></body>`);
    assert.deepEqual(rules(checkGeneratedPage(accents)), ['page_too_large']);
    assert.deepEqual(rules(checkGeneratedPage(Buffer.from(padding(5 * MAX_PAGE_BYTES)))), ['page_too_large'], 'a huge page is refused on size alone');
  });

  it('bom: a UTF-8 BOM is refused, not skipped (string or bytes)', () => {
    assert.deepEqual(rules(checkGeneratedPage(`\uFEFF${good()}`)), ['bom']);
    assert.deepEqual(rules(checkGeneratedPage(Buffer.concat([Buffer.from([0xef, 0xbb, 0xbf]), Buffer.from(good())]))), ['bom']);
  });

  it('head_start: <!DOCTYPE html> first (any case), then <html …>, then <head>, with only HTML whitespace between', () => {
    assert.deepEqual(checkGeneratedPage(edit(good(), '<!DOCTYPE html>', '<!doctype HTML>')), [], 'case-insensitive doctype');
    assert.deepEqual(checkGeneratedPage(edit(good(), '<head>', '\t\f\r\n <head>')), [], 'tab, FF, CR, LF and space are HTML whitespace');
    const cases = [
      [`\n${good()}`, 'whitespace before the doctype'],
      [`<!-- note -->\n${good()}`, 'a comment before the doctype'],
      [edit(good(), '<!DOCTYPE html>', '<!DOCTYPE html >'), 'another doctype'],
      [edit(good(), '<html lang', '<!-- c --><html lang'), 'a comment before <html>'],
      [edit(good(), '<html lang', `${NBSP}<html lang`), 'U+00A0 is JS whitespace, not HTML whitespace (the parser would open the body)'],
      [edit(good(), '<html lang', '\u2028<html lang'), 'U+2028 likewise'],
      [edit(good(), '<head>', '<!-- c --><head>'), 'a comment before <head>'],
      [edit(good(), '<head>', '<head id="h">'), 'attributes on <head>'],
      [edit(good(), '<head>', `<head${NBSP}>`), 'U+00A0 inside the head tag'],
      [good().replace('<head>', '').replace('</head>', ''), 'no explicit <head>'],
      [edit(good(), '<head>', '<script>fetch("x")</script><head>'), 'an element before <head>'],
    ];
    for (const [html, label] of cases) {
      const found = checkGeneratedPage(html);
      assert.equal(found[0]?.rule, 'head_start', `${label}: ${JSON.stringify(found)}`);
      assert.ok(found[0].line >= 1);
    }
  });

  it('csp_meta: exactly CSP_META, byte for byte, right after <head> (no comment, no other element)', () => {
    const cases = [
      good().replace(CSP_META, ''),
      good().replace(CSP_POLICY, 'default-src *'),
      good().replace(CSP_POLICY, `${CSP_POLICY}; script-src 'unsafe-eval'`),
      good().replace(CSP_META, CSP_META.replace('<meta ', '<meta id="x" ')),
      good().replace(CSP_META, `<meta content="${CSP_POLICY}" http-equiv="Content-Security-Policy">`),
      good().replace(CSP_META, CSP_META.replace('Content-Security-Policy', 'content-security-policy')),
      good().replace(CSP_META, CSP_META.replace('">', '" />')),
      good().replace(CSP_META, CSP_META.replace('<meta http-equiv', `<meta${NBSP}http-equiv`)),
      good().replace(CSP_META, `<meta charset="utf-8">${CSP_META}`),
      good().replace(CSP_META, `<title>x</title>${CSP_META}`),
      good().replace(CSP_META, `<!-- the policy -->\n  ${CSP_META}`),
    ];
    for (const html of cases) {
      const found = checkGeneratedPage(html);
      assert.equal(found[0].rule, 'csp_meta', JSON.stringify(found));
      assert.ok(found[0].line >= 1);
    }
  });

  it('guard_script: exactly GUARD_SCRIPT right after the CSP meta (no comment, no ./, no attribute)', () => {
    const cases = [
      good().replace(GUARD_SCRIPT, ''),
      good().replace(GUARD_SCRIPT, '<script src="other.js"></script>'),
      good().replace(GUARD_SCRIPT, '<script src="./guard.js"></script>'),
      good().replace(GUARD_SCRIPT, '<script src="guard.js" defer></script>'),
      good().replace(GUARD_SCRIPT, '<script src="guard.js">alert(1)</script>'),
      good().replace(GUARD_SCRIPT, `<script${NBSP}src="guard.js"></script>`),
      good().replace(GUARD_SCRIPT, `<script>window.fetch = null;</script>${GUARD_SCRIPT}`),
      good().replace(GUARD_SCRIPT, `<!-- the guard -->${GUARD_SCRIPT}`),
    ];
    for (const html of cases) {
      assert.equal(checkGeneratedPage(html)[0].rule, 'guard_script', html.slice(0, 600));
    }
  });

  it('comment_syntax: <!-->, <!---> and --!> are refused anywhere (they end a comment early for the parser)', () => {
    // The T24b masker read `<!--> <script>…</script> -->` as one comment; the parser ends it at `<!-->`.
    const cases = [
      edit(good(), '</body>', '<!--> <script>fetch("x")</script> --></body>'),
      edit(good(), '</body>', '<!---> <script>fetch("x")</script> --></body>'),
      edit(good(), '</body>', '<!-- a --!> <script>fetch("x")</script> --></body>'),
    ];
    for (const html of cases) {
      assert.ok(rules(checkGeneratedPage(html)).includes('comment_syntax'), html.slice(-120));
    }
    assert.deepEqual(checkGeneratedPage(edit(good(), '</body>', '<!-- a plain comment --></body>')), []);
  });

  it('readStartTag tokenizes like the HTML tokenizer: HTML whitespace only, `/` between attributes, quotes, first duplicate wins', () => {
    assert.deepEqual(readStartTag('<a/href="x">', 0).attributes.map((attribute) => attribute.name), ['href'], '`/` separates attributes');
    assert.deepEqual(readStartTag('<a href="x"title=y>', 0).attributes.map((attribute) => [attribute.name, attribute.raw]), [['href', 'x'], ['title', 'y']]);
    assert.equal(readStartTag(`<script${NBSP}src="g.js">`, 0).name, `script${NBSP}src="g.js"`, 'U+00A0 belongs to the tag name');
    assert.deepEqual(readStartTag('<img src=a src=b>', 0).attributes.map((attribute) => attribute.raw), ['a']);
    assert.equal(readStartTag('<img data-x=">" src="y">', 0).attributes[1].raw, 'y', 'quoted values may hold >');
    assert.equal(readStartTag('<img src="never closed', 0), null);
  });

  it('decodeAttributeValue decodes numeric and the few named references, and refuses the other named ones', () => {
    assert.deepEqual(decodeAttributeValue('&#104;ttp&#x3A;//a'), { value: 'http://a', entityError: null });
    assert.deepEqual(decodeAttributeValue('&#104ttp'), { value: 'http', entityError: null });
    assert.deepEqual(decodeAttributeValue('a &amp; b &lt;&gt;&quot;&apos;&nbsp;'), { value: `a & b <>"'${NBSP}`, entityError: null });
    assert.equal(decodeAttributeValue('http&colon;//a').entityError, '&colon;');
    assert.equal(decodeAttributeValue('R&D').entityError, '&D');
  });
});

describe('generated page shape rules: the rest of the file (H2)', () => {
  it('external_url: http:, https:, ws:, wss: and //host anywhere, comments included, with the line', () => {
    const cases = [
      ['<img src="https://cdn.example.com/a.png">', 'body'],
      ['<!-- see http://example.com -->', 'body'],
      ["var socket = 'wss://example.com/x';", 'script'],
      ["var u = '//cdn.example.com/x.js';", 'script'],
      ['<div style="background: url(//1.2.3.4/a.png)"></div>', 'body'],
      ["var host = '//localhost:8080/x';", 'script'],
      ["var ns = 'http://www.w3.org/2000/svg.evil.example/x';", 'script'],
    ];
    for (const [snippet, where] of cases) {
      const found = checkGeneratedPage(minimalPage({ [where]: snippet }));
      assert.deepEqual(rules(found), ['external_url'], snippet);
      assert.ok(found[0].line > 1, 'with the line');
      assert.ok(found[0].message.length < 300);
    }
    const ok = minimalPage({ script: "// set the stage\n var a = 1; // two\n var ns = 'http://www.w3.org/2000/svg'; var x = \"http://www.w3.org/1999/xlink\"; var t = `http://www.w3.org/1999/xhtml`;" });
    assert.deepEqual(checkGeneratedPage(ok), [], 'JS comments and whole quoted namespace literals are not URLs');
    const many = minimalPage({ body: Array.from({ length: 30 }, (_, i) => `<img src="https://e.example/${i}.png">`).join('\n') });
    assert.equal(checkGeneratedPage(many).length, 10, 'at most 10 findings per rule');
  });

  it('external_url: a namespace name concatenated with anything is a URL (only the exact quoted literal is allowed)', () => {
    for (const script of [
      "var u = 'http://www.w3.org/2000/svg' + '.example.com/x';",
      "var u = 'http://www.w3.org/2000/svg'\n  + rest;",
      "var u = prefix + 'http://www.w3.org/2000/svg';",
      "var u = `http://www.w3.org/2000/svg${rest}`;",
      'var u = http://www.w3.org/2000/svg;',
      "var u = 'http://www.w3.org/2000/svg\";",
    ]) {
      assert.deepEqual(rules(checkGeneratedPage(minimalPage({ script }))), ['external_url'], script);
    }
    assert.deepEqual(checkGeneratedPage(minimalPage({ body: '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"></svg>' })), []);
  });

  it('external_url after character references in attribute values; attribute_entity for other named references; javascript_url', () => {
    const decoded = checkGeneratedPage(minimalPage({ body: '<img alt="" src="&#104;ttps://cdn.example.com/a.png">' }));
    assert.deepEqual(rules(decoded), ['external_url']);
    assert.match(decoded[0].message, /after decoding character references/);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<img alt="" src="&#x2F;&#x2F;cdn.example.com/a.png">' }))), ['external_url']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<img alt="" src="https&colon;//cdn.example.com/a.png">' }))), ['attribute_entity']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<svg><use href="java&#115;cript:alert(1)"></use></svg>' }))), ['javascript_url']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<div title="Gears &amp; pulleys"></div>' }))), []);
  });

  it('refused_element: base, iframe, frame, frameset, object, embed, form, portal, link anywhere (any case), and <a> with href', () => {
    const cases = [
      '<base href="./media/">', '<IFRAME src="about:blank"></IFRAME>', '<frame>', '<frameset></frameset>', '<object data="media/x.svg"></object>',
      '<embed src="media/x.svg">', '<form><button>go</button></form>', '<portal src="media/x.html"></portal>',
      '<link rel="preconnect" href="media/">', '<link rel="stylesheet" href="_shared/scene.css">', '<a href="#x">x</a>', '<a/href="#x">x</a>',
      '<svg><a xlink:href="#x"><text>x</text></a></svg>', '<!-- <iframe></iframe> -->',
    ];
    for (const snippet of cases) {
      assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: snippet }))), ['refused_element'], snippet);
    }
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ script: "var html = '<iframe src=\"about:blank\">';" }))), ['refused_element', 'script_markup'], 'inside a script string too');
    assert.deepEqual(checkGeneratedPage(minimalPage({ body: '<a id="anchor">no href</a><linkage></linkage><formula></formula>' })), [], 'names are matched whole');
  });

  it('http_equiv (any other than the prefix\'s CSP meta, entities or not), srcdoc, inline event handlers', () => {
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ head: '<meta http-equiv="refresh" content="0;url=media/x.html">' }))), ['http_equiv']);
    const refreshWithEntities = '<meta http-equiv="&#114;efresh" content="0;url=&#104;ttp://127.0.0.1:9/">';
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ head: refreshWithEntities }))), ['external_url', 'http_equiv']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ head: `<meta http-equiv="Content-Security-Policy" content="${CSP_POLICY}">` }))), ['http_equiv'], 'a second CSP meta too');
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ script: "el.setAttribute('srcdoc', 'x');" }))), ['srcdoc']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<img alt="" src="media/a.png" onerror="fetch(1)">' }))), ['event_handler']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<svg><set attributeName="x" onbegin="go()"></set></svg>' }))), ['event_handler']);
  });

  it('script_token: navigation, other windows, workers, WebRTC and code from strings, as JS words (comments and strings included)', () => {
    const cases = [
      ['location', "window.location.href = 'media/x.html';"],
      ['location', '// the location of the brake'],
      ['window.open', 'var o = window . open;'],
      ['window.open', 'var o = window/* hide */.open;'],
      ['open(', "xhr.open('GET', 'media/a.json');"],
      ['open(', "open /* x */ ('media/a.html');"],
      ['navigation', "navigation.navigate('media/x.html');"],
      ['RTCPeerConnection', 'new RTCPeerConnection();'],
      ['webkitRTCPeerConnection', 'new webkitRTCPeerConnection();'],
      ['document.write', "document.writeln('<p>');"],
      ['Worker', "new Worker('media/w.js');"],
      ['SharedWorker', "new SharedWorker('media/w.js');"],
      ['ServiceWorker', "navigator.serviceWorker.register('sw.js');"],
      ['ServiceWorker', 'var c = ServiceWorkerContainer;'],
      ['importScripts', "importScripts('x.js');"],
      ['eval', "eval('1');"],
      ['Function(', "new Function('return 1')();"],
      ['httpEquiv', "meta.httpEquiv = 'refresh';"],
      ['speculationrules', "s.type = 'speculationrules';"],
      ['importmap', "s.type = 'importmap';"],
    ];
    for (const [token, script] of cases) {
      const found = checkGeneratedPage(minimalPage({ script }));
      assert.ok(found.some((finding) => finding.rule === 'script_token' && finding.message.includes(`use ${token} `)), `${token}: ${script} → ${JSON.stringify(found)}`);
    }
    assert.deepEqual(checkGeneratedPage(minimalPage({ script: "var allocation = 1; var reopened = 0; var evaluate = 2; var fn = function () {}; var WorkerCount = 3;" })), [], 'whole words only');
    assert.ok(rules(checkGeneratedPage(minimalPage({ module: "const x = location;" }))).includes('script_token'), 'module scripts too');
  });

  it('script_escape: \\u escapes of ASCII identifier characters (\\u006cocation); other escapes are fine', () => {
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ script: 'window[\'\\u006cocation\'].href = "x";' }))), ['script_escape']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ script: 'var \\u{6c}ocation2 = 1;' }))), ['script_escape']);
    assert.deepEqual(checkGeneratedPage(minimalPage({ script: "var dash = '\\u2014'; var arrow = '\\u{2192}';" })), []);
  });

  it('script_type, script_source and script_comment', () => {
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<script type="speculationrules">{}</script>' }))), ['script_type']);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<script type="text/plain">x</script>' }))), ['script_type']);
    for (const src of ['other.js', 'media/x.js', '_vendor/../x.js', '/abs.js', 'data:text/javascript,alert(1)', '_vendor/three/three.module.js?x=1', 'guard.js']) {
      assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: `<script src="${src}"></script>` }))), ['script_source'], src);
    }
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<svg><script href="media/x.js"></script></svg>' }))), ['foreign_content', 'script_source'], 'SVG script href (and a script inside <svg>)');
    assert.deepEqual(checkGeneratedPage(minimalPage({ body: '<script type="module" src="./_vendor/three/three.module.js"></script>' })), []);
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<!-- <script src="other.js"></script> -->' }))), ['script_source'], 'commented scripts are checked too');
    // `<!--` inside a script makes the parser end it at a later </script> (script data escaped states).
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ script: "var s = '<!--<script>';" }))), ['script_comment', 'script_markup']);
  });

  it('module_import: static and dynamic imports only from ./_vendor/ or ./_shared/, import() only with a literal (JS whitespace and comments included)', () => {
    const refused = [
      "import * as THREE from 'three';",
      "import { a } from './media/a.js';",
      "import './x.js';",
      "export { x } from './elsewhere.js';",
      "const m = await import('./x.js');",
      'const name = "./_vendor/three/three.module.js"; const m = await import(name);',
      "import x from './_vendor/../media/x.js';",
      `import${NBSP}'./media/x.js';`,
      "import/* hide */'./media/x.js';",
      "const m = await import /* hide */ ('./x.js');",
    ];
    for (const module of refused) {
      assert.deepEqual(rules(checkGeneratedPage(minimalPage({ module }))), ['module_import'], module);
    }
    const allowed = "import * as THREE from './_vendor/three/three.module.js';\nconst again = await import('./_vendor/three/three.module.js');\nconsole.log(import.meta.url, 'important');";
    assert.deepEqual(checkGeneratedPage(minimalPage({ module: allowed })), []);
  });

  it('composition_root and root_duration: the generated_animation root and exactly one data-duration, on it', () => {
    assert.deepEqual(rules(checkGeneratedPage(good().replace(`data-composition-id="${GENERATED_TEMPLATE}"`, 'data-composition-id="timeline"'))), ['composition_root']);
    assert.deepEqual(rules(checkGeneratedPage(good().replace('<div id="box" class="layer">', '<div id="box" class="layer" data-duration="1">'))), ['root_duration']);
    assert.deepEqual(rules(checkGeneratedPage(good().replace(' data-duration="2"', ''))), ['root_duration']);
    assert.deepEqual(rules(checkGeneratedPage(good().replace('data-duration="2"', 'data-duration="0"'))), ['root_duration']);
  });

  it('reports every broken rule at once, in the documented order', () => {
    const html = good().replace(CSP_META, '').replace('</body>', '<script src="https://x.example/a.js"></script></body>');
    assert.deepEqual(rules(checkGeneratedPage(html)), ['csp_meta', 'external_url', 'script_source']);
  });

  it('insertAfterGuard puts a script right after the guard script (never ahead of the CSP meta)', () => {
    const html = insertAfterGuard(good(), '<script>window.x = 1;</script>');
    assert.ok(html.includes(`${CSP_META}\n  ${GUARD_SCRIPT}<script>window.x = 1;</script>`));
  });

  it('generatedTimeoutMs: 60 s + 3 s per video second by default, from GENERATED_TIMEOUT_BASE_S / _PER_S', () => {
    assert.equal(generatedTimeoutMs(good()), 66_000);
    assert.equal(generatedTimeoutMs(minimalPage({ duration: 30 }), { generatedTimeoutBaseMs: 10_000, generatedTimeoutPerSecondMs: 500 }), 25_000);
    const config = loadConfig({ RENDERER_TOKEN: 'x'.repeat(16), GENERATED_TIMEOUT_BASE_S: '5', GENERATED_TIMEOUT_PER_S: '0.5' });
    assert.deepEqual([config.generatedTimeoutBaseMs, config.generatedTimeoutPerSecondMs], [5_000, 500]);
    const defaults = loadConfig({ RENDERER_TOKEN: 'x'.repeat(16) });
    assert.deepEqual([defaults.generatedTimeoutBaseMs, defaults.generatedTimeoutPerSecondMs], [60_000, 3_000]);
  });
});

describe('generated page shape rules: T24e (second security review)', () => {
  const GUARD_IN_ATTRIBUTE = good().replace('<html lang="en"', `<html lang="en" data-x='${GUARD_SCRIPT}'`);

  it('H-A: <html> carries only lang and data-composition-variables, each once, with safe values', () => {
    assert.deepEqual(checkGeneratedPage(good()), []);
    assert.deepEqual(checkGeneratedPage(good().replace('<html lang="en" ', '<html ')), [], 'lang is optional');
    const cases = [
      [GUARD_IN_ATTRIBUTE, /may carry only lang and data-composition-variables; refused data-x/],
      [good().replace('<html lang="en"', '<html lang="en" lang="fr"'), /repeats lang/],
      [good().replace('<html lang="en"', '<html lang="en\'><script>x</script>"'), /letters and hyphens/],
      [good().replace('<html lang="en"', '<html lang=e_n'), /letters and hyphens/],
      [good().replace('<html lang="en"', '<html lang="en" class="x"'), /refused class/],
      [good().replace("data-composition-variables='[", 'data-composition-variables="[').replace("]'>", ']">'), /single-quoted/],
      [good().replace('"label":"Scene length (s)"', '"label":"<b>x</b>"'), /may not contain <, > or &/],
      [good().replace('"label":"Scene length (s)"', '"label":"R&amp;D"'), /may not contain <, > or &/],
      [good().replace("data-composition-variables='[", "data-composition-variables='{").replace("]'>", "}'>"), /JSON array/],
    ];
    for (const [html, message] of cases) {
      const found = checkGeneratedPage(html);
      assert.equal(found[0]?.rule, 'html_attribute', JSON.stringify(found));
      assert.match(found[0].message, message);
    }
  });

  it('H-A: insertAfterGuard uses the prefix offset, so a quote in snapshot variables cannot land in an <html> attribute', () => {
    assert.throws(() => insertAfterGuard(GUARD_IN_ATTRIBUTE, variablesScript({ section: "it's" })), /no valid prefix \(html_attribute/);
    const later = good().replace('</body>', `<!-- ${GUARD_SCRIPT} --></body>`);
    const inserted = insertAfterGuard(later, variablesScript({ section: "it's </script>" }));
    assert.ok(inserted.includes(`${GUARD_SCRIPT}<script>window.__hfVariables`), 'right after the prefix guard');
    assert.ok(inserted.indexOf('window.__hfVariables') < inserted.indexOf('<body>'), 'in <head>, not at the later copy of the text');
    assert.deepEqual(checkGeneratedPage(inserted).map((finding) => finding.rule).filter((rule) => rule.startsWith('h') || rule === 'csp_meta' || rule === 'guard_script'), []);
  });

  it('H-A: every <script> but the prefix guard goes through the script rules (a second guard.js script is refused)', () => {
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: GUARD_SCRIPT }))), ['script_source']);
  });

  it('M-A: <script> inside <svg> is refused (children, references, CDATA, comments and attribute values do not close it); <math>, <foreignObject>, <desc> anywhere', () => {
    const refused = [
      '<svg><script>window.x = 1;</script></svg>',
      '<svg><g><circle r="1"></circle><script>window.x = 1;</script></g></svg>',
      '<svg><SCRIPT>loc&#97;tion</SCRIPT></svg>',
      '<svg><![CDATA[</svg>]]><script>window.x = 1;</script></svg>',
      '<svg><!-- </svg> --><script>window.x = 1;</script></svg>',
      '<svg data-x="</svg>"><script>window.x = 1;</script></svg>',
      '<svg><svg></svg><script>window.x = 1;</script></svg>',
      '<svg><style></svg></style><script>window.x = 1;</script>',
      '<svg><title>x</title></svg>',
      '<svg><script></script>',
    ];
    for (const body of refused) {
      assert.ok(rules(checkGeneratedPage(minimalPage({ body }))).includes('foreign_content'), body);
    }
    for (const body of ['<math><mi>x</mi></math>', '<svg><foreignObject></foreignObject></svg>', '<svg><desc>x</desc></svg>']) {
      assert.ok(rules(checkGeneratedPage(minimalPage({ body }))).includes('foreign_content'), body);
    }
    for (const body of ['<svg viewBox="0 0 10 10"><g><rect width="1" height="1"></rect></g></svg><script>window.x = 1;</script>', '<svg/><script>window.x = 1;</script>', '<SVG></SVG><script>window.x = 1;</script>']) {
      assert.deepEqual(checkGeneratedPage(minimalPage({ body })), [], body);
    }
    assert.deepEqual(checkGeneratedPage(minimalPage({ head: '<title>scene</title>' })), [], 'a page <title> in <head> is fine');
    assert.ok(rules(checkGeneratedPage(minimalPage({ body: '<svg a=b/><script>window.x = 1;</script></svg>' }))).includes('foreign_content'), 'b/ is an unquoted value, not a self-closing slash');
  });

  it('M-A: script bodies hold no & before a letter, # or /, and no < before a letter or /', () => {
    for (const script of ['var a = b&&c;', 'var x = loc&#97;tion;', "var s = 'R&amp;D';", 'for (var i = 0; i<n; i += 1) {}', "var s = '</div>';"]) {
      assert.deepEqual(rules(checkGeneratedPage(minimalPage({ script }))), ['script_markup'], script);
    }
    assert.deepEqual(checkGeneratedPage(minimalPage({ script: 'var a = true && false; for (var i = 0; i < 2; i += 1) {} var m = 6 & 3; var s = 1 << 2;' })), []);
  });

  it('M-B: exactly one data-duration and one data-composition-id, any case, any quoting, comments included; written as Laravel writes it', () => {
    const cases = [
      [good().replace('<div id="box" class="layer">', '<div id="box" class="layer" DATA-DURATION="1">'), 'root_duration'],
      [good().replace('<div id="box" class="layer">', "<div id=\"box\" class=\"layer\" data-duration='9'>"), 'root_duration'],
      [good().replace('data-duration="2"', 'data-duration="2" data-duration="9"'), 'root_duration'],
      [good().replace('</body>', '<!-- data-duration --></body>'), 'root_duration'],
      [good().replace('data-duration="2"', "data-duration='2'"), 'root_duration'],
      [good().replace('data-duration="2"', 'data-duration=2'), 'root_duration'],
      [good().replace('data-duration="2"', 'data-duration="2e1"'), 'root_duration'],
      [good().replace('data-duration="2"', 'Data-Duration="2"'), 'root_duration'],
      [good().replace('<div id="box" class="layer">', '<div id="box" class="layer" data-composition-id="x">'), 'composition_root'],
      [good().replace('</body>', '<!-- data-composition-id --></body>'), 'composition_root'],
    ];
    for (const [html, rule] of cases) {
      assert.deepEqual(rules(checkGeneratedPage(html)), [rule], html.slice(-200));
    }
    const written = setCompositionDuration(good(), 4.233333);
    assert.deepEqual(checkGeneratedPage(written), [], 'the value Laravel writes passes');
    assert.equal(ROOT_DURATION_PATTERN.exec(written)[1], '4.233333');
  });

  it('M-E: no C0 control other than tab, LF, FF, CR; valid UTF-8; charset only utf-8', () => {
    for (const [char, code] of [['\u0000', '0000'], ['\u001b', '001B'], ['\u000b', '000B']]) {
      const found = checkGeneratedPage(good().replace('</body>', `<!-- ${char} --></body>`));
      assert.deepEqual(rules(found), ['control_character'], code);
      assert.match(found[0].message, new RegExp(`U\\+${code}`));
    }
    assert.deepEqual(checkGeneratedPage(good().replace('</body>', '<!--\t\r\f--></body>')), []);
    const invalid = Buffer.concat([Buffer.from(good().replace('</body>', '<!-- ')), Buffer.from([0xc3, 0x28]), Buffer.from(' --></body></html>\n')]);
    assert.deepEqual(rules(checkGeneratedPage(invalid)), ['invalid_utf8']);
    assert.deepEqual(rules(checkGeneratedPage(good().replace('</body>', '<!-- \ud800 --></body>'))), ['invalid_utf8'], 'a lone surrogate');
    const iso2022 = Buffer.concat([
      Buffer.from(good().replace('<meta charset="utf-8">', '<meta charset="iso-2022-jp">').replace('</body>', '<!-- ')),
      Buffer.from([0x1b, 0x24, 0x42, 0x24, 0x33, 0x1b, 0x28, 0x42]),
      Buffer.from(' --></body></html>\n'),
    ]);
    assert.deepEqual(rules(checkGeneratedPage(iso2022)), ['control_character', 'control_character', 'charset'], 'iso-2022-jp with its ESC sequences');
    for (const meta of ['<meta charset="&#105;so-2022-jp">', '<meta charset=" utf8">', '<meta charset="windows-1252">']) {
      assert.deepEqual(rules(checkGeneratedPage(good().replace('<meta charset="utf-8">', meta))), ['charset'], meta);
    }
    assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body: '<script charset="shift_jis" src="_shared/scene.js"></script>' }))), ['charset']);
    assert.deepEqual(checkGeneratedPage(good().replace('<meta charset="utf-8">', '<meta charset="UTF-8">')), []);
  });

  it('M-D: target and formtarget attributes are refused', () => {
    for (const body of ['<div target="_blank"></div>', '<button formtarget=_blank>x</button>', '<svg><g TARGET="x"></g></svg>']) {
      assert.deepEqual(rules(checkGeneratedPage(minimalPage({ body }))), ['target_attribute'], body);
    }
    assert.deepEqual(checkGeneratedPage(minimalPage({ body: '<div data-target="x"></div>' })), []);
  });
});

describe('generated scene folder (lib/generated.mjs checkGeneratedFolder, isGeneratedComposition)', () => {
  let media;

  before(async () => {
    media = await makeMediaRoot();
  });

  after(() => media.cleanup());

  it('accepts what Laravel writes (plus a _vendor/); refuses other entries, .hyperframes/, a missing or changed guard.js', async () => {
    const dir = await stageGenerated(path.join(media.base, 'folder-ok'), good(), { media: { 'logo.png': 'png' } });
    await mkdir(path.join(dir, '_vendor'));
    assert.deepEqual(await checkGeneratedFolder(dir), []);

    await writeFile(path.join(dir, 'other.html'), 'x');
    await mkdir(path.join(dir, 'scripts'));
    await mkdir(path.join(dir, 'guard.js.d'));
    await mkdir(path.join(dir, '.hyperframes'));
    const found = await checkGeneratedFolder(dir);
    assert.deepEqual(rules(found), ['extra_file', 'extra_file', 'extra_file', 'extra_file']);
    assert.ok(found.some((finding) => finding.message.endsWith('other.html')));
    assert.ok(found.some((finding) => finding.message.includes('found .hyperframes/')), 'L3: .hyperframes/ is refused before a render');

    const changed = await stageGenerated(path.join(media.base, 'folder-guard'), good());
    await writeFile(path.join(changed, 'guard.js'), '/* nothing */');
    assert.deepEqual(rules(await checkGeneratedFolder(changed)), ['guard_file']);
  });

  it('shared_file: _shared/ must be byte-identical to the image\'s templates/hyperframes/_shared/ (L3)', async () => {
    const changed = await stageGenerated(path.join(media.base, 'shared-changed'), good());
    await writeFile(path.join(changed, '_shared', 'scene.js'), 'window.fetch("x");');
    assert.match((await checkGeneratedFolder(changed))[0].message, /_shared\/scene\.js differs/);

    const extra = await stageGenerated(path.join(media.base, 'shared-extra'), good());
    await writeFile(path.join(extra, '_shared', 'evil.js'), 'x');
    assert.match((await checkGeneratedFolder(extra))[0].message, /extra evil\.js/);

    const missing = await stageGenerated(path.join(media.base, 'shared-missing'), good());
    await writeFile(path.join(missing, '_shared', 'scene.css'), '');
    assert.deepEqual(rules(await checkGeneratedFolder(missing)), ['shared_file']);

    const none = path.join(media.base, 'shared-none');
    await stageGenerated(none, good());
    await rm(path.join(none, '_shared'), { recursive: true });
    assert.match((await checkGeneratedFolder(none))[0].message, /_shared\/ is missing/);
  });

  it('a folder is generated when its root says so, when the page names generated_animation anywhere, or when it holds guard.js', async () => {
    const plain = path.join(media.base, 'plain');
    await mkdir(plain, { recursive: true });
    assert.equal(await isGeneratedComposition(plain, good()), true);
    const other = (await readFile(path.join(RENDERER_ROOT, 'fixtures', 'smoke', 'index.html'), 'utf8'));
    assert.equal(await isGeneratedComposition(plain, other), false, 'the smoke fixture is not a generated page');
    const named = good().replace(`data-composition-id="${GENERATED_TEMPLATE}"`, 'data-composition-id="timeline"');
    assert.equal(await isGeneratedComposition(plain, named), true, 'another root, but the page names generated_animation: checked (and refused for its root)');
    const guarded = await stageGenerated(path.join(media.base, 'guarded'), other);
    assert.equal(await isGeneratedComposition(guarded, other), true);
  });

  it('T24g L3: the classification compares in lower case (root id and anywhere in the page)', async () => {
    const plain = path.join(media.base, 'plain-case');
    await mkdir(plain, { recursive: true });
    const other = await readFile(path.join(RENDERER_ROOT, 'fixtures', 'smoke', 'index.html'), 'utf8');
    for (const spelled of ['Generated_Animation', 'GENERATED_ANIMATION', 'generated_Animation']) {
      assert.equal(await isGeneratedComposition(plain, good().replace(`data-composition-id="${GENERATED_TEMPLATE}"`, `data-composition-id="${spelled}"`)), true, `root ${spelled}`);
      assert.equal(await isGeneratedComposition(plain, other.replace('</body>', `<!-- ${spelled} --></body>`)), true, `named ${spelled}`);
    }
    assert.equal(await isGeneratedComposition(plain, other), false);
  });

  it('M-C: treeBytes sums regular files; watchGeneratedTemp sets TMPDIR, aborts its signal while the folder is above the limit, and reports it', async () => {
    const dir = path.join(media.base, 'temp-watch');
    const watch = await watchGeneratedTemp({ dir, limitBytes: 1000, intervalMs: 20 });
    assert.deepEqual(watch.env, { TMPDIR: dir, TMP: dir, TEMP: dir });
    await mkdir(path.join(dir, 'profile', 'Default'), { recursive: true });
    await writeFile(path.join(dir, 'profile', 'Default', 'blob'), Buffer.alloc(1500));
    await symlink('/etc/hostname', path.join(dir, 'link'));
    await waitFor(() => watch.signal.aborted, 2000);
    assert.deepEqual(await watch.finish(), { bytes: 1500, exceeded: true });
    assert.equal(await treeBytes(dir), 1500, 'symlinks are not followed');
    assert.equal(await treeBytes(path.join(media.base, 'missing')), 0);

    const small = await watchGeneratedTemp({ dir: path.join(media.base, 'temp-small'), limitBytes: 1000, intervalMs: 20 });
    assert.deepEqual(await small.finish(), { bytes: 0, exceeded: false });
    assert.equal(small.signal.aborted, false);
  });
});

describe('page errors and lint findings (lib/generated.mjs)', () => {
  it('PageErrors keeps console errors, page errors, guard hits and buildReady rejections; drops warnings and noise; dedupes; strips ANSI', () => {
    const errors = PageErrors.from([
      'log line 1',
      '[Browser:WARN] THREE.WebGLRenderer: KHR_parallel_shader_compile extension not supported.',
      'Browser: env',
      '\u001b[31m[Browser:ERROR] [network-guard] network request blocked (fetch http://x/y)\u001b[39m',
      '[Browser:ERROR] [network-guard] network request blocked (fetch http://x/y)',
      '[Browser:PAGEERROR] boom',
      '✗ window.__hf.buildReady["generated_animation"] rejected: Error: nope. The composition reported that its own setup failed',
      '[non-blocking] Failed to load resource: the server responded with a status of 404 (Not Found)',
    ]);
    assert.equal(errors.found(), true);
    assert.deepEqual(errors.lines, [
      '[Browser:ERROR] [network-guard] network request blocked (fetch http://x/y)',
      '[Browser:PAGEERROR] boom',
      '✗ window.__hf.buildReady["generated_animation"] rejected: Error: nope. The composition reported that its own setup failed',
      '[non-blocking] Failed to load resource: the server responded with a status of 404 (Not Found)',
    ]);
    assert.ok(errors.message().startsWith('generated_animation page failed: [Browser:ERROR]'));
    assert.equal(PageErrors.from(['log', '[Browser:WARN] x']).found(), false);
  });

  it('the page part of the message is cut at 2 000 characters and fits in a job error', () => {
    const long = PageErrors.from([`[Browser:ERROR] ${'a'.repeat(1500)}`, `[Browser:PAGEERROR] ${'b'.repeat(1500)}`]);
    const message = long.message();
    assert.equal(message.length, 'generated_animation page failed: '.length + PAGE_MESSAGE_CHARS);
    assert.ok(message.length <= MAX_ERROR_CHARS);
  });

  it('lintFindings maps hyperframes lint --json to errors and warnings; output that is not JSON is one error', () => {
    const stdout = JSON.stringify({
      errorCount: 1, warningCount: 1,
      findings: [
        { severity: 'error', code: 'missing_timeline', message: 'no timeline', line: 12 },
        { severity: 'warning', code: 'nested_timed', message: 'nested' },
        { severity: 'info', code: 'note', message: 'fyi' },
      ],
    });
    assert.deepEqual(lintFindings({ stdout }, 'x'), {
      errors: [{ rule: 'hyperframes:missing_timeline', message: 'no timeline', line: 12 }],
      warnings: [{ rule: 'hyperframes:nested_timed', message: 'nested' }],
    });
    assert.deepEqual(lintFindings({ stdout: 'Error: crashed' }, 'hyperframes lint: exit 1'), {
      errors: [{ rule: 'hyperframes_lint', message: 'hyperframes lint gave no findings: hyperframes lint: exit 1' }], warnings: [],
    });
  });
});

describe('runtime guard (templates/hyperframes/generated_animation/landscape/guard.js, in vm)', () => {
  const PAGE = 'http://127.0.0.1:41234/index.html';
  const OUTSIDE = 'https://cdn.example.com/x';

  /** A tiny element: tag, attributes (in order), text. */
  function element(tagName, attributes = {}, text = '') {
    const list = Object.entries(attributes).map(([name, value]) => ({ name, value }));
    return {
      tagName,
      localName: tagName.toLowerCase(),
      nodeType: 1,
      attributes: list,
      textContent: text,
      getAttribute: (name) => list.find((attribute) => attribute.name === name)?.value ?? null,
      hasAttribute: (name) => list.some((attribute) => attribute.name === name),
    };
  }

  /** `<head>` as HyperFrames serves it: its injected elements, then the page's CSP meta and guard script. */
  function headOf(children) {
    const head = { tagName: 'HEAD', children };
    children.forEach((child, index) => {
      child.parentNode = head;
      child.previousElementSibling = children[index - 1] ?? null;
    });

    return head;
  }
  const cspMeta = () => element('META', { 'http-equiv': 'Content-Security-Policy', content: CSP_POLICY });
  const guardScript = () => element('SCRIPT', { src: 'guard.js' });
  const injected = () => [
    element('META', { name: 'hyperframes-preview-for-another-site' }),
    element('SCRIPT', {}, '"use strict";(()=>{var e=window.__HF_VIRTUAL_TIME__;})()'),
    element('SCRIPT', { 'data-hf-after-fonts-fallback': '' }, 'document.addEventListener("DOMContentLoaded", function () {})'),
    element('STYLE', { 'data-hyperframes-text-rendering': 'true' }, 'html{}'),
  ];

  /**
   * The guard in `vm`, over stubs that record what reaches the "network" (or a real API) and what is logged.
   * `head` lists the elements of <head> up to and including the guard script (the last one is document.currentScript).
   */
  async function installGuard({ page = PAGE, head = [...injected(), cspMeta(), guardScript()], base = null, currentScript } = {}) {
    const reached = [];
    const logged = [];
    const windowListeners = [];
    const navigationListeners = {};
    class XMLHttpRequest {
      open(method, url) {
        reached.push(['xhr', String(url)]);
      }
    }
    class WebSocket {
      static OPEN = 1;
      constructor(url) {
        reached.push(['ws', String(url)]);
      }
    }
    class EventSource {
      constructor(url) {
        reached.push(['sse', String(url)]);
      }
    }
    class Document {
      createElement(name) {
        reached.push(['createElement', name]);
        return element(String(name).toUpperCase());
      }

      createElementNS(namespace, name) {
        reached.push(['createElementNS', name]);
        return element(String(name).toUpperCase());
      }

      execCommand(command, showUi, value) {
        reached.push(['execCommand', command, value]);
        return true;
      }

      open() {
        reached.push(['document.open']);
      }

      write() {
        reached.push(['document.write']);
      }

      writeln() {
        reached.push(['document.writeln']);
      }
    }
    class EventTarget {
      dispatchEvent(event) {
        reached.push(['dispatchEvent', event.type]);
        return true;
      }
    }
    /** `type` lives in a private slot behind a getter on the prototype, as in Chrome (plain objects make it throw). */
    class Event {
      #type;

      constructor(type) {
        this.#type = type;
      }

      get type() {
        return this.#type;
      }
    }
    class DOMImplementation {
      createDocument(namespace, qualifiedName) {
        reached.push(['createDocument', qualifiedName]);
        return {};
      }

      createHTMLDocument() {
        reached.push(['createHTMLDocument']);
        return {};
      }
    }
    const embedding = (name) => class {
      get contentWindow() {
        reached.push([`${name}.contentWindow`]);
        return {};
      }

      get contentDocument() {
        reached.push([`${name}.contentDocument`]);
        return {};
      }
    };
    class StorageBucketManager {
      open() {
        reached.push(['StorageBucketManager.open']);
        return Promise.resolve({});
      }
    }
    class StorageBucket {
      persist() {
        reached.push(['StorageBucket.persist']);
        return Promise.resolve(true);
      }

      get indexedDB() {
        reached.push(['StorageBucket.indexedDB']);
        return {};
      }
    }
    const observers = [];
    class MutationObserver {
      constructor(callback) {
        this.callback = callback;
        observers.push(this);
      }

      observe() {}

      disconnect() {
        reached.push(['observer.disconnect']);
      }
    }
    class Element extends EventTarget {
      set innerHTML(value) {
        reached.push(['innerHTML', value]);
      }

      get innerHTML() {
        return '';
      }

      insertAdjacentHTML(where, markup) {
        reached.push(['insertAdjacentHTML', markup]);
      }

      setAttribute(name) {
        reached.push(['setAttribute', name]);
      }

      setAttributeNS(namespace, name) {
        reached.push(['setAttributeNS', name]);
      }

      toggleAttribute(name) {
        reached.push(['toggleAttribute', name]);
      }

      setAttributeNode(attribute) {
        reached.push(['setAttributeNode', attribute.name]);
      }
    }
    class HTMLElement extends Element {
      click() {
        reached.push(['HTMLElement.click']);
      }
    }
    class Navigator {
      sendBeacon(url) {
        reached.push(['beacon', String(url)]);
        return true;
      }

      get storage() {
        return { real: 'storage' };
      }

      get storageBuckets() {
        return { real: 'storageBuckets' };
      }
    }
    class StorageManager {
      getDirectory() {
        reached.push(['getDirectory']);
        return Promise.resolve({});
      }

      estimate() {
        reached.push(['estimate']);
        return Promise.resolve({});
      }
    }
    class DOMParser {
      parseFromString(markup) {
        reached.push(['DOMParser', markup]);
        return {};
      }
    }
    const real = (name) => class {
      constructor() {
        reached.push([name]);
      }

      submit() {
        reached.push([`${name}.submit`]);
      }

      requestSubmit() {
        reached.push([`${name}.requestSubmit`]);
      }

      click() {
        reached.push([`${name}.click`]);
      }
    };
    class ServiceWorkerContainer {
      register(url) {
        reached.push(['serviceWorker.register', url]);
        return Promise.resolve();
      }
    }
    const headElements = headOf(head);
    const document = Object.assign(new Document(), {
      currentScript: currentScript === undefined ? head.at(-1) : currentScript,
      head: headElements,
      baseURI: page,
      documentElement: {},
      querySelector: (selector) => (selector === 'base' ? base : null),
    });
    class HTMLAnchorElement extends real('a') {
      get target() {
        return '';
      }

      set target(value) {
        reached.push(['a.target', value]);
      }
    }
    // Storage getters on a prototype of the window (where a Chrome could define them) and on Navigator.prototype.
    const windowPrototype = {};
    for (const name of ['indexedDB', 'caches', 'localStorage', 'sessionStorage']) {
      Object.defineProperty(windowPrototype, name, { get: () => ({ real: name }), configurable: true, enumerable: true });
    }
    const window = Object.assign(Object.create(windowPrototype), {
      URL,
      location: { href: page },
      console: { error: (message) => logged.push(message) },
      addEventListener: (name, handler, capture) => windowListeners.push({ name, handler, capture }),
      fetch: async (input) => {
        reached.push(['fetch', typeof input === 'string' ? input : input.url ?? String(input)]);
        return { ok: true };
      },
      XMLHttpRequest,
      WebSocket,
      EventSource,
      Navigator,
      StorageManager,
      navigator: new Navigator(),
      navigation: { addEventListener: (name, handler) => { navigationListeners[name] = handler; } },
      WebAssembly: {
        instantiateStreaming: async (source) => reached.push(['instantiateStreaming', (await source).url]),
        compileStreaming: async (source) => reached.push(['compileStreaming', (await source).url]),
      },
      open: (url) => reached.push(['open', url]),
      HTMLFormElement: real('form'),
      HTMLAnchorElement,
      HTMLAreaElement: real('area'),
      RTCPeerConnection: real('RTCPeerConnection'),
      webkitRTCPeerConnection: real('webkitRTCPeerConnection'),
      Worker: real('Worker'),
      SharedWorker: real('SharedWorker'),
      XSLTProcessor: real('XSLTProcessor'),
      ServiceWorkerContainer,
      Document,
      DOMImplementation,
      EventTarget,
      Event,
      MutationObserver,
      HTMLIFrameElement: embedding('iframe'),
      HTMLFrameElement: embedding('frame'),
      HTMLObjectElement: embedding('object'),
      StorageBucketManager,
      StorageBucket,
      Element,
      HTMLElement,
      DOMParser,
      document,
    });
    window.window = window;
    let error = null;
    try {
      // The window is its own object (not the context's global), so it can have a prototype like Chrome's window.
      vm.runInContext(await readFile(GUARD_SOURCE, 'utf8'), vm.createContext({ window }));
    } catch (thrown) {
      error = thrown;
    }

    return { window, document, reached, logged, windowListeners, navigationListeners, observers, guard: window.__networkGuard, error };
  }

  it('lets the page\'s own files through: relative, same origin, data: and blob:; same-host sockets', async () => {
    const { window, reached, guard, error } = await installGuard();
    assert.equal(error, null);
    await window.fetch('./_vendor/three/three.module.js');
    await window.fetch('http://127.0.0.1:41234/media/a.json');
    await window.fetch('data:application/json,{}');
    await window.fetch('blob:http://127.0.0.1:41234/6e3a');
    new window.XMLHttpRequest().open('GET', 'media/a.json');
    new window.WebSocket('ws://127.0.0.1:41234/live');
    new window.EventSource('media/events');
    window.navigator.sendBeacon('media/beacon');
    await window.WebAssembly.instantiateStreaming(Promise.resolve({ url: 'http://127.0.0.1:41234/x.wasm' }));
    assert.equal(reached.length, 9);
    assert.equal(guard.hits.length, 0);
  });

  it('refuses every network API to another origin without calling the real one, and logs each hit with console.error', async () => {
    const { window, reached, logged, guard } = await installGuard();
    await assert.rejects(window.fetch(OUTSIDE), /network request blocked \(fetch https:\/\/cdn\.example\.com\/x\)/);
    await assert.rejects(window.fetch('//cdn.example.com/x'), /network request blocked/);
    assert.throws(() => new window.XMLHttpRequest().open('GET', OUTSIDE), /\(XMLHttpRequest /);
    assert.throws(() => new window.WebSocket('wss://example.com/live'), /\(WebSocket wss:/);
    assert.throws(() => new window.WebSocket('ws://127.0.0.1:41235/live'), /\(WebSocket /, 'another port');
    assert.throws(() => new window.WebSocket('http://127.0.0.1:41234/live'), /\(WebSocket /, 'not a socket scheme');
    assert.throws(() => new window.EventSource(OUTSIDE), /\(EventSource /);
    assert.equal(window.navigator.sendBeacon(OUTSIDE, 'x'), false);
    await assert.rejects(window.WebAssembly.compileStreaming({ url: OUTSIDE }), /\(WebAssembly\.compileStreaming /);
    assert.deepEqual(reached, [], 'nothing reached the network');
    assert.deepEqual(Array.from(guard.hits, (hit) => hit.api), ['fetch', 'fetch', 'XMLHttpRequest', 'WebSocket', 'WebSocket', 'WebSocket', 'EventSource', 'navigator.sendBeacon', 'WebAssembly.compileStreaming']);
    assert.equal(logged.length, 9);
    assert.ok(logged.every((line) => line.startsWith('[network-guard] network request blocked (')));
    assert.equal(window.WebSocket.OPEN, 1, 'static constants kept');
  });

  it('L1: the CSP violation listener is the first one, on window, capture phase; console.error is bound at load', async () => {
    const { window, windowListeners, logged, guard } = await installGuard();
    assert.equal(windowListeners[0].name, 'securitypolicyviolation');
    assert.equal(windowListeners[0].capture, true);
    window.console.error = () => {};
    windowListeners[0].handler({ effectiveDirective: 'script-src-elem', blockedURI: 'https://cdn.example.com/m.js' });
    const seen = [];
    guard.listen((hit) => seen.push(hit.api));
    windowListeners[0].handler({ violatedDirective: 'img-src', blockedURI: 'https://cdn.example.com/a.png' });
    assert.deepEqual(seen, ['CSP script-src-elem', 'CSP img-src'], 'earlier hits replayed to listeners');
    assert.match(logged[0], /^\[network-guard\] network request blocked \(CSP script-src-elem https:\/\/cdn\.example\.com\/m\.js\)/, 'still logged after the page replaced console.error');
  });

  it('L2: URLs resolve against document.baseURI and any <base> element makes every URL foreign', async () => {
    const { window, reached, guard } = await installGuard({ base: element('BASE', { href: 'https://cdn.example.com/' }) });
    await assert.rejects(window.fetch('./media/a.json'), /network request blocked/);
    assert.deepEqual(reached, []);
    assert.ok(guard.hits.some((hit) => hit.api === '<base>'));
  });

  it('H2: a navigate listener cancels and reports every navigation', async () => {
    const { navigationListeners, logged } = await installGuard();
    let cancelled = false;
    navigationListeners.navigate({ destination: { url: OUTSIDE }, cancelable: true, preventDefault: () => { cancelled = true; } });
    assert.equal(cancelled, true);
    assert.match(logged.at(-1), /^\[network-guard\] navigation blocked \(navigation https:\/\/cdn\.example\.com\/x\): a generated page may not navigate/);
  });

  it('H2: window.open, form submit/requestSubmit, anchor/area click, WebRTC, workers, service workers and document.write report and throw', async () => {
    const { window, document, reached, guard } = await installGuard();
    assert.throws(() => window.open(OUTSIDE), /navigation blocked \(window\.open https:/);
    const form = new window.HTMLFormElement();
    reached.length = 0;
    assert.throws(() => form.submit(), /navigation blocked \(form\.submit/);
    assert.throws(() => form.requestSubmit(), /navigation blocked \(form\.requestSubmit/);
    assert.throws(() => window.HTMLAnchorElement.prototype.click.call({ href: OUTSIDE }), /navigation blocked \(anchor\.click https:/);
    assert.throws(() => window.HTMLAreaElement.prototype.click.call({ href: OUTSIDE }), /navigation blocked \(area\.click/);
    for (const name of ['RTCPeerConnection', 'webkitRTCPeerConnection', 'Worker', 'SharedWorker']) {
      assert.throws(() => new window[name]('blob:x'), new RegExp(`API blocked \\(${name}`));
    }
    await assert.rejects(window.ServiceWorkerContainer.prototype.register('sw.js'), /API blocked \(navigator\.serviceWorker\.register sw\.js\)/);
    assert.throws(() => document.write('<p>'), /element blocked \(document\.write\)/);
    assert.throws(() => document.writeln('<p>'), /element blocked \(document\.writeln\)/);
    assert.deepEqual(reached, [], 'no real API was called');
    assert.equal(Reflect.set(window, 'open', () => 'restored'), false, 'the stubs cannot be replaced back');
    assert.throws(() => window.open('x'), /navigation blocked/);
    assert.ok(guard.hits.length >= 11);
  });

  it('M1: indexedDB, caches, localStorage, sessionStorage and navigator.storage report and give undefined', async () => {
    const { window, logged } = await installGuard();
    for (const name of ['indexedDB', 'caches', 'localStorage', 'sessionStorage']) {
      assert.equal(window[name], undefined, name);
      assert.match(logged.at(-1), new RegExp(`^\\[network-guard\\] storage blocked \\(${name}\\): a generated page may not use browser storage`));
    }
    assert.equal(window.navigator.storage, undefined);
    assert.match(logged.at(-1), /storage blocked \(navigator\.storage\)/);
  });

  it('H2: elements that embed, preconnect, refresh or rebase cannot be created (createElement, NS, innerHTML, insertAdjacentHTML, DOMParser)', async () => {
    const { window, document, reached } = await installGuard();
    for (const name of ['iframe', 'IFRAME', 'frame', 'frameset', 'object', 'embed', 'portal', 'link', 'meta', 'base']) {
      assert.throws(() => document.createElement(name), /element blocked \(document\.createElement </, name);
    }
    assert.throws(() => document.createElementNS('http://www.w3.org/1999/xhtml', 'html:iframe'), /element blocked \(document\.createElementNS <iframe>/);
    assert.deepEqual(reached, []);
    document.createElement('div');
    document.createElementNS('http://www.w3.org/2000/svg', 'line');
    assert.equal(reached.length, 2, 'other elements are created');
    const target = new window.Element();
    assert.throws(() => { target.innerHTML = '<p>x</p><ifr' + 'ame src="about:blank"></iframe>'; }, /element blocked \(innerHTML <iframe>\)/);
    assert.throws(() => target.insertAdjacentHTML('beforeend', '<link rel=preconnect href="x">'), /element blocked \(insertAdjacentHTML <link>\)/);
    assert.throws(() => new window.DOMParser().parseFromString('<meta http-equiv="refresh">', 'text/html'), /element blocked \(DOMParser\.parseFromString <meta>\)/);
    target.innerHTML = '<p>fine</p>';
    assert.deepEqual(reached.slice(2), [['innerHTML', '<p>fine</p>']]);
  });

  it('H1: accepts the head HyperFrames serves (its injected elements, then the CSP meta and the guard)', async () => {
    const { error, logged } = await installGuard();
    assert.equal(error, null);
    assert.deepEqual(logged, []);
    assert.equal((await installGuard({ head: [cspMeta(), guardScript()] })).error, null, 'without injected elements too');
  });

  it('H1: reports and throws when the guard is not in <head>, the CSP meta is not right before it, or a page element comes first', async () => {
    const cases = [
      [[...injected(), element('SCRIPT', {}, 'fetch("x")'), cspMeta(), guardScript()], /an element of the page comes before the Content-Security-Policy meta: <script>/],
      [[element('LINK', { rel: 'preconnect' }), cspMeta(), guardScript()], /comes before the Content-Security-Policy meta: <link>/],
      [[element('META', { name: 'hyperframes-preview-for-another-site', id: 'x' }), cspMeta(), guardScript()], /comes before/],
      [[...injected(), guardScript()], /not the Content-Security-Policy meta/],
      [[element('META', { 'http-equiv': 'Content-Security-Policy', content: 'default-src *' }), guardScript()], /not the Content-Security-Policy meta/],
      [[element('META', { 'http-equiv': 'Content-Security-Policy', content: CSP_POLICY, id: 'x' }), guardScript()], /not the Content-Security-Policy meta/],
      [[cspMeta(), element('SCRIPT', {}, 'x'), guardScript()], /not the Content-Security-Policy meta/],
    ];
    for (const [head, pattern] of cases) {
      const { error, logged, window } = await installGuard({ head });
      assert.match(String(error?.message), pattern);
      assert.match(logged.at(-1), /^\[network-guard\] page shape refused: /);
      assert.equal(typeof window.__networkGuard.isLocal, 'function', 'the other protections are installed before the throw');
    }
  });

  it('H1: a guard whose parent is not <head> (the parser put it in the body) is refused', async () => {
    const meta = cspMeta();
    const loose = Object.assign(guardScript(), { parentNode: { tagName: 'BODY' }, previousElementSibling: meta });
    const { error, logged } = await installGuard({ head: [meta], currentScript: loose });
    assert.match(String(error?.message), /guard\.js is not a script of <head>/);
    assert.match(logged.at(-1), /page shape refused/);
    assert.match(String((await installGuard({ head: [meta], currentScript: null })).error?.message), /guard\.js is not a script of <head>/, 'no currentScript');
  });

  it('unparsable URLs are foreign', async () => {
    const { window, guard } = await installGuard();
    await assert.rejects(window.fetch('http://[bad'), /network request blocked/);
    assert.equal(guard.hits.length, 1);
  });

  it('Low: the wrapped constructors are also the prototypes\' constructor, and sendBeacon is guarded on Navigator.prototype', async () => {
    const { window, reached } = await installGuard();
    const fromInstance = Object.getPrototypeOf(new window.WebSocket('ws://127.0.0.1:41234/ok')).constructor;
    reached.length = 0;
    assert.throws(() => new window.WebSocket.prototype.constructor('wss://example.com/x'), /network request blocked \(WebSocket wss:/);
    assert.throws(() => new fromInstance('wss://example.com/x'), /network request blocked \(WebSocket wss:/, 'the constructor found on an instance');
    assert.throws(() => new window.EventSource.prototype.constructor(OUTSIDE), /\(EventSource /);
    assert.equal(window.Navigator.prototype.sendBeacon.call(window.navigator, OUTSIDE, 'x'), false);
    assert.deepEqual(reached, [], 'nothing reached the network');
    assert.equal(Reflect.set(window.WebSocket.prototype, 'constructor', function () {}), false, 'cannot be put back');
  });

  it('M-C: storage getters taken from a prototype refuse too (descriptors on the window prototype and Navigator.prototype); StorageManager methods reject', async () => {
    const { window, reached, logged } = await installGuard();
    for (const name of ['indexedDB', 'caches', 'localStorage', 'sessionStorage']) {
      const descriptor = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(window), name);
      assert.equal(descriptor.get.call(window), undefined, name);
      assert.equal(descriptor.configurable, false);
      assert.match(logged.at(-1), new RegExp(`storage blocked \\(${name}\\)`));
    }
    const storage = Object.getOwnPropertyDescriptor(window.Navigator.prototype, 'storage');
    assert.equal(storage.get.call(window.navigator), undefined, 'OPFS through the Navigator.prototype getter');
    assert.match(logged.at(-1), /storage blocked \(navigator\.storage\)/);
    await assert.rejects(window.StorageManager.prototype.getDirectory.call({}), /storage blocked \(StorageManager\.getDirectory\)/);
    await assert.rejects(window.StorageManager.prototype.estimate.call({}), /storage blocked \(StorageManager\.estimate\)/);
    assert.deepEqual(reached, []);
  });

  it('M-D: document.open (3 arguments), HTMLElement.prototype.click, a dispatched click, target by attribute or property, and creating a form report and throw', async () => {
    const { window, document, reached, logged } = await installGuard();
    const anchor = new window.HTMLAnchorElement();
    reached.length = 0;
    assert.throws(() => document.open(OUTSIDE, '_blank', ''), /navigation blocked \(document\.open https:\/\/cdn\.example\.com\/x\)/);
    assert.throws(() => window.Document.prototype.open.call(document), /navigation blocked \(document\.open\)/);
    const button = new window.HTMLElement();
    assert.throws(() => button.click(), /navigation blocked \(element\.click\)/, 'button.click() (a form submit)');
    assert.throws(() => window.HTMLElement.prototype.click.call({ href: OUTSIDE }), /navigation blocked \(element\.click https:/);
    assert.throws(() => button.dispatchEvent(new window.Event('click')), /navigation blocked \(dispatchEvent click/);
    assert.equal(button.dispatchEvent(new window.Event('hf-seek')), true, 'other events pass');
    assert.throws(() => button.setAttribute('target', '_blank'), /navigation blocked \(setAttribute target\)/);
    assert.throws(() => button.setAttribute('TARGET', '_blank'), /navigation blocked \(setAttribute target\)/);
    assert.throws(() => button.setAttributeNS(null, 'formtarget', '_blank'), /navigation blocked \(setAttributeNS formtarget\)/);
    assert.throws(() => button.toggleAttribute('target'), /navigation blocked/);
    assert.throws(() => button.setAttributeNode({ name: 'target', value: '_blank' }), /navigation blocked \(setAttributeNode target\)/);
    assert.throws(() => { anchor.target = '_blank'; }, /navigation blocked \(anchor\.target\)/);
    assert.throws(() => document.createElement('form'), /element blocked \(document\.createElement <form>\)/);
    assert.throws(() => { new window.Element().innerHTML = '<span target="_blank">x</span>'; }, /navigation blocked \(innerHTML target=\)/);
    assert.throws(() => { new window.Element().innerHTML = '<FORM>'; }, /element blocked \(innerHTML <form>\)/);
    button.setAttribute('data-target', 'x');
    assert.deepEqual(reached, [['dispatchEvent', 'hf-seek'], ['setAttribute', 'data-target']], 'only the harmless calls reached the real APIs');
    assert.ok(logged.every((line) => line.startsWith('[network-guard] ')));
  });

  it('T24g M1: dispatchEvent reads the type through the captured Event.prototype getter: a fake own `type`, button 1 and auxclick are refused', async () => {
    const { window, reached } = await installGuard();
    const target = new window.HTMLElement();
    reached.length = 0;
    const faked = new window.Event('click');
    Object.defineProperty(faked, 'type', { value: 'hf-seek' });
    assert.equal(faked.type, 'hf-seek', 'the page can fake what it reads');
    assert.throws(() => target.dispatchEvent(faked), /navigation blocked \(dispatchEvent click/);
    const middle = Object.assign(new window.Event('auxclick'), { button: 1 });
    assert.throws(() => target.dispatchEvent(middle), /navigation blocked \(dispatchEvent auxclick/);
    const innocent = new window.Event('hf-seek');
    Object.defineProperty(innocent, 'type', { value: 'click' });
    assert.equal(target.dispatchEvent(innocent), true, 'a fake click type on a harmless event does not matter: the real type counts');
    assert.equal(reached.length, 1, 'only the harmless event reached the real dispatchEvent');
  });

  it('T24g M2: the handle is frozen and read-only, exposes no observer, and its hit list is a copy', async () => {
    const { window, guard, observers } = await installGuard();
    assert.equal(observers.length, 1, 'the observer exists');
    assert.equal(guard.observer, undefined);
    assert.deepEqual(Object.keys(guard).sort(), ['hits', 'isLocal', 'listen']);
    assert.equal(Object.isFrozen(guard), true);
    assert.equal(Reflect.set(window, '__networkGuard', {}), false, 'the window property cannot be replaced');
    assert.equal(Reflect.deleteProperty(window, '__networkGuard'), false);
    assert.equal(Reflect.set(guard, 'isLocal', () => true), false);
    await assert.rejects(window.fetch(OUTSIDE));
    assert.equal(guard.hits.length, 1);
    guard.hits.length = 0;
    guard.hits.push({ api: 'fake' });
    assert.deepEqual(Array.from(guard.hits, (hit) => hit.api), ['fetch'], 'clearing or adding to the copy changes nothing');
  });

  it('T24g M2: createDocument with a refused root, XSLTProcessor, execCommand with markup and the contentWindow/contentDocument getters report and throw', async () => {
    const { window, document, reached, logged } = await installGuard();
    reached.length = 0;
    const implementation = new window.DOMImplementation();
    assert.throws(() => implementation.createDocument('http://www.w3.org/1999/xhtml', 'iframe'), /element blocked \(DOMImplementation\.createDocument <iframe>\)/);
    assert.throws(() => implementation.createDocument(null, 'x:OBJECT'), /<object>/);
    implementation.createDocument(null, 'svg');
    implementation.createDocument(null, null);
    implementation.createHTMLDocument('t');
    assert.deepEqual(reached, [['createDocument', 'svg'], ['createDocument', null], ['createHTMLDocument']], 'other documents are made');
    reached.length = 0;
    assert.throws(() => new window.XSLTProcessor(), /API blocked \(XSLTProcessor\)/);
    assert.throws(() => document.execCommand('insertHTML', false, '<iframe src="x"></iframe>'), /element blocked \(execCommand inserthtml <iframe>\)/);
    assert.throws(() => document.execCommand('InsertText', false, '<form>'), /element blocked \(execCommand inserttext <form>\)/);
    assert.throws(() => document.execCommand('insertHTML', false, '<a target="_blank">x</a>'), /navigation blocked \(execCommand inserthtml target=\)/);
    assert.equal(document.execCommand('insertHTML', false, '<b>fine</b>'), true);
    assert.equal(document.execCommand('bold'), true);
    assert.deepEqual(reached, [['execCommand', 'insertHTML', '<b>fine</b>'], ['execCommand', 'bold', undefined]]);
    reached.length = 0;
    for (const [type, name] of [['HTMLIFrameElement', 'iframe'], ['HTMLFrameElement', 'frame'], ['HTMLObjectElement', 'object']]) {
      for (const property of ['contentWindow', 'contentDocument']) {
        const holder = new window[type]();
        assert.throws(() => holder[property], new RegExp(`element blocked \\(${type}\\.${property}\\)`), `${name}.${property}`);
        const descriptor = Object.getOwnPropertyDescriptor(window[type].prototype, property);
        assert.throws(() => descriptor.get.call(holder), /element blocked/, 'through the prototype getter too');
        assert.equal(descriptor.configurable, false);
      }
    }
    assert.deepEqual(reached, [], 'no real getter ran');
    assert.ok(logged.every((line) => line.startsWith('[network-guard] ')));
  });

  it('T24g L1: navigator.storageBuckets, StorageBucketManager and StorageBucket report and give nothing', async () => {
    const { window, reached, logged } = await installGuard();
    reached.length = 0;
    assert.equal(window.navigator.storageBuckets, undefined);
    assert.match(logged.at(-1), /storage blocked \(navigator\.storageBuckets\)/);
    const descriptor = Object.getOwnPropertyDescriptor(window.Navigator.prototype, 'storageBuckets');
    assert.equal(descriptor.get.call(window.navigator), undefined, 'through the prototype getter');
    assert.equal(descriptor.configurable, false);
    await assert.rejects(window.StorageBucketManager.prototype.open.call({}, 'b'), /storage blocked \(StorageBucketManager\.open\)/);
    await assert.rejects(window.StorageBucket.prototype.persist.call({}), /storage blocked \(StorageBucket\.persist\)/);
    assert.equal(new window.StorageBucket().indexedDB, undefined);
    assert.match(logged.at(-1), /storage blocked \(StorageBucket\.indexedDB\)/);
    assert.deepEqual(reached, []);
  });
});

describe('installVendor with three.js (lib/composition.mjs)', () => {
  let media;

  before(async () => {
    media = await makeMediaRoot();
  });

  after(() => media.cleanup());

  it('writes GSAP and _vendor/three/, and overwrites its own earlier copy', async () => {
    const dir = path.join(media.base, 'vendor-ok');
    await mkdir(dir, { recursive: true });
    await installVendor(dir, media.gsapFile, { threeDir: media.threeDir });
    await installVendor(dir, media.gsapFile, { threeDir: media.threeDir });
    assert.deepEqual((await readdir(path.join(dir, '_vendor'))).sort(), ['gsap.min.js', 'three']);
    assert.deepEqual((await readdir(path.join(dir, '_vendor', 'three'))).sort(), [...THREE_FILES].sort());
    assert.equal(await readFile(path.join(dir, '_vendor', 'three', 'three.module.js'), 'utf8'), FAKE_THREE_FILES['three.module.js']);
  });

  it('refuses a _vendor/three that is a symlink or holds a file that is not ours', async () => {
    const linked = path.join(media.base, 'vendor-linked');
    await mkdir(path.join(linked, '_vendor'), { recursive: true });
    await symlink(media.threeDir, path.join(linked, '_vendor', 'three'));
    await assert.rejects(installVendor(linked, media.gsapFile, { threeDir: media.threeDir }), { status: 422, code: 'path_escape' });

    const foreign = path.join(media.base, 'vendor-foreign');
    await mkdir(path.join(foreign, '_vendor', 'three'), { recursive: true });
    await writeFile(path.join(foreign, '_vendor', 'three', 'addons.js'), 'x');
    await assert.rejects(installVendor(foreign, media.gsapFile, { threeDir: media.threeDir }), { status: 422, code: 'invalid_path', message: /_vendor\/three holds addons\.js/ });
  });

  it('the image lock pins three 0.187.0 (package.json) with the T21 sha256 values', async () => {
    const lock = await readVendorLock(path.join(RENDERER_ROOT, 'vendor.lock.json'));
    const three = lock.find((entry) => entry.name === 'three');
    const pkg = JSON.parse(await readFile(path.join(RENDERER_ROOT, 'package.json'), 'utf8'));
    assert.equal(three.version, pkg.dependencies.three);
    assert.equal(three.dest, 'three');
    assert.deepEqual(three.files.map((file) => file.name), THREE_FILES);
    const spike = JSON.parse(await readFile(path.join(RENDERER_ROOT, 'spikes', 'animation', 'libs.lock.json'), 'utf8')).packages.find((entry) => entry.name === 'three');
    assert.equal(spike.version, three.version);
    assert.deepEqual(three.files.map((file) => file.sha256), spike.files.map((file) => file.sha256));
  });
});

describe('generated_animation through the service (fake HyperFrames)', () => {
  let media;
  let callsFile;

  before(async () => {
    media = await makeMediaRoot();
  });

  after(() => media.cleanup());

  beforeEach(() => {
    callsFile = path.join(media.base, `calls-${Date.now()}-${Math.random()}.jsonl`);
    process.env.FAKE_CALLS_FILE = callsFile;
  });

  afterEach(() => {
    for (const name of ['FAKE_CALLS_FILE', 'FAKE_HF_PAGE_LINES', 'FAKE_LINT_JSON', 'FAKE_LINT_SEEN_FILE', 'FAKE_HF_SLEEP_MS', 'FAKE_HF_MODE', 'FAKE_HF_SEEN_FILE', 'FAKE_HF_DOTDIR']) {
      delete process.env[name];
    }
  });

  async function scene(name, html = good()) {
    await stageGenerated(path.join(media.mediaRoot, 'gen', name), html, { durationS: 2 });

    return `gen/${name}`;
  }

  async function finished(api, id) {
    return waitFor(async () => {
      const response = await api.request('GET', `/renders/${id}`);
      return ['done', 'failed'].includes(response.body?.status) ? response.body : null;
    });
  }

  const renders = async () => (await readCalls(callsFile)).filter((call) => call.tool === 'hyperframes' && call.args[0] === 'render');

  it('renders a good page from a copy in the job\'s work folder with GSAP and three; the scene folder is not changed; /health reports three', async () => {
    const api = await startService(media);
    try {
      assert.equal((await api.request('GET', '/health', { token: null })).body.three, FAKE_THREE_VERSION);
      const dir = await scene('ok');
      const seen = path.join(media.base, 'render-seen-ok.json');
      process.env.FAKE_HF_SEEN_FILE = seen;
      process.env.FAKE_HF_DOTDIR = '1';
      const submitted = await api.request('POST', '/renders', { body: { id: 'gen-ok', composition_dir: dir, output: 'renders/gen-ok/scene.mp4' } });
      assert.equal(submitted.status, 202, JSON.stringify(submitted.body));
      assert.equal((await finished(api, 'gen-ok')).status, 'done');
      const render = JSON.parse(await readFile(seen, 'utf8'));
      assert.match(render.dir, /renders\/\.service\/gen-ok\/work\/composition$/);
      assert.deepEqual(render.entries, ['_shared', '_vendor', 'guard.js', 'index.html']);
      assert.deepEqual([render.vendor, render.three], [['gsap.min.js', 'three'], [...THREE_FILES].sort()]);
      assert.match(render.tmpdir, /renders\/\.service\/gen-ok\/work\/tmp$/, 'M-C: Chrome profile and temporaries in the work folder');
      assert.deepEqual((await readdir(path.join(media.mediaRoot, dir))).sort(), ['_shared', 'guard.js', 'index.html'], 'no _vendor/ and no .hyperframes/ in the scene folder');

      // The same folder renders again (nothing the first render left there is refused).
      assert.equal((await api.request('POST', '/renders', { body: { id: 'gen-ok-2', composition_dir: dir, output: 'renders/gen-ok-2/scene.mp4' } })).status, 202);
      assert.equal((await finished(api, 'gen-ok-2')).status, 'done');
    } finally {
      await api.close();
    }
  });

  it('refuses at submit (422 invalid_composition naming the rules, nothing queued): bad shape, extra file, .hyperframes/, changed guard or _shared, another root, another composition file', async () => {
    const api = await startService(media);
    try {
      const submit = (id, dir, extra = {}) => api.request('POST', '/renders', { body: { id, composition_dir: dir, output: `renders/${id}/scene.mp4`, ...extra } });
      let response = await submit('bad-shape', await scene('bad-shape', good().replace(CSP_META, '').replace('</body>', '<img src="https://x.example/a.png"></body>')));
      assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_composition']);
      assert.match(response.body.error.message, /^generated_animation page refused: csp_meta \(line \d+\): .*; external_url \(line \d+\): /);

      const extra = await scene('extra');
      await writeFile(path.join(media.mediaRoot, extra, 'evil.js'), 'x');
      response = await submit('extra', extra);
      assert.match(response.body.error.message, /extra_file: .* found evil\.js/);

      const dotdir = await scene('dotdir');
      await mkdir(path.join(media.mediaRoot, dotdir, '.hyperframes'));
      response = await submit('dotdir', dotdir);
      assert.match(response.body.error.message, /extra_file: .* found \.hyperframes\//);

      const changed = await scene('changed');
      await writeFile(path.join(media.mediaRoot, changed, 'guard.js'), '/* no guard */');
      response = await submit('changed', changed);
      assert.match(response.body.error.message, /guard_file: guard\.js differs/);

      const shared = await scene('shared');
      await writeFile(path.join(media.mediaRoot, shared, '_shared', 'scene.js'), 'x');
      response = await submit('shared', shared);
      assert.match(response.body.error.message, /shared_file: _shared\/scene\.js differs/);

      response = await submit('other-root', await scene('other-root', good().replace(`data-composition-id="${GENERATED_TEMPLATE}"`, 'data-composition-id="timeline"')));
      assert.match(response.body.error.message, /composition_root/);

      const other = await scene('other-file');
      await writeFile(path.join(media.mediaRoot, other, 'page.html'), good());
      response = await submit('other-file', other, { composition: 'page.html' });
      assert.match(response.body.error.message, /composition: a generated_animation scene renders index\.html/);

      const foreignVendor = await scene('foreign-vendor');
      await mkdir(path.join(media.mediaRoot, foreignVendor, '_vendor'), { recursive: true });
      await writeFile(path.join(media.mediaRoot, foreignVendor, '_vendor', 'extra.js'), 'x');
      response = await submit('foreign-vendor', foreignVendor);
      assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_path']);
      assert.match(response.body.error.message, /_vendor holds extra\.js/);

      assert.equal((await api.request('GET', '/renders/bad-shape')).status, 404, 'nothing queued');
      assert.deepEqual(await renders(), []);
    } finally {
      await api.close();
    }
  });

  /** Appends bytes that are not UTF-8 (a lone 0xFF) after `</html>`: nothing else about the page changes. */
  async function breakUtf8(dir) {
    const file = path.join(media.mediaRoot, dir, 'index.html');
    await writeFile(file, Buffer.concat([await readFile(file), Buffer.from([0x0a, 0xff, 0x0a])]));
  }

  it('T24g M3: a page that is not valid UTF-8 is refused on every path: /renders at submit and at job start, /snapshots, /lint', async () => {
    const api = await startService(media);
    try {
      const dir = await scene('bad-utf8');
      await breakUtf8(dir);
      const submit = await api.request('POST', '/renders', { body: { id: 'bad-utf8', composition_dir: dir, output: 'renders/bad-utf8/scene.mp4' } });
      assert.deepEqual([submit.status, submit.body.error.code], [422, 'invalid_composition']);
      assert.match(submit.body.error.message, /invalid_utf8: the page must be valid UTF-8/);
      assert.deepEqual(await renders(), []);

      const still = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/bad-utf8' } });
      assert.deepEqual([still.status, still.body.error.code], [422, 'invalid_composition']);
      assert.match(still.body.error.message, /invalid_utf8/);
      const withVariables = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/bad-utf8-v', variables: { section: 'x' } } });
      assert.equal(withVariables.status, 422);
      assert.deepEqual(await readCalls(callsFile).then((calls) => calls.filter((call) => call.args[0] === 'snapshot')), []);

      const lint = await api.request('POST', '/lint', { body: { composition_dir: dir } });
      assert.equal(lint.body.ok, false);
      assert.ok(lint.body.errors.some((finding) => finding.rule === 'invalid_utf8'));

      // Job start: good at submit, broken before the job reads it.
      process.env.FAKE_HF_SLEEP_MS = '400';
      const busy = await scene('bad-utf8-busy');
      await api.request('POST', '/renders', { body: { id: 'bad-utf8-busy', composition_dir: busy, output: 'renders/bad-utf8-busy/scene.mp4' } });
      const late = await scene('bad-utf8-late');
      assert.equal((await api.request('POST', '/renders', { body: { id: 'bad-utf8-late', composition_dir: late, output: 'renders/bad-utf8-late/scene.mp4' } })).status, 202);
      await breakUtf8(late);
      const done = await finished(api, 'bad-utf8-late');
      assert.equal(done.status, 'failed');
      assert.match(done.error, /generated_animation page refused: invalid_utf8/);
    } finally {
      await api.close();
    }
  });

  it('a page changed after submit is checked again at job start and fails its job', async () => {
    const api = await startService(media);
    try {
      process.env.FAKE_HF_SLEEP_MS = '400';
      const busy = await scene('busy');
      await api.request('POST', '/renders', { body: { id: 'gen-busy', composition_dir: busy, output: 'renders/gen-busy/scene.mp4' } });
      const dir = await scene('changes');
      assert.equal((await api.request('POST', '/renders', { body: { id: 'gen-changes', composition_dir: dir, output: 'renders/gen-changes/scene.mp4' } })).status, 202);
      await writeFile(path.join(media.mediaRoot, dir, 'index.html'), good().replace(CSP_META, ''));
      const done = await finished(api, 'gen-changes');
      assert.equal(done.status, 'failed');
      assert.match(done.error, /generated_animation page refused: csp_meta/);
    } finally {
      await api.close();
    }
  });

  it('a page that logs an error fails its job with the page\'s messages, even when the render finishes; the output is not kept', async () => {
    const api = await startService(media);
    try {
      process.env.FAKE_HF_PAGE_LINES = [
        '[Browser:WARN] harmless warning',
        '[Browser:ERROR] [network-guard] network request blocked (fetch http://x.example/y): a generated page may only load files of its own folder',
        '[Browser:PAGEERROR] TypeError: scene is undefined',
      ].join('\n');
      const dir = await scene('logs-error');
      await api.request('POST', '/renders', { body: { id: 'gen-logs', composition_dir: dir, output: 'renders/gen-logs/scene.mp4' } });
      const done = await finished(api, 'gen-logs');
      assert.equal(done.status, 'failed');
      assert.equal(done.error, 'generated_animation page failed: [Browser:ERROR] [network-guard] network request blocked (fetch http://x.example/y): a generated page may only load files of its own folder | [Browser:PAGEERROR] TypeError: scene is undefined');
      assert.ok(!(await readdir(path.join(media.mediaRoot, 'renders', 'gen-logs')).catch(() => [])).includes('scene.mp4'));

      process.env.FAKE_HF_MODE = 'fail';
      process.env.FAKE_HF_PAGE_LINES = '✗ window.__hf.buildReady["generated_animation"] rejected: Error: no scene. The composition reported that its own setup failed';
      await api.request('POST', '/renders', { body: { id: 'gen-rejects', composition_dir: dir, output: 'renders/gen-rejects/scene.mp4' } });
      assert.match((await finished(api, 'gen-rejects')).error, /^generated_animation page failed: .*rejected: Error: no scene/);

      delete process.env.FAKE_HF_MODE;
      // Output lines are cut at 500 characters each (lib/process.mjs); several lines fill the 2 000.
      process.env.FAKE_HF_PAGE_LINES = Array.from({ length: 6 }, (_, i) => `[Browser:ERROR] ${String(i).repeat(600)}`).join('\n');
      await api.request('POST', '/renders', { body: { id: 'gen-long', composition_dir: dir, output: 'renders/gen-long/scene.mp4' } });
      assert.equal((await finished(api, 'gen-long')).error.length, 'generated_animation page failed: '.length + PAGE_MESSAGE_CHARS, 'the first 2 000 characters reach the status');
    } finally {
      await api.close();
    }
  });

  it('M1: a generated render past GENERATED_TIMEOUT_BASE_S + PER_S × seconds fails with that message (other templates keep RENDER_TIMEOUT_S)', async () => {
    const api = await startService(media, { generatedTimeoutBaseMs: 300, generatedTimeoutPerSecondMs: 100, renderTimeoutMs: 20_000 });
    try {
      process.env.FAKE_HF_MODE = 'slow';
      process.env.FAKE_HF_PAGE_LINES = '[Browser:ERROR] still loading';
      const dir = await scene('slow');
      const started = Date.now();
      await api.request('POST', '/renders', { body: { id: 'gen-slow', composition_dir: dir, output: 'renders/gen-slow/scene.mp4' } });
      const done = await finished(api, 'gen-slow');
      assert.equal(done.status, 'failed');
      assert.match(done.error, /^generated_animation page failed: the render did not finish within 0\.5 s \(GENERATED_TIMEOUT_BASE_S \+ GENERATED_TIMEOUT_PER_S × the scene seconds\)/);
      assert.match(done.error, /\| generated_animation page failed: \[Browser:ERROR\] still loading/);
      assert.ok(Date.now() - started < 8_000, 'killed at the generated deadline, not at RENDER_TIMEOUT_S');
    } finally {
      await api.close();
    }
  });

  it('M-C: a render whose browser profile and temporaries pass GENERATED_TEMP_MAX_MB fails; the work folder (and its tmp/) is removed', async () => {
    const api = await startService(media, { generatedTempMaxBytes: 1024 * 1024, generatedTempCheckMs: 50 });
    try {
      process.env.FAKE_HF_TMP_BYTES = String(2 * 1024 * 1024);
      const dir = await scene('temp-big');
      await api.request('POST', '/renders', { body: { id: 'gen-temp-big', composition_dir: dir, output: 'renders/gen-temp-big/scene.mp4' } });
      const done = await finished(api, 'gen-temp-big');
      assert.equal(done.status, 'failed');
      assert.match(done.error, /^generated_animation page failed: the browser profile and temporary files of the render grew to 2\.0 MB \(at most 1\.0 MB, GENERATED_TEMP_MAX_MB\)/);
      assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.service', 'gen-temp-big')).then((entries) => entries.filter((name) => name === 'work')), [], 'work folder removed');

      delete process.env.FAKE_HF_TMP_BYTES;
      process.env.FAKE_HF_TMP_BYTES = String(100 * 1024);
      await api.request('POST', '/renders', { body: { id: 'gen-temp-small', composition_dir: dir, output: 'renders/gen-temp-small/scene.mp4' } });
      assert.equal((await finished(api, 'gen-temp-small')).status, 'done', 'below the limit');
    } finally {
      delete process.env.FAKE_HF_TMP_BYTES;
      await api.close();
    }
  });

  it('M-C: /snapshots and /lint run with TMPDIR next to the staged copy (removed after); a snapshot past the limit answers 500', async () => {
    const api = await startService(media, { generatedTempMaxBytes: 1024 * 1024, generatedTempCheckMs: 50 });
    try {
      const dir = await scene('temp-still');
      const ok = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/temp-ok' } });
      assert.equal(ok.status, 200, JSON.stringify(ok.body));
      const seenDir = await readFile(path.join(media.mediaRoot, 'stills', 'temp-ok', 'seen-dir.txt'), 'utf8');
      assert.equal(await readFile(path.join(media.mediaRoot, 'stills', 'temp-ok', 'seen-tmpdir.txt'), 'utf8'), `${seenDir}-tmp`);
      assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), [], 'staged copy and its tmp removed');

      process.env.FAKE_HF_TMP_BYTES = String(2 * 1024 * 1024);
      const big = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/temp-big' } });
      assert.deepEqual([big.status, big.body.error.code], [500, 'snapshot_failed']);
      assert.match(big.body.error.message, /temporary files of the snapshot grew to 2\.0 MB/);
      assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), []);
      delete process.env.FAKE_HF_TMP_BYTES;

      assert.deepEqual((await api.request('POST', '/lint', { body: { composition_dir: dir } })).body, { ok: true, errors: [], warnings: [] });
      assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), []);
    } finally {
      delete process.env.FAKE_HF_TMP_BYTES;
      await api.close();
    }
  });

  it('H-A: /snapshots with a quote in the variables on a page holding the guard script in an <html> attribute is 422 (never inserted there)', async () => {
    const api = await startService(media);
    try {
      const html = good().replace('<html lang="en"', `<html lang="en" data-x='${GUARD_SCRIPT}'`);
      const response = await api.request('POST', '/snapshots', { body: { composition_dir: await scene('attr-guard', html), at: [1], output_dir: 'stills/attr-guard', variables: { section: "it's" } } });
      assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_composition']);
      assert.match(response.body.error.message, /html_attribute \(line 2\): <html> may carry only lang and data-composition-variables; refused data-x/);
      assert.deepEqual(await readCalls(callsFile).then((calls) => calls.filter((call) => call.args[0] === 'snapshot')), []);
    } finally {
      await api.close();
    }
  });

  it('a page that names generated_animation without a guard.js (root of another template) is refused, not rendered unchecked', async () => {
    const api = await startService(media);
    try {
      const dir = 'gen/no-guard';
      await mkdir(path.join(media.mediaRoot, dir), { recursive: true });
      await writeFile(path.join(media.mediaRoot, dir, 'index.html'), good().replace(`data-composition-id="${GENERATED_TEMPLATE}"`, 'data-composition-id="timeline"'));
      const response = await api.request('POST', '/renders', { body: { id: 'gen-no-guard', composition_dir: dir, output: 'renders/gen-no-guard/scene.mp4' } });
      assert.deepEqual([response.status, response.body.error.code], [422, 'invalid_composition']);
      assert.match(response.body.error.message, /composition_root.*guard_file: guard\.js is missing/);
    } finally {
      await api.close();
    }
  });

  it('page errors of other templates do not fail their jobs (unchanged behaviour)', async () => {
    const api = await startService(media);
    try {
      process.env.FAKE_HF_PAGE_LINES = '[Browser:ERROR] something';
      await api.request('POST', '/renders', { body: { id: 'smoke-logs', composition_dir: 'compositions/smoke', output: 'renders/smoke-logs/video.mp4' } });
      assert.equal((await finished(api, 'smoke-logs')).status, 'done');
    } finally {
      await api.close();
    }
  });

  it('POST /lint: a good page is ok; lint runs on a staged copy with _vendor installed, the original is untouched', async () => {
    const api = await startService(media);
    try {
      const seen = path.join(media.base, 'lint-seen.json');
      process.env.FAKE_LINT_SEEN_FILE = seen;
      const dir = await scene('lint-ok');
      const response = await api.request('POST', '/lint', { body: { composition_dir: dir } });
      assert.equal(response.status, 200, JSON.stringify(response.body));
      assert.deepEqual(response.body, { ok: true, errors: [], warnings: [] });
      const lint = JSON.parse(await readFile(seen, 'utf8'));
      assert.match(lint.dir, /renders\/\.staging\/[0-9a-f-]{36}$/);
      assert.deepEqual([lint.vendor, lint.three], [['gsap.min.js', 'three'], [...THREE_FILES].sort()]);
      assert.deepEqual((await readdir(path.join(media.mediaRoot, dir))).sort(), ['_shared', 'guard.js', 'index.html'], 'original folder unchanged');
      assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), [], 'staged copy removed');
    } finally {
      await api.close();
    }
  });

  it('POST /lint: a bad page gives ok false with shape rules (and lines) and the hyperframes findings', async () => {
    const api = await startService(media);
    try {
      process.env.FAKE_LINT_JSON = JSON.stringify({ errorCount: 1, warningCount: 1, findings: [{ severity: 'error', code: 'no_timeline', message: 'no timeline registered' }, { severity: 'warning', code: 'w', message: 'careful' }] });
      const dir = await scene('lint-bad', good().replace(GUARD_SCRIPT, ''));
      await writeFile(path.join(media.mediaRoot, dir, 'notes.txt'), 'x');
      const response = await api.request('POST', '/lint', { body: { composition_dir: dir } });
      assert.equal(response.status, 200);
      assert.equal(response.body.ok, false);
      assert.deepEqual(rules(response.body.errors), ['guard_script', 'extra_file', 'hyperframes:no_timeline']);
      assert.ok(Number.isInteger(response.body.errors[0].line));
      assert.deepEqual(response.body.warnings, [{ rule: 'hyperframes:w', message: 'careful' }]);
    } finally {
      await api.close();
    }
  });

  it('POST /lint: the generated deadline applies (M1)', async () => {
    const api = await startService(media, { generatedTimeoutBaseMs: 300, generatedTimeoutPerSecondMs: 100 });
    try {
      process.env.FAKE_HF_SLEEP_MS = '5000';
      const response = await api.request('POST', '/lint', { body: { composition_dir: await scene('lint-slow') } });
      assert.equal(response.status, 200);
      assert.equal(response.body.ok, false);
      assert.equal(response.body.errors[0].rule, 'hyperframes_lint');
      assert.match(response.body.errors[0].message, /hyperframes lint did not finish within 0\.5 s/);
    } finally {
      await api.close();
    }
  });

  it('POST /lint: needs the token, refuses unknown fields and confinement escapes, and answers 503 + Retry-After while the snapshot slot is taken', async () => {
    const api = await startService(media);
    try {
      const dir = await scene('lint-busy');
      assert.equal((await api.request('POST', '/lint', { token: null, body: { composition_dir: dir } })).status, 401);
      assert.deepEqual((await api.request('POST', '/lint', { body: { composition_dir: dir, x: 1 } })).body.error.code, 'unknown_field');
      assert.equal((await api.request('POST', '/lint', { body: { composition_dir: '../etc' } })).status, 422);
      assert.deepEqual((await api.request('POST', '/lint', { body: { composition_dir: 'gen/none' } })).body.error.code, 'not_found');

      process.env.FAKE_HF_SLEEP_MS = '1500';
      const slow = api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [0.5], output_dir: 'stills/lint-busy' } });
      await waitFor(async () => api.service.server.listening && (await readCalls(callsFile)).some((call) => call.args[0] === 'snapshot'));
      const busy = await api.request('POST', '/lint', { body: { composition_dir: dir } });
      assert.deepEqual([busy.status, busy.body.error.code, busy.headers.get('retry-after')], [503, 'busy', '5']);
      assert.equal((await slow).status, 200);
    } finally {
      await api.close();
    }
  });

  it('/snapshots of a generated page: checked (422 for a bad page), taken from a copy with _vendor/three/, variables right after the guard', async () => {
    const api = await startService(media);
    try {
      const dir = await scene('still');
      const ok = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/gen', variables: { section: 'x' } } });
      assert.equal(ok.status, 200, JSON.stringify(ok.body));
      const seenDir = await readFile(path.join(media.mediaRoot, 'stills', 'gen', 'seen-dir.txt'), 'utf8');
      assert.match(seenDir, /renders\/\.staging\/[0-9a-f-]{36}$/);
      const seenPage = await readFile(path.join(media.mediaRoot, 'stills', 'gen', 'seen-index.html'), 'utf8');
      assert.ok(seenPage.includes(`${CSP_META}\n  ${GUARD_SCRIPT}<script>window.__hfVariables = Object.assign({}, window.__hfVariables, {"section":"x"});</script>`), 'variables after the guard');
      assert.deepEqual((await readdir(path.join(media.mediaRoot, dir))).sort(), ['_shared', 'guard.js', 'index.html'], 'original folder unchanged');
      assert.deepEqual(await readdir(path.join(media.mediaRoot, 'renders', '.staging')), [], 'staged copy removed');

      const plain = await api.request('POST', '/snapshots', { body: { composition_dir: dir, at: [1], output_dir: 'stills/gen-plain' } });
      assert.equal(plain.status, 200);
      assert.equal(await readFile(path.join(media.mediaRoot, 'stills', 'gen-plain', 'seen-index.html'), 'utf8'), await readFile(path.join(media.mediaRoot, dir, 'index.html'), 'utf8'));

      const bad = await api.request('POST', '/snapshots', { body: { composition_dir: await scene('still-bad', good().replace(CSP_META, '')), at: [1], output_dir: 'stills/gen-bad' } });
      assert.deepEqual([bad.status, bad.body.error.code], [422, 'invalid_composition']);
    } finally {
      await api.close();
    }
  });

  it('/snapshots: the generated deadline applies (M1)', async () => {
    const api = await startService(media, { generatedTimeoutBaseMs: 300, generatedTimeoutPerSecondMs: 100 });
    try {
      process.env.FAKE_HF_MODE = 'slow';
      const response = await api.request('POST', '/snapshots', { body: { composition_dir: await scene('still-slow'), at: [1], output_dir: 'stills/gen-slow' } });
      assert.deepEqual([response.status, response.body.error.code], [500, 'snapshot_failed']);
      assert.match(response.body.error.message, /^generated_animation page failed: the snapshot did not finish within 0\.5 s/);
    } finally {
      await api.close();
    }
  });

  it('without verified three.js files: /health three null (still ok), generated renders and /lint 503, other renders work', async () => {
    const broken = await makeThreeDir(path.join(media.base, 'broken-three'));
    await writeFile(path.join(broken, 'three.core.js'), 'tampered');
    const api = await startService(media, { threeDir: broken });
    try {
      const health = await api.request('GET', '/health', { token: null });
      assert.deepEqual([health.status, health.body.ok, health.body.three], [200, true, null]);
      const dir = await scene('no-three');
      const response = await api.request('POST', '/renders', { body: { id: 'gen-no-three', composition_dir: dir, output: 'renders/gen-no-three/scene.mp4' } });
      assert.deepEqual([response.status, response.body.error.code], [503, 'engine_unavailable']);
      assert.equal((await api.request('POST', '/lint', { body: { composition_dir: dir } })).status, 503);
      const smoke = await api.request('POST', '/renders', { body: { id: 'smoke-three', composition_dir: 'compositions/smoke', output: 'renders/smoke-three/video.mp4' } });
      assert.equal(smoke.status, 202);
    } finally {
      await api.close();
    }
  });

  it('Remotion has no generated_animation template (422 unknown_template)', async () => {
    const api = await startService(media);
    try {
      const response = await api.request('POST', '/renders', {
        body: { id: 'rm-gen', engine: 'remotion', template: 'generated_animation', composition_dir: 'gen/ok', output: 'renders/rm-gen/scene.mp4', frames: 60 },
      });
      assert.deepEqual([response.status, response.body.error.code], [422, 'unknown_template']);
    } finally {
      await api.close();
    }
  });
});
