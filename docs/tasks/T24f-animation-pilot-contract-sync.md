# T24f — align the pilot (Laravel) with the T24e renderer contract

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list, no High item). Same worktree `t23a` (uncommitted T24a + T24d
changes), test DB `video_pipeline_testing_t23a`, PHP only. Every command under ~8 minutes; never `pest --parallel`.
Contract (read only): `/Users/henriquesimeao/Documents/htdocs/PV/Videos/video-pipeline-worktrees/t23b/renderer/templates/hyperframes/generated_animation/landscape/README.md`
and `.../t23b/renderer/lib/generated.mjs`.

- **Prefix check (PHP)**: `<html>` may carry only `lang` (`[A-Za-z-]{1,20}`) and `data-composition-variables` (single-quoted JSON
  **array**, no `<`, `>`, `&`), each at most once — rule `html_attribute`, same as the renderer.
- **Skeleton and writer**: the prompt skeleton and whatever Laravel writes into `data-composition-variables` use a real JSON array; the
  duration is written by replacing the single match of `/\bdata-duration="[^"]*"/` (n/fps, at most 6 decimals); a page with more than one
  `data-duration` or `data-composition-id` occurrence anywhere (comments included, case-insensitive) is a `root_duration` page error.
- **Prompt (`PROMPT_VERSION` → `animation-pilot.3`)** adds: spaces around operators (`a && b`, `i < n`) because `<`/`&` followed by a letter,
  `#` or `/` inside scripts is refused; no markup in script strings (build DOM with `createElement`/`createElementNS`, not `innerHTML`
  strings with tags); no `<script>` inside `<svg>`, no `<math>`, `<foreignObject>`, `<desc>`; no `target`/`formtarget`; charset only
  `utf-8`; never write the words `data-duration` or `data-composition-id` except on the root. Refresh the golden prompt file.
- **Fixtures**: re-copy `tests/Fixtures/animation/generated/{svg,three}/index.html` from the t23b worktree (their comments changed);
  both still pass the PHP checks.

Tests for each item. Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`; no real API call. Do not commit.
Short report with real output.
