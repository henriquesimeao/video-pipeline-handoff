# T13b — Music and SEO fixes from the T13 review

Phase 3. Continues T13 in worktree `t13` (branch `t13`), agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t13`.
Same allowed paths as T13, plus `config/queue.php` and `config/horizon.php` (music connection/supervisor only). Read decisions 83, 84.
H1/H2 of the review (audio gate counting music; approvals/resume for music) are done in the integration task, not here.

## SEO

- **M1 — never touch owner text.** Store the last generated block in `videos.seo.chapters_block`. On refresh, replace only an exact
  match of that block; when it is not found verbatim (owner changed it), leave the description alone and set
  `seo.warnings[] = "chapters_out_of_date"`. When new audio yields < 3 chapters, remove only the exact stored block.
- **M2 — no duplicate blocks.** If the payload description already has a chapter list (a line starting `0:00` or `00:00` followed by ≥ 2
  more timestamp lines), do not append ours; set `seo.warnings[] = "description_has_chapters"`. Recognise `00:00` as well as `0:00`.
- **M3 — YouTube limits (decision 83: never truncate).** Compute and store `seo.warnings[]` for: description > 5 000 **bytes** (UTF-8),
  title > 100 characters, tags total > 500 characters (YouTube counting: tags with spaces count +2 for quotes, plus commas),
  `<` or `>` in title or description. The step is still `done`; warnings are for the panel and the upload step.

## Music

- **M4 — real audio only.** Accept the body only if it starts with an MP3 signature (`ID3` or frame sync `\xFF[\xE0-\xFF]`) and is
  ≥ 10 KB; otherwise `invalid_response`, **not retried**, cost recorded (conservative: the call may have been billed), step `failed`.
- **L1 — timeout.** Separate `pipeline.music.timeout` (default 300 s). Run music on its own queue `music` on a redis connection
  `redis-long` (`retry_after` 660) with a Horizon supervisor `supervisor-music` (1 process, timeout 600). Stale threshold derived from it.
- **L4** — reuse verifies the file checksum (sha256 = `assets.checksum`); mismatch → no reuse.
- **L5** — in-flight credits use the credits stored for the running step (estimate), not the current config.
- **L3** — `BuildSeo` before the audio is complete releases itself (or is not dispatched) instead of writing a `failed_jobs` row.
- L2 (two videos of a channel starting together both pay) is an accepted risk: document it.

## Tests

Every item of the review's "Missing tests" that belongs to T13 (music responses, retries/timeouts, `replaceChapters` adversarial cases,
existing chapters in the payload, limits, null section in the middle, > 1 h from real audio, `ChapterBuilder` edge cases, `BuildSeo`
overlap and failure, duplicate `GenerateMusic`).

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t13`; Pint; Larastan.
