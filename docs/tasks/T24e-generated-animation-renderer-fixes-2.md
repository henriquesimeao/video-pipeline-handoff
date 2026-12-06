# T24e — second security review fixes (renderer `generated_animation`)

**Kiro: `claude-opus-5.5`, effort `high`** (decision 103: High security item). Same worktree `t23b` (uncommitted T24b + T24c changes there),
same file limits (`renderer/**`, `docker/renderer/**`). Every command under ~8 minutes. Context: the container has no network (decision
111); these fixes keep the checks sound and close the resource paths. Code comments: the pilot is **decision 110** (was 108), the network
isolation **111** — fix comments that say otherwise.

- **H-A** `<html>` attributes: allow only `lang` (value `[A-Za-z-]{1,20}`) and the attributes HyperFrames/the service need (list them;
  values without `<`, `>`, `&`, quotes of the other kind); `insertAfterGuard` uses the offset returned by the prefix check, never
  `indexOf`; every `<script` in the file except the prefix guard tag goes through the script rules. Also verify how HyperFrames injects its
  head elements (text match on `<head`?) and make the check consistent with it; `injectedByHyperFrames` in `guard.js` must not accept
  page-authored elements (only elements that precede the CSP meta, and with H-A nothing of the page can).
- **M-A** refuse `<script` inside `<svg>`/`<math>`; refuse `&` and `<` followed by a letter or `/` inside script bodies (except the closing tag).
- **M-B** `data-duration`: counted case-insensitively with any quoting across the whole file; exactly one, on the root; the service and the
  Laravel-written value agree (same regex documented for T24d).
- **M-C** stubs on prototypes (`Navigator.prototype.storage`, `StorageManager.prototype.getDirectory/estimate/persist`, `window.indexedDB`,
  `caches`, `localStorage`, `sessionStorage` wherever they are defined in this Chrome — test with descriptors); Chrome's profile and temp
  for generated renders live in the job work folder (removed after the job, also on kill) with a size check after the render.
- **M-D** stub `Document.prototype.open`, `HTMLElement.prototype.click` and `dispatchEvent` of click events for `a`/`area`/`button`/`input`;
  refuse `target` attributes statically and at runtime; refuse creating `form` at runtime (add to `REFUSED`); a popup opened anyway is
  detected by the service (new targets in the browser) and fails the job if HyperFrames exposes that, else document.
- **M-E** refuse C0 control bytes other than tab/LF/FF/CR, invalid UTF-8, and any `charset` other than `utf-8` (meta or attribute).
- **Low** wrap network constructors on their prototypes (`WebSocket.prototype.constructor`, `EventSource`, `WebTransport`,
  `Navigator.prototype.sendBeacon`); README states the inherent limits of static rules (computed names, escapes) and that the network
  isolation is the boundary; `isGeneratedComposition` also treats a root `data-composition-id="generated_animation"` as generated (guard.js
  required) so a missing guard is refused, not rendered unchecked; check-then-use gap accepted while Laravel is the only writer (document).

Tests: the reviewer's missing-tests list (H-A with a `'` in snapshot variables; `<svg><script>` with references/children; `DATA-DURATION`
and a single-quoted duplicate; OPFS via the prototype getter; `_blank` via prototype click/dispatchEvent, form via `button.click()`,
3-argument `document.open`; iso-2022-jp + ESC bytes; `WebSocket.prototype.constructor`).

Acceptance: build OK; `node --test` green 3 runs in a row (paste the summaries); integration files green (in pieces); lint clean. Do not
commit. Short report per item with real output and any contract change for T24d (PHP mirrors only the prefix, size and duration rules).
