# T04c — Template schema hardening (T04b review) + validation in the panel (absorbs T06)

Phase 1. Depends on T03b and T04b (merged). Worktree `t04c` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t04c`).
May run in parallel with T05 fixes: do not touch `app/Filament/Pages/**` nor `app/Filament/Resources/Scripts/**`.
Read decisions 43, 45, 46 and 47 in `docs/decisions.md`. Background: Opis 2 has no `$ref` cycle detection and dies with an
uncatchable out-of-memory fatal error, so **nothing may reach Opis unless it is proven bounded**.

## 1. Pointer decoding must match Opis exactly (review H1)

`SchemaReferenceGuard` decodes the whole fragment and then splits on `/`; Opis (`JsonPointer::parse` + `decodePath`) splits first and
then `rawurldecode`s each segment, then unescapes `~1` and `~0`. So `#/$defs/a%2Fb` points to key `"a/b"` for Opis but not for the guard,
and `{"$defs":{"a/b":{"$ref":"#/$defs/a%2Fb"}},"$ref":"#/$defs/a%2Fb"}` passes the guard and kills PHP. Decode exactly like Opis.
Tests: cycles through `%2F`, `~1`, `~0`, `%7E1`, `%24defs` are all rejected.

## 2. Work budget on the actual data (review H2, decision 47)

Same-value expansion is bounded, but a schema can apply itself k times per data level
(e.g. `{"$defs":{"n":{"allOf":[{"items":{"$ref":"#/$defs/n"}},{"items":{"$ref":"#/$defs/n"}}]}},"properties":{"t":{"$ref":"#/$defs/n"}}}`
with 30 nested arrays ⇒ ~2³⁰ applications ⇒ timeout/500).

Before calling Opis for `visual.params`, walk the **schema graph together with the actual params data** and count schema applications,
following the same keywords Opis evaluates in compliant draft 2020-12 mode (same-value: `$ref`, `allOf`, `anyOf`, `oneOf`, `not`,
`if`/`then`/`else`, `dependentSchemas`; descending: `properties`, `patternProperties`, `additionalProperties`, `items`, `prefixItems`,
`contains`, `propertyNames`, `unevaluatedItems`/`unevaluatedProperties`). Stop as soon as the count exceeds the budget
(`config('pipeline.template_schema.max_applications')`, default **100 000**) and return `invalid_template_params` with a pt_BR message
("Os parâmetros do template «{key}» exigem validação cara demais para este schema (limite de {n} aplicações); simplifique o template
ou os parâmetros."). Memoize nothing that could hide repeated work; the counter must be a hard upper bound of what Opis would do.
Tests: the k=2 case above with 30 levels is rejected fast (assert duration < 2 s), a `properties` + matching `patternProperties`
doubling case too; a legitimate binary tree (`left`/`right`) with realistic depth passes.

## 3. Smaller items

- **L1 (pre-existing):** a non-finite number (e.g. `1e400` → `INF`) anywhere in the script must not throw. Return an error
  `invalid_number` ("Número fora do intervalo suportado em {path}.") with its JSON path, before checksum/schema. Test it.
- **L2 refinements:** follow Opis compliant semantics — ignore `dependencies` in 2020-12 (Opis does), and for schemas declaring
  draft-07 ignore keywords alongside `$ref` (Opis does); build the `$anchor` map once per schema (not per reference). Document in the
  guard docblock that unused `$defs` cycles are rejected on purpose.
- Missing tests from the review: a cycle through each same-value keyword (`allOf`, `oneOf`, `not`, `if`/`then`/`else`,
  `dependentSchemas`); a cycle inside a nested `$id` resource with `$ref: "#"`; positive cases (non-cyclic `$anchor`, boolean schemas
  `true`/`false` at root and in subschemas, internal `$ref` inside a nested `$id` resource); `character_deleted` with a
  `visual.type: character` scene does not also emit `character_scene_without_character`.

## 4. Validate `params_schema` when saving a template (decision 46, was T06)

Today the Templates form accepts any JSON object. Validate at save time with the **same** code the importer uses (no duplicated rules):
- `App\Rules\ValidTemplateParamsSchema`: runs `SchemaReferenceGuard` (structure, cycles, size, references) and compiles the schema with
  the importer's validator setup (draft 2020-12, no external resolver); every failure becomes a pt_BR field error reusing the guard's
  reasons. Decode with objects (`json_decode($text)`), not `true`.
- Use it on Templates create and edit together with the JSON-object rule. You may add public methods to the guard/validator without
  changing importer behaviour. The work budget (section 2) needs data, so it stays import-only.
- Tests: create/edit with `{"$ref":"#"}`, the `%2F` cycle, an anchor cycle, an external `$ref`, `$dynamicRef`, an oversized schema,
  `"type": 5` → field error, nothing saved; the seeded `timeline`/`labeled_diagram` and a recursive tree schema save fine; the importer
  still reports `invalid_template_schema` for a bad schema inserted directly in the DB.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t04c app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
3. Report lists every Opis behaviour you relied on with the vendor file/line you checked.
