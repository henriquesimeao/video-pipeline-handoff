# T18g — T18b review fixes (renderer `/probe` + `character_clip`)

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list, no High item). Same worktree `t18b` (uncommitted T18b changes
there), same file limits as T18b. Every command under ~8 minutes.

- **M1** `-format_whitelist mov,mp4,m4a,3gp,3g2,mj2,matroska,webm` before `-i` in the probe, the frame count and the fit; check the probed
  `format_name` against the list (422 `invalid_media`). Test: `#EXTM3U` file named `.mp4` refused by `/probe` and by the render.
- **M2** Measure and report `du` of `work/` (fitted clip and HyperFrames extract cache apart) for 9 s and 30 s clip scenes; re-check free
  space after the fit with an estimate (frames × bytes per extracted frame); document both in the README.
- **L1** Keep the probed stream `index`; use `-map 0:<index>` / `-select_streams <index>` everywhere (skip `attached_pic`).
- **L2** Count with `-count_packets` (`nb_read_packets`), fall back to `-count_frames` only when missing.
- **L3** `scale=iw*sar:ih` before the cover scale; `in_color_matrix=auto:out_color_matrix=bt709:out_range=tv`.
- **L4** The service builds the fit plan from the request's `clip_frames`/`clip_fps` (already checked against the probe) so service and pages
  always agree; boundary tests at rate 0.8 and 1.0 with 29.97 and 23.976 fps.
- **L5** Submit-time probes take a `PROBE_CONCURRENCY` slot.
- **L6** Accept and document the `/probe` check-then-use race (token-protected, metadata only).
- **L7** Add the symlink case to the integration test (or fix its title).
- **Hash for Laravel**: `/health` adds `clip_fit` = sha256 of `lib/clip.mjs` + `remotion/src/clip-fit.js` (content). README: paths are
  relative to the Laravel `local` disk root; `clip_frames` must be a JSON integer and `clip_fps` a JSON number; apply the 1.25× rule with
  `clip_frames / clip_fps`.

Tests: the reviewer's list (playlist refused; attached_pic first; work-folder size report; Remotion leaves `media/` untouched with link count
back to 1; `/snapshots` fit failure → 500 and clean staging; shutdown/cancel during the fit → interrupted, ffmpeg group killed, `work/`
removed; fit eating the timeout → render fails as timeout; `clip_fps` as string → 422; boundary parity).

Acceptance: build OK; `node --test` green 3 runs in a row (paste the summaries); integration files green (in pieces). Do not commit.
Short report per item with real output.
