# T18f — T18a review fixes (character scenes)

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list, no High item). Same worktree `t18a` (uncommitted T18a changes
there), test DB `video_pipeline_testing_t18a`, same file limits as T18a.

- **M1** Character no longer ready after «Produzir» (soft-deleted, sheet/set un-approved, channel switched character): a character-scene
  step never falls into the plain-image path. It ends `done` with no asset and the note «Personagem do canal indisponível: a cena usa o
  cartão do narrador» (the planner already falls back to `narrator_card`), so the render is not blocked. `stepsWaitingForAudio()` is decided
  from the step rows + payload, not from readiness.
- **M2** On `VideoAudioCompleted`, recompute the choices: a `done` non-manual step whose clip no longer passes `CharacterClipChooser::matches()`
  with the new slot, or whose new choice is a clip while the old one was an image, is reset to `pending` and dispatched. Never reset in a way
  that spends money (image → image stays). Refresh `meta.slot_ms` when the choice is unchanged. A manual clip shorter than `slot / 1.25`
  shows a warning on the page.
- **M3** `attachClip` re-reads the clip with `lockForUpdate()` inside its transaction and re-chooses (or fails clearly) when it is gone;
  `CharacterClips::delete()` locks the row, deletes it and checks references in one transaction, and removes the file after commit.
- **L1** Adjacency uses the stored non-manual clips of `done` neighbours as fixed choices.
- **L2** `useImage()` checks the queued marker first and returns false before writing anything.
- **L3** Only «Usar imagem» and «Trocar clipe» are manual; «Refazer imagem» keeps the automatic mode. Add «Voltar à escolha automática»
  (clears `meta.manual`, re-resolves; cost confirmation when it would generate an image).
- **L4** Scene without valid codes: prefer clips with no codes (neutral); record the fallback in the asset meta.
- **L5** Modal labels predicted clips «estimado; pode virar imagem (~US$ x)» and `blockers()` counts the image path (missing Gemini key).
- **L6** Panel `MAX_UPLOAD_MB = 60`; per-upload staging folder; a scheduled cleanup removes staging folders older than 1 day.
- **L7** Reference images above `pipeline.visuals.max_reference_image_bytes` (default 7 MB) are sent as a downscaled JPEG (longest side
  1536, q90) — the input hash keeps the original sha256 plus the downscale parameters.
- **L9** `dispatchFailed` skips steps waiting for audio.
- **L10** Decision: the character's `prompt_suffix` is **not** appended to still images (it is written for video clips: sound, camera
  movement); it is used only for clips (T18c/T18d). Leave a code comment pointing to this.
- **L11** Clip choice for a long (16:9) video requires a landscape clip (`width/height ≥ 1.5`); portrait clips are only for Shorts.

Tests: the reviewer's list (M1 pending and failed steps, not stuck; M2 slot growth → re-resolve, manual kept with warning; M3 delete between
choice and attach; dispatch failure of `QueueCharacterVisuals` → stuck → «Retomar»; `retry()` on a waiting step; reference-image ledger from
real usage different from the estimate; `chooseClip` refused during render/queued; `useImage` when queued; media route 404 for an `.mp4`
visual without `meta.kind = clip`; slot missing → clip of any length is not accepted for long videos) plus L4, L6, L7, L11.

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report per item with real output.
