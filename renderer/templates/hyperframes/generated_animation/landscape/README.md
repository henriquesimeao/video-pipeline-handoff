# `generated_animation` — a scene page written by Claude (decision 110, T24b; hardened in T24c and T24e)

HyperFrames only (not in `REMOTION_TEMPLATES`: `engine: "remotion"` with `template: "generated_animation"` is 422
`unknown_template`). This folder holds **no `index.html`**: only `guard.js` (the runtime guard) and this README. The
page itself comes from Claude (T24a); the renderer treats it as untrusted code. The static rules, the CSP and
`guard.js` are defence in depth: the container's network isolation (decision 111) is the boundary.

Inherent limits of the static rules: they read text, so they cannot follow names computed at run time
(`window['loc' + 'ation']`, `document['op' + 'en']`) or escapes inside string literals (`'\x6c'`). `guard.js` covers
the APIs it wraps at run time; what both miss still has no network (decision 111).

## Scene folder (Laravel writes it)

```
<scene dir>/          e.g. pilot/animations/<video>/<scene>/<attempt>/ (any folder under MEDIA_ROOT)
  index.html          the generated page, root data-duration set as for every template (README "Frames")
  guard.js            byte-identical copy of this folder's guard.js (rule guard_file)
  _shared/            byte-identical copy of templates/hyperframes/_shared/ (rule shared_file: same files, same bytes)
  media/…             optional
```

Nothing else may sit at the top of the folder (rule `extra_file`), `.hyperframes/` included. The service never writes
into the scene folder: it renders, snapshots and lints a **copy** (hard links; `index.html` written from the bytes it
checked) with `_vendor/` (GSAP + three.js) installed in the copy — `renders/.service/<id>/work/composition/` for a
render, `renders/.staging/<uuid>/` for a snapshot or `/lint` — and removes the copy afterwards, so whatever HyperFrames
leaves (`.hyperframes/`) goes with it. A `_vendor/` left in the folder by the T24b service is still accepted if it
holds only what the service writes (`gsap.min.js`, `three/`; 422 `invalid_path` otherwise) and is not used.

A folder is a generated page when its root `data-composition-id` is `generated_animation`, **or** the page names
`generated_animation` anywhere (both compared in lower case, so `Generated_Animation` counts; T24g L3), **or** it has a top-level `guard.js`. Such a page is always checked on its raw bytes on every path (`/renders` at submit and at job start, `/snapshots`, `/lint`; T24g M3, so `invalid_utf8` applies everywhere): a missing
`guard.js` is refused (`guard_file`), never rendered unchecked, and a page whose root names another template is refused
(`composition_root`).

Check, then use: the service checks the folder and renders a copy written from the bytes it checked (`index.html`) and
hard links of the rest. A writer that changes `_shared/` or `guard.js` between the check and the copy is not caught.
This gap is accepted while Laravel is the only writer of scene folders.

## Required shape of `index.html` (`lib/generated.mjs`)

Checked at `POST /renders` (submit and again when the job starts, on the bytes that are then rendered),
`POST /snapshots` and `POST /lint`. A page that breaks a rule is **422 `invalid_composition`**, message
`generated_animation page refused: <rule> (line <n>): <message>; <rule>: …` (at most 2 000 characters, at most 10
findings per rule). Laravel (T24d) mirrors only the prefix, the size and the duration rules and asks `/lint` for the
rest.

The rules read the file the way the HTML parser does, not tolerantly: the page must **start** with an exact prefix,
and every other rule looks at the **whole file, raw** — comments, `<style>`, attribute values and strings inside
scripts included — so no construct hides markup from them. "Whitespace" below is HTML whitespace only: tab, LF, FF,
CR, space (never U+00A0, U+FEFF, U+2028…).

### Bytes (T24e M-E)

