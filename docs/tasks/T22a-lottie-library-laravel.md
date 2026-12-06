# T22a — Animation library and `lottie` scenes (Laravel)

Decision 107; table `animations` in `docs/data-model.md`. **Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: CRUD + an import rule,
no concurrency or money). Worktree `t22a` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t22a`), from `main`. **Runs in
parallel with T22b** (renderer): PHP only, no `renderer/**`. Every command under ~8 minutes; never `pest --parallel`.

- **Migration + model** `Animation` (UUID v7, soft deletes, `global_key` generated column + unique indexes exactly like `templates`),
  `resolveFor(Channel, key)` like `Template::resolveFor`.
- **Reading a file** (`App\Domain\Animations\AnimationFile`): Lottie JSON (`.json`) or dotLottie (`.lottie`, zip via `ZipArchive`:
  `manifest.json` + the first animation in `animations/`; refuse > 20 MB uncompressed, > 50 entries, paths with `..`/absolute). From the
  animation JSON: `fr` > 0, `ip`, `op` > `ip`, `w`, `h` > 0, `layers` array → `frames = op − ip` (int, ≥ 1, ≤ 36 000), `fps = fr`.
  Refuse external assets (an `assets[].p` that is not a `data:` URI with `e` ≠ 1) and expressions (`"x"` keys holding strings) with pt_BR
  messages. Max 5 MB file. Stored as `animations/<id>.<ext>` on the `local` disk with its sha256.
- **Panel** (Filament resource «Animações», pt_BR): list (name, key with copy button, channel or «Global», duration `frames/fps`, size,
  loopable, license), create/edit with upload, channel (optional), key, name, loopable, license, source link, tags; preview on the view page
  with a small pinned player (dotLottie web component **not** allowed — no new JS package: show the first frame size/duration and a link to
  download the file; a live preview comes later). Replacing the file re-reads it. Soft delete; delete refused while a script revision in a
  video not yet `done` references the key (pt_BR message).
- **Template row**: seed a global `lottie` template (`TemplateSeeder`, idempotent) with params_schema: `animation` (required,
  `^[a-z0-9_]+$`, max 64), `layout` (enum `full`, `right`; default `full`), `additionalProperties: false`.
- **Import rule**: a `template` scene with `template = lottie` whose `params.animation` has no `Animation::resolveFor($channel, …)` →
  **error** `unknown_animation` «Animação «x» não existe para o canal «y» nem entre as globais.» on `scenes/<i>/visual/params/animation`.
- **Planner** (`ScenePlanner::visual()`): `lottie` → media `media/animation.<json|lottie>` from the animation row, variables
  `animation`, `animation_frames`, `animation_fps` (JSON int / number), `loopable` (bool), `layout` (default `full`). Animation missing at
  plan time (deleted after import) → `ScenePlanException` with a pt_BR message. Remotion engine → the existing unknown-template block, but
  with a message saying «lottie» exists only in HyperFrames.
- **Hash**: a `lottie` scene's input hash adds the animation sha256 and `/health` `dotlottie` (missing → planning of lottie scenes blocked
  like a missing `clip_fit`, T18h). Golden test: hashes of every other scene unchanged.
- The `lottie` HyperFrames folder arrives with T22b: tests fake the templates folder the way existing planner tests do.

Tests: file reading (good JSON, good dotLottie, each refusal), panel CRUD/upload/copy key/delete refusal, seeder idempotent, import accepted /
`unknown_animation`, channel animation overrides global, planner variables and media, deleted animation, Remotion block message, hash
incl. sha256 and dotlottie, golden hashes.

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report with real output.
