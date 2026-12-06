# T24d — T24a review fixes + alignment with the final renderer contract (T24c)

**Kiro: `claude-opus-5.5`, effort `high`** (decision 103: paid API loop and cost recording; the prompt decides how many paid corrections a
scene needs). Same worktree `t23a` (uncommitted T24a changes there), test DB `video_pipeline_testing_t23a`, PHP only. Every command under
~8 minutes; never `pest --parallel`. Decision numbers: the pilot is **decision 110** (was 108), renderer isolation **111** — fix every
code comment that says "decision 108" for the pilot.

**The renderer is the single source of truth for page rules.** Read its final contract (not merged yet) in the other worktree:
`/Users/henriquesimeao/Documents/htdocs/PV/Videos/video-pipeline-worktrees/t23b/renderer/templates/hyperframes/generated_animation/landscape/README.md`
and `.../t23b/renderer/lib/generated.mjs` (`PAGE_RULES`, tokens, skeleton), plus the sample pages `.../t23b/renderer/tests/fixtures/generated/{svg,three}/index.html`.

- **Page checks in PHP shrink to**: extract exactly one ```html block (`html_block`); size ≤ 204 800 bytes (`page_too_large`); exact prefix
  (`<!DOCTYPE html>`, `<html …>`, `<head>`, CSP meta, guard script — cheap and catches most model slips before a renderer round trip);
  determinism (`Math.random`, `Date`, `performance.now`, `requestAnimationFrame`, `setTimeout`, `setInterval`, `setAnimationLoop`,
  `gsap.delayedCall`) **only inside `<script>` bodies with JS comments masked**. Everything else comes from `RendererClient::lint()`;
  remove the duplicated rules. Rule names match the renderer's. Test: both T24b fixtures pass the PHP checks.
- **Prompt (`PROMPT_VERSION` bump)** rewritten from the final contract: the exact skeleton (prefix, `@import url("_shared/scene.css");` as
  the first line of the first `<style>`, no `<link>`), the forbidden elements/attributes/tokens and entity rule as listed in the README
  (incl. `open(` matching `xhr.open(`, inline `on…` handlers, `javascript:`), XML namespaces only as exact quoted literals, three.js setup
  (`window.__hf = window.__hf || {}; window.__hf.buildReady = …`, the SwiftShader `gl.readPixels` flush after `renderer.render()` as in the
  three fixture), `// ` comments with a space, **target ≤ 40 KB**, the generated-page deadline (60 s + 3 s per scene second). Test: the
  skeleton in the prompt passes the PHP checks; snapshot of the prompt text.
- **M1**: `/health.three === null` (or no `/lint`) blocks before any paid call.
- **M2**: only 422 `invalid_composition`, 500 `snapshot_failed`, a lint result with errors, and a failed render job with a page message
  lead to a correction call. Every other renderer error (503 `engine_unavailable`, 507, other 422s, 5xx, timeouts) stops the run with a
  pt_BR message and no further paid call. The status poll goes through `withBusyRetry`.
- **L6**: page messages from `snapshot_failed`/`invalid_composition` reach the correction prompt in full (up to 2 000 chars), not cut at 300.
- **L7**: a stream that breaks after `message_start` records the usage received so far in the ledger; `model_context_window_exceeded` is
  handled like `max_tokens`.
- **L8**: document in `AnthropicUsage` that cache tokens are priced as input because the pilot sends no `cache_control`.
- **L11**: command help and the confirmation text say the runs count against the video's budget.
- **L12**: any exception inside `run()` after the first paid call still exports `report.json` and prints totals, then rethrows/exit 1.
- **L13**: time spent `queued` in the renderer does not count against `render_wait_seconds`; a separate `queue_wait_seconds` (default 3600).

Tests: the reviewer's missing-tests list (fixtures pass; three null blocks; 503/507/5xx stop without another call; busy then 200 on lint and
snapshots; render deadline; broken stream usage; 2 000-char message in the correction prompt) plus L12, L13.

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`; no real API call. Do not commit. Short report per item with real
output and the exact command to run the first pilot.
