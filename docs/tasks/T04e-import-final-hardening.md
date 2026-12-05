# T04e — Final, lean hardening of the import (T04d review)

Phase 1 follow-up. Continues T04d in worktree `t04d` (branch `t04d`, agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t04d`).
Touch only `app/Domain/Scripts/**`, `app/Rules/**`, tests, and in `config/pipeline.php` **only** the `template_schema.max_applications`
default (T08b edits other keys of that file). Read decision **65**. After this task the topic is closed: do not add anything beyond it.

## 1. Size caps before the contract (review H2)

Right after JSON parsing, before the schema stage: `scenes` ≤ 1 000, `seo.tags` ≤ 100, each `scenes[].source_ids` ≤ 50, each
`shorts[].scene_ids` ≤ 200. Over → error `too_many_items` ("{campo} tem {n} itens; o máximo é {max}.") with the JSON path, and stop (no
contract validation). Limits in a constant list in the importer (not config). Tests for each cap (at the limit passes, +1 fails, fast).

## 2. Compile once per template (review H1)

Per template key per import keep one decoded schema, one `SchemaDocument` (anchors map built once) and one Opis validator/loader, so Opis
parses the template once (it caches by schema object). Test: 1 000 scenes sharing a ~1 500-subschema template import (or fail on budget)
in < 5 s; Opis parse/registration happens once per template (spy or counter).

## 3. Walker cost (review M1, M3)

- Skip the property/item loops when the node has no keyword targeting them; with only `properties`, iterate the schema's keys.
- Whenever a loop over the data runs, charge 1 unit per element visited.
- Each application of a node to an object also charges the number of keys of `properties`, `dependentSchemas` and `dependentRequired`.
- Tests: doubling `allOf` (~8 000) over params with 100 000 properties rejected fast; `items: {properties: 1 999}` over 99 000 `{}`
  rejected fast.

## 4. Limit and regex (review M4, M5)

- Default `template_schema.max_applications` → **1 000 000**. Add a test that a synthetic worst case of 1 000 000 units (cheapest
  units, e.g. `required`) runs in < 10 s; the realistic `labeled_diagram` of the review (20 labels × enum of 300 icons, 17 scenes) passes.
- While validating template params (walker and Opis), set `pcre.backtrack_limit` to 10 000 and restore it afterwards (also on
  exceptions). A regex that hits the limit makes the value invalid (Opis behaviour) — document it in the class docblock. Test with
  `^(\w+\s?)*$` over adversarial strings: fast.

## 5. Smaller items

- `SchemaReferenceGuard` back to `final`; count calls another way (e.g. a test-only counter on `SchemaDocument` construction, or a
  container-bound wrapper) (review L1).
- Tests from the review: shared counter across **two** template keys; `JsonObject` flags `1e400` deep inside lists of objects and accepts
  the string `"1e400"`.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t04d app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
3. Report the measured time of the 1 000 000-unit worst case and of the example import.