| Rule | Refused |
|---|---|
| `page_too_large` | more than **204 800 bytes** (200 KiB) |
| `bom` | a UTF-8 byte order mark at the start (refused, not skipped) |
| `invalid_utf8` | bytes that are not valid UTF-8 (a lone surrogate when the page is given as text) |
| `control_character` | a C0 control character other than tab, LF, FF and CR (NUL, ESC, VT, …), anywhere |
| `charset` | any `charset` attribute (`<meta charset>`, `<script charset>`, …) other than `utf-8` (any case; after decoding references too) |

### The prefix (H1, T24e H-A)

The file must begin, byte for byte, with:

```html
<!DOCTYPE html>
<html …attributes…>
<head>
<meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:">
<script src="guard.js"></script>
```

separated only by whitespace. The doctype's case is free; `<head>` has no attributes; the CSP meta (`CSP_META`) and the
guard script (`GUARD_SCRIPT`) are exact strings (attribute order, quotes and case as written; no `/>`, no `./guard.js`).
No BOM, no comment and nothing else before the guard script. Comments are fine after it.

`<html>` may carry only these attributes, each at most once (H-A):

- `lang`: letters and hyphens, 1 to 20 (`[A-Za-z-]{1,20}`), e.g. `lang="en"`;
- `data-composition-variables` (HyperFrames reads the variable declarations there, and nothing else on `<html>`):
  **single-quoted**, a JSON array, with no `<`, `>` or `&` inside. Its JSON uses double quotes; those are the only
  quotes of the other kind allowed in an `<html>` attribute.

So no `<html>` attribute can hold markup or the guard script's text. The service inserts snapshot variables right after
the guard script at the offset the prefix check returns, never at a text search, and every `<script` of the file other
than that guard script goes through the script rules.

HyperFrames finds `<head` with a tokenizer that skips comments, raw text and quoted attribute values (0.10.15,
`headContentStart`/`findDocumentTag`) and injects its own meta, runtime scripts and styles right after `<head>`; with the
prefix above that is ahead of the CSP meta, which is what `guard.js` expects. One step of its font handling inserts a
`<style data-hf-system-fonts>` before the first textual `</head>`; that is always after the guard script.

| Rule | Refused |
|---|---|
| `head_start` | anything but `<!DOCTYPE html>`, whitespace, `<html …>`, whitespace, `<head>` at the start |
| `html_attribute` | an `<html>` attribute other than `lang` and `data-composition-variables`, a repeated one, or a value as above |
| `csp_meta` | anything but whitespace and then exactly `CSP_META` after `<head>` |
| `guard_script` | anything but whitespace and then exactly `GUARD_SCRIPT` after the CSP meta |

### Everywhere in the file (H2)

| Rule | Refused |
|---|---|
| `external_url` | any `http:`, `https:`, `ws:`, `wss:` URL and any protocol-relative `//host` (after a quote, `(`, `=`, `,`, a backtick or whitespace, followed by `a.b`, `localhost` or `[`), comments included; also one hidden behind character references in an attribute value (`src="&#104;ttps://…"`). Exception: the XML namespace names `http://www.w3.org/2000/svg`, `…/1999/xlink`, `…/1999/xhtml`, `…/1998/Math/MathML`, `…/2000/xmlns/`, `…/XML/1998/namespace`, **only as a whole quoted literal** (`'…'`, `"…"` or `` `…` ``, same quote on both sides) **with no `+` right before or after** |
| `attribute_entity` | in an attribute value, any named character reference other than `&amp;` `&lt;` `&gt;` `&quot;` `&apos;` `&nbsp;` (numeric ones are fine and decoded): write `R&amp;D`, not `R&D` |
| `javascript_url` | an attribute value starting with `javascript:` or `vbscript:` (after decoding) |
| `refused_element` | the elements `<base`, `<iframe`, `<frame`, `<frameset`, `<object`, `<embed`, `<form`, `<portal`, `<link` (any case, the name ending at whitespace, `/` or `>`), even in comments or script strings; and `<a>` with `href` or `xlink:href`. Load `_shared/scene.css` with `@import` (below), not `<link>` |
| `foreign_content` | `<math>`, `<foreignObject>` and `<desc>` anywhere (MathML and the SVG HTML integration points), and `<script>` or `<title>` inside `<svg>` (T24e M-A, see below) |
| `target_attribute` | `target` and `formtarget` attributes (any element; T24e M-D) |
| `event_handler` | inline handlers (`onload=`, `onerror=`, `onbegin=`, … any `on<letters>` attribute); add listeners from a script |
| `http_equiv` | `http-equiv` anywhere other than the prefix's CSP meta (any case; a second CSP meta too) |
| `srcdoc` | `srcdoc` anywhere (any case) |
| `comment_syntax` | `<!-->`, `<!--->` and `--!>` (they end a comment earlier than a naive reading); write comments as `<!-- text -->` |

