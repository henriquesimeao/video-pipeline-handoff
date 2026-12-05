# T10b — Captions fixes from the T10 review

Phase 2. Continues T10 in worktree `t10` (branch `t10`, agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t10`).
Same allowed paths as T10 (`app/Domain/Captions/**`, `app/Jobs/Captions/**`, tests). T09 runs in parallel.

## 1. Safe file replacement (review M1, M2)

- Write each run into its own folder `videos/<video_id>/captions/<ulid>/` (`captions.srt`, `captions.vtt`, `words.json`); check every
  `put()` result (the `local` disk does not throw) and the written size; any failure throws before the DB swap and removes that run's
  folder. Then, in one transaction, create the new caption assets and delete the old rows; after commit, delete the old run folders
  that no asset references. Old assets stay consistent with their checksums whenever a run fails.
- Tests: `put()` returning false (fake disk/adapter), failure after the first write, failure in the transaction → step not `done`,
  previous assets and files intact and matching their checksums.

## 2. Queueing (review M3, L6, L7)

- `uniqueFor = 600`; `timeout` below the Redis `retry_after` (e.g. 60 s); a rebuild dispatched while one runs must not be lost
  (re-dispatch on release exhaustion or longer release window) and a stale run must never mark the step `done` after a newer run
  started (compare a run token stored in the step before writing `done`). Tests for both.

## 3. Timing edges (review L2, L3, L4, L5)

- Empty `alignment` (no characters) falls back to `normalized_alignment` before the proportional spread.
- Approximate path: the last narration character maps to the last timed character of its range.
- Negative times (and times beyond `duration_ms`) are clamped, not rejected; only non-finite values invalidate the file.
- No zero-length cues: give the last cue at least the minimum duration when there is room, otherwise drop a cue with no duration and
  merge its text into the previous cue.

## 4. Text (review L1, L8, L9)

- Exact mapping compares ignoring whitespace differences (match the non-whitespace characters in order); a multi-code-point alignment
  item (e.g. `👋🏽`) still maps exactly. Skip the tag prefix on that path too.
- SRT: replace `-->` in text with `→`; no other escaping.
- Line length counted with `grapheme_strlen` (intl is installed).

## 5. Tests from the review

All items of the review's "Missing tests" (multibyte tag + narration exact path, whitespace variants, alignment variants, cue edges,
SRT/VTT special characters, job failures and queueing, and a 40-minute fixture — ~6 000 words, 200 scenes — through
`VideoCaptions::build` in < 3 s and < 64 MB).

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t10`; Pint clean; Larastan no errors.
