# T17b — T17 review fixes (reference characters)

Same worktree `t17` (uncommitted T17 changes are there), test DB `video_pipeline_testing_t17`, same file limits as T17.

- **M1** `characters.bible` → `mediumText` inside T17's migration (`2026_12_05_600000_add_reference_characters.php`, not merged yet, edit
  it; `down()` reverts to `text`). Keep the 512 KB «Carregar .md» limit and add the same byte cap (512 KB) to the textarea and to the command
  (pt_BR error, nothing written).
- **M2** Panel uploads up to 20 MB: publish `config/livewire.php` with only what is needed (`temporary_file_upload.rules` =
  `['required', 'file', 'max:20480']`), keep everything else at defaults.
- **M3** Command: after staging each file, re-inspect the staged copy and compare sha256/width/height/mime with the plan; mismatch →
  «O arquivo {file} mudou durante a importação; rode de novo.», rollback.
- **L1** `--character`: a file whose bytes already exist in the character under another role → error naming both roles, nothing written.
- **L2** Panel upload of bytes that exist under another role → notification «já está no personagem como {role}».
- **L3** Delete guard counts soft-deleted channels too (`withTrashed`), message unchanged.
- **L4** Docblock in the migration's `down()` about the sprite columns staying nullable.
- **L6** Filename rules: role patterns match on the normalised name as substrings (`retrato1x1`, `retrato-1x1`, `portrait_16x9` all work);
  `nao-aprovad|não-aprovad|not-approved|unapproved` are **not** approved. Keep the rest of T17's behaviour (`--character` may omit an
  already-approved role; `--name` xor `--character`).
- **L7** Report lists the stable warning codes added (`unknown_emotion`, `character_not_ready`).

Tests: everything above, plus rollback with `--character` failing after `approve()` (old approvals, bible and images unchanged, new files
removed); failure at commit; media route returns 404 for a stored MIME outside the list and still serves images of a soft-deleted
character; command ignores subfolders and symlinks (pin the behaviour: skipped and listed).

Acceptance: pest green; `pint --test`; Larastan. Do not commit. Short report per item with real output.
