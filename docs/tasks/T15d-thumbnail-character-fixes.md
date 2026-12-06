# T15d — T15c review fixes

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: closed list, no High item). Same worktree `t15c` (uncommitted T15c changes
there), test DB `video_pipeline_testing_t15c`, PHP only.

- **M1 request size**: with 3 references (thumbnail) the inline images can exceed Gemini's ~20 MB request limit (each image is only
  downscaled above `max_reference_image_bytes`). In `ImageGeneration::inputImages()` (shared path, scenes and thumbnail): when the sum of
  the raw reference sizes exceeds `pipeline.visuals.max_reference_total_bytes` (new config, default 12 MB = 12582912), downscale **every**
  reference with the existing `ReferenceImageFitter` rule (JPEG, longest side 1536, q90), not only the big ones. If it still exceeds the
  budget after that, fail before calling Gemini with a clear pt_BR error naming the images. Add the total budget to
  `ReferenceImageFitter::parameters()` so it is part of the input hash; this changes the hash of scenes/thumbnails **with** references
  only (scenes and thumbnails without references keep their golden hashes — assert both).
- **Generic character traits**: the thumbnail prompt must not name Cogwick's features. Replace "(face, glasses, moustache, clothes,
  proportions)" with "(face, hair, clothes, colours, proportions)".

Tests: 3 references totalling > 12 MB each under 7 MB → all three sent downscaled; total under budget → unchanged bytes; still over after
downscale → pt_BR failure without an HTTP call; thumbnail sheet > `max_reference_image_bytes` → downscaled JPEG in the request; hash with
references changes with the new parameter, hashes without references unchanged; prompt wording.

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report with real output.
