# T14c — Render orchestration in Laravel, «Renderizar», diagram images, test mode

Phase 3. Worktree `t14c` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t14c`). Read decisions 55, 67, 68, 75,
78, 86, 88–96, the T14a/T14e contract (`renderer/templates/hyperframes/README.md` on branch `t14a` — T14e is changing it in parallel:
use the contract **as written in `docs/tasks/T14e-renderer-assemble-fixes.md`**: frame-aligned scenes, cut in the middle of each pause,
fades ≤ p/2, `fade_color`, templates read the length from the root `data-duration`, `/assemblies` scenes with `frames`), and the
T11 client (`app/Domain/Render/**`). Do not touch `renderer/**`. Everything in `app/**`, `config/**`, `database/migrations/**` (one
migration), `resources/**`, `tests/**` may change. Tests never call real services (`Http::fake` + `preventStrayRequests`). No packages.

## 1. Test mode (decision 93)
- Migration: `videos.test_mode` boolean default false (after `renderer`). Cast on `Video`.
- «Produzir»: when the ElevenLabs plan cannot produce `pcm_44100` (today's blocker), instead of only blocking, offer a second action
  «Produzir em modo teste» with an explicit warning in the modal (24 kHz, sem upload). It creates the video with `test_mode = true`;
  audio requests use `pcm_24000` for test videos; music only when the plan allows music (free → no music step, «sem trilha (plano
  free)»); everything else (costs, ledger, gates) as usual. When the plan cannot be read, keep today's behaviour.
- Audio reuse: `TtsRequest::inputHash()` includes the output format / sample rate, so test audio is never reused by a production
  video (and vice-versa). Existing tests updated.
- Badge «Teste» on the videos list and view page. `Video::canUpload(): bool` returns false for test videos (Phase 5 uses it).

## 2. Diagram images (decision 89)
- `ScenePromptBuilder` also returns an `ImagePrompt` for `template` scenes whose template is `labeled_diagram`: "Technical cutaway
  illustration of {Humanised diagram} for an explainer video about {script topic/title}, clearly showing the {humanised highlight},
  clean editorial style, soft light, no text, no letters, no labels, no logos, no watermark" + channel `style.visual.image_style`;
  aspect from the video kind. Humanise = `snake_case` → "Safety brake". The visual step, reuse, costs work as for `ai_image`.

## 3. Renderer interface and scene compositions
- `App\Domain\Render\Renderer` (interface): `renderScene(SceneComposition): RenderHandle`, `sceneStatus(RenderHandle)`,
  `assemble(Assembly): RenderHandle`, `assemblyStatus(RenderHandle)`. `HyperFramesRenderer` implements it with `RendererClient`
  (extend the client with `/assemblies`). `Renderer::Remotion` videos → «Renderizar» disabled «Remotion chega na T16».
- `ScenePlanner::plan(Video): list<PlannedScene>` (pure, fully unit-tested):
  - scene audio offsets with the pause rule (reuse the existing timeline code — do not duplicate it); cut points in the middle of
    each pause; first scene starts at 0; last ends at the narration end (superseded by T14f M1: narration end + `tail_ms`);
  - frame alignment at 30 fps: `F_i = round(cut_ms_i × 30 / 1000)`, `frames_i = F_{i+1} − F_i`, `duration_s = frames_i / 30`
    (6 decimals); the sum of frames equals `round(narration_ms × 30 / 1000)`;
  - fades: `fade_in_ms` = half of the pause before (0 for the first scene), `fade_out_ms` = half of the pause after (last scene
    400 ms — superseded by T14f M1: `min(max_fade_ms, tail_ms)`), each ≤ 350;
  - template + variables per visual type: `ai_image|stock|ai_video` → `image_motion` (`image` = the scene's `visual` asset copied as
    `media/image.<ext>`, `motion` chosen deterministically from the scene id: zoom_in, pan_right, zoom_out, pan_left);
    `template` → its key (`timeline`: `year`, `label`; `labeled_diagram`: `image` = diagram asset, `title`, `highlight_label`
    humanised); a template key with no HyperFrames folder → plan error «Template sem implementação no HyperFrames: {key}»;
    `character` → `narrator_card` (decision 78; `channel_name`). Common: channel colours/fonts (`style`), `logo` when the channel has
    one (copied as `media/logo.<ext>`), `section`, `on_screen_text`, `fade_color` = background.
  - `input_hash` per scene = sha256(template key, hash of the template folder files, variables, media checksums, frames, fps).
- `SceneCompositionWriter`: copies `renderer/templates/hyperframes/<key>/landscape/` + `_shared/` + media into
  `renders/<video_id>/scenes/<scene_id>/<input_hash>/composition/` on the `media` volume (disk `local`), writes `data-duration`
  (exactly one match, else error) and returns the paths for the service. The renderer templates folder is read from the app
  container: mount `./renderer/templates` read-only into `app` and `horizon` in `compose.yaml` (only that change in compose), path in
  `config/services.php` `renderer.templates_path`.

## 4. Steps, jobs, «Renderizar»
- «Renderizar» (video page header): enabled when every `audio`, `visual`, `music` (if any) and `captions` step is `done`, the renderer
  is healthy (`health()`, cached 30 s) and the video is not Remotion. Confirmation: scenes to render vs reused (hash hit: an existing
  `render` asset of that scene with the same `input_hash` and its file present), estimated time (2 s per video second, configurable),
  disk note. On confirm: one `render` step per scene (`scene_key`) + one `render` step without scene (assembly); steps are reset, never
  deleted (re-render reuses them).
- Jobs on queue `render` (new Horizon supervisor `supervisor-render`, 1 process, timeout 120): `RenderScene` (submit with id =
  `scene-<input_hash>`; then `release(10)` polling until done/failed — never block; give up after a configurable max wait, default
  2 h) → asset `render` (meta: `kind` scene, `input_hash`, frames, duration, size) + step `done`. When all scene steps are done
  (under a lock, once): `AssembleVideo` → `/assemblies` with scenes + frames in order, `videos/<id>/narration.wav`, the music asset
  (when any), output `renders/<video_id>/final/<ulid>.mp4` → asset `render` (meta: `kind` final, duration, size, loudness,
  normalisation type, warnings, video info) + step `done` + video status `review`. Failures → step `failed` with the service error
  and the log tail (pt_BR prefix), video stays `producing`. Old final files are kept until a new final succeeds, then removed.
- «Refazer cena» is not needed: redoing audio/image changes the hash; «Renderizar de novo» renders only changed scenes + assembly.
- Queue-failure handling like T14d: `render` steps join `stuckSteps()` / `requeueStuck()`.

## 5. Video page
Render section: per-scene status/progress table (collapsed by default), assembly status, final `<video controls>` player (media route
serves `render` final assets as `video/mp4` with Range, auth), duration, size, loudness (I, TP, LRA) and warnings, and a download
link. Render steps have no cost (no ledger).

## Tests
Test mode (action offered, 24 kHz request, no music on free, hash differs, badge, `canUpload`); diagram prompt; ScenePlanner (pause
midpoints, frame sums for 50 scenes with fractional durations, fades, first/last scene, motion determinism, unknown template error,
character → narrator_card, missing visual asset error); composition writer (files copied, one `data-duration` written, hash stable and
sensitive to each input); jobs with `Http::fake` (submit idempotent id, polling via release, done → asset, failure → step failed with
log tail, assembly once under concurrent completion, reuse skips render, Remotion disabled); «Renderizar» enable rules and modal
numbers; media route serves the final video with Range; stuck render steps recovered.

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t14c`); Pint; Larastan. Real output. Do not commit. Report what the
orchestrator must run (migration, compose change, Horizon restart) and how to render the example end to end.
