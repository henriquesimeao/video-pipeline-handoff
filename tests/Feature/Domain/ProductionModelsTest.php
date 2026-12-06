<?php

declare(strict_types=1);

use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\ScriptFormat;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Exceptions\ImmutableRecordException;
use App\Models\Asset;
use App\Models\BudgetApproval;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\ProviderQuotaApproval;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

dataset('production models', [
    'video' => Video::class,
    'pipeline step' => PipelineStep::class,
    'asset' => Asset::class,
    'cost ledger' => CostLedger::class,
    'budget approval' => BudgetApproval::class,
    'provider quota approval' => ProviderQuotaApproval::class,
]);

it('creates valid records with a lowercase UUID v7 primary key', function (string $modelClass): void {
    /** @var class-string<Model> $modelClass */
    $records = $modelClass::factory()->count(2)->create();

    foreach ($records as $record) {
        expect($record->getKey())->toBeString()->toBeUuidV7()
            ->and($modelClass::query()->whereKey($record->getKey())->exists())->toBeTrue();
    }
})->with('production models');

it('stores the cost ledger in the cost_ledger table', function (): void {
    expect((new CostLedger)->getTable())->toBe('cost_ledger');
});

it('has exactly the columns of the data model', function (string $table, array $columns): void {
    expect(Schema::getColumnListing($table))->toEqualCanonicalizing([...$columns, 'id', 'created_at', 'updated_at']);
})->with([
    'videos' => ['videos', [
        'script_revision_id', 'kind', 'short_key', 'renderer', 'test_mode', 'thumbnail_asset_id', 'status', 'duration_ms', 'youtube_video_id', 'seo', 'published_at',
    ]],
    'pipeline_steps' => ['pipeline_steps', [
        'video_id', 'step', 'scene_key', 'status', 'attempts', 'estimated_cost_usd', 'error', 'started_at', 'finished_at',
    ]],
    'assets' => ['assets', [
        'video_id', 'pipeline_step_id', 'type', 'scene_key', 'disk', 'path', 'meta', 'checksum', 'input_hash',
    ]],
    'cost_ledger' => ['cost_ledger', [
        'channel_id', 'video_id', 'pipeline_step_id', 'provider_price_id', 'provider', 'operation', 'units', 'unit_type', 'cost_usd',
    ]],
    'budget_approvals' => ['budget_approvals', [
        'video_id', 'pipeline_step_id', 'budget_usd', 'estimated_total_usd', 'approved_limit_usd', 'approved_by', 'approved_at', 'note',
    ]],
    'provider_quota_approvals' => ['provider_quota_approvals', [
        'provider', 'cycle_resets_at', 'extra_units', 'approved_by', 'approved_at', 'note',
    ]],
]);

it('has the indexes of the task', function (string $table, array $columns, bool $unique): void {
    $matching = collect(Schema::getIndexes($table))
        ->filter(fn (array $index): bool => $index['columns'] === $columns);

    expect($matching)->not->toBeEmpty()
        ->and($matching->every(fn (array $index): bool => $index['unique'] === $unique))->toBeTrue();
})->with([
    'videos (revision, kind, short key), not unique' => ['videos', ['script_revision_id', 'kind', 'short_key'], false],
    'pipeline_steps (video, step, scene)' => ['pipeline_steps', ['video_id', 'step', 'scene_key'], false],
    'assets input_hash' => ['assets', ['input_hash'], false],
    'cost_ledger video' => ['cost_ledger', ['video_id'], false],
    'cost_ledger (provider, created_at)' => ['cost_ledger', ['provider', 'created_at'], false],
]);

