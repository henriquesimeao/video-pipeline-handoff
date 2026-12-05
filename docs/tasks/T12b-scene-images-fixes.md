# T12b — Scene images fixes from the T12 review

Phase 3. Continues T12 in worktree `t12` (branch `t12`), agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t12`.
Same allowed paths as T12. Read decision **84**. The panel/«Produzir» hooks stay for the integration task (not here).

- **H1 — single paid call per step.** Claim the step atomically: conditional update
  `status='running', started_at=now WHERE id=? AND (status='pending' OR (status='running' AND started_at < now - stale))` and proceed only
  when exactly 1 row changed; the stale threshold is derived from the queue `retry_after`. `resume()` dispatches only the steps it moved
  from `paused` to `pending`; `dispatch()` never queues a step already queued or waiting a retry (cache marker per step with TTL). Do not
  rely on `ShouldBeUnique` for safety (batches skip it).
- **M1 — paid but unreadable answers.** A 200 that cannot be decoded is retried at most once, and its cost (1 image) is recorded before the
  step fails. Same for a text-only 200 (refusal): record it only if Google bills it — not documented; do not record, but log the shape.
- **M2 — redo intent survives.** Keep the redo intent per step (cache flag, TTL 7 days, consumed on success); retry/resume after a redo
  regenerate instead of reusing the old image.
- **M3 — cost per generation.** "Already recorded" means a ledger row tied to that asset (store the ledger id in the asset `meta`), not any
  row of the step.
- **M5 — empty prompt/query** → step created as `failed` with a pt_BR message; unknown `short_key` → clear failure, not silence (L8).
- **L3 — image checks.** Response body cap (20 MB), decoded image fully validated with GD (`imagecreatefromstring`), dimensions ≤ 4096,
  aspect within 2 % of the requested one, else `invalid_response` (non-retryable after one retry, as M1).
- **L4** — honour Google's `error.details[].retryDelay` (RetryInfo) as well as `Retry-After`. **L5** — `retry()` refreshes the estimate.
  **L6** — pass `$prompt->model` to `generate()`.
- **Decision 84** — the image hash includes `channel_id`; reuse only within the channel.
- L1/L2 (reuse vs deletion race; crash after a paid call) are accepted risks: document them in the class docblocks.

Tests: every item of the review's "Missing tests", plus channel-scoped reuse.

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t12`; Pint; Larastan.
