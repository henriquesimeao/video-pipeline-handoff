# T10 — Captions: word timings, SRT and VTT

Phase 2. Depends on T07 and T08 (merged). Worktree `t10` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t10`).
**Runs in parallel with T09:** touch only `app/Domain/Captions/**`, `app/Jobs/Captions/**` and tests. Do not touch Filament, the audio
jobs, `config/**` or event wiring (T09 creates `App\Events\VideoAudioCompleted`; the listener is wired at merge).
Read decisions 52, 54, 55 and section 1 of `docs/tasks/T09-audio-production.md` (file layout, alignment JSON, pause rule — the shared
contract). No new packages.

## 1. Reading alignments

`SceneAlignmentFile::fromJson(string $json)` for the format in T09 §1 (`version` 1; reject anything else with a clear exception).
Use `alignment` (characters of the text actually sent, so numbers stay as written), falling back to `normalized_alignment`; when both are
null, distribute the words of `narration` over `duration_ms` proportionally to their length and flag `estimated: true`.

## 2. Words

`WordTimings::fromScene(SceneAlignmentFile $scene): list<Word>` (`text`, `startMs`, `endMs`, scene-relative):
- walk `text_sent` characters with their times, skipping the first `tag_prefix_length` characters (the audio tag prefix, decision 52).
  Never strip other brackets: narration may contain legitimate ones (`in [1854]`);
- a word is a maximal run of non-whitespace characters; punctuation stays attached (`elevator,`); start = first char start, end = last
  char end (ms, rounded); zero-length or inverted times are clamped (end ≥ start, monotonic within the scene);
- the concatenated words (single spaces) must equal `narration` normalised for whitespace — assert it in tests.

## 3. Timeline

`CaptionTimeline::build(list<SceneAlignmentFile> $scenesInOrder, ChannelAudioStyle $style): list<Word>` with absolute times, using the
pause rule of T09 §1 (scene offset = previous scenes' `duration_ms` + pauses). Words carry `sceneId`.

## 4. Cues and files

- `CueBuilder` groups words into cues: max 42 characters per line, max 2 lines, max 7 s, min 0.8 s (extend into the following gap only,
  never overlapping the next cue); break after `. ! ? …`, prefer breaking after `, ; :` when a line is over 32 characters; break on a
  silence ≥ 500 ms; never across scenes. Lines are balanced (split near the middle on a space).
- `SrtWriter` (`HH:MM:SS,mmm`, 1-based index, blank line between cues, `\n` line endings) and `VttWriter` (`WEBVTT` header,
  `HH:MM:SS.mmm`).
- `words.json`: `{"version":1,"language":"en-US","words":[{"scene_id":"s001","text":"Ever","start_ms":0,"end_ms":180}, …]}` — the data
  for burned-in captions (decision 54).

## 5. Job

`App\Jobs\Captions\BuildCaptions` (`$videoId`, queue `default`, unique per video):
- loads the video's `alignment` assets with `scene_key` (one per scene; the newest when several), orders them by the scene order of the
  revision payload; fails clearly when a scene has no alignment;
- writes `videos/<video_id>/captions/captions.srt`, `captions.vtt`, `words.json` on disk `local`; replaces the video's previous
  `caption` assets (rows and files) with three new ones (`meta`: `format` srt|vtt|words, `language` = channel language, `cues`/`words`
  count, `estimated` when any scene was estimated);
- marks the video's `captions` step `running` → `done` (or `failed` with a pt_BR message); idempotent (running twice gives the same files).

## 6. Tests

Unit: tag prefix skipped and legitimate brackets kept; punctuation; numbers kept as written; fallback distribution; clamping; long sentence split into ≤ 2 lines of ≤ 42
chars; 7 s cap; silence break; no cue across scenes; pause rule offsets (300/700 ms); exact SRT and VTT output for a small fixture.
Feature (Storage::fake, factories): job creates the three assets and files, replaces old ones, marks the step, fails on a missing scene.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t10 app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
3. Report the public API and how the merge should wire `VideoAudioCompleted` → `BuildCaptions`.
