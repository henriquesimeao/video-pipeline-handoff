# T09b — Audio production fixes from the T09 review + captions wiring

Phase 2. Continues T09 in worktree `t09` (branch `t09`, already merged with `main`, so T10 captions code is here), agent
`laravel-dev-worktree`, test DB `video_pipeline_testing_t09`. Touch `app/Domain/Audio/**`, `app/Jobs/Audio/**`, `app/Domain/Captions/**`
(section normalisation only), `app/Events/**`, `app/Listeners/**`, `app/Providers/**` (event wiring only), `app/Filament/**` (audio/video
pages only), `app/Http/**` (media route only), tests. No migrations. Note: branches `t12`/`t13` are based on `t09`; keep public APIs stable.

## High

- **H1 — section.** Normalise a missing/null `section` to `''` in `ScriptScenes::fromPayload`, write `''` in the alignment file, and
  make `SceneAlignmentFile` accept null as `''` (old files). Audio and captions apply the same pause rule.
- **H2 — wiring.** Listener for `VideoAudioCompleted` → `BuildCaptions::dispatch($videoId)` (after commit). End-to-end test with the
  fake API: «Produzir» → all scenes → narration → event → `BuildCaptions` → three caption assets; every alignment file is accepted by
  `SceneAlignmentFile::fromJson`; `videos.duration_ms === CaptionTimeline::totalDurationMs(...)`; also with a scene without `section`
  and one with `""`.
- **H3 — chains never stop.** In a chain, any final failure of a scene (unexpected exception, timeout, tries exhausted) marks that step
  `failed` and lets the chain continue (do not `fail()` the job; for timeouts use `failOnTimeout` false + a `failed()` that marks the step
  and dispatches the remaining pending steps of the chain). Test: unexpected exception on s004 → s005… still run.

## Medium

- **M1** — a redelivered job that finds its step `running` but not stale must `release()` until it is stale (then take over), never end
  silently. Stale threshold > `retry_after` (240 s) — derive it from config.
- **M2** — subscription read inside the quota lock with a short HTTP timeout (10 s; separate from the 120 s synthesis timeout); lock TTL
  above the worst case of the critical section; job `timeout` ≥ sum of its waits or the waits reduced so they fit. Document the budget.
- **M3** — action «Retomar» on a paused video: re-checks both gates now and resumes without writing an approval when they pass; with
  `resetsAt` null it explains that the plan has no cycle date.
- **M4** — approvals serialised (`Cache::lock` per video for budget, per provider for quota) and re-checked inside the lock: a second
  submit writes nothing and shows "já aprovado".
- **M5** — «Tentar de novo» after a failed «Refazer áudio» must generate again (keep the force intent, e.g. a cache flag per step consumed
  on success, TTL 7 days); and «done without ledger row of its own generation» must record the cost. Tests.
- **M6** — panel never blocks on ElevenLabs: one subscription read per request (memoised), 5 s timeout for panel reads, failures cached
  60 s, «indisponível» shown. Test that an outage makes a bounded number of HTTP calls per page.

## Low

- **L1** — `resume()`/`dispatch()` only queue steps that are `pending` and not already queued or waiting a retry (track a "queued at"
  marker in cache per step); never two chains for the same video.
- **L2** — do not rely on `ShouldBeUnique` for safety (keep the in-flight guard); `redo()`/`retry()` must report honestly when a job is
  already queued instead of saying «na fila» after a dropped dispatch.
- **L3** — completion errors are not blamed on a `done` scene: catch them in completion, log, and surface them on the video (a
  notification-friendly message in the video page, e.g. a failed `captions`-independent marker such as the `audio` steps summary); a
  missing file at completion is shown, not only logged.
- **L6** — «Produzir» is disabled with a clear tooltip when the subscription tier cannot produce `pcm_44100` (free and below Pro —
  same tier list as the spike), decision 66.
- **L7** — double clicks: «Produzir» guarded by a lock per revision (second click → notification, no second video); redo/retry
  exceptions become notifications, never a 500.
- **L8** — WAV header and `meta.sample_rate` use `$result->sampleRate`. **L9** — fix the `BuildCaptions` docblock (`retry_after` 240 s).
- L4 and L5 are accepted risks: document them in the class docblocks (crash after a paid call may pay again; voice/model are read live).

## Tests

Everything listed in the review's "Missing tests", plus the H2 end-to-end test above.

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t09`; Pint; Larastan.
