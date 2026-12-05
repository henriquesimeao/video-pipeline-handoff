# T14e — Templates and `/assemblies`: review fixes

Worktree `t14a` (branch `t14a`, agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t14a`). Same allowed paths as T14a
(`docker/renderer/**`, `renderer/**`, `compose.yaml` renderer service). No PHP. Read decisions 55, 68, 75, 90 and the T14a README.

## High
- **H1 frame alignment.** Measure real template renders at `4.21` s and `127/30` s and record the frame counts in the README.
  Document the T14c rule: cumulative boundaries `F_i = round(cum_start_ms_i × fps / 1000)`, scene `i` has `n_i = F_{i+1} − F_i`
  frames, `data-duration` = `n_i / fps` written with enough decimals (allow 6 in `formatSeconds`, or what the measurement needs) so
  HyperFrames renders exactly `n_i` frames. Add optional `frames` per scene to `/assemblies` (`scenes: [{path, frames}]` or a parallel
  `scene_frames` array — keep plain strings accepted) and fail with `frame_mismatch` when a scene file's frame count differs, and
  when the intermediate video's frame count differs from the sum. **Templates read the length from the root `data-duration`**
  (L8; `duration_s` becomes a fallback only).

## Medium
- **M1** re-check control characters on every resolved path written to the concat list; `-protocol_whitelist file` on every input;
  require ffprobe `format_name` to contain `mp4` for scenes.
- **M2** probe narration and music in `validate()` (submit) and at job start: audio stream present, music ≥ 1 s, loop plan valid.
- **M3** fail with `narration_longer_than_video` when narration > video + 2 frames; report `narration_ms` and `padded_ms`.
- **M4 fades (decision 90):** document for T14c that the cut sits in the middle of each pause: scene *i* covers
  `[start_i − p_before/2, end_i + p_after/2]` (first scene starts at 0, last ends at narration end + its trailing pause if any),
  `fade_out_ms`/next `fade_in_ms` ≤ p/2 each (150 ms for 300 ms pauses, 350 ms for 700 ms). Add a `fade_color` variable, default =
  `color_background` (no more dip to `#000`).
- **M5** music level relative to the narration: measure the music's integrated loudness and apply
  `gain = narrationLufs + music_gain_db − musicLufs` (document: `music_gain_db` is relative to the narration, default −18 in the
  gaps, decision 68); keep ducking `reduction_db` on top. Test the under-speech reduction within 12–24 dB and the gap level within
  ±3 dB of the target.
- **M6** parse loudnorm `Normalization Type` and report it; `warnings[]` when |I − target| > 1 LU or peak > `true_peak`
  (job still `done`, warnings visible to T14c).

## Low
L1 one output tail per stream; L2 no `+faststart` on the intermediate; L3 bt709 colour tags (`-colorspace bt709 -color_primaries
bt709 -color_trc bt709 -color_range tv`); L4 refuse scenes whose fps differs from `request.fps`; L5 spare loop copy or `apad` before
`atrim`; L6 build one loop unit in the work dir and `-stream_loop -1` instead of N inputs; L7 failed final probe → job `failed`;
L9 frame time from the root fps (no hardcoded 1/30); L10 note in README (probing cost at submit); L11 `output` must be under
`renders/`.

## Missing tests (add all from the review)
Fractional-length template renders with frame counts; ~50-scene assembly with fractional lengths (frames sum = video, narration ends
where expected); `/assemblies` over real HyperFrames scene MP4s; music longer than video; real assembly without music; music
> 1000 loops and < 1 s refused at submit; narration longer → fails, shorter → padded and reported; ducking range 12–24 dB; symlink
with `\n` in the target name refused; symlink at `output` refused; scene symlink into `renders/.service` refused via `/assemblies`;
step deadline → failed + work folder removed; loudnorm/ebur128 parsers with progress lines mixed; normalization type + warnings.

Acceptance: `docker compose build renderer`; `node --test` 10 runs green; integration green; paste measured frame counts, the
50-scene assembly result and loudness/ducking numbers. Do not commit. Report the final contract changes for T14c.
