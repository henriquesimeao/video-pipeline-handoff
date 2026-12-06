# T24c — T24b security review fixes (renderer `generated_animation`)

**Kiro: `claude-opus-5.5`, effort `high`** (decision 103: High security items). Same worktree `t23b` (uncommitted T24b changes there), same
file limits as T24b (`renderer/**`, `docker/renderer/**`; the compose network change is done by the orchestrator, not here). Every
command under ~8 minutes.

- **H1 parser mismatch** — replace the tolerant head scan with an **exact prefix**: the page must start (after an optional UTF-8 BOM is
  refused, not skipped) with `<!DOCTYPE html>` (case-insensitive), `<html` + attributes `>`, `<head>`, `CSP_META`, `GUARD_SCRIPT`, separated
  only by `[\t\n\f\r ]`, **no comments before the guard script**. Everywhere else use HTML whitespace `[\t\n\f\r ]` (never JS `\s`) in
  attribute and close-tag patterns; comment masking follows the HTML spec (`<!-->`, `<!--->`, `--!>` end a comment) or such sequences are
  refused anywhere. Runtime second layer in `guard.js`: `document.currentScript.parentNode === document.head` and
  `document.head.firstElementChild` is the CSP meta with the exact policy, else report and throw (job fails).
- **H2 navigation and other channels** — shape rules refuse anywhere (case-insensitive, after HTML entity decoding of attribute values):
  `<base`, `<iframe`, `<frame`, `<frameset`, `<object`, `<embed`, `<form`, `<portal`, `<a ` with `href`, `<link`, any `http-equiv` other
  than the CSP meta, `srcdoc`; and in scripts the tokens `location`, `window.open`, `open(`, `navigation`, `RTCPeerConnection`,
  `webkitRTCPeerConnection`, `document.write`, `Worker`, `SharedWorker`, `ServiceWorker`/`serviceWorker`, `importScripts`, `eval`,
  `Function(` — pt_BR-agnostic English messages naming the rule (the prompt in T24a will list them). The XML namespace exception accepts only
  the exact quoted literals (no concatenation adjacent: refuse `'<ns>' +` and `+ '<ns>'`). Runtime in `guard.js`: `navigation`
  `navigate` listener cancels and reports any navigation; stubs that report+throw for `window.open`, `HTMLFormElement.prototype.submit`/
  `requestSubmit`, `HTMLAnchorElement.prototype.click`, `RTCPeerConnection`/`webkitRTCPeerConnection`, `Worker`, `SharedWorker`,
  `navigator.serviceWorker.register`; resolve URLs against `document.baseURI` refusing any `<base>` (L2). These are defence in depth; the
  container network isolation (orchestrator) is the boundary.
- **M1 exhaustion** — generated pages get their own deadline: `60 s + 3 s × video seconds` (env `GENERATED_TIMEOUT_BASE_S`/`_PER_S`), for
  render, snapshot and `/lint`; `guard.js` removes/stubs `indexedDB`, `caches`, `navigator.storage`, `localStorage`, `sessionStorage`.
- **L1** guard binds `console.error` at load and listens to `securitypolicyviolation` on `window` in the capture phase, registered first.
- **L3** `_shared/` must be byte-identical to the image's template `_shared/` (like `guard.js`); `.hyperframes/` allowed only when created
  by the render itself (refuse at submit if present before the render).

Tests: the reviewer's missing-tests list (parser cases as unit tests + one real render each; navigation via location/a.click/form/window.open/
meta refresh with entities/base; WebRTC with a UDP listener; preconnect; blob worker/SharedWorker/srcdoc/about:blank iframe; busy loop and
never-settling buildReady fail within the new deadline; IndexedDB write refused; console.error replaced and pre-empted
securitypolicyviolation still fail the job). Every outbound case asserts zero connections at the listener.

Acceptance: build OK; `node --test` green 3 runs in a row (paste the summaries); integration files green (in pieces); lint clean. Do not
commit. Short report per item with real output and the updated contract (README) for T24a.

> Renumerada em 06/12/2026: era T23a/T23b/T23c e decisão 108 (colidia com a T23 e as decisões 108–109 do lip-sync). Os worktrees continuam `t23a`/`t23b`.
