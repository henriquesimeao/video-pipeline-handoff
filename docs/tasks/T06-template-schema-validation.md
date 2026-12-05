> **Incorporada à T04c (seção 4).** Mantida só como histórico.

# T06 — Validate `params_schema` when saving a template (decision 46)

Phase 1. Depends on T03b and T04b (both merged). Agent `laravel-dev` on the main checkout (nothing else runs in parallel).

Today the Templates form only checks that `params_schema` is a JSON object; a schema with a `$ref` cycle, an external reference or
one that is too large is accepted and only fails later, at script import (`invalid_template_schema`). Validate it at save time
with the **same** code the importer uses — do not duplicate rules:

- Add `App\Rules\ValidTemplateParamsSchema` that runs `SchemaReferenceGuard` and then compiles the schema with the importer's
  `JsonSchemaValidator` setup (draft 2020-12, no external resolver), turning every failure into a pt_BR validation message
  (reuse the guard's reasons, e.g. "referência circular: «#…» volta a ser aplicado ao mesmo valor sem fim").
- Use it on the Templates create and edit forms, together with the existing JSON-object rule. Decode the text with objects
  (`json_decode($text)`, not `true`) so `{}` stays an object.
- If a public method is needed on `SchemaReferenceGuard`/`JsonSchemaValidator`, add it without changing importer behaviour.

## Tests
- Create/edit with each of: `{"$ref":"#"}`, an anchor cycle, an external `$ref` (URI), `$dynamicRef`, an oversized schema,
  an invalid keyword value (e.g. `"type": 5`) → field error in pt_BR, nothing saved.
- A valid recursive tree schema and the seeded `timeline`/`labeled_diagram` schemas save fine.
- The importer still reports `invalid_template_schema` for a bad schema inserted directly in the DB (regression).

## Acceptance criteria
1. `docker compose exec app ./vendor/bin/pest` → all green; Pint clean; Larastan no errors.
