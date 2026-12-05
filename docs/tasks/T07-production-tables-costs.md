# T07 — Production tables, cost ledger, budget and quota gates (no UI)

Phase 2. Depends on Phase 1 (merged). Worktree `t07` (agent `laravel-dev-worktree`, test DB `video_pipeline_testing_t07`).
**Runs in parallel with T08:** do not touch `app/Domain/Audio/**`, `config/services.php`, `app/Console/**`, `app/Filament/**`.
Read `docs/data-model.md` (videos, pipeline_steps, assets, budget_approvals, provider_quota_approvals, cost_ledger, provider_prices)
and decisions 40, 41, 49, 55, 56, 57, 58, 59, 60, 61 in `docs/decisions.md`.

**Out of scope:** jobs, HTTP calls, Filament screens, the «Produzir» button (T09). No new packages.

## 1. Enums (`app/Enums`)

`VideoKind` (long, short), `VideoStatus` (draft, producing, review, approved, published, failed, paused_budget),
`PipelineStepName` (import, audio, alignment, lipsync, visual, captions, thumbnail, seo, music, render, shorts, review, upload),
`PipelineStepStatus` (pending, running, done, failed, paused), `AssetType` (audio, alignment, lipsync, visual, caption, thumbnail,
music, render). Each with a pt_BR `label()` like the existing enums.

## 2. Migrations, models, factories

Exactly the columns of `docs/data-model.md`, UUID v7, FKs `restrictOnDelete` (history is never cascaded away), indexes:
- `videos`: index `(script_revision_id, kind, short_key)` — not unique (a revision can be produced again).
- `pipeline_steps`: index `(video_id, step, scene_key)`; `attempts` default 0.
- `assets`: `input_hash char(64) nullable` indexed; `meta json`; `checksum` = sha256 of the file.
- `cost_ledger`: `provider_price_id` FK restrict; `units decimal(14,4)`; `cost_usd decimal(10,4)`; indexes `(video_id)`,
  `(provider, created_at)`.
- `budget_approvals`, `provider_quota_approvals`: as documented; `approved_by` FK to `users` restrict.

Models with relations both ways (Video ↔ ScriptRevision, Video → steps/assets/ledger/approvals, Channel → ledger …), casts
(enums, decimals as strings, json as arrays), factories with sensible states (`Video::factory()->short('sh01')`, `PipelineStep::factory()->audio('s001')`, …).

**Immutable (decision 41, same pattern as `ScriptRevision`/`ProviderPrice`):** `cost_ledger`, `budget_approvals`,
`provider_quota_approvals` — `updating` and `deleting` throw `ImmutableRecordException`. Tests for each.

## 3. Prices (decisions 40, 58)

- `ProviderPrice::currentFor()` compares `valid_from` with the date **in `config('app.display_timezone')`** (America/Sao_Paulo):
  at 2026-12-10 01:30 UTC (= 22:30 on the 9th in São Paulo) a price valid from 2026-12-10 is **not** current yet. Update the docblock.
- Replace `NoPriceUsage` with `LedgerPriceUsage` (a price is in use when any `cost_ledger` row references it); bind it in
  `AppServiceProvider`; delete `NoPriceUsage`. The existing panel behaviour (delete allowed only while unused) now works for real:
  add a test with a ledger row.

## 4. Units and cost (`app/Domain/Costs`)

- `UnitType::parse(string $priceUnitType)`: `"1k chars"` → base `chars`, scale 1000; `"1M tokens"` → `tokens`, 1 000 000;
  `"second"` → `second`, 1; accept `<n><k|M>? <base>` and `<base>`; anything else throws `InvalidArgumentException`.
- `CostRecorder::record(string $provider, string $sku, string $operation, string|int $units, Channel $channel, ?Video $video = null, ?PipelineStep $step = null, ?CarbonInterface $at = null): CostLedger`
  — finds the current price (throws `MissingPriceException` with provider/sku when none), stores `units` in the base unit,
  `unit_type` = base, `cost_usd = units × unit_price / scale` rounded half-up to 4 decimals. **All money math with bcmath strings**
  (never float). Example: 12 345 chars at `0.165000` per `1k chars` → `2.0369`.
- `CostEstimator::estimate(string $provider, string $sku, string|int $units, ?CarbonInterface $at = null): string` — same math,
  no write (used before a step).

## 5. Video budget gate (decision 59)

`VideoBudget::check(Video $video, string $additionalEstimateUsd): BudgetCheck` (readonly result: `allowed`, `spentUsd`,
`pendingEstimateUsd`, `projectedTotalUsd`, `limitUsd`, `limitSource` = `channel`|`approval`).
- spent = sum of `cost_ledger.cost_usd` of the video;
- pending = sum of `estimated_cost_usd` of the video's steps with status `pending` or `paused` (null counts as 0);
- projected = spent + pending + `$additionalEstimateUsd`;
- limit = `approved_limit_usd` of the **latest** `budget_approvals` row of the video, else the channel's `budget_long_usd` /
  `budget_short_usd` by `video.kind`;
- allowed when projected ≤ limit. Tests: under, equal, over; approval raises the limit; a later approval wins; short uses the short budget.

`VideoBudget::approve(Video $video, string $newLimitUsd, User $by, ?PipelineStep $step = null, ?string $note = null): BudgetApproval`
— records the row (budget_usd = channel budget at that moment, estimated_total_usd = current projected total) and refuses a limit
below the current projected total (`InvalidArgumentException`). It does **not** resume anything (T09).

## 6. Provider quota gate (decision 60)

`App\Domain\Costs\ProviderQuota` (readonly DTO: `provider`, `used`, `limit`, `resetsAt` CarbonImmutable).
`QuotaGate::check(ProviderQuota $quota, int $unitsNeeded): QuotaCheck` (`allowed`, `used`, `limit`, `approvedExtra`, `available`,
`shortfall`) — `approvedExtra` = sum of `extra_units` of `provider_quota_approvals` for that provider with `cycle_resets_at` equal to
`$quota->resetsAt` (compare at second precision); allowed when `used + unitsNeeded ≤ limit + approvedExtra`.
`QuotaGate::approve(ProviderQuota $quota, int $extraUnits, User $by, ?string $note = null)` records an approval for that cycle.
Tests: inside quota; over quota → not allowed with shortfall; approval for the same cycle allows; approval for a previous cycle is ignored;
two approvals add up.

## 7. Channel style defaults (decisions 54, 55)

`Channel::audioStyle(): ChannelAudioStyle` (readonly) reading `style.audio` with defaults: `pause_between_scenes_ms` 300,
`pause_section_change_ms` 700, `burn_captions_long` false. Invalid values (negative, non-int, > 5000 ms) fall back to the default.
Document the keys in the `Channel` docblock. Do not change the panel form.

## Acceptance criteria (from the worktree)

1. `docker compose run --rm --no-deps -e DB_DATABASE=video_pipeline_testing_t07 app ./vendor/bin/pest` → all green (Phase 1 tests included).
2. Pint clean; Larastan no errors.
3. `php artisan migrate:fresh --seed` works on the test DB (fresh clone path).
4. Report lists every public class/method added (T09 builds on them).
