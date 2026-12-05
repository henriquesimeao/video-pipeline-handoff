# T03b — Catalog fixes from the T03 review (decision 44 and soft-deleted relations)

Phase 1. Depends on T03. **Runs in parallel with T04b and T05** in its own worktree (agent `laravel-dev-worktree`,
test database `video_pipeline_testing_t03b`). Touch only `app/Filament/Resources/{Channels,Voices,Characters,Templates,ProviderPrices}/**`,
`app/Filament/{Forms,Actions,Support}/**`, `app/Rules/**`, `app/Models/ProviderPrice.php` and tests. Do not touch `app/Domain/Scripts/**`
(T04b) nor create script/import pages (T05).

## 1. Decision 44 — channel with a soft-deleted voice or character (review H1, H2)

Today the trashed voice/character is missing from the select, the field looks empty, and saving fails with the generic
"O voz selecionado é inválido". Required behaviour:
- The **current record's** trashed voice/character appears in its select, labelled with `TrashedLabel` ("Nome (excluído)"); other trashed
  items never appear.
- Saving with that trashed item still selected fails with a clear pt_BR message on the field:
  "A voz deste canal foi excluída — restaure-a em Vozes ou escolha outra voz." / "O personagem deste canal foi excluído — restaure-o em
  Personagens, escolha outro ou selecione «Sem personagem»."
- A hint/helper on the field shows the state before submitting.
- The clear message must be the one shown (not the generic `in` message) — also fixes **L4** for the taken-voice case: the specific
  "voz já usada" message must win over the generic one.

## 2. Lists show soft-deleted relations (review M1, L2)

- Channels table: voice and character columns include trashed ones, labelled "(excluído)" (same approach as `VoicesTable`).
- Characters table: channels count/list include soft-deleted channels, labelled.

## 3. Template whose channel was soft-deleted (review L1)

Same pattern as section 1: the current trashed channel appears labelled; saving keeps failing with
"O canal deste template foi excluído — restaure-o ou mude o escopo para Global." Switching to Global must still respect decision 34.

## 4. Price in use cannot be deleted, also outside the UI (review M2, decisions 40 and 41)

- `ProviderPriceResource::canDelete()` returns `! $record->isInUse()`.
- `ProviderPrice` gets a `deleting` guard throwing `ImmutableRecordException::cannotDelete()` when `isInUse()` is true
  (unused prices stay deletable).

## 5. Bulk force delete message (review L3)

Replace the stock `ForceDeleteBulkAction` in the four tables with a variant that skips records still referenced (MySQL 1451) and
notifies "N excluídos permanentemente; M mantidos porque ainda estão em uso (inclusive por registros excluídos)."

## 6. Tests (all from the review's "missing tests")

- Edit channel with trashed voice: shown as "(excluído)", save → clear message; picking another voice saves.
- Same for trashed character, including that «Sem personagem» saves (deliberate change).
- Channels list shows trashed voice/character labelled; characters list counts trashed channels.
- Template uniqueness against **soft-deleted** rows **on edit** (key change and switch to Global).
- Edit template whose channel is trashed → clear message.
- Bulk force delete of referenced + unreferenced records → referenced kept, others deleted, notification text.
- Force-delete a character used only by a soft-deleted channel → kept, friendly notification.
- Delete of an in-use price refused at resource level (`canDelete`) and at model level (exception), with `PriceUsage` swapped.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t03b app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
