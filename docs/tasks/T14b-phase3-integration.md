# T14b — Phase 3 integration: «Produzir» starts images and music, approvals for every step, SEO, cleanup

Phase 3. Worktree `t14b` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t14b`). Read decisions 49, 59–64, 69, 72, 74,
80–84 and the code of T09/T09b (audio, video page, approvals), T12/T12b (`app/Domain/Visuals/**`), T13/T13b (`app/Domain/Music/**`,
`app/Domain/Seo/**`). **Runs in parallel with T12c** (which changes Gemini cost recording inside `app/Domain/Visuals/**`) and T14a
(renderer only): do **not** edit `app/Domain/Visuals/**`, `app/Jobs/Visuals/**`, `renderer/**`; only call the Visuals public API
(`VisualProduction::plan/start/redo/retry/resume/blockers`, `VisualScriptException`). Everything else in `app/**`, `config/**`,
`resources/**`, `tests/**` may change. No new packages, no migration unless unavoidable (then propose it in the report first).

## 1. «Produzir» (decision 49, extended)
- Before creating anything: `VisualProduction::plan()` (catch `VisualScriptException` → disabled/notification with its pt_BR message,
  nothing created) and the blockers of every part (`ElevenLabsClient::hasApiKey`, `VisualProduction::blockers()` e.g. missing
  `GEMINI_API_KEY`, the voice checks of T09).
- Modal: per part (áudio, imagens, trilha) the count, reused items and estimate, plus the total against the channel budget; credits
  section counts TTS + music credits; script without `music` → "sem trilha" (decision 83).
- On confirm, in one transaction: the video + audio/captions steps (as today) + `seo` step + music step (`MusicProduction::start`)
  + visual steps (`VisualProduction::start`), then dispatch. Order so that an exception leaves nothing half-created.

## 2. Gates and approvals for every step type (reviews T12 M4, T13 H1/H2)
- Quota (ElevenLabs credits): the in-flight credits used by the audio gate also count `MusicGenerator::runningCredits()`, and the
  music gate counts the audio ones (both directions); `quotaNeed()`/`isPausedFor()` consider the `music` step.
- Lock `quota:elevenlabs`: align music with audio (T09b M2): short subscription timeout (10 s) inside the lock, lock 30 s, wait 20 s;
  keep each job's worst-case time budget below its timeout and document it as T09b did.
- «Aprovar novo teto», «Liberar créditos extras» and «Retomar»: visible when any `audio`, `visual` or `music` step is paused for that
  reason; resume re-queues every paused step through its own service (`AudioProduction`, `VisualProduction::resume`,
  `MusicProduction`), with the same re-check of the gates.
- Audio `SceneAudioGenerator::completeOwnPair`: decide "cost already recorded" by the asset's own `meta.cost_ledger_id` (as T12b M3
  did for images), not by any ledger row of the step.

## 3. Video page
- Steps table shows every step type (audio, visual, music, captions, seo) with status, attempts, estimate vs real cost, error.
- Per `visual` step: image preview (extend the media route to serve `visual` assets as images, auth required, never disk paths),
  «Refazer imagem» (confirmation with cost; `redo()` returning `false` → notification "já está na fila") and «Tentar de novo».
- Music: `<audio>` player for the `music` asset, «Refazer trilha» and «Tentar de novo».
- SEO: a section showing `videos.seo` (title, description with chapters, tags) and its `warnings` via `SeoWarning::message()`, with an
  «Editar SEO» form (`VideoSeo::edit()`; character counters for title/description/tags as YouTube counts them).

## 4. Events and cleanup
- `VideoAudioCompleted` also dispatches `BuildSeo` (listener, after commit), next to the captions listener.
- Remove «Queimar legendas no vídeo longo» from the channel form and `burnCaptionsLong`/`style.audio.burn_captions_long` from the code
  (decision 82); existing `style` JSON keeps working (the key is ignored).
- `config/horizon.php`: fix the `supervisor-audio` comment/timeout to the T09b values; `VoiceSpikeCommand` uses
  `Subscription::PCM_44100_TIERS` instead of its own list.

## Tests
«Produzir» creates all step types and dispatches them; unknown short / missing Gemini key disables it with nothing created; modal totals;
quota counted both ways (audio running + music, music running + audio); approvals and «Retomar» resume paused visual and music steps;
`completeOwnPair` by asset ledger id; image preview route (auth, only image assets, 404 when missing); redo/retry notifications;
SEO edit form saves via `VideoSeo::edit()` and shows warnings; `BuildSeo` dispatched after `VideoAudioCompleted`; burn option gone.

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t14b`; Pint; Larastan. Do not commit. Report changes per section,
real output, deviations, and anything T14c must know.