describe('videos', function (): void {
    it('casts kind, renderer, status, duration and published_at', function (): void {
        $video = Video::factory()->create([
            'renderer' => 'remotion',
            'status' => 'paused_budget',
            'duration_ms' => '123456',
            'published_at' => '2026-12-05 18:00:00',
        ])->refresh();

        expect($video->kind)->toBe(VideoKind::Long)
            ->and($video->renderer)->toBe(Renderer::Remotion)
            ->and($video->status)->toBe(VideoStatus::PausedBudget)
            ->and($video->duration_ms)->toBe(123456)
            ->and($video->published_at?->toDateTimeString())->toBe('2026-12-05 18:00:00');
    });

    it('defaults to draft in the database', function (): void {
        $revision = ScriptRevision::factory()->create();
        $video = Video::query()->create([
            'script_revision_id' => $revision->getKey(),
            'kind' => VideoKind::Long,
            'renderer' => Renderer::HyperFrames,
        ])->refresh();

        expect($video->status)->toBe(VideoStatus::Draft);
    });

    it('builds a Short with its key', function (): void {
        $short = Video::factory()->short('sh02')->create()->refresh();

        expect($short->kind)->toBe(VideoKind::Short)
            ->and($short->short_key)->toBe('sh02');
    });

    it('allows producing the same revision again', function (): void {
        $revision = ScriptRevision::factory()->create();
        Video::factory()->for($revision)->create();
        Video::factory()->for($revision)->create();
        Video::factory()->for($revision)->short('sh01')->count(2)->create();

        expect($revision->videos()->count())->toBe(4);
    });

    it('relates to its revision, steps, assets, costs and approvals both ways', function (): void {
        $video = Video::factory()->create();
        $step = PipelineStep::factory()->for($video)->audio('s001')->create();
        $asset = Asset::factory()->for($video)->for($step)->audio('s001')->create();
        $cost = CostLedger::factory()->forVideo($video, $step)->create();
        $approval = BudgetApproval::factory()->for($video)->for($step)->create();

        $video->refresh();

        expect($video->scriptRevision->videos->modelKeys())->toBe([$video->getKey()])
            ->and($video->steps->modelKeys())->toBe([$step->getKey()])
            ->and($video->assets->modelKeys())->toBe([$asset->getKey()])
            ->and($video->costLedger->modelKeys())->toBe([$cost->getKey()])
            ->and($video->budgetApprovals->modelKeys())->toBe([$approval->getKey()])
            ->and($step->video->is($video))->toBeTrue()
            ->and($step->assets->modelKeys())->toBe([$asset->getKey()])
            ->and($step->costLedger->modelKeys())->toBe([$cost->getKey()])
            ->and($step->budgetApprovals->modelKeys())->toBe([$approval->getKey()])
            ->and($asset->video->is($video))->toBeTrue()
            ->and($asset->pipelineStep?->is($step))->toBeTrue()
            ->and($cost->video?->is($video))->toBeTrue()
            ->and($cost->pipelineStep?->is($step))->toBeTrue()
            ->and($approval->video->is($video))->toBeTrue()
            ->and($approval->pipelineStep?->is($step))->toBeTrue();
    });

    it('resolves its channel through the revision, including a soft-deleted channel', function (): void {
        $channel = Channel::factory()->create();
        $script = Script::factory()->for($channel)->create();
        $revision = ScriptRevision::factory()->for($script)->create();
        $video = Video::factory()->for($revision)->create();
        Video::factory()->create(); // another channel's video

        expect($video->resolveChannel()->is($channel))->toBeTrue();

        $channel->delete();

        expect($video->resolveChannel()->is($channel))->toBeTrue()
            ->and($video->resolveChannel()->trashed())->toBeTrue();
    });

    it('never cascades deletes: a revision with videos and a video with steps stay', function (): void {
        $step = PipelineStep::factory()->create();

        expect(fn () => Video::query()->whereKey($step->video_id)->delete())->toThrow(QueryException::class)
            ->and(Video::query()->whereKey($step->video_id)->exists())->toBeTrue();
    });

    it('refuses to delete a video with recorded costs', function (): void {
        $video = Video::factory()->create();
        CostLedger::factory()->forVideo($video)->create();

        expect(fn () => $video->delete())->toThrow(QueryException::class)
            ->and(fn () => Video::query()->whereKey($video->getKey())->delete())->toThrow(QueryException::class)
            ->and(Video::query()->whereKey($video->getKey())->exists())->toBeTrue()
            ->and(CostLedger::query()->where('video_id', $video->getKey())->count())->toBe(1);
    });
});

