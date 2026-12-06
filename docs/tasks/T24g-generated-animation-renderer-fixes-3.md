# T24g — final review fixes (renderer `generated_animation`) — last round

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list; nothing reaches the network, which the container blocks — decision
111). Same worktree `t23b` (uncommitted T24b + T24c + T24e changes), same file limits. Every command under ~8 minutes. After this round
the in-page checks are closed as defence in depth; residual in-page bypasses are an accepted risk documented in the README.

- **M1** `dispatchEvent` check reads the type through the captured `Event.prototype` `type` getter; refuse `auxclick` as well as `click`.
- **M2** the MutationObserver stays in the guard's closure; `window.__networkGuard` is frozen/read-only and exposes no observer; wrap
  `DOMImplementation.prototype.createDocument`/`createHTMLDocument` with the element-name check; lock `XSLTProcessor`; refuse
  `document.execCommand('insertHTML'|'insertText' with markup)`; stub `contentWindow`/`contentDocument` getters of `HTMLIFrameElement`,
  `HTMLFrameElement`, `HTMLObjectElement` (report + throw).
- **M3** pass the raw `page` Buffer to the shape checks on every path (submit, render, snapshot, lint) so `invalid_utf8` applies everywhere.
- **L1** stub `navigator.storageBuckets` (and `StorageBucket.prototype` methods) like the other storage APIs.
- **L2** measure the peak `work/tmp` size of a 60 s generated scene (SVG page) and set `GENERATED_TEMP_MAX_MB` default with 4× headroom
  over it (min 256); report the number. The watcher interval stays 2 s (bounded by the free-space margin; document).
- **L3** classification compares in lower case.
- **README**: an "Accepted risk" section: the in-page guard is defence in depth; the boundary is the container's network isolation
  (decision 111) plus the deadline and temp-size limit; static rules cannot see computed names.

Tests: the reviewer's missing-tests list (invalid UTF-8 through `/renders` and `/snapshots`; fake `type` click with button 1 and `auxclick`;
`createDocument` iframe + `contentWindow`, observer disconnect attempt; `storageBuckets`; the 60 s temp measurement).

Acceptance: build OK; `node --test` green 3 runs in a row (paste the summaries); integration files green (in pieces); lint clean. Do not
commit. Short report with real output.