Inside `<svg>` a `<script>` is foreign content: the parser decodes character references and reads markup inside it,
so what runs is not the text the script rules read (measured: `'loc&#97;tion'.length` in an SVG script under
HyperFrames gives 20, not the 12 characters of the file). The SVG depth is followed the way the parser does it, erring
on the side of a deeper nesting: comments, CDATA and quoted attribute values never close an `<svg>`, an end tag inside
the text of `<style>`, `<textarea>`, `<title>`, … within an `<svg>` is not counted, and `<svg/>` opens nothing. Draw SVG
with plain elements and drive it from scripts outside it.

### Scripts

Every `<script …>` start tag anywhere other than the prefix's guard script is checked (also one inside a comment or an
attribute value), its body running to the next `</script` followed by whitespace, `/` or `>`.

| Rule | Refused |
|---|---|
| `script_type` | a `type` other than none, `text/javascript` or `module` (no `importmap`, `speculationrules`, data blocks) |
| `script_source` | a `src` that is not a file under `_vendor/` or `_shared/` (optional `./`, no `..`, no query; `guard.js` only in the prefix), and any `href`/`xlink:href` on a script |
| `script_comment` | `<!--` inside a script (it changes where the parser ends the script) |
| `script_markup` | `&` followed by a letter, `#` or `/`, and `<` followed by a letter or `/`, inside a script body (T24e M-A). Write `a && b`, `i < n`, `x & mask` with spaces; build elements with the DOM (`document.createElement`), not markup strings (`'<div>'`, `'</p>'`) |
| `script_token` | these JavaScript words, case-sensitive, also in comments and strings: `location`, `window.open`, `open(` (so `xhr.open(` too), `navigation`, `RTCPeerConnection`, `webkitRTCPeerConnection`, `document.write`, `Worker`, `SharedWorker`, `ServiceWorker`/`serviceWorker`, `importScripts`, `eval`, `Function(`, `httpEquiv`, `speculationrules`, `importmap`. Words are whole (`allocation`, `evaluate`, `reopened` are fine); `window . open`, `window/* */.open` count |
| `script_escape` | `\u` escapes of ASCII letters, digits, `_` and `$` (`\u006cocation`); write the character itself (`'\u2014'` is fine) |
| `module_import` | static `import … from '…'`, `import '…'`, `export … from '…'` and `import('…')` other than `./_vendor/…` or `./_shared/…`; `import()` without a string literal (JS whitespace and `/* */` comments between the parts count) |

### The root (T24e M-B)

| Rule | Refused |
|---|---|
| `composition_root` | not **exactly one** `data-composition-id` in the file (counted raw and case-insensitively: comments, scripts and any quoting included), on the root element, with the value `generated_animation` |
| `root_duration` | not **exactly one** `data-duration` in the file (counted the same way), or not on the root, or not written as `data-duration="<seconds>"` (lowercase, double quotes, a plain positive decimal number) |

The root duration has one form for every reader: the service reads and checks it with
`ROOT_DURATION_PATTERN = /[\t\n\f\r ]data-duration="([0-9]+(?:\.[0-9]+)?)"/` on the root start tag (and its own root
reading must give the same number); Laravel writes it like `templates.mjs` `setCompositionDuration()`, replacing the
single match of `/\bdata-duration="[^"]*"/` with `data-duration="<n / fps, at most 6 decimals>"`. Do not write
`data-duration` anywhere else in the page, not even in a comment or a script (read the length from
`SceneKit.common(…).duration`).