describe('enum columns', function (): void {
    /**
     * Values of a MySQL `enum(...)` column, in definition order, read with SHOW COLUMNS.
     *
     * @return list<string>
     */
    function mysqlEnumValues(string $table, string $column): array
    {
        $definition = DB::selectOne(sprintf("SHOW COLUMNS FROM `%s` WHERE Field = '%s'", $table, $column));
        $type = (string) ($definition->Type ?? '');

        expect($type)->toStartWith('enum(');
        preg_match_all("/'((?:[^']|'')*)'/", $type, $matches);

        return array_map(fn (string $value): string => str_replace("''", "'", $value), $matches[1]);
    }

    it('has the cases of the PHP enum, in the same order', function (string $table, string $column, string $enum): void {
        /** @var class-string<BackedEnum> $enum */
        $cases = array_map(fn (BackedEnum $case): string|int => $case->value, $enum::cases());

        expect(mysqlEnumValues($table, $column))->toBe($cases);
    })->with([
        'videos.kind' => ['videos', 'kind', VideoKind::class],
        'videos.renderer' => ['videos', 'renderer', Renderer::class],
        'videos.status' => ['videos', 'status', VideoStatus::class],
        'pipeline_steps.step' => ['pipeline_steps', 'step', PipelineStepName::class],
        'pipeline_steps.status' => ['pipeline_steps', 'status', PipelineStepStatus::class],
        'assets.type' => ['assets', 'type', AssetType::class],
        'channels.default_renderer' => ['channels', 'default_renderer', Renderer::class],
        'scripts.format' => ['scripts', 'format', ScriptFormat::class],
    ]);
});

describe('pipeline steps', function (): void {
    it('casts step, status, attempts, estimate and dates, with attempts 0 by default', function (): void {
        $video = Video::factory()->create();
        $step = PipelineStep::query()->create([
            'video_id' => $video->getKey(),
            'step' => 'audio',
            'scene_key' => 's007',
            'estimated_cost_usd' => '0.1650',
            'started_at' => '2026-12-05 18:00:00',
        ])->refresh();

        expect($step->step)->toBe(PipelineStepName::Audio)
            ->and($step->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->attempts)->toBe(0)
            ->and($step->scene_key)->toBe('s007')
            ->and($step->estimated_cost_usd)->toBe('0.1650')
            ->and($step->started_at?->toDateTimeString())->toBe('2026-12-05 18:00:00')
            ->and($step->finished_at)->toBeNull();
    });

    it('has factory states for step, scene and status', function (): void {
        $paused = PipelineStep::factory()->audio('s003')->paused()->estimated('1.2345')->create()->refresh();
        $failed = PipelineStep::factory()->step(PipelineStepName::Render)->failed('Erro')->create()->refresh();

        expect($paused->step)->toBe(PipelineStepName::Audio)
            ->and($paused->scene_key)->toBe('s003')
            ->and($paused->status)->toBe(PipelineStepStatus::Paused)
            ->and($paused->estimated_cost_usd)->toBe('1.2345')
            ->and($failed->step)->toBe(PipelineStepName::Render)
            ->and($failed->status)->toBe(PipelineStepStatus::Failed)
            ->and($failed->error)->toBe('Erro');
    });
});

describe('assets', function (): void {
    it('casts type and meta, and finds files by input hash', function (): void {
        $hash = hash('sha256', 'inputs');
        $asset = Asset::factory()->audio('s004', $hash)->create(['meta' => ['duration_ms' => 4200, 'sample_rate' => 44100]])->refresh();

        expect($asset->type)->toBe(AssetType::Audio)
            ->and($asset->scene_key)->toBe('s004')
            ->and($asset->meta)->toBeJsonEquivalentTo(['duration_ms' => 4200, 'sample_rate' => 44100])
            ->and($asset->checksum)->toMatch('/^[0-9a-f]{64}$/')
            ->and(Asset::query()->where('input_hash', $hash)->sole()->is($asset))->toBeTrue();
    });
});

