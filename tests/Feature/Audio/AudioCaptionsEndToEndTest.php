<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Captions\CaptionTimeline;
use App\Domain\Captions\SceneAlignmentFile;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Events\VideoAudioCompleted;
use App\Jobs\Captions\BuildCaptions;
use App\Listeners\QueueCaptionsBuild;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AudioFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.elevenlabs.key', 'sk_test_e2e');
    AudioFakes::price();
    AudioFakes::fakeApi();
});

/**
 * The video's scene alignment files, in script order.
 *
 * @return list<SceneAlignmentFile>
 */
function alignmentFilesOf(Video $video): array
{
    $order = array_flip(AudioFakes::EXAMPLE_SCENES);

    return Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Alignment)->get()
        ->sortBy(fn (Asset $asset): int => $order[$asset->scene_key])
        ->map(fn (Asset $asset): SceneAlignmentFile => SceneAlignmentFile::fromJson((string) Storage::disk('local')->get($asset->path)))
        ->values()
        ->all();
}

it('wires VideoAudioCompleted to the captions, after the commit', function (): void {
    Event::fake();
    Event::assertListening(VideoAudioCompleted::class, QueueCaptionsBuild::class);

    Queue::fake();
    $video = Video::factory()->create();
    (new QueueCaptionsBuild)->handle(new VideoAudioCompleted($video));

    Queue::assertPushed(BuildCaptions::class, fn (BuildCaptions $job): bool => $job->videoId === $video->getKey() && $job->afterCommit === true);
});

it('goes from «Produzir» to the captions with the fake API', function (string $model, string $variant): void {
    $payload = $variant === 'sections' ? function (array $payload): array {
        unset($payload['scenes'][3]['section']);   // s004: no section
        $payload['scenes'][4]['section'] = '';     // s005: empty section

        return $payload;
    } : null;

    $video = app(AudioProduction::class)->start(AudioFakes::revision($model, payload: $payload))->refresh();

    $steps = PipelineStep::query()->where('video_id', $video->getKey())->get();
    $captions = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Caption)->get();
    $files = alignmentFilesOf($video);

    expect($steps->where('step', PipelineStepName::Audio)->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done])
        ->and($steps->firstWhere('step', PipelineStepName::Captions)?->status)->toBe(PipelineStepStatus::Done)
        ->and($captions->map(fn (Asset $asset): string => $asset->meta['format'])->sort()->values()->all())->toBe(['srt', 'vtt', 'words'])
        ->and($captions->every(fn (Asset $asset): bool => Storage::disk('local')->exists($asset->path)))->toBeTrue()
        ->and($files)->toHaveCount(6)
        // Same pause rule in the narration and in the captions: 6 × 500 ms + 700 + 300 + 700 + 300 + 700.
        ->and($video->duration_ms)->toBe(CaptionTimeline::totalDurationMs($files, $video->resolveChannel()->audioStyle()))
        ->and($video->duration_ms)->toBe(5_700);

    if ($variant === 'sections') {
        expect($files[3]->section)->toBe('')
            ->and($files[4]->section)->toBe('');
    }
})->with([
    'chain (stitching model)' => ['eleven_multilingual_v2', 'example'],
    'batch (eleven_v3)' => ['eleven_v3', 'example'],
    'scene without section and one with ""' => ['eleven_multilingual_v2', 'sections'],
]);

it('rebuilds the captions after «Refazer áudio»', function (): void {
    $video = app(AudioProduction::class)->start(AudioFakes::revision());
    $before = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Caption)->pluck('id')->all();

    app(AudioProduction::class)->redo(PipelineStep::query()->where('video_id', $video->getKey())->where('scene_key', 's003')->sole());

    $after = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Caption)->pluck('id')->all();
    expect($after)->toHaveCount(3)
        ->and(array_intersect($after, $before))->toBe([]);
});