No `'unsafe-eval'` in the CSP: `eval`/`new Function` would be blocked anyway. No `'wasm-unsafe-eval'` either:
generated pages cannot compile WebAssembly.

### Page skeleton (passes every rule)

```html
<!DOCTYPE html>
<html lang="en" data-composition-variables='[{"id":"duration_s","type":"number","label":"Scene length (s)","default":4}]'>
<head>
  <meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:">
  <script src="guard.js"></script>
  <!-- comments are fine from here on -->
  <meta charset="utf-8">
  <style>
    @import url("_shared/scene.css");
    /* the page's own CSS */
  </style>
</head>
<body>
  <div id="root" data-composition-id="generated_animation" data-width="1920" data-height="1080" data-duration="4">…</div>
  <script src="_vendor/gsap.min.js"></script>
  <script src="_shared/scene.js"></script>
  <script>/* timeline, registered as window.__timelines['generated_animation'] = tl; */</script>
  <script type="module">import * as THREE from './_vendor/three/three.module.js'; /* … */</script>
</body>
</html>
```

`@import` must be the first statement of the page's first `<style>` (HyperFrames merges adjacent `<style>` elements and
keeps the order). Libraries: GSAP as `<script src="_vendor/gsap.min.js"></script>`; three.js **0.187.0** as
`import * as THREE from './_vendor/three/three.module.js';` (it imports `./three.core.js` itself; no addons);
`_shared/scene.css` and `_shared/scene.js` (`window.SceneKit`) like the other templates. The usual HyperFrames rules
apply (frame = function of time; paused GSAP timeline at absolute seconds registered as
`window.__timelines['generated_animation'] = tl;`; three.js/canvas drawn in an `hf-seek` listener; heavy setup behind
`window.__hf.buildReady['generated_animation']`; seeded PRNG; no clock, rAF or timers). Examples that pass every rule:
`renderer/tests/fixtures/generated/svg/index.html` (GSAP + SVG) and `…/three/index.html` (three.js).

## At run time: CSP + `guard.js`

- **CSP** (`'self'` everywhere): images, styles, fonts, frames, scripts and modules of another origin are blocked by
  the browser, including `import()` (which no script can wrap). Chrome ignores a CSP meta outside `<head>` (measured:
  "delivered via a <meta> element outside the document's <head> … The policy has been ignored"), which is why the
  prefix is exact.
