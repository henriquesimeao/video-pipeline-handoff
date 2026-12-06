# T24h — pilot output budget (first real run was cut at max_tokens)

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: small closed change). Runs in the **main checkout** (agent `laravel-dev`, no
worktree; nothing else is running). PHP only. Every command under ~8 minutes; never `pest --parallel`.

First real run (06/12/2026): call 1 used 6 073 input + **32 000 output** tokens and stopped at `max_tokens` (Opus 5.5 thinks before
answering; at effort `high` the thinking used the whole budget and no page was written). Owner decision: effort `medium`, 64 000.

- `config/pipeline.php` `animation`: `effort` ← `env('ANIMATION_EFFORT', 'medium')` (allowed: low, medium, high, xhigh — invalid value →
  pt_BR error before any call), `max_tokens` ← `env('ANIMATION_MAX_TOKENS', 64000)` (1 000–128 000), `estimated_output_tokens` ←
  `env('ANIMATION_ESTIMATED_OUTPUT_TOKENS', 24000)`. Add the three to `.env.example` with a comment.
- A correction after a `max_tokens`/context-window cut does **not** resend the same request: the correction prompt says the previous answer
  ran out of output before the page was complete, asks it to think briefly and write the complete page directly, at most 25 KB, simpler
  scene if needed. Bump `PROMPT_VERSION` to `animation-pilot.4`, refresh the golden file.
- The command's header line prints effort and max tokens (already prints effort) and the ceiling per call (max_tokens × output price +
  input), next to the estimate.

Tests: env overrides and validation; correction prompt after a cut differs from the generic one and contains the instruction; ceiling shown.

Acceptance: pest green; `pint --test`; Larastan; no real API call. Do not commit. Short report with real output.
