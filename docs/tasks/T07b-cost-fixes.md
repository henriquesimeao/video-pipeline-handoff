# T07b — Cost and budget fixes from the T07 review

Phase 2. Continues T07 in worktree `t07` (branch `t07`, agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t07`).
Touch only `app/Domain/Costs/**`, `app/Domain/Channels/**`, `app/Models/**`, `app/Filament/Resources/ProviderPrices/**`, `database/**`
and tests. Do not touch `app/Domain/Audio/**`, `config/**` (T08). Read decisions 59 and **64**.

## 1. Budget projection (review M1, M2 — decision 64)

- `VideoBudget::check()` counts estimates of steps in `pending`, `paused` **and `running`** (a running step has no ledger row yet).
  Callers must record the cost and set the step `done` in one transaction (T09), so each step is counted once.
- New `VideoBudget::checkStep(PipelineStep $step, string $estimateUsd): BudgetCheck` — projection that **excludes** that step's stored
  estimate and adds `$estimateUsd` instead (step counted exactly once, whatever its status). `check()` stays for whole-video checks.
- `approve(..., ?PipelineStep $step)` refuses a limit below `checkStep($step, $step->estimated_cost_usd ?? '0')->projectedTotalUsd` when a
  step is given, else below `check($video, '0')`. Tests: spent 18 + paused step estimated 3 → approve 21 → `checkStep` allows (no second
  pause); running steps counted; a failed step not counted.

## 2. Price unit type (review M3)

- Provider price form: `unit_type` must parse with `UnitType::parse` (pt_BR field error listing accepted forms, e.g. `1k chars`,
  `1M tokens`, `second`, `credits`); a new price whose **base** differs from the current price of the same provider + sku is refused
  ("A unidade base deve continuar «chars»…").
- `CostRecorder::record()` and `CostEstimator` take an optional `?string $expectedBase`; mismatch → `InvalidArgumentException` before
  anything is written.

## 3. Ranges and style (review L2, L4)

- `CostMath`/`CostRecorder`/`VideoBudget::approve`/`QuotaGate::approve`: validate against the column ranges (`units` decimal(14,4),
  money decimal(10,4), `extra_units` unsigned int) and throw `InvalidArgumentException` with a clear message before the write.
- `ChannelAudioStyle`: accept integral floats (`900.0` → 900), as decision 45 does.

## 4. Missing tests from the review

FK protects a used price from `ProviderPrice::query()->whereKey()->delete()`; deleting a video with ledger rows fails; each PHP enum's
cases equal the MySQL `enum(...)` definition (`SHOW COLUMNS`); out-of-range amounts; base-unit change; `checkStep` vs double count.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t07 app ./vendor/bin/pest` → all green.
2. Pint clean; Larastan no errors.
