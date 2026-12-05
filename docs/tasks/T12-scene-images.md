# T12 — Scene images with Gemini (ai_image, stock, ai_video as image)

Phase 3. Worktree `t12` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t12`). Read decisions 56, 59–64, 71, 72, 76, 77, 79.
**Runs in parallel with T11 and T13.** Touch only `app/Domain/Visuals/**`, `app/Jobs/Visuals/**`, `app/Console/Commands/ImageSpikeCommand.php`,
`config/services.php` (add `gemini` only), `config/pipeline.php` (add a `visuals` key only), `config/horizon.php` (add a `visual`
supervisor only), `database/seeders/ProviderPriceSeeder.php`, `.env.example`, tests. Do not touch `app/Domain/Audio/**` nor Filament
(the hook into «Produzir» and the video page is done at merge). Tests never call the real API. No new packages.

## API facts (checked 05/12/2026 — https://aistudio.google.com/docs/image-generation; verify with the spike)

- `POST https://generativelanguage.googleapis.com/v1beta/interactions`, headers `x-goog-api-key`, `Content-Type: application/json`,
  `Api-Revision: 2026-05-20`.
- Body: `{"model":"gemini-nano-banana-2.1","input":"<prompt>","response_format":{"type":"image","mime_type":"image/jpeg","aspect_ratio":"16:9","image_size":"1K"}}` — the API accepts only `image/jpeg` here (checked by the spike on 05/12/2026); assets are saved as `.jpg`.
  (`image_size` `1K|2K|4K`, uppercase K). `9:16` is not shown in the docs: support it, the spike confirms.
- Response: convenience `output_image.data` (base64); full shape `steps[]` with `type: "model_output"` → `content[]` blocks
  (`type: "image"` with `data`, or `type: "text"`). Safety/finish fields are not documented: when no image comes back, treat any text
  as the refusal reason. Parse defensively (both shapes).
- Price: US$ 0,0336 per 1K image (batch half). SynthID watermark on every image.

## 1. Client and prompts

- `config/services.php` `gemini`: `key` (`GEMINI_API_KEY`), `base_url`, `api_revision`, `timeout` 120. `.env.example` entry, empty.
- `GeminiImageClient::generate(string $prompt, string $aspectRatio, string $size = '1K'): GeneratedImage` (bytes, mime, width/height
  read from the PNG/JPEG header). Exceptions like the ElevenLabs ones: rate limited/server (retryable), invalid request, blocked
  (refusal text, not retryable), auth; key never in messages or traces (`#[\SensitiveParameter]`, no key in factories).
- `ScenePromptBuilder::for(array $scene, Channel $channel): ?ImagePrompt` — `ai_image`: `prompt`; `ai_video`: `prompt`; `stock`:
  "Photograph: {query}" — each + channel style (`style.visual.image_style`, default "clean editorial illustration, soft light";
  `style.visual.photo_style` for stock, default "realistic documentary photograph") + fixed suffix "no text, no letters, no logos, no
  watermark"; aspect from video kind (long 16:9, short 9:16). `template`/`character` → null (no image).

## 2. Visual steps and job

- `VisualProduction::plan(Video $video): list<ScenePlan>` and `start(Video $video)`: one `visual` step per scene that needs an image,
  `estimated_cost_usd` from `CostEstimator` (sku `gemini-nano-banana-2.1-1k`, unit `image`); dispatch `GenerateSceneImage` jobs
  (`Bus::batch`, queue `visual`, allow failures). Do not create steps for template/character scenes.
- Reuse by `input_hash` (decision 56 style): sha256 of (scene id, final prompt, model, aspect, size); file must exist.
- `GenerateSceneImage`: unique per step; budget gate `VideoBudget::checkStep`; call; write `images/<hash>/<ulid>.png`;
  asset `visual` (`scene_key`, `input_hash`, `checksum`, meta: prompt, model, aspect, size, width, height, source type) + ledger
  (`CostRecorder::record('google', 'gemini-nano-banana-2.1-1k', 'image', 1, …, expectedBase: 'image')`) + step `done` in one
  transaction; retries 10/30/60/120 s on retryable errors; blocked → step `failed` with the refusal text (pt_BR prefix).
  «Redo» = `VisualProduction::redo(PipelineStep)` (new image, no reuse).
- `ProviderPriceSeeder`: `['google', 'gemini-nano-banana-2.1-1k', 'image', '0.033600']`.
- Horizon: supervisor `supervisor-visual`, queue `visual`, 2 processes, timeout 180.

## 3. Spike command

`php artisan pipeline:image-spike "<prompt>" {--aspect=16:9} {--size=1K} {--force}`: shows the estimated cost, asks confirmation, saves
the image under `spikes/images/<ts>/`, prints the parsed response shape (which fields were present), the size and a `docker compose cp` line.

## Tests

Prompt building per type and channel style; reuse hit (no HTTP); both response shapes; no image + text → blocked; 429 then success
(cost once); budget pause; `9:16` for shorts; redo; spike with `Http::fake`; key never in `(string) $exception`.

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t12`; Pint; Larastan. Report the public API for T14 and the merge hook.
