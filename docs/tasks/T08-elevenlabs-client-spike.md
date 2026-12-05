# T08 — ElevenLabs client, WAV, delivery tags and the model comparison command

Phase 2. Depends on Phase 1 (merged). Worktree `t08` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t08`).
**Runs in parallel with T07:** touch only `app/Domain/Audio/**`, `app/Console/Commands/**`, `config/services.php`,
`config/pipeline.php` (add keys only), `.env.example` and tests. No migrations, no models, no Filament.
Read decisions 50–53, 56, 61 in `docs/decisions.md`.

**Tests never call the real API** (`Http::preventStrayRequests()` in every test of this task). No new packages: Laravel HTTP client.

## API facts (checked 05/12/2026 — https://elevenlabs.io/docs/api-reference)

- Auth header `xi-api-key`. Base `https://api.elevenlabs.io`.
- `POST /v1/text-to-speech/{voice_id}/with-timestamps?output_format=pcm_44100` (PCM 44.1 kHz needs Pro or above).
  Body: `text`, `model_id`, `voice_settings` (`stability`, `similarity_boost`, `style`, `use_speaker_boost`, `speed`),
  `previous_text`, `next_text`, `previous_request_ids` (max 3; when sent, `previous_text` is ignored), `next_request_ids`,
  `pronunciation_dictionary_locators` (max 3: `{pronunciation_dictionary_id, version_id?}`), `seed`, `apply_text_normalization`
  (`auto`), `language_code` (ISO 639-1; omit for `eleven_multilingual_v2`).
  Response: `audio_base64`, `alignment` and `normalized_alignment` (`characters[]`, `character_start_times_seconds[]`,
  `character_end_times_seconds[]`, nullable). The request id used for stitching comes in the `request-id` response header.
- `GET /v1/user/subscription`: `character_count`, `character_limit`, `next_character_count_reset_unix`, `tier`, `status`,
  `can_extend_character_limit`, `max_credit_limit_extension` (int or `"unlimited"`).
- `GET /v1/models`: per model `model_id`, `can_do_text_to_speech`, `maximum_text_length_per_request`, `languages[]`.
- Errors: `{"detail": {type, code, message, request_id}}` (older responses may have `detail` as a string or a list).
  429 `rate_limit_exceeded` / `concurrent_limit_exceeded` / `system_busy`; 402 `insufficient_credits`; 401 auth codes;
  400/422 validation (`text_too_long`, `invalid_voice_settings`, …); 5xx.

## 1. Configuration

- `config/services.php` → `elevenlabs`: `key` (`ELEVENLABS_API_KEY`), `base_url` (default above), `timeout` (120 s).
  `.env.example`: `ELEVENLABS_API_KEY=` (empty, with a comment: set it only in `.env`).
- `config/pipeline.php` → `elevenlabs.models`: map `model_id => [max_chars, audio_tags (bool), stitching (bool), language_code (bool)]`.
  Initial values (the docs disagree; the spike confirms): `eleven_v3` 5000/true/false/true, `eleven_v4` 100000/false/true/true,
  `eleven_multilingual_v2` 10000/false/true/false, `eleven_flash_v2_5` 40000/false/true/true. Unknown model → conservative
  defaults (5000, false, false, false) and a log warning.

## 2. Client (`App\Domain\Audio\ElevenLabs`)

- `ElevenLabsClient` (autowired from the container, config read in the constructor — do not edit `app/Providers/**`, T07 does; key never logged):
  - `synthesize(TtsRequest $r): TtsResult` — calls with-timestamps; `TtsResult` has `pcm` (decoded bytes), `alignment`,
    `normalizedAlignment` (`Alignment` value objects, null-safe), `requestId` (header, nullable), `billedCharacters` (= `mb_strlen($r->text)`),
    `durationMs` (from PCM length: 16-bit mono at 44 100 Hz).
  - `subscription(): Subscription` and `models(): list<ModelInfo>`.
  - Exceptions (all extend `ElevenLabsException`, carry `status`, `code`, `requestId`, safe message — never the API key or the full text):
    `ElevenLabsRateLimited` (429, retryable), `ElevenLabsServerError` (5xx and connection errors, retryable),
    `ElevenLabsInsufficientCredits` (402), `ElevenLabsAuthFailed` (401/403), `ElevenLabsInvalidRequest` (400/404/422).
    Each has `isRetryable()`. The client itself does not retry (the job will).
- `TtsRequest::forScene(Voice $voice, string $narration, ?string $delivery, ?string $previousText, ?string $nextText, array $previousRequestIds = [])`:
  - text = narration, prefixed by delivery tags when the model has `audio_tags` (section 3);
  - `previous_request_ids` only when the model has `stitching` (keep the last 3); otherwise `previous_text`/`next_text`;
  - voice settings from `voices.settings` (only the known keys); `pronunciation_dict` → one locator
    (`"<dictionary_id>"` or `"<dictionary_id>:<version_id>"`);
  - `language_code` from `voices.language` (`en-US` → `en`) only when the model supports it;
  - throws `ElevenLabsInvalidRequest` before calling when the text exceeds the model's `max_chars`.
  - `inputHash()`: sha256 of the canonical JSON of (scene id passed in, narration, delivery, provider voice id, model id, settings)
    — **not** the neighbours (decision 56). Put the scene id in the factory signature.
- `Wav::fromPcm16Mono(string $pcm, int $sampleRate = 44100): string` and `Wav::durationMs(string $wav): int`, plus
  `Wav::concat(list<string> $wavs, list<int> $silencesMsBefore)` (same format only; inserts silence — used for the full narration).

## 3. Delivery as audio tags (decision 52)

`DeliveryTags::apply(string $narration, ?string $delivery, bool $modelSupportsTags): string` — when supported and delivery is not
empty: prefix `[<delivery>] ` (strip `[`, `]`, control chars, collapse spaces, max 200 chars). `DeliveryTags::strip(string $text)`
removes any `[...]` tag — captions and duration use the plain narration (T10). Tests with the example's deliveries.

## 4. Model comparison command (decision 50)

`php artisan pipeline:voice-spike {voice : UUID of a voice} {--models=eleven_v3,eleven_v4,eleven_multilingual_v2} {--scenes=3}
{--script=docs/contracts/examples/elevator.v1.json} {--force}`
- Prints the models from `GET /v1/models` with their limits (and flags requested models missing there), the subscription
  (used/limit/reset in São Paulo time), the total characters it will spend and the estimated cost (`provider_prices` sku
  `tts-pro-credit`, read-only query); asks for confirmation unless `--force`; refuses when the key is missing.
- For each model, generates the first N scenes in order with that model's continuity strategy, saves
  `storage/app/spikes/voice/<YYYYmmdd-His>/<model>/<scene_id>.wav` + `full.wav` (concat with 300/700 ms pauses), and a
  `report.md` (per model: chars, audio seconds, wall time, request ids, alignment present yes/no, alignment char count = text
  length?, errors). One failing model does not stop the others.
- Does not write `cost_ledger` (the table arrives in T07); the spend shows in the subscription.
- Tests with `Http::fake` (sequence per model), `Storage::fake`: files and report written; confirmation declined → no request;
  missing key → error; 429 on one model → reported, next model runs.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t08 app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
3. Report: public API of the client (T09/T10 use it), the alignment value object, and how to run the spike.
