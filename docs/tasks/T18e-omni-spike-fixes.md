# T18e — T18c review fixes (Omni clip spike)

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list of fixes on a spike command, no production path). Same worktree
`t18c` (uncommitted T18c changes there), test DB `video_pipeline_testing_t18c`, same file limits as T18c.

- **M1** Paid but unusable answers (bad base64, video over the cap, file `FAILED`, empty download, refusal) carry the parsed `VideoUsage`
  on the exception; the command prints «Custo provável (cobrado, sem clipe utilizável): US$ …» and writes `response.json` (without media)
  for every failure after an HTTP 2xx. `request_timeout` prints the estimate as «pode ter sido cobrado».
- **M2** The `uri` download retries 3× (poll interval, honouring `Retry-After`) on 429/5xx/connection errors; the final failure carries the
  `fileId` and the command prints it with a `curl -H "x-goog-api-key: $GEMINI_API_KEY" …` hint (placeholder, never the value).
- **L1** Check `Content-Length` against the caps before reading the body; the download streams to a temp file (`sink`) and checks its size.
- **L2** Download the exact URI when it is `https` on the configured Gemini host; otherwise keep the id-only path.
- **L3** One deadline (`omni_timeout_seconds`) shared by polling and download; fix the config comment.
- **L4** Spike folder `spikes/clips/<Ymd-His>-<ulid8>/`.
- **Synchronous check**: an interaction answering `in_progress`/`queued` without a video → clear pt_BR error saying it may have been
  billed and that background generation is not supported by the spike (no polling with `store: false`).

Tests: the reviewer's list (paid-unusable through the command with tokens/cost/`response.json`; download 503→200, connection failure, final
failure printing the file id; non-MP4 bytes warning; caps on inline and download; polling connection error then timeout; `request_timeout`
and `in_progress` through the command; `VideoUsage` edge cases incl. refusal with only `total_output_tokens`; Omni price in force at
2026-12-06 03:00 UTC and not at 02:00 UTC).

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report per item with real output.
