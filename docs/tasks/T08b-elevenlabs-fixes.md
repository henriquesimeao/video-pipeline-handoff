# T08b — ElevenLabs client fixes from the T08 review

Phase 2. Continues T08 in worktree `t08` (branch `t08`, agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t08`).
Same allowed paths as T08 (`app/Domain/Audio/**`, `app/Console/Commands/**`, `config/services.php`, `config/pipeline.php`, tests).
Read decisions 56, 63 and **64**. Tests never call the real API.

## 1. Secrets (review H1)

`#[\SensitiveParameter]` on every parameter that carries the key (`fromResponse`, `safe`, constructor, anything else); better, stop
passing the key into exception factories at all. Test: `(string) $exception` and `getTraceAsString()` never contain the key, for a
401, a 429 and a connection error.

## 2. Bad audio and long narrations (review M1, M2)

- `synthesize()`: empty `audio_base64`, invalid base64 or an odd PCM byte count → `ElevenLabsServerError` code `invalid_response`.
- `Wav::concatToFile(list<string> $wavPaths, list<int> $silencesMsBefore, string $targetPath)` streaming (header with final sizes, data
  copied in chunks, constant memory); keep `concat()` for small inputs. Test a 40-min equivalent with a memory assertion
  (`memory_get_peak_usage` delta < 32 MB) using generated files.

## 3. Hash, text and tags (review M3, L7 — decision 63)

- `inputHash()` covers: scene id, **text sent** (narration + tag prefix), delivery, provider voice id, model id, settings,
  pronunciation locators, `language_code`. Not the neighbours.
- `TtsRequest` exposes `tagPrefixLength` (characters of the `"[...] "` prefix in `text`, 0 when none). `DeliveryTags::strip()` is
  removed or limited to the leading prefix — narration may contain legitimate brackets (`in [1854]`).
- `DeliveryTags::clean` also removes `\p{Cf}` and full-width/other bracket characters (`［］【】〔〕`).

## 4. Credits per model (decision 64, review L9)

- `config('pipeline.elevenlabs.models')` gets `credits_per_char` (1.0 for v3, v4, multilingual v2; 0.5 for flash v2.5 — to be
  confirmed by the spike). `TtsResult` gets `billedCredits` = ceil(characters × credits_per_char). Read the map with
  `config('pipeline.elevenlabs.models')[$id] ?? null` (model ids may contain dots — review L5).
- Spike: read the subscription before and after each model and report the real credit delta vs predicted, plus whether
  `next_character_count_reset_unix` stayed the same across calls. Print a `docker compose cp app:<path> ./spikes` line for the output
  folder (review L10).

## 5. Smaller items

- 408 (and 425) → retryable (L1).
- `language_code` only for 2-letter primary subtags; otherwise omit it (L3).
- Settings given as numeric strings are cast (`"0.5"` → 0.5); non-numeric values are dropped with a log warning (L4).
- Locator `"id:version"` splits on the first `:`; more than one `:` or empty parts → `ElevenLabsInvalidRequest` before calling (L4).

## 6. Missing tests from the review

All items of the review's "Missing tests" list (error bodies, WAV edge cases, delivery edge cases, `TtsRequest` language/locator/settings
cases, spike partial failures, no price, over-credit warning, invalid options, `--scenes` above the scene count).

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t08 app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
3. Report the final public API changes (T09/T10 depend on them).
