# T18a — Character scenes: clip bank + reference image

Phase 4 (decisions 78, 88, 95, 100, 104). **Kiro: `claude-opus-5.5`, effort `high`** (decision 103: costs/gates, new step behaviour,
uploads). Worktree `t18a` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t18a`). **Runs in parallel with T18b** (renderer
template `character_clip`) **and T18c** (Omni spike command): do not touch `renderer/**`, and do not create `app/Domain/Visuals/Gemini/GeminiVideoClient.php`
or `app/Console/Commands/ClipSpikeCommand.php` (T18c). Read the T17 code (`app/Domain/Characters/**`, `CharacterImages`, the folder import),
the visuals code (`ImageGeneration`, `GeminiImageClient`, `ImagePrompt`, `ScenePromptBuilder`, `VisualProduction`), `ScenePlanner` and
`docs/data-model.md` (`character_clips`). One migration, no packages. Tests never call real services.

## 1. Clip bank
- Migration: table `character_clips` exactly as in the data model (UUID v7, FK cascade, unique `(character_id, sha256)`).
- Service `CharacterClips`: add (mp4/mov/webm ≤ 500 MB), dedupe by sha256, codes validated against the character's expression codes,
  delete (file removed when unreferenced by assets). The app image has no FFmpeg: probe through the renderer's new `POST /probe`
  (T18b §1: `{path}` relative to the media root → `{duration_ms, frames, fps, width, height, codec, has_audio}`; 422 `invalid_media`);
  add `RendererClient::probe()` and fake it in tests. The file is staged on the `local` disk first so the renderer can read it.
- Panel: «Clipes» relation manager on reference characters: upload (several), `<video>` preview (media route, auth, Range), codes
  (multi-select of the character's codes), label, «Reutilizável» toggle, duration/size shown, delete.
- Command `pipeline:character-clips-import {folder} --character=<id> [--codes-from-name] [--force]`: imports every video file (no
  recursion, no symlinks), label from the file name; with `--codes-from-name`, codes like `E1`/`G3` found in the name become the codes
  (unknown codes → warning, ignored). Summary table + confirmation; staged then moved in one transaction (like T17).

## 2. Character scenes get a `visual` step
For a channel whose character is `reference` and `isReady()`, every `character` scene (`visual.type = character`, or
`scene.character.visible` true on a `character` visual) gets a `visual` step at «Produzir» (count, reuse and estimate in the modal like
images). Channels without a character, or with a `sprites` character, keep `narrator_card` (no step). The step resolves to one of:
1. **Bank clip** (no cost): candidates = reusable clips of the character whose `codes` contain every code of the scene's `pose`/`emotion`
   (case-insensitive; a scene with no codes matches any clip) and whose duration ≥ `slot_ms / 1.25` (`slot_ms` = the scene's planned
   length from `ScenePlanner` timing). Pick deterministically: prefer a clip not used by an adjacent scene of the same video, then the
   shortest duration that covers the slot, then the lowest id. The choice is stored on the asset (`meta.kind = clip`, `clip_id`) and is part
   of the scene's input hash; no file copy (the asset points to the clip's disk/path).
2. **Reference image** (no matching clip): Gemini image (same model/size/thinking as scenes, 16:9) with the approved **sheet and set** as
   input images (inline parts, in that order) and the prompt: "Medium shot of {character name}, exactly the same character as the first
   reference image (face, glasses, moustache, clothes, proportions), inside the setting of the second reference image. {expression/gesture
   descriptions of the scene codes}. Scene context: {section} — {on_screen_text}. Calm, deliberate, he does not speak, mouth closed.
   No text, no letters, no logos, no watermark." + channel `image_style`. Input hash includes both reference sha256s. Costs from real tokens
   (input images included), ledger, budget gate/pause, reuse, retries exactly as scene images (extend `GeminiImageClient` with optional input
   images; scene images unchanged — golden hash test).
- Panel per character scene: preview (clip `<video>` or image), «Trocar clipe» (pick any clip of the bank, even non-matching; stored as a
  manual choice that survives re-plans), «Usar imagem» (forces the image path), «Refazer imagem» (cost confirmation).

## 3. Render planning
`ScenePlanner`: a character scene with an `image` asset → `image_motion` (as `ai_image`); with a `clip` asset → template
`character_clip` with variables `clip` (copied as `media/clip.<ext>`), `clip_frames`, `clip_fps`, plus the common ones (T18b defines the
template; until it is merged the planner error «Template sem implementação no HyperFrames: character_clip» is expected and tested).
Without a step (no/ sprites character) → `narrator_card` as today.

## Tests
Clip bank (dedupe, codes validation, probe, delete), panel upload/preview/route auth, folder import (codes from name, unknown codes, rollback);
«Produzir» creates character visual steps only for ready reference characters; matching rules (codes, 1.25× rule, adjacency, determinism,
manual choice wins); reference image request (2 input images in order, prompt text, hash includes reference sha256s), cost/ledger/budget/
reuse; golden hash for a plain scene image unchanged; planner mapping (image → image_motion, clip → character_clip, none → narrator_card).

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t18a`); `pint --test`; Larastan; never `pest --parallel`. Do not commit.
Report per section, real output, deviations, and how to import the 21 Flow clips (the owner gives the folder path at merge).