- **`guard.js`** (classic script, right after the CSP meta):
  - **network**: refuses non-same-origin `fetch`, `fetchLater`, `XMLHttpRequest.open`,
    `WebAssembly.instantiateStreaming`/`compileStreaming`, `WebSocket` (ws/wss of the page's host only), `EventSource`,
    `WebTransport`, `Navigator.prototype.sendBeacon`. The wrapped constructors are also their prototype's `constructor`
    (`new WebSocket.prototype.constructor(url)` is checked; T24e). URLs resolve against `document.baseURI`, and any
    `<base>` element makes every URL foreign; a `MutationObserver` removes foreign URL attributes (`src`, `href`,
    `srcset`, `poster`, `data`, `action`, …) and `target`/`formtarget` from added or changed elements;
  - **navigation and other browsing contexts** (T24c H2, T24e M-D): a `navigation` `navigate` listener cancels and
    reports every navigation (location, links, forms, meta refresh); `window.open`, `document.open` (with 3 arguments it
    opens a window), `HTMLFormElement` `submit`/`requestSubmit`, `HTMLAnchorElement`/`HTMLAreaElement` `click`,
    `HTMLElement.prototype.click` (so `button.click()` too), `dispatchEvent` of a `click` or `auxclick` event on anything
    (the type is read through the `Event.prototype` getter captured at load, so a fake own `type` does not help; T24g M1),
    `target`/`formtarget` set with `setAttribute`/`setAttributeNS`/`toggleAttribute`/`setAttributeNode`/`setNamedItem`
    or with the `target`/`formTarget` properties, `RTCPeerConnection`, `webkitRTCPeerConnection`, `Worker`,
    `SharedWorker`, `XSLTProcessor`, `navigator.serviceWorker.register`, `document.write`/`writeln` report and throw (replaced as
    constants); `base`, `iframe`, `frame`, `frameset`, `object`, `embed`, `portal`, `link`, `meta` and `form` cannot be
    created (`createElement`/`createElementNS`, `DOMImplementation.createDocument` with such a root, `innerHTML`/`outerHTML`
    setters, `insertAdjacentHTML`, `setHTMLUnsafe`, `Range.createContextualFragment`, `DOMParser.parseFromString`,
    `Document.parseHTMLUnsafe`, `document.execCommand('insertHTML' | 'insertText', …)`; markup
    with a `target=` is refused the same way) and are removed if they appear anyway (`meta` only with `http-equiv`); the
    `contentWindow`/`contentDocument` getters of iframe, frame and object elements report and throw (T24g M2). The
    MutationObserver, the hit list and the listeners live in the guard's closure: `window.__networkGuard` is a frozen,
    read-only handle (`hits` returns a copy, `isLocal`, `listen`; no observer);
    A popup opened anyway cannot be seen by the service: the HyperFrames CLI does not report new browser targets. The
    stubs above, the navigation listener and the network isolation are what stops one;
  - **storage** (T24c M1, T24e M-C, T24g L1): `indexedDB`, `caches`, `localStorage`, `sessionStorage`, `navigator.storage` and
    `navigator.storageBuckets` (with the `StorageBucketManager` and `StorageBucket` members)
    report and give `undefined` wherever this Chrome defines them. The guard walks the prototype chain and replaces the
    getter on each owner; measured in the image's chrome-headless-shell: `indexedDB`, `localStorage` and `caches` are
    own properties of `window`, `storage` is on `Navigator.prototype`, so
    `Object.getOwnPropertyDescriptor(Navigator.prototype, 'storage').get` is the refusing getter too.
    `StorageManager.prototype` `getDirectory`/`estimate`/`persist`/`persisted` (OPFS), `IDBFactory.prototype`
    `open`/`deleteDatabase`/`databases` and `CacheStorage.prototype` methods report and reject;
  - **page shape** (T24c H1): `guard.js` must be a script of `<head>` (its `document.currentScript.parentNode` is
    `document.head`), its previous element must be the CSP meta with the exact policy and only `http-equiv` and
    `content`, and the only elements before that meta may be the ones HyperFrames injects into every page it serves
    (`<meta name="hyperframes-preview-for-another-site">`, scripts/styles with a `data-hf…`/`data-hyperframes…`
    attribute, inline scripts of its runtime). HyperFrames puts its own elements first in `<head>` (measured, 0.10.15),
    so "the CSP meta is `head.firstElementChild`" cannot hold literally; this is the check that can. The page cannot
    author anything before the CSP meta (the prefix rule and H-A), so whatever this accepts came from HyperFrames.
    Otherwise the guard reports `[network-guard] page shape refused: …` and throws, after installing everything above;
  - **L1**: the guard logs with the `console.error` bound at load (a page that replaces `console.error` cannot hide a
    hit), and its `securitypolicyviolation` listener is the first one, on `window`, in the capture phase (a page
    listener cannot stop it).

  Every hit is logged as `console.error('[network-guard] <kind> blocked (<api> <url>): …')` — kinds `network request`,
  `navigation`, `element`, `API`, `storage` — so it fails the job (below).

Known limit: a guard that never runs (a prefix the parser reads differently from the static rule, e.g.
`<script\u00a0src="guard.js">`, measured: an unknown element) cannot report anything; the static prefix rule is what
refuses such a page, and the CSP still applies.

## Chrome's profile and temporary files (T24e M-C)

A render, snapshot or `/lint` of a generated page runs HyperFrames with `TMPDIR` (and `TMP`, `TEMP`) inside its own
work folder: `renders/.service/<id>/work/tmp/` for a render, `renders/.staging/<uuid>-tmp/` next to the staged copy for
a snapshot or `/lint`. Chrome's profile (measured: `puppeteer_dev_chrome_profile-*`) and HyperFrames' temporary files
are created there, so they are removed with the job (also after a kill), and by `RenderQueue.recover()` after a
restart. The folder size is checked every 2 s while the child runs and once more when it ends; above
`GENERATED_TEMP_MAX_MB` (default **256**) the process group is killed and the job fails with
`generated_animation page failed: the browser profile and temporary files of the render grew to <n> MB (at most <m> MB,
GENERATED_TEMP_MAX_MB): does the page write browser storage or large blobs?` (500 `snapshot_failed` for a snapshot, a
`hyperframes_lint` finding for `/lint`).

Measured (T24g L2, `tests/generated-temp-integration.test.mjs`; a 60 s SVG scene, 1 800 frames, `quality: high`, sampled every
200 ms): peak `work/tmp` **2.7 MB** (the whole `work/` folder peaks at 32.1 MB, the MP4 included), 79 s to render. The
default of 256 MB is the 256 MB minimum and about 95× that peak (the task asks for at least 4×). The 2 s watcher
interval is safe because the free-space margin (`RENDER_MIN_FREE_GB`, 10 GB by default) is checked before a job starts and
a profile cannot grow 10 GB in 2 s on this disk; a page that tries still hits the limit within a few seconds.

## Accepted risk (T24g)

The checks inside the page are **defence in depth**: the static rules of `lib/generated.mjs`, the CSP meta and `guard.js`.
They stop mistakes and the usual tricks, and they report, in the job's error, what a page tried so that Claude can fix
it. They are not the security boundary, and a page written to get around them can:

- **Static rules cannot see names computed at run time** (`window['loc' + 'ation']`, `'\x6c…'` escapes in strings) or
  what a script does to built-ins the guard itself uses (`Array.prototype.forEach`, `Function.prototype.call`, …). The
  run-time guard covers the common cases; it cannot cover every route to a built-in.
- **`window.__networkGuard`** is frozen and read-only, exposes no observer and returns a copy of its hits, and the
  MutationObserver lives in the guard's closure. A page can still, for example, replace what the observer's callback
  depends on.
- **A popup or other target** the page opens cannot be seen by the service (the HyperFrames CLI does not report new
  browser targets).

The boundary is the **container's network isolation** (decision 111: the container blocks the network, so nothing a
page does reaches it), plus the render **deadline** (`GENERATED_TIMEOUT_*`), the **temp-size limit**
(`GENERATED_TEMP_MAX_MB`), the work folder removed after every job and the non-root user. Do not rely on the in-page
checks for anything the container could not already withstand.

