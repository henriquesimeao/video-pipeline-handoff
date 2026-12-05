# T09 — Audio production per scene: «Produzir», jobs, gates, video page, approvals

Phase 2. Depends on T07 and T08 (merged). Worktree `t09` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t09`).
**Runs in parallel with T10:** do not touch `app/Domain/Captions/**` nor create a captions job; T10 owns captions.
Read decisions 49–63 and the T07/T08 code (`app/Domain/Costs/**`, `app/Domain/Audio/**`, models `Video`, `PipelineStep`, `Asset`).
**Tests never call the real API** (`Http::preventStrayRequests()`). No new packages.

## 1. File layout and formats (shared contract with T10 — do not change)

- Disk `local`. Scene audio is content-addressed: `audio/<input_hash>/<ulid>.wav` (WAV PCM 16-bit mono 44.1 kHz) and, next to it,
  `audio/<input_hash>/<ulid>.alignment.json`. A video's full narration: `videos/<video_id>/narration.wav`.
- Alignment file (UTF-8 JSON), exactly:
  ```json
  {"version": 1, "scene_id": "s001", "section": "Hook", "narration": "plain narration", "text_sent": "[curious] plain narration",
   "tag_prefix_length": 10, "duration_ms": 4210, "request_id": "abc",
   "alignment": {"characters": [], "character_start_times_seconds": [], "character_end_times_seconds": []},
   "normalized_alignment": null}
  ```
- Assets per video and scene: one `audio` asset and one `alignment` asset (`scene_key` = scene id, `input_hash`, `checksum` sha256 of
  the file, `meta`: audio → `duration_ms`, `sample_rate`, `request_id`, `billed_characters`, `billed_credits`, `model_id`, `reused_from_asset_id` (nullable);
  alignment → `has_alignment`). The narration is an `audio` asset with `scene_key` null.
- **Pause rule** (decision 55; T10 uses the same): before scene *i* > 0, `pause_section_change_ms` when its `section` differs from
  scene *i−1*'s, else `pause_between_scenes_ms` (`Channel::audioStyle()`). `videos.duration_ms` = sum of scene durations + pauses.

## 1b. Price in credits (decision 64)

`ProviderPriceSeeder` adds `['elevenlabs', 'tts-credit', '1k credits', '0.165000']` (same valid_from). The old `tts-pro-credit` row stays
(immutable, unused). The voice spike switches to `tts-credit` and T07's `CostEstimator`/`UnitType` (drop its own unit parsing).

## 2. «Produzir» (decision 49)

Header action on the script view page for the **selected revision**:
- Disabled (with tooltip) when: the channel or its voice is soft-deleted; `ElevenLabsClient::hasApiKey()` is false; the voice's
  `provider_voice_id` is `demo-voice-id`.
- Confirmation modal: scenes, characters to send (text with tags), scenes that will be reused (hash hit), estimated cost
  (`CostEstimator`, `elevenlabs` / `tts-credit`, credits = chars × `credits_per_char`), channel budget, ElevenLabs credits (used/limit/reset in São Paulo time,
  "indisponível" when the call fails), and a warning when another video of this revision is still `producing`/`paused_budget`.
- On confirm (in a transaction): `Video` (kind from the script format, `renderer` = payload `renderer` ?? channel `default_renderer`,
  status `producing`); one `audio` step per scene (`scene_key`, `estimated_cost_usd` = estimate for that scene, 0 when reused) and one
  `captions` step (no estimate). Then dispatch production (section 3) and redirect to the video page.

## 3. Orchestration

`App\Domain\Audio\AudioProduction` (service) + jobs in `app/Jobs/Audio/**`, queue `audio`:
- **Reuse (decisions 56, 63):** for each scene compute `TtsRequest::forScene(...)->inputHash()`; when an `audio` asset with that hash
  exists and its file is on disk, create this video's `audio` + `alignment` assets pointing to the same files
  (`reused_from_asset_id`), no API call, no cost, step `done`.
- **Strategy:** model with `stitching` → scenes run as a `Bus::chain` in order, passing the request ids of the previous ≤ 3 scenes whose
  audio was generated less than 2 h ago (decision 63); otherwise `Bus::batch` in parallel. `previous_text`/`next_text` always.
- **`GenerateSceneAudio` job** (unique per step id, `tries` 5, backoff 10/30/60/120 s, retry only `isRetryable()` exceptions;
  release on 429 respecting a `Retry-After` header when present):
  1. Skip if step already `done`. Budget gate: `VideoBudget::checkStep($step, $estimate)` (T07b; the step is counted once). Not allowed → step `paused`, video `paused_budget`, `error` = pt_BR reason; stop (other jobs pause the same way).
  2. Quota gate, serialised per provider with `Cache::lock('quota:elevenlabs')` around check + marking the step `running`:
     subscription (cached 30 s) → `ProviderQuota` → `QuotaGate::check($quota, $credits + predicted credits of other `running` audio
     steps)`. `resetsAt` null → treat as no approvals possible (pause asks to check the plan). Not allowed → same pause, quota reason.
  3. Step `running`, `attempts`+1, `started_at`. Call `ElevenLabsClient::synthesize()`. Write WAV + alignment file, assets,
     `CostRecorder::record('elevenlabs', 'tts-credit', 'tts', billedCredits, channel, video, step, expectedBase: 'credits')` (decision 64). Files first, then
     **assets + ledger row + step `done` in one DB transaction** (a step is counted once: estimate or cost). If recording fails after
     the paid call (e.g. `MissingPriceException`), keep the files and assets, mark the step `failed` with the error.
  4. Non-retryable error or retries exhausted → step `failed` with a pt_BR message (never the key); video stays `producing`.
- **Completion:** when every `audio` step of the video is `done` (check under a lock so it runs once): build `narration.wav`
  (`Wav::concat` with the pause rule), set `videos.duration_ms`, and dispatch the event `App\Events\VideoAudioCompleted` (`$video`).
  T10 listens to it (wired at merge). Do not change the video status here.
- Horizon: supervisor for queue `audio` with `maxProcesses` 3 (local) and job `timeout` 180 s (HTTP timeout is 120 s); `default` unchanged.
- Steps are **never deleted and recreated** (FKs from assets, ledger and approvals pin them): redo = reset status.
- Drop `previous_request_ids` older than 2 h before building the request (decision 63).
- `narration.wav` with `Wav::concatToFile()` (streaming; a 40-min narration does not fit in memory).

## 4. Video page (Filament, group «Produção»)

- **Videos resource** (read-only list): script title, kind, status badge, renderer, duration (m:ss), real cost vs estimate, created at.
  Filters: status, channel.
- **View page:** header with status, budget (`spent / projected / limit`, source channel or approval), credits; steps table per scene:
  scene, status, attempts, estimated vs real cost, duration, reused yes/no, error, `<audio controls>` player; full narration player.
- **Audio streaming route** (`/admin/media/assets/{asset}` or similar): panel auth required, `response()->file()` (supports Range),
  only assets of type audio, 404 when missing. Never expose disk paths.
- **Actions:**
  - «Aprovar novo teto» (visible when the budget gate fails): limit field prefilled with the projected total rounded up to the cent,
    note; `VideoBudget::approve()`, then resume (paused steps → `pending`, re-dispatch, video `producing`).
  - «Liberar créditos extras» (visible when the quota gate fails): extra credits ≥ shortfall; `QuotaGate::approve()`, then resume this
    video (other paused videos show the same action).
  - «Refazer áudio» per scene: confirmation with cost; forces a new generation (no reuse), new files, old assets of that scene for this
    video are replaced (rows deleted, files kept while referenced by other assets); then completion runs again (new narration + event).
  - «Tentar de novo» on a failed step.
- **Dashboard widget «Créditos ElevenLabs»:** used/limit, reset (São Paulo), extra approved this cycle, ElevenLabs cost this month from
  `cost_ledger`. Cached 5 min; "indisponível" on error.
- **Channel form:** section «Áudio» with the three `style.audio` fields (two pauses in ms 0–5000, «Queimar legendas no vídeo longo»),
  saved inside `style` without losing the other keys; the style JSON editor keeps working.
- **Voice form:** `model_id` as a select of `config('pipeline.elevenlabs.models')` keys plus the current value.

## 5. Tests

Reuse hit (no HTTP); parallel batch vs chain by model; request ids older than 2 h dropped; budget pause → approve → resume;
quota pause → approve → resume; 429 then success (cost recorded once); non-retryable 422 → failed; completion runs once with
concurrent last jobs (event dispatched once, narration duration = sum + pauses); «Refazer áudio» replaces assets and re-runs
completion; streaming route requires auth and returns Range responses; «Produzir» disabled cases and modal numbers; Channel/Voice form
fields; ledger rows reference the price in force (São Paulo date).

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t09 app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
3. Report: how to produce the example from the panel, and anything T10 or the merge must wire.
