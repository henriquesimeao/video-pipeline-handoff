# T04d — Work budget per import and keyword costs (T04c review)

Phase 1 follow-up. Depends on T04c (merged). Worktree `t04d` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t04d`).
**Runs in parallel with T07 and T08:** touch only `app/Domain/Scripts/**`, `app/Rules/**`, `app/Filament/Forms/**` and tests.
Do not touch `config/**` (T08 edits `config/pipeline.php`), `app/Models/**`, `app/Providers/**`.
Read decisions 46, 47 and **62** in `docs/decisions.md`. Same rule as T04c: nothing reaches Opis unless it is proven bounded.

## 1. One budget for the whole import (review H1)

Today `ScriptImporter::validateParams` decodes the schema, runs the guard and starts a fresh budget for every scene, so 1 000 scenes
with 65 000 applications each pass. Required:
- A single remaining-work counter per `import()` call, shared by every scene, starting at
  `config('pipeline.template_schema.max_applications')` (keep the key; it now means work units per import).
- Per template key, decode the schema and run the reference guard **once** per import (cache the decoded schema and the guard verdict
  in the import run, never across imports). Caching the verdict hides no work: the budget still walks every scene's data.
- When the counter runs out, add **one** issue `invalid_template_params` on the scene where it ran out, with the message
  "Os parâmetros de template deste roteiro exigem validação cara demais no total (limite de {n} unidades de trabalho por import);
  simplifique os templates ou os parâmetros." and stop calling Opis for the remaining scenes (their params are not validated; no
  extra issues for them). The import is rejected as any error does.
- `SchemaWorkBudget` gets the remaining budget and returns the work used (or a "passed the limit" result); keep the class
  stateless between calls.

## 2. Keyword costs in the same counter (review H2, M1, M2)

Every application still costs 1. In addition, when a node is applied to a value, charge:
- `uniqueItems: true` on an array of n items: n·(n−1)/2;
- `patternProperties` on an object: (number of properties) × (number of patterns) — also when no pattern matches;
- `enum`: number of entries; `const`: 1;
- `required`: number of names; `dependentRequired`: total names listed.
Stop as soon as the counter passes the limit (check before multiplying large numbers; use int with overflow guard).
Update the class docblock. `pattern`/regex backtracking stays uncounted (bounded by PCRE's backtrack limit) — say so in the docblock.

## 3. Non-finite numbers in the panel (review L1)

`1e400` in any `JsonEditor` field (template `params_schema`, channel `style`, voice `settings`, character `poses`) must give the
field error "Número fora do intervalo suportado." instead of a 500. Put the check in `JsonObject` (shared by all of them).

## 4. Tests

- 1 000 scenes sharing the review's k=2 template with 14-level params → rejected with the single issue, in < 5 s; the same
  template with 3 scenes passes.
- A template used by 200 scenes is decoded/guarded once (spy or counter on the guard).
- `uniqueItems` with params of 25 000 numbers → rejected fast (< 2 s) without calling Opis; 100 items pass.
- `patternProperties` with 1 000 patterns × 5 000 properties → rejected fast; `enum` of 20 000 over 99 999 items → rejected fast.
- The example `elevator.v1.json` still imports (work used stays small; assert it).
- Panel: `1e400` in template schema, channel style, voice settings, character poses → field error, nothing saved.
- From the review's missing tests: anchor whose name has percent signs (`"$anchor": "a%62"`, `"$ref": "#a%62"`) as a cycle; an
  `$anchor` on a `$defs` map object whose `allOf` key forms a cycle; `anyOf` cycle at the document root; panel field errors for an
  `$id` with a fragment and for an unsupported draft (`draft-04`).

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t04d app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
3. Report states the cost of the example import in work units.