## Page errors and the deadline fail the job

For a generated page, any of these lines in the HyperFrames output **fails the render job**, also when the render
itself finished (the MP4 is not kept): a console error (`[Browser:ERROR] …`, guard hits and CSP violations included),
an uncaught exception (`[Browser:PAGEERROR] …`), a rejected `buildReady` (`window.__hf.buildReady["generated_animation"]
rejected: Error: <reason>. …`), a runtime start-up error, a failed load of the page's own files
(`[non-blocking] Failed to load resource …`). Warnings (`[Browser:WARN]`) do not.

**Deadline (M1)**: one render, snapshot or `/lint` of a generated page gets
`GENERATED_TIMEOUT_BASE_S + GENERATED_TIMEOUT_PER_S × <root data-duration>` seconds (defaults **60 + 3 × s**; never more
than `RENDER_TIMEOUT_S` / `SNAPSHOT_TIMEOUT_S`). Past it the process group (Chrome included) is killed and the error is
`generated_animation page failed: the render did not finish within <n> s (GENERATED_TIMEOUT_BASE_S +
GENERATED_TIMEOUT_PER_S × the scene seconds): a busy loop, or a buildReady that never settles?` (`the snapshot`, or as
the `hyperframes_lint` finding for `/lint`), followed by ` | <page errors>` when there were any. HyperFrames itself gives
up on a `buildReady` that never settles after 45 s.

