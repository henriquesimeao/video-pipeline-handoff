# T15b — T15 review fixes (thumbnail)

Same worktree `t15` (uncommitted T15 changes are there; the orchestrator already added `'thumbnail'` to the folder-list test in
`renderer/tests/templates.test.mjs`), test DB `video_pipeline_testing_t15`, same file limits as T15 plus `renderer/tests/**` for the
thumbnail template tests.

- **M1** Lost composition after «Refazer arte»: `needsComposition()` is also true when any option's `meta.art_asset_id` differs from the
  current usable art; `GenerateThumbnailArt` redelivered on a `done` step dispatches the composition when it is needed.
- **M2** Shorts (decision 101): «Produzir» does not create a `thumbnail` step when the video kind is short (no estimate, no Gemini blocker
  for it); `Video::canUpload()` requires a chosen thumbnail only for long videos.
- **L1** The edited text survives a failed composition: keep the pending text per step (cache key consumed by `finish()`, read first by
  `text()`); a short `Cache::lock("thumbnail:{step}")` around `assertIdle` + dispatch so two edits cannot both pass.
- **L2** `retry()` uses `plan($video)->estimatedCostUsd` (0 when the art is reusable).
- **L3** `ThumbnailImage::fit()` requires 1280×720, else `InvalidThumbnail` («Thumbnail com tamanho inesperado: {w}×{h}»).
- **L4** After `finish()` commits, delete the video's composition folders other than the current hash.
- **L5** Limit = 2 000 000 bytes.
- **L6** Gemini blocker says «(arte da thumbnail)» when only the thumbnail needs Gemini.

Tests: all the above; plus the reviewer's list: art price missing after the call → fail, retry records once without a second request;
two art jobs for one step → one Gemini request; redo → budget pause → approval still forces new art; queue failure at «Produzir» marks
the thumbnail step `failed` and «Retomar» re-queues; compose 5xx backs off 3× then pt_BR failure; `ThumbnailTooLarge` through the job;
golden input hashes for a fixed scene `ImagePrompt` and for the thumbnail art prompt (equal to the values on `main` for the scene one);
media route `?download=1` on a thumbnail and a non-PNG/JPEG extension → 404; renderer: `thumbnail/` in the lint run and a static test
(variables declared, one `data-duration`, `textContent` only) in `renderer/tests/`.

Acceptance: pest green; `pint --test`; Larastan; `docker compose run --rm --no-deps renderer node --test` green; paste the raw
`hyperframes lint` output for `thumbnail/`. Do not commit. Short report per item with real output.
