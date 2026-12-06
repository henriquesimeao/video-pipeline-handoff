# T15c — Character in the thumbnail art

**Kiro: `claude-sonnet-5.5`, effort `high`** (decision 103: small change reusing the T18a reference-image path). Worktree `t15c`
(agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t15c`), from `main`. Read decisions 99, 104, 105, `app/Domain/Thumbnails/**`
(`ThumbnailScript::prompt()`, `ThumbnailArtGenerator`), `app/Domain/Visuals/CharacterPromptBuilder.php` (`references`, `ImageReference`),
`ImagePrompt`, `ReferenceImageFitter`. PHP only, no migration, no packages.

- When the video's channel has a `reference` character that `isReady()`, `ThumbnailScript::prompt()` returns an `ImagePrompt` with
  `references` = approved `sheet`, approved `portrait_wide` (only if present), approved `set` — in that order, same `ImageReference`
  construction and downscale rule as character scenes (reuse the code, don't copy it) — and the text:
  "{concept}. YouTube thumbnail background art about \"{title}\" featuring {character name}, exactly the same character as the reference
  images (face, glasses, moustache, clothes, proportions), large in the right third of the frame, expressive face readable at small size,
  inside the setting of the last reference image. Keep the left half calm and uncluttered for a headline. Bold composition, strong
  contrast. No text, no letters, no labels, no logos, no watermark" + channel `image_style`. No `prompt_suffix` (decision 105).
- No ready reference character (none, sprites, or not ready): the prompt and hash are **byte-identical** to today (golden test with the
  current value on `main`).
- Hash includes the reference sha256s (and downscale parameters) through `ImagePrompt` as for character scenes; reuse across videos keeps
  working when nothing changed; a new approved sheet/set/portrait changes the hash.
- Estimate includes the input images (`estimated_input_image_tokens` per reference); the ledger uses the real usage.
- «Produzir» modal: the thumbnail line says «com o personagem {name}» when references are used.

Tests: references and their order (with and without portrait), prompt text, golden hash without character unchanged, hash changes when an
approved image changes, estimate with input images, sprites/not-ready character → old prompt, modal wording.

Acceptance: pest green; `pint --test`; Larastan; never `pest --parallel`. Do not commit. Short report with real output.