The job's `error` is `generated_animation page failed: <the lines, deduplicated, joined with " | ">`, the page part cut
at **2 000 characters** (each output line is already cut at 500); `error_code` is null; `log_tail` has the last 50
lines. T24a sends that text back to Claude. A failed snapshot answers 500 `snapshot_failed` with the same message when
the output has such lines (`hyperframes snapshot` does not print the page console, so it is usually the
`buildReady`/runtime error only).

## `POST /lint {composition_dir}`

Token required; `composition_dir` relative to MEDIA_ROOT, confined, no symlinks (422 `path_escape`), `index.html`
must exist (404 `not_found`); unknown fields 422 `unknown_field`. Synchronous; shares the snapshot slots
(`SNAPSHOT_CONCURRENCY`): 503 `busy` + `Retry-After: 5` when they are taken; cancelled when the client disconnects;
503 `engine_unavailable` without verified three.js files.

Runs the shape and folder rules above, then `hyperframes lint --json` (within the generated deadline) on a copy of
the folder in `renders/.staging/<uuid>/` with the service's `_vendor/` installed (the original folder is not changed,
the copy is removed). Answer 200:

```json
{"ok": false,
 "errors": [{"rule": "csp_meta", "message": "the first element of <head> must be exactly <meta …>", "line": 4},
            {"rule": "hyperframes:<code>", "message": "…"}],
 "warnings": [{"rule": "hyperframes:<code>", "message": "…"}]}
```

`ok` is true when `errors` is empty (HyperFrames warnings never make it false). Rules of the shape checks as in the
tables, plus `extra_file`, `guard_file`, `shared_file`, `vendor_folder` (a `_vendor/` the service did not write),
`hyperframes:<code>` (a HyperFrames lint finding) and `hyperframes_lint` (lint gave no usable output, ran past the
deadline, or its temporary files passed `GENERATED_TEMP_MAX_MB`). `line` is present when known.

## `/health`

`three`: the three.js version in the image (`/opt/renderer-vendor/three/`, checked against `renderer/vendor.lock.json`
at image build), once every file of its `manifest.json` matches its sha256; null otherwise (generated renders and
`/lint` then answer 503 `engine_unavailable`). Not part of `ok`.

## Measured (arm64 Mac, 06/12/2026; `quality: high`, 20M, 1 worker; 4 s scenes = 120 frames; T24e guard)

| Page | Render (two runs) | s per video second | Frames identical (`framemd5`) |
|---|---|---|---|
| `svg` (GSAP + SVG) | 7.1 s / 6.7 s | 1.77 / 1.67 | 120/120 |
| `three` (three.js, SwiftShader) | 7.5 s / 7.4 s | 1.87 / 1.85 | 120/120 |

Tests with `RENDERER_INTEGRATION=1`: `tests/generated-integration.test.mjs` (renders, `/lint`, `/snapshots`,
`/health`), `tests/generated-temp-integration.test.mjs` (T24g: peak temp size of a 60 s scene),
`tests/generated-guard-integration.test.mjs` (network APIs, CSP, navigation, other documents, workers and
WebRTC — each asserting no connection or UDP packet reached a local listener) and
`tests/generated-hardening-integration.test.mjs` (parser cases, the deadline, storage, a replaced `console.error`, a
pre-empted `securitypolicyviolation`; T24e: quotes in snapshot variables, a script inside `<svg>`, OPFS and IndexedDB
through prototype getters with Chrome's profile in the work folder, popups and forms through prototype clicks, and
prototype constructors). Dev still:
`docker compose run --rm --no-deps -T renderer node bin/preview-generated.mjs <svg|three|file.html> --at=2 > still.png`.
