# T17 — Reference characters (sheet + set + portraits + bible)

Phase 1 extension (decision 100). Worktree `t17` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t17`). **Runs in parallel
with T15** (thumbnail: touches `Video`, `VideoProduction`, visuals, render, the video page): do not edit those. Read decisions 6, 26, 29, 44,
78, 100, `docs/data-model.md` (`characters`, `character_images`), `app/Models/Character.php`, `app/Filament/Resources/Characters/**`,
`app/Domain/Scripts/ScriptImporter.php` (pose warning ~line 865), `ScriptRevisionDetails.php`, `database/seeders/DemoSeeder.php`.
The real example lives in the main checkout at `docs/personagem/` (untracked; not in your worktree): `biblia-cogwick.md`,
`cogwick-folha-APROVADA.png`, `cogwick-folha-1.png` (same bytes as APROVADA), `cogwick-folha-2.png`, `cogwick-oficina-APROVADA.png`,
`cogwick-oficina-1.png` (same bytes), `cogwick-oficina-2.png`, `cogwick-retrato-1x1.png` (768×768), `cogwick-retrato-16x9.jpg`
(1376×768); the others are 1376×768 PNG. Tests use small generated fixtures (GD), never that folder. No packages; one migration.

## 1. Data
- Migration: `characters.kind` enum `sprites|reference` default `sprites` (existing rows stay `sprites`); `characters.expressions` json
  null; `characters.prompt_suffix` text null; table `character_images` exactly as in `docs/data-model.md` (UUID v7, FK cascade, unique
  `(character_id, sha256)`, index `(character_id, role, approved)`).
- Enums `CharacterKind`, `CharacterImageRole` (pt_BR labels: Folha de personagem, Cenário, Retrato 1:1, Retrato 16:9). Model
  `CharacterImage` (`character()`, `url` never exposes disk paths). `Character::images()`, `approvedImage(role)`, `isReady(): bool`
  (sprites: as today; reference: approved sheet + approved set), `expressionCodes(): list<string>`.
- `expressions` shape `[{code, description}]`: `code` `^[A-Z][0-9]{1,2}$` unique, description 1–300 chars.
- Rules (domain service `CharacterImages`, used by the panel and the command): add image (png/jpeg/webp, ≤ 20 MB, read width/height/mime
  with GD/`getimagesize`, sha256; same sha256 already in the character → return the existing row, no duplicate file) stored at
  `characters/<character_id>/<role>-<ulid>.<ext>` on disk `local`; `approve(image)` un-approves the other image of that role in one
  transaction; delete image removes the file (refuse deleting the approved sheet/set of a reference character used by a channel, pt_BR).
- Soft-deleting a character keeps its images (decision 29); force delete is not offered.

## 2. Import rules (contract unchanged)
- `ScriptImporter`: for a `reference` character, `scenes[].character.pose` and `.emotion` are checked against `expressionCodes()`
  (case-insensitive); unknown → the same kind of **warning** as today's pose warning, listing the codes. `sprites` unchanged.
- A channel whose character is `reference` but not `isReady()` → import warning «O personagem {name} não tem folha e cenário aprovados».
- `ScriptRevisionDetails` shows codes with their descriptions for reference characters.

## 3. Panel (Characters resource)
- Form: «Tipo» (radio, pt_BR labels; changing it after images exist asks for confirmation; fields of the other kind are kept, hidden).
  Sprites: as today. Reference: «Bíblia» (markdown textarea + «Carregar .md» file upload that fills it), «Expressões e gestos»
  (repeater code + description), «Final padrão dos prompts» (textarea, English hint).
- Images (reference): a relation manager or section per role with upload (several per role), thumbnails (media route for character
  images, auth), «Aprovar» (marks it, un-marks the other), «Excluir», label edit; badge «Aprovada»; the list shows width×height.
- View page: bible rendered as markdown (safe: `Str::markdown` with `html_input => 'strip'`, `allow_unsafe_links => false`), approved
  sheet and set large, portraits, other options in a collapsed «Opções não aprovadas».
- Characters table: «Tipo» column and a «Pronto» badge (`isReady()`).
- Channel form: choosing a reference character that is not ready shows a hint (does not block).

## 4. Command `pipeline:character-import {folder} {--name=} {--character=} {--force}`
- Reads one folder (absolute or relative to the app base path; must exist; no recursion; ignores dot files). Classifies by filename
  (case-insensitive, accents ignored): `folha|sheet|turnaround` → sheet; `oficina|cenario|set|scenario` → set; `retrato.*1x1|portrait.*1x1`
  → portrait_square; `retrato.*16x9|portrait.*16x9` → portrait_wide; `aprovad|approved` in the name → approved. `biblia*.md|bible*.md` →
  bible. Labels from the name (`cogwick-folha-2` → «folha 2»). Unrecognised files listed and skipped.
- Same bytes as another file (sha256) → one image; approved if any of the duplicates is approved.
- Exactly one approved per role is required for sheet and set (none or two → error, nothing written). Portraits without «aprovad» in the
  name: when there is a single file for that role it is approved.
- Expressions: parsed from the bible table rows `| E1 | … |` / `| G1 | … |` (code column then description); none found → empty, warning.
  `prompt_suffix`: the first fenced code block under a heading containing «Final padrão» or «prompt suffix»; absent → null.
- `--name` creates a new `reference` character (refuse if a non-deleted one has that name unless `--character=<id>` targets an existing
  one to add images/update the bible). Shows a summary table (role, file, size, approved, duplicate-of) and asks for confirmation unless
  `--force`. All in one transaction; files written first to a temp prefix and moved, removed on failure.

## Tests
Migration/kind default; image rules (dimensions, sha256 dedupe, approve un-approves, delete refused, files on disk); `isReady`; importer
warnings (codes case-insensitive, unknown code, character not ready, sprites unchanged); panel: create reference character, upload,
approve, markdown view escapes HTML, table badges, media route auth/404; command with a generated fixture folder mirroring the Cogwick
names (APROVADA + duplicate `-1`, `-2` alternative, portraits, bible with E/G table and a «Final padrão» block): roles, approvals, dedupe,
labels, expressions, suffix, errors (two approved sheets, no set, missing folder, name taken), `--character` update, rollback leaves no
files. DemoSeeder untouched (sprites).

Acceptance: pest green (`-e DB_DATABASE=video_pipeline_testing_t17`); `pint --test`; Larastan. Do not commit. Report per section, real
output, deviations, and the exact command the orchestrator runs to import `docs/personagem/` in the main checkout.
