# T22c — T22a review fixes (animation library)

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list, no High item). Same worktree `t22a` (uncommitted T22a changes
there), test DB `video_pipeline_testing_t22a`, same file limits as T22a.

- **M1 one animation per dotLottie**: refuse a `.lottie` with more than one animation (manifest entries or animation files), pt_BR message.
  Support both layouts: v1 (`manifest.json` + `animations/*.json`, images `images/`) and v2 (`a/*.json`, images `i/`). An asset `p` with
  `e: 0` that names an image entry present in the zip (under the image folder of that layout, safe path) is self-contained and accepted;
  anything else non-`data:` is refused as today. Helper text on the upload field states the supported formats.
- **M2 references**: `AnimationReferences` counts every video whose status is not `published` (approved included). The same refusal applies
  to: delete, `replaceFile()`, and an edit that changes `key` or `channel_id` (L5). pt_BR message naming the videos (max 5 + «e mais N»).
- **L1**: the animation JSON inside a dotLottie is capped at 5 MB, like a plain `.json`.
- **L3**: refuse `fonts.list[]` entries with a non-empty `fPath` or an `fOrigin` other than `n`/absent (remote fonts), pt_BR message.
- **L4 atomic replace**: every stored file gets a new path `animations/<id>-<ulid8>.<ext>`; the row is updated in a transaction; the old file
  is deleted after commit (and the new one on failure).
- **L6 import**: a `lottie` scene without `params.animation` → `unknown_animation` error; a script whose effective renderer (script
  `renderer`, else the channel default) is `remotion` and has `lottie` scenes → import **warning** «Cenas «lottie» só renderizam no
  HyperFrames».
- **L7**: refused uploads delete the temporary file on every path (as T05b L3).
- **L2** (duplicate JSON keys): accepted risk, single owner (decision 65); document in a code comment.

Tests: the reviewer's missing-tests list (two-animation dotLottie v1 and v2; approved video blocks delete/replace/key change; 20 MB entry of
small objects → field error; declared size smaller than real data; `fPath`; channel `lottie` schema without `animation`; temp file removed)
plus v2 with an internal image accepted, renderer warning, atomic replace (save failure keeps old file and row).

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report per item with real output.
