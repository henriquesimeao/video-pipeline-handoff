# T13 — Background music (ElevenLabs Music) and SEO with chapters

Phase 3. Worktree `t13` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t13`). Read decisions 56, 59–64, 69, 74, 80, 81.
**Runs in parallel with T11 and T12.** Touch only `app/Domain/Music/**`, `app/Domain/Seo/**`, `app/Jobs/Music/**`, `app/Jobs/Seo/**`,
`app/Models/Video.php` (cast only), `database/migrations/**` (one new migration), `database/seeders/ProviderPriceSeeder.php`,
`config/pipeline.php` (add a `music` key only), tests. Use the existing `ElevenLabsClient` config and `ElevenLabsException::fromResponse`
but put the music call in a new class (do not edit `ElevenLabsClient`). No Filament (the panel edit form comes at merge). No new packages.

## API facts (checked 05/12/2026 — https://elevenlabs.io/docs/api-reference/music/compose)

- `POST https://api.elevenlabs.io/v1/music?output_format=mp3_48000_192`, header `xi-api-key`, JSON body: `prompt`, `music_length_ms`
  (3 000–600 000), `model_id` (`music_v2_5`; `music_v1` is deprecated on 31/01/2027 and is still the default — always send it),
  `force_instrumental` (true), `seed` (optional). Response 200 = the audio file bytes (not JSON); errors as in T08 (422 `detail[]`).
- Credits: about 900 per minute (pricing FAQ); API music only on paid plans.

## 1. Music

- `config/pipeline.php` `music`: `model_id` `music_v2_5`, `length_ms` 150 000, `credits_per_minute` 900, `output_format` `mp3_48000_192`.
- `MusicPromptBuilder::for(array $payloadMusic, Channel $channel): string` — from `music.mood` + `music.energy` (low/medium/high →
  tempo words) + `style.music.prompt_suffix` (default "instrumental background music for a narrated YouTube explainer, unobtrusive,
  no vocals, seamless loopable ending").
- `ElevenLabsMusicClient::compose(string $prompt, int $lengthMs): ComposedMusic` (bytes, mime, request id).
- `MusicProduction::start(Video $video)`: one `music` step (no scene), estimate = credits(length) at sku `music-credit`; reuse by
  `input_hash` (prompt, model, length, format) **across videos of the same channel**; job `GenerateMusic` (queue `audio`): budget gate
  `checkStep`, quota gate exactly like the audio job (same `Cache::lock('quota:elevenlabs')`, same `QuotaGate`), call, write
  `music/<hash>/<ulid>.mp3`, asset `music` (meta: prompt, model, length_ms, format) + ledger
  (`CostRecorder::record('elevenlabs', 'music-credit', 'music', $credits, …, expectedBase: 'credits')`) + step `done` in one transaction.
  The loop/crossfade and ducking happen in the mix (T14), not here.
- `ProviderPriceSeeder`: `['elevenlabs', 'music-credit', '1k credits', '0.165000']`.

## 2. SEO (decisions 69, 81)

- Migration: `videos.seo` json nullable (after `youtube_video_id`); `Video` cast `array`.
- `ChapterBuilder::build(list<array{title:string,start_ms:int}>): list<Chapter>` — YouTube rules: first chapter at 0:00, at least 3
  chapters, each ≥ 10 s; titles from the payload `section`; merge consecutive scenes of the same section; drop/merge chapters shorter
  than 10 s into the previous one; if fewer than 3 remain → no chapters. Timestamps `m:ss` (or `h:mm:ss` from 1 h).
- Section starts come from the scene offsets of the audio: use `App\Domain\Captions\CaptionTimeline::offsets()` with the payload scenes
  and the scenes' `alignment` assets (same pause rule), or the audio assets' `duration_ms` — whichever T09/T10 code already exposes;
  do not duplicate the pause rule.
- `SeoBuilder::forVideo(Video $video): array` → `{title, description, tags}` from the payload `seo` (keep it as written), description +
  "\n\n" + chapters block (when any). Job `BuildSeo` (queue `default`, unique per video) writes `videos.seo` and marks the `seo` step
  `done`; idempotent; never overwrites a `seo` the owner edited (keep a `seo.edited_at` marker — when present, only the chapters block is
  refreshed inside the description).

## Tests

Prompt building; reuse across videos of the same channel (no HTTP); quota pause shared with audio; credits/ledger; binary response saved;
422 error; chapters (rules above, 1 h formatting, merges); SEO idempotency and owner edits preserved.

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t13`; Pint; Larastan. Report the public API and the merge hooks
(music starts at «Produzir»; SEO runs after `VideoAudioCompleted`).
