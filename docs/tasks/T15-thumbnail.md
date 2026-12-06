# T15 — Thumbnail: one AI art × 3 layouts

Phase 3. Worktree `t15` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t15`). Read decisions 72, 73, 87, 88, 95, 96, 99,
the visuals code (`app/Domain/Visuals/**`: `GeminiImageClient`, `ImagePrompt`, `ImageCost`, `SceneImageGenerator`, `VisualProduction`),
`VideoProduction` («Produzir»), the render code (`RendererClient::snapshot`, `SceneCompositionWriter`, `HyperFramesTemplates`) and
`renderer/templates/hyperframes/README.md` + `_shared/`. You may change `app/**`, `config/**`, `database/migrations/**` (one migration),
`resources/**`, `tests/**` and add **only** `renderer/templates/hyperframes/thumbnail/**` (+ a README section). No other `renderer/**`
change, no packages. Tests never call real services (`Http::fake` + `preventStrayRequests`).

## 1. Data
- Migration: `videos.thumbnail_asset_id` nullable `CHAR(36)` FK `assets` null on delete (after `test_mode`). Relation `Video::thumbnail()`.
- Assets of type `thumbnail`: the art (`meta.kind = art`, prompt, input_hash, model, size, mime, `cost_ledger_ids` like scene images) and
  the options (`meta.kind = option`, `layout`, `text`, `art_asset_id`, `width`, `height`, `mime`, `bytes`). Files under
  `thumbnails/<video_id>/…` on the `local` disk; art reuse across videos by `input_hash`, exactly like scene images (same reuse rules).

## 2. Step and jobs
- «Produzir» creates one `thumbnail` step (no scene) in the same transaction as the others; it does not wait for audio. The modal's
  images part counts it (1 image, reuse shown) and the budget/gates include it.
- `GenerateThumbnailArt` (queue `visual`): prompt =
  "{concept}. Background art for a YouTube thumbnail about \"{title}\": one clear focal subject, bold composition, strong contrast,
  empty area for a headline, no text, no letters, no labels, no logos, no watermark" + channel `style.visual.image_style`; no concept →
  "{title} — {topic}". Aspect `16:9`, size `1K`, thinking `pipeline.visuals.thinking_level`. Cost estimate, ledger (real tokens, decision 88),
  budget gate/pause, retries and errors exactly as scene images (reuse the generator code — extract shared parts, do not duplicate).
  Then dispatches `ComposeThumbnail`.
- `ComposeThumbnail` (queue `render`): writes one composition folder (`thumbnail/landscape/` + `_shared/` + `media/art.jpg` + logo when
  any) under `thumbnails/<video_id>/<hash>/composition/`, then calls `/snapshots` once per layout (`left`, `bottom`, `center`) with the
  variables, at `0.5` s. 503 → `release(Retry-After)`. Each PNG ≤ 2 MB is kept; above → GD JPEG q90 (then q80; still above → step failed
  «Thumbnail acima de 2 MB»). Creates the 3 option assets, removes the previous options (and their files) of the video, step `done`. If the
  video had a chosen thumbnail, the new option with the same layout becomes the chosen one; else none is chosen. No ledger (free).
- Text: `seo.thumbnail.text` of the revision; none → the video title. ≤ 40 enforced only for edited text (the title may be longer: the
  template shrinks it).

## 3. Template `renderer/templates/hyperframes/thumbnail/landscape/index.html`
1280×720, static (final state at t ≥ 0.5 s, `data-duration` 1). Variables: `art` (path under `media/`), `text`, `layout`
(`left|bottom|center`), `color_primary`, `color_background`, `color_text`, `font_heading`, `logo` (optional). Art cover-fit; text in
`font_heading` heavy weight, uppercase off (text as given), auto-fit (largest size that fits ≤ 3 lines in its box), thick outline/shadow
for phone readability, accent bar or chip in `color_primary`; `left` = text box on the left 45 % with a gradient scrim; `bottom` = band
across the lower third; `center` = darkened art, centred text. Logo small in a corner. All text via `textContent`. `hyperframes lint` clean
(run `docker compose run --rm --no-deps renderer npx hyperframes lint <dir>`), and render one real snapshot of each layout for the report.

## 4. Panel (video page)
Section «Thumbnail»: the 3 options as images (media route serves `thumbnail` assets as `image/png|jpeg`, auth, never disk paths), the
chosen one marked; per option «Escolher»; «Editar texto» (≤ 40, counter; recomposes only — `ComposeThumbnail`, no cost, notification
«Recompondo a thumbnail…»); «Refazer arte» (confirmation with the estimate; new art → compose); «Tentar de novo» on a failed step.
Disabled while the step is running. The thumbnail step shows in the steps table like the others.

## 5. Others
- `Video::canUpload()` also requires a chosen thumbnail (Phase 5 uses it).
- `VideoProduction::stuckSteps()/requeueStuck()` include `thumbnail`; resume after approvals re-queues a paused `thumbnail` step.

## Tests
Step created by «Produzir» (and in test mode); modal counts; prompt text (concept / fallback, style appended); art cost, ledger, reuse by
hash, budget pause and resume; compose: one composition, 3 snapshot calls with the right variables, 503 → release, PNG kept, > 2 MB → JPEG,
options replaced and files removed, chosen layout carried over; «Escolher», «Editar texto» (no Gemini request, no ledger), «Refazer arte»;
media route for thumbnail assets (auth, 404); `canUpload` needs a thumbnail; stuck/requeue. Template lint + real snapshots in the report.

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t15`); `pint --test`; Larastan; lint clean. Do not commit. Report per section,
real output (snapshot sizes and render time per layout), deviations, and what the orchestrator must run (migration, Horizon restart).
