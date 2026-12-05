# T08c — Sample rate option for the voice spike (free plan)

Phase 2. Small. Worktree `t08c` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t08c`). Touch only
`app/Domain/Audio/**`, `app/Console/Commands/VoiceSpikeCommand.php` and tests. **T09 runs in parallel** and uses `synthesize()` and
`TtsResult`: keep every existing signature working (new parameters optional, defaults = today's behaviour). Read decision **66**.

The owner's account is on the free plan: `pcm_44100` needs Pro. The spike must run at 24 kHz to compare models; production keeps 44.1 kHz.

1. `ElevenLabsClient::synthesize(TtsRequest $r, int $sampleRate = 44_100)`: allowed 16 000, 22 050, 24 000, 44 100 (else
   `InvalidArgumentException`); `output_format=pcm_<rate>`. `TtsResult` gets `int $sampleRate = 44_100` as the **last** constructor
   argument and `durationMs` uses it (keep `SAMPLE_RATE` as the production default).
2. Spike: `--sample-rate=44100` option (same allowed values). WAVs are written at that rate. Before asking for confirmation, when the
   subscription tier is `free` (or not `pro`/higher) and the rate is 44 100, print a pt_BR warning that 44,1 kHz needs Pro and suggest
   `--sample-rate=24000`. The report shows the rate used, and when the tier is `free`, a line saying the free plan does not allow
   commercial use (production needs a paid plan).
3. Tests (Http::fake): 24 000 requested → query has `output_format=pcm_24000`, WAV header 24 000 Hz, duration right; invalid rate →
   error before any request; warning shown for free + 44 100; existing callers unchanged.

Acceptance: pest green with `-e DB_DATABASE=video_pipeline_testing_t08c`; Pint clean; Larastan no errors.