describe('cost ledger', function (): void {
    it('casts units and cost as 4-decimal strings and relates to channel and price', function (): void {
        $price = ProviderPrice::factory()->create(['unit_type' => '1k chars', 'unit_price_usd' => '0.165000']);
        $entry = CostLedger::factory()->for($price)->create(['units' => '12345'])->refresh();

        expect($entry->units)->toBe('12345.0000')
            ->and($entry->cost_usd)->toBe('2.0369')
            ->and($entry->unit_type)->toBe('chars')
            ->and($entry->provider)->toBe($price->provider)
            ->and($entry->providerPrice->is($price))->toBeTrue()
            ->and($price->costLedger->modelKeys())->toBe([$entry->getKey()])
            ->and($entry->channel->costLedger->modelKeys())->toBe([$entry->getKey()]);
    });

    it('keeps showing a soft-deleted channel', function (): void {
        $entry = CostLedger::factory()->create();
        $entry->channel->delete();

        expect($entry->fresh()?->channel?->trashed())->toBeTrue();
    });
});

describe('approvals', function (): void {
    it('relates approvals to the approving user both ways', function (): void {
        $user = User::factory()->create();
        $budget = BudgetApproval::factory()->for($user, 'approver')->create();
        $quota = ProviderQuotaApproval::factory()->for($user, 'approver')->create();

        expect($budget->approver->is($user))->toBeTrue()
            ->and($quota->approver->is($user))->toBeTrue()
            ->and($user->budgetApprovals->modelKeys())->toBe([$budget->getKey()])
            ->and($user->providerQuotaApprovals->modelKeys())->toBe([$quota->getKey()]);
    });

    it('casts budget approval amounts as decimal strings', function (): void {
        $approval = BudgetApproval::factory()->create([
            'budget_usd' => '20',
            'estimated_total_usd' => '21.5',
            'approved_limit_usd' => '25',
            'approved_at' => '2026-12-05 18:00:00',
        ])->refresh();

        expect($approval->budget_usd)->toBe('20.00')
            ->and($approval->estimated_total_usd)->toBe('21.5000')
            ->and($approval->approved_limit_usd)->toBe('25.0000')
            ->and($approval->approved_at?->toDateTimeString())->toBe('2026-12-05 18:00:00');
    });

    it('refuses to delete a user who approved something (FK restrict)', function (): void {
        $approval = BudgetApproval::factory()->create();

        expect(fn () => User::query()->whereKey($approval->approved_by)->delete())->toThrow(QueryException::class);
    });
});

describe('immutable records (decision 41)', function (): void {
    dataset('immutable production records', [
        'cost ledger' => [fn (): Model => CostLedger::factory()->create(), ['operation' => 'changed']],
        'budget approval' => [fn (): Model => BudgetApproval::factory()->create(), ['note' => 'changed']],
        'provider quota approval' => [fn (): Model => ProviderQuotaApproval::factory()->create(), ['extra_units' => 1]],
    ]);

    it('refuses to update', function (Closure $make, array $changes): void {
        /** @var Model $record */
        $record = $make();
        $original = $record->fresh()?->getAttributes();

        expect(fn () => $record->update($changes))->toThrow(ImmutableRecordException::class)
            ->and($record->fresh()?->getAttributes())->toBe($original);
    })->with('immutable production records');

    it('refuses to delete', function (Closure $make): void {
        /** @var Model $record */
        $record = $make();

        expect(fn () => $record->delete())->toThrow(ImmutableRecordException::class)
            ->and($record::query()->whereKey($record->getKey())->exists())->toBeTrue();
    })->with('immutable production records');
});
