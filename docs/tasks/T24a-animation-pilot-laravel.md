# T24a — Animation pilot: Claude writes the scene (Laravel)

Decision 110. **Kiro: `claude-opus-5.5`, effort `high`** (decision 103: new library, paid API, cost control). Worktree `t23a` (agent
`laravel-dev-worktree`, test DB `video_pipeline_testing_t23a`), from `main`. **Runs in parallel with T24b**: PHP only, no `renderer/**`.
`composer require anthropic-ai/sdk` is approved (guzzle is already present). Every command under ~8 minutes; never `pest --parallel`.
Read: `docs/tasks/T24b-generated-animation-renderer.md` (the renderer contract — follow it exactly), `app/Domain/Render/**`
(`RendererClient`, `SceneCompositionWriter`, `ScenePlanner` common variables, brand), `app/Domain/Visuals/Gemini/*` (how a paid client, its
usage, estimate, ledger and fakes are done), `app/Domain/Costs/**`, `database/seeders/ProviderPriceSeeder.php`.

## Pieces
- **Template row**: global `generated_animation` in `TemplateSeeder` (idempotent): `brief` required string 20–1500, `layout` enum
  `full`/`right` (default `full`), `additionalProperties: false`. The importer accepts it like any template. Planning a video with this
  template before etapa 2 → `ScenePlanException` «Cenas «generated_animation» ainda são só do piloto (`pipeline:animation-pilot`)».
- **Client** `App\Domain\Animations\Claude\AnthropicClient` (wraps the SDK; an interface so tests fake it — no real HTTP in tests): key from
  `config('services.anthropic.key')` ← `ANTHROPIC_API_KEY` (never logged, never in exceptions — reuse the redaction approach of the other
  clients). `messages->create` with model `config('pipeline.animation.model')` (default `claude-opus-5-5`), `outputConfig` effort
  `config('pipeline.animation.effort')` (default `high`), `maxTokens` 32000, **streaming** (long outputs; use the SDK's stream helper and
  get the final message), no `thinking` parameter (always on for Opus 5.5), no temperature. Handle `stop_reason` `refusal` and
  `max_tokens` as failures with pt_BR messages; read only `text` blocks. Usage: `input_tokens`, `output_tokens` (+ cache fields if present).
- **Prices**: `ProviderPriceSeeder` rows `anthropic` `claude-opus-5-5-input` and `-output`, unit `1M tokens`, 4.000000 and 20.000000,
  `valid_from` like the others (decision 58). Estimate before each call = input tokens (≈ chars/3.5 of system + user) + 24 000 output →
  printed; the ledger records real usage (provider `anthropic`, video id, no step), like the Gemini image ledger.
- **Prompt** (`AnimationPromptBuilder`, a versioned constant `PROMPT_VERSION`): system = the HyperFrames rules that matter (frame is a
  function of time only; GSAP timeline at absolute seconds registered last; `hf-seek` for three.js/canvas; seeded PRNG; no clock/rAF/timers;
  `buildReady` for heavy setup), the exact required page shape from T24b (CSP meta, `guard.js`, root `data-duration`, allowed script
  sources, three.js import path, ≤ 200 KB, no URLs), 1920×1080 safe area, brand variables from `_shared/scene.css` (use them, no new
  fonts), the lower-third zone to keep free when `on_screen_text` is set, layout `right` = left half free for the title, and "answer with one
  ```html block only". User = brief, scene narration text, **word timestamps relative to the scene start** (from the scene's audio asset),
  scene duration (frames/fps as the planner computes it), `on_screen_text`, section, channel name, layout.
- **Validation loop** (`AnimationPilot`): extract the single html block → static shape checks (same rules as T24b, in PHP) → write the scene
  folder under the `local` disk `pilot/animations/<video>/<scene>/<attempt>/` (`_shared/`, `guard.js` from the T24b folder, `index.html`
  with `data-duration`) → `RendererClient::lint()` (new, `POST /lint`) → `snapshot()` at 10 %, 50 %, 90 % → `/renders` for the MP4. Any
  failure (static, lint, snapshot or render error message) → a correction call with the previous HTML + the errors (a new single-turn
  request; do not replay thinking blocks). Max `config('pipeline.animation.max_attempts')` = 3 calls per run.
- **Command** `pipeline:animation-pilot {video} {scene} {--brief=} {--layout=} {--yes}`: the scene must have finished audio; `--brief`
  overrides the scene's params (so any scene of an existing video can be tried). Prints the estimate and asks for confirmation unless
  `--yes`; prints per attempt: tokens, cost, check results; at the end copies `index.html`, the 3 PNGs, the MP4 and `report.json` (prompt
  version, model, attempts, usage, cost, errors — never the key) to `base_path('spikes/generated/<video>-<scene>-<Ymd-His>/')` (gitignored
  `/spikes/`). Exit non-zero when all attempts fail.

## Tests
Seeder/import of the template; planner block message; prompt builder (word timings relative to the scene, layout/lower-third rules, page
shape text); static checks (each rule); loop with a fake client and `Http::fake` for the renderer: success first try, lint error → correction
→ success, render error → correction, 3 failures → non-zero exit; refusal and max_tokens; ledger rows with real usage and prices; estimate
printed and confirmation; key never in output/exceptions; report.json contents.

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. **No real API call** (the owner runs the first one). Do not
commit. Short report with real output and the exact command to run.

> Renumerada em 06/12/2026: era T23a/T23b/T23c e decisão 108 (colidia com a T23 e as decisões 108–109 do lip-sync). Os worktrees continuam `t23a`/`t23b`.
