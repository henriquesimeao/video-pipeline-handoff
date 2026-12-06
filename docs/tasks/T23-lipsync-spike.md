# T23 — Spike: local lip-sync (Rhubarb + mouth layers × MuseTalk native)

Phase 4 (decisions 87, 95, 100, 104, 108, 109). A spike: **nothing enters the template catalog, `ScenePlanner`, steps, migrations or
the panel**. Two parts:
- **Part A (Kiro)** — Rhubarb in the renderer image, a spike command that builds Cogwick's mouth set with Gemini, and a HyperFrames
  composition that swaps mouths on Rhubarb's cues. **Kiro: `claude-opus-5.5`, effort `high`** (decision 103: native library built into
  the image, frame-exact timing, paid API cost). Worktree **`t23ls`** (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t23ls`;
  `t23a`/`t23b` are other tasks' worktrees, T24a/T24b), from `main`. Touch only: `docker/renderer/Dockerfile` (new build stage + copy), `renderer/spikes/lipsync/**`,
  `app/Console/Commands/MouthSpikeCommand.php`, `app/Console/Commands/LipsyncInputCommand.php`, their tests, `.gitignore`. Allowed:
  `docker compose build renderer`, `docker compose run --rm --no-deps renderer …`, `docker compose run --rm --no-deps app …`; every command
  under ~8 minutes. **T24b also changes the renderer image and `compose.yaml`** (T22 is merged): start T23 after T24b is merged.
  **Decision 111**: the renderer has no internet and reaches no other service at runtime. Rhubarb is fetched and built at image build time; `run.mjs`
  only reads and writes the media volume. Do not change the renderer's networks or limits. **Shared image tag**: the compose project
  name is fixed, so `docker compose build renderer` in the worktree overwrites `video-pipeline-renderer:dev`, which main uses. After the
  spike, run `docker compose build renderer` from main before main's renderer is recreated.
  The agent **never calls Gemini for real** (tests fake it); the paid run is done by Claude after the owner approves.
- **Part B (Claude, on the Mac host, outside Docker)** — MuseTalk 1.5 on the example clips (a still clip of the A2 base frame and one Omni clip). The Kiro agents only run `docker compose`, so they
  cannot do this part. Starts only after the owner approves the host install (see Prerequisites).

## Prerequisites (owner)
1. **Host install for Part B**: Homebrew `ffmpeg` — **approved and installed** (06/12/2026, ffmpeg 9.1). Also **approved** (06/12/2026): a Python 3.12
   venv made with `uv` (the host has Python 3.15, too new for the ML wheels) with MuseTalk and its weights, all under
   `~/video-pipeline-spikes/musetalk/` (outside the repository, nothing committed); OpenCV (`opencv-python`) goes in the same venv for the grid alignment.
2. **No Flow clips** (owner, 06/12/2026): the example clips are created by the system. (a) **Still clip**: the A2 `base.jpg` (the approved portrait) turned into
   a video on the host with FFmpeg (slow zoom/drift, no cost). (b) **One Omni clip**: Claude runs the existing `pipeline:clip-spike`
   (T18c) with Cogwick, refs `sheet,set`, `--duration=8 --resolution=720p --aspect=16:9`, ~US$ 0.56, prompt: medium close-up, front-facing,
   centred, calm small head movements and blinking, **mouth closed, not speaking**, workshop set (+ the character's prompt suffix). Any
   sound Omni adds is discarded. Output `spikes/clips/<timestamp>/clip.mp4` on the `local` disk. Spike total ~US$ 0.68 (grid + this clip), ~US$ 1.01 if the edits fallback is needed.
3. **Test audio**: two scenes of the elevator demo (Demo Channel, voice of the channel, en-US, test mode 24 kHz): one short (5–8 s) and
   one long (20–30 s). Claude picks them and tells the owner which.

## Part A
### A1. Rhubarb in the renderer image
New stage `rhubarb` in `docker/renderer/Dockerfile`: builds **Rhubarb Lip Sync v1.14.0** from the source tarball of the official
release (sha256 pinned in the Dockerfile; cmake + boost from Debian). The runtime image is `node:22-bookworm-slim`, so build on
**`debian:bookworm-slim`** (same glibc). The 05/12 test built on trixie, and that binary would not run on bookworm. If bookworm's toolchain
fails, link statically and say so. Copy the binary and its `res/` (PocketSphinx models) to `/opt/rhubarb/`, with the LICENSE (MIT).
Nothing in `server.mjs` uses it. Check: `docker compose run --rm --no-deps renderer /opt/rhubarb/rhubarb --version`.

### A2. Inputs and mouth set (Laravel, spike commands, no ledger row)
- `pipeline:lipsync-input {video} {scene_id}`: copies the scene's narration WAV and its narration text (without audio tags) to
  `spikes/lipsync/input/<scene_id>/{audio.wav,dialog.txt}` on the `local` disk (the renderer reads it under `MEDIA_ROOT`). Prints
  duration and sample rate.
- `pipeline:mouth-spike {--character=} {--base=} {--generate-base} {--mode=grid|edits} {--boxes-only=} {--force}`: builds one mouth set in `spikes/lipsync/mouths/<timestamp>/`:
  1. **Base** (`base.jpg`, 16:9): by default the character's **approved `portrait_wide`** (owner, 06/12/2026: Cogwick's is front-facing,
     centred, mouth closed, plain teal background, 1376×768), copied with no call, so the face is exactly the approved one. With
     `--base=<path on the local disk>` another image is used; with `--generate-base`, Gemini makes one (approved sheet and set as input
     images: medium close-up, front-facing, head still, relaxed closed mouth, in the set, no text). No approved `portrait_wide` and no
     option → clear error. The moustache covers the upper lip: the mouth prompts must keep it and show the mouth below it.
  2. **Mouths A–H + eyes closed, `--mode=grid` (default; owner, 06/12/2026: one paid call)**: **one** Gemini call, size **4K**, with
     **only the base as input image**, asking for a 3×3 grid of the same image (equal cells, no gutters, no borders, no labels), identical
     except: row 1 mouths A, B, C; row 2 D, E, F; row 3 G, H, eyes closed (mouth X). Saves `grid.jpg` and cuts it into 9 equal cells with
     GD, scaled to the base size: `cell-A.jpg` … `cell-H.jpg`, `cell-blink.jpg`. The cells are **not** used directly: the faces in a grid
     shift a little, so Claude aligns them to the base on the host (Part B tooling, OpenCV) and writes `mouth-*.jpg`/`blink.jpg`, then
     runs `--boxes-only=<folder>` (no call) for steps 4–5. ~US$ 0.12.
  3. **`--mode=edits`** (fallback, used only if the grid cells do not align): one 1K edit per shape and one for the eyes, base only as
     input image: "Return the same image unchanged in every pixel except the mouth, which now shows: {shape}" → `mouth-A.jpg` …
     `mouth-H.jpg`, `blink.jpg`. ~US$ 0.33.
     Shapes (Rhubarb), for both modes: A closed, lips pressed (P B M); B slightly open, teeth together (K S T EE); C open (EH AE); D wide
     open (AA); E slightly rounded (AO ER); F puckered (UW OW W); G upper teeth on lower lip (F V); H tongue behind upper teeth, open (L).
     X = the base itself. The moustache stays unchanged; the mouth shows below it.
  4. **Boxes**: for each variant, the bounding box of the pixel difference to the base (threshold configurable, padded 15%). Union for
     the mouths → `mouth_box`; blink → `eye_box`. **Drift**: mean absolute difference outside the box per variant. If it is above the
     threshold, Gemini moved the whole image and the patch approach fails for that variant: print it.
  5. `manifest.json`: files, boxes, drift per variant, prompts, tokens and real cost per call (from `usage`, else estimated and labelled
     so), elapsed time.
  Shows the estimate per mode (grid ~US$ 0.12; edits ~US$ 0.33; +~US$ 0.04 with `--generate-base`) and asks for confirmation unless `--force`. Missing key, unknown character, no approved
  sheet/set → clear error, nothing sent. Records **no** `cost_ledger` row (like `pipeline:clip-spike`).

### A3. Composition `renderer/spikes/lipsync/talking_rhubarb/` (HyperFrames, 1920×1080, 30 fps, duration = audio + 1 s)
- Layers: `base.jpg` full frame (cover); the **mouth patch** = the crop of `mouth-<shape>.jpg` at `mouth_box`, placed at the same spot,
  with feathered edges (CSS radial mask); the **eye patch** (`blink.jpg` at `eye_box`) shown for 4 frames every 3–5 s (seeded PRNG, never
  during a D/C shape).
- Mouth cues from Rhubarb's JSON (`mouthCues[{start,end,value}]`), shape at a frame = the cue covering `t`, pure function of the seek time
  (no timers). Idle motion on the **whole group** (base + patches together, so the mouth stays aligned): breathing scale 1.000 ↔ 1.006
  and a slow drift, both sines of `t`.
- `renderer/spikes/lipsync/run.mjs <scene_id> <mouth-set> [--recognizer=pocketSphinx|phonetic]`: runs
  `rhubarb -f json --extendedShapes GHX -r <recognizer> --dialogFile dialog.txt audio.wav` (times it), stages the composition like the
  T21 runner (`_shared`, GSAP vendor), lints, renders with `renderArgs()` from `lib/args.mjs` (same arguments as scenes), then **muxes the
  scene WAV** with FFmpeg so the owner can judge sync. Writes `spikes/lipsync/out/<scene>-rhubarb-<recognizer>.mp4` + `.json` (Rhubarb
  s per audio second, render s per video second, peak RSS like T21) + `.framemd5`; `compare` like T21 (two renders frame-identical).
- Run both recognizers: `pocketSphinx` (English only, uses the dialog) and `phonetic` (any language, needed for pt-BR channels).

### Tests (Part A)
Commands: approved `portrait_wide` used as base with no call (default), `--generate-base` request (sheet then set), grid request (4K, base
only, one call) and the 9-cell cut on a fixture grid, edits mode (base only, 9 calls), `--boxes-only` makes no call, prompts per shape, estimate and confirmation, decline → nothing sent,
`--base` and the default skip the base call, missing portrait → error, box and drift maths on fixture images (known diff rectangle, whole-image shift flagged), no ledger row, files
written, input command copies WAV and strips audio tags. Renderer: `node --test` still green; the composition lints clean.

## Part B (Claude, host)
1. Setup under `~/video-pipeline-spikes/musetalk/`: `uv venv --python 3.12`. **First** try the MLX port (`mlx-community/MuseTalk-1.5-*`,
   follow its model card). If it has no runnable inference, use the official repository (`TMElyralab/MuseTalk`, v1.5) with PyTorch on
   `mps`. Weights only from the official Hugging Face repos. Record the commit, versions, sha256 of the weights and the license of every
   component (MuseTalk, whisper, DWPose, face parsing, VAE).
2. **Grid alignment** (before Part A's render): `renderer/spikes/lipsync/align_cells.py` (OpenCV in the same venv), run by Claude. Per
   cell: feature match (ORB/SIFT) on the face **outside the mouth** (eyes, glasses, nose, moustache, ears) against `base.jpg`, similarity
   transform (scale, rotation, shift; refined with ECC), warp to the base, write `mouth-<shape>.jpg`/`blink.jpg`, and report per cell the
   residual error and inliers. A cell above the residual limit fails; if any mouth cell fails, run `--mode=edits` for the whole set.
3. Inputs (copied out of the media volume with `docker compose cp`): the same two scene WAVs; base videos = (a) the still clip of
   `base.jpg` (same frame as Part A, fair comparison) and (b) the Omni clip, ping-pong looped with FFmpeg to the audio length (head
   movement); the 720p result is scaled to 1080p for the side-by-side, and the report says so.
4. Measure: wall time per video second, peak memory, frames where the face was not detected, output resolution and sharpness of the mouth
   area in 1080p, artifacts (glasses, moustache, teeth), sync by eye. Mux the WAV in the same way.
5. Nothing leaves the machine except the weight downloads.

## Report and comparison
- `renderer/spikes/lipsync/README.md` (Part A by the agent; Claude appends Part B): a table per scene and method with s per video second,
  cost (one-time / per video), frame-identical yes/no, failures, plus what a production version would need (mouth set per character
  stored where; 9:16 for Shorts; scenes longer than a clip).
- `spikes/lipsync/out/compare-<scene>.mp4` (gitignored): Rhubarb pocketSphinx | Rhubarb phonetic | MuseTalk on the still | MuseTalk on the Omni clip, side by side, with the audio.
  The owner watches and decides (next decision).

Acceptance (Part A): `rhubarb --version` in the image; pest green (`-e DB_DATABASE=video_pipeline_testing_t23ls`); `pint --test`; Larastan;
never `pest --parallel`; composition lints clean; with the fixture mouth set in `renderer/spikes/lipsync/fixtures/` (flat coloured patches,
no Gemini), a render exists, has audio, and two renders are frame-identical. Do not commit. Report real output and deviations.
