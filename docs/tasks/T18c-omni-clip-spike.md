# T18c — Spike: character clip with Gemini Omni Flash

Phase 4 (decisions 85, 87, 88, 104). **Kiro: `claude-opus-5.5`, effort `high`** (decision 103: new API, cost calculation). Worktree `t18c`
(agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t18c`). **Runs in parallel with T18a/T18b**: only the new files below plus
`config/**`, `database/seeders/**` (prices) and tests; do not edit `GeminiImageClient`, `ImageGeneration` or the Characters code (T18a).
Read `app/Console/Commands/ImageSpikeCommand.php` (same pattern), `GeminiImageClient` (Interactions API usage, headers, errors, key never
logged) and the official docs: https://aistudio.google.com/docs/omni and https://aistudio.google.com/docs/pricing (Omni 1.2 Flash).
No packages. Tests never call the real API.

## 1. Client `app/Domain/Visuals/Gemini/GeminiVideoClient.php`
`generate(prompt, list<ReferenceImage> refs, int durationSeconds 3–15, resolution 360p|720p|1080p, aspect 16:9|9:16, ?model)` →
`GeneratedVideo {bytes|uri, mime, usage, interactionId}` via `POST /v1beta/interactions` (model `gemini-omni-1.2-flash`, config
`pipeline.character.omni_model`), `response_format {type: video, duration: "Ns", resolution, aspect_ratio}`, reference images as inline
image parts (≤ 6), `store: false`. Handle inline data and `delivery: uri` (poll the file until ACTIVE, every 5 s, max
`pipeline.character.omni_timeout_seconds` default 600). Same error model as the image client (blocked, HTTP errors, timeouts); key only in
the header, never in messages/logs.

## 2. Prices
Seeder adds `provider_prices` (São Paulo `valid_from` today, decision 58): `google/gemini-omni-1.2-flash-input` US$ 1.50 per 1M tokens,
`-output-video` US$ 12.00 per 1M tokens, `-output-text` US$ 9.00 per 1M tokens. Estimate = `duration × tokens_per_second(resolution)`
(360p 1931, 720p 5792, 1080p 8688 — config) × video price + input estimate. Real cost from `usage` when present (log which fields exist),
else estimated and labelled so.

## 3. Command `pipeline:clip-spike`
`{prompt} {--character=} {--refs=sheet,set} {--duration=8} {--resolution=720p} {--aspect=16:9} {--force}`: loads the approved images of a
reference character for the given roles (`sheet`, `set`, `portrait_square`, `portrait_wide`), appends the character's `prompt_suffix`,
shows model/duration/resolution/refs and the estimate, asks for confirmation (unless `--force`), calls the API, saves
`spikes/clips/<timestamp>/clip.mp4` (+ `request.json` without image bytes, `response.json` without video bytes), prints fields present in
the response, tokens, real cost, elapsed seconds and the `docker compose cp` line. Records **no** ledger row.

## Tests
Request body (refs order, response_format, store false, no key leak), inline vs uri delivery with polling (fake), errors (refusal, 4xx,
timeout), estimate maths per resolution, real cost from usage / estimated fallback, command flow (confirm, decline → nothing sent, missing
key, unknown character/role, no approved image), files written.

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t18c`); `pint --test`; Larastan; never `pest --parallel`. Do not commit.
Report: the exact command the owner runs for the C03 test with Cogwick (prompt from the bible's C03 + suffix), the expected cost, and
what in the docs was ambiguous.
