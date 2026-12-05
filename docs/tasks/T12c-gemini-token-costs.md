# T12c — Gemini image cost from real token usage (decision 88)

Phase 3. Main checkout (agent `laravel-dev`, test DB `video_pipeline_testing`). Read decisions 57, 64, 72, 87, 88 and the T12/T12b code
(`app/Domain/Visuals/**`, `app/Jobs/Visuals/**`, `ImageSpikeCommand`, `app/Domain/Costs/**`). Touch only those, `config/pipeline.php`
(`visuals` key), `database/seeders/ProviderPriceSeeder.php`, tests. No migration, no new packages, no Filament.

## Facts (checked 05/12/2026)
- Prices (https://aistudio.google.com/docs/pricing, Nano Banana 2.1, Standard): input US$ 1.50 / 1M tokens; output **text and
  thinking** US$ 7.50 / 1M; output **images** US$ 30.00 / 1M. 1K image = 1120 tokens, 2K = 1680, 4K = 3780. Thought images not charged.
- Interaction response (https://aistudio.google.com/api-reference/interactions-api): `usage` with `total_input_tokens`,
  `total_output_tokens`, `output_tokens_by_modality` (`[{modality: "image"|"text"|…, tokens}]`), `total_thought_tokens`,
  `total_cached_tokens`, `total_tokens`. Not documented: whether image tokens appear in `output_tokens_by_modality` and whether thought
  tokens are inside `total_output_tokens` (the example suggests they are separate: input + output + thought = total).
- Real spike: 2 images at 1K → dashboard showed 34 input tokens, 4011 output tokens (thinking included).

## 1. Prices and config
- `ProviderPriceSeeder` adds (same `valid_from` as the others): `['google', 'gemini-nano-banana-2.1-input', '1M tokens', '1.500000']`,
  `['google', 'gemini-nano-banana-2.1-output-text', '1M tokens', '7.500000']`, `['google', 'gemini-nano-banana-2.1-output-image',
  '1M tokens', '30.000000']`. The per-image row `gemini-nano-banana-2.1-1k` stays (immutable) but is no longer used.
- `config('pipeline.visuals')`: `image_tokens` `['1K' => 1120, '2K' => 1680, '4K' => 3780]`, `estimated_thought_tokens` 900,
  `estimated_input_tokens` 100. Sku names derived from the model (`<model>-input`, `-output-text`, `-output-image`).

## 2. Usage parsing
- `GeminiUsage` value object (`inputTokens`, `imageOutputTokens`, `textOutputTokens` (text + thought), `thoughtTokens`, `estimated`
  bool, `rawShape` list of field names present). Parse defensively from the response `usage`:
  - image tokens = `output_tokens_by_modality[modality=image]` when present; else, when the response contains exactly the image and no
    text block, `total_output_tokens`; else the configured tokens for the size.
  - text tokens = `output_tokens_by_modality[modality=text]` (0 when absent) + `total_thought_tokens`. If `total_output_tokens` is
    larger than image + text-by-modality, count the difference as text (never lose tokens; never count one token twice).
  - no `usage` at all → estimate from config, `estimated = true`.
- `GeneratedImage` carries `usage` (`GeminiUsage`). A paid unusable answer (T12b M1) and a text-only refusal also expose the usage
  when present; a refusal with `usage` reporting output/thought tokens **is** recorded (it was billed), without usage it is not (as today).

## 3. Estimate and ledger
- `CostEstimator`/`VisualProduction` estimate per image = image tokens(size) × output-image price + estimated thought tokens ×
  output-text price + estimated input × input price (bcmath, prices from `provider_prices` at the São Paulo date).
- Recording: up to three `cost_ledger` rows per generation via `CostRecorder::record` (units = tokens, unit `1M tokens`; use the
  expected base the recorder needs for token units — follow how `anthropic` token prices are handled, extend `UnitType` only if needed).
  Skip rows with 0 units. Meta/`operation` `image`. All rows + asset + step `done` in the same transaction as today.
- `meta.cost_ledger_id` becomes `meta.cost_ledger_ids` (list); "already recorded" checks that list (keep reading the old single key
  for assets created before this change). Asset meta also stores `usage` (the parsed numbers and `estimated`).

## 4. Spike
`pipeline:image-spike`: show the estimate with the breakdown (image / thinking / input); after the call, print the `usage` fields
present (`rawShape`), the parsed numbers and the real cost (computed, not recorded — the spike does not write the ledger, as today).

## Tests
Usage parsing: full shape with image+text modalities; only totals; thought separate; no usage (estimated); `total_output_tokens` larger
than the modality sum; refusal with usage (recorded) and without (not recorded); paid unusable answer uses the usage. Ledger: three rows
with the right skus and costs (e.g. 1120 image + 900 thought + 34 input = US$ 0.0336 + 0.00675 + 0.000051); zero rows skipped; old
`cost_ledger_id` assets still recognised; estimate numbers in `plan()`; seeder count and values (SeederTest).

Acceptance: `docker compose exec app ./vendor/bin/pest` with the testing DB green; Pint; Larastan. Report the real output. Do not commit.
