<?php

declare(strict_types=1);

use App\Domain\Captions\VideoCaptions;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Jobs\Captions\BuildCaptions;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\PipelineStep;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AlignmentFixtures;

beforeEach(function (): void {
    Storage::fake('local');

    $this->channel = Channel::factory()->create(['language' => 'en-US', 'style' => ['colors' => []]]);
    $this->video = captionsVideo($this->channel, [
        ['scene_id' => 's001', 'section' => 'Intro'],
        ['scene_id' => 's002', 'section' => 'The safety brake'],
    ]);
    $this->step = PipelineStep::factory()->for($this->video)->step(PipelineStepName::Captions)->create();
});

/**
 * A producing video whose revision payload has the given scenes (only the fields the captions read).
 *
 * @param  list<array{scene_id: string, section: string}>  $scenes
 */
function captionsVideo(Channel $channel, array $scenes): Video
{
    $payloadScenes = array_map(static fn (array $scene): array => [...$scene, 'narration' => 'x'], $scenes);
    $revision = ScriptRevision::factory()
        ->for(Script::factory()->for($channel))
        ->create(['payload' => ['schema_version' => '1.0.0', 'nonce' => (string) Str::uuid7(), 'scenes' => $payloadScenes]]);

    return Video::factory()->for($revision)->producing()->create();
}

/**
 * Stores an alignment file like the audio job does (T09 §1) and its `alignment` asset.
 *
 * @param  array<string, mixed>|string  $file  the file, or raw contents
 */
function storeAlignment(Video $video, string $sceneKey, array|string $file, ?string $createdAt = null): Asset
{
    $contents = is_string($file) ? $file : AlignmentFixtures::json($file);
    $path = 'audio/'.hash('sha256', $sceneKey.Str::random(8)).'/'.Str::ulid().'.alignment.json';
    Storage::disk('local')->put($path, $contents);

    $asset = Asset::factory()->for($video)->create([
        'type' => AssetType::Alignment,
        'scene_key' => $sceneKey,
        'disk' => 'local',
        'path' => $path,
        'meta' => ['has_alignment' => true],
        'checksum' => hash('sha256', $contents),
    ]);

    if ($createdAt !== null) {
        $asset->forceFill(['created_at' => $createdAt])->save();
    }

    return $asset;
}

function storeExampleAlignments(Video $video): void
{
    [$first, $second] = AlignmentFixtures::exampleScenes();
    // Stored out of order: the payload decides the order.
    storeAlignment($video, 's002', $second);
    storeAlignment($video, 's001', $first);
}

/**
 * @return Collection<int, Asset>
 */
function captionAssets(Video $video): Collection
{
    return $video->assets()->where('type', AssetType::Caption)->orderBy('path')->get();
}

it('writes the SRT, VTT and words files and their assets', function (): void {
    storeExampleAlignments($this->video);

    BuildCaptions::dispatchSync($this->video->id);

    $directory = "videos/{$this->video->id}/captions";
    $disk = Storage::disk('local');

    expect($disk->get("{$directory}/captions.srt"))->toBe(AlignmentFixtures::EXAMPLE_SRT)
        ->and($disk->get("{$directory}/captions.vtt"))->toBe(AlignmentFixtures::EXAMPLE_VTT);

    $words = json_decode((string) $disk->get("{$directory}/words.json"), true);
    expect($words['version'])->toBe(1)
        ->and($words['language'])->toBe('en-US')
        ->and($words['words'])->toHaveCount(20)
        ->and($words['words'][0])->toBe(['scene_id' => 's001', 'text' => 'Ever', 'start_ms' => 500, 'end_ms' => 700])
        ->and($words['words'][7])->toBe(['scene_id' => 's002', 'text' => 'In', 'start_ms' => 3_550, 'end_ms' => 3_650]);

    $assets = captionAssets($this->video);
    expect($assets->pluck('path')->all())->toBe(["{$directory}/captions.srt", "{$directory}/captions.vtt", "{$directory}/words.json"])
        ->and($assets->pluck('meta')->all())->toBeJsonEquivalentTo([
            ['format' => 'srt', 'language' => 'en-US', 'cues' => 3, 'estimated' => false],
            ['format' => 'vtt', 'language' => 'en-US', 'cues' => 3, 'estimated' => false],
            ['format' => 'words', 'language' => 'en-US', 'words' => 20, 'estimated' => false],
        ]);

    foreach ($assets as $asset) {
        expect($asset->disk)->toBe('local')
            ->and($asset->scene_key)->toBeNull()
            ->and($asset->pipeline_step_id)->toBe($this->step->id)
            ->and($asset->checksum)->toBe(hash('sha256', (string) $disk->get($asset->path)));
    }

    $step = $this->step->refresh();
    expect($step->status)->toBe(PipelineStepStatus::Done)
        ->and($step->attempts)->toBe(1)
        ->and($step->error)->toBeNull()
        ->and($step->started_at)->not->toBeNull()
        ->and($step->finished_at)->not->toBeNull();
});

it('uses the channel pauses and the sections of the payload', function (): void {
    $this->channel->update(['style' => ['audio' => ['pause_between_scenes_ms' => 100, 'pause_section_change_ms' => 1_000]]]);
    [$first, $second] = AlignmentFixtures::exampleScenes();
    $second['section'] = 'Intro'; // stale section of a reused file: the payload says "The safety brake"
    storeAlignment($this->video, 's001', $first);
    storeAlignment($this->video, 's002', $second);

    BuildCaptions::dispatchSync($this->video->id);

    // s001 lasts 2 850 ms; the section changes, so s002 starts 1 000 ms later.
    expect(Storage::disk('local')->get("videos/{$this->video->id}/captions/captions.vtt"))
        ->toContain("00:00:03.850 --> 00:00:07.100\nIn 1854, a mechanic named Elisha");
});

it('replaces the previous caption assets and is idempotent', function (): void {
    storeExampleAlignments($this->video);
    $directory = "videos/{$this->video->id}/captions";
    Storage::disk('local')->put("{$directory}/captions.srt", 'stale');
    Storage::disk('local')->put("{$directory}/old.srt", 'old');
    $stale = Asset::factory()->for($this->video)->create([
        'type' => AssetType::Caption, 'scene_key' => null, 'path' => "{$directory}/captions.srt", 'meta' => ['format' => 'srt'],
    ]);
    $old = Asset::factory()->for($this->video)->create([
        'type' => AssetType::Caption, 'scene_key' => null, 'path' => "{$directory}/old.srt", 'meta' => ['format' => 'srt'],
    ]);

    BuildCaptions::dispatchSync($this->video->id);
    $firstRun = captionAssets($this->video);
    $files = array_map(fn (string $path): ?string => Storage::disk('local')->get($path), $firstRun->pluck('path')->all());

    BuildCaptions::dispatchSync($this->video->id);
    $secondRun = captionAssets($this->video);

    expect(Asset::query()->whereKey([$stale->id, $old->id])->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists("{$directory}/old.srt"))->toBeFalse()
        ->and(Storage::disk('local')->get("{$directory}/captions.srt"))->toBe(AlignmentFixtures::EXAMPLE_SRT)
        ->and($secondRun)->toHaveCount(3)
        ->and($secondRun->pluck('id')->intersect($firstRun->pluck('id')))->toBeEmpty()
        ->and($secondRun->pluck('checksum')->all())->toBe($firstRun->pluck('checksum')->all())
        ->and(array_map(fn (string $path): ?string => Storage::disk('local')->get($path), $secondRun->pluck('path')->all()))->toBe($files)
        ->and($this->step->refresh()->status)->toBe(PipelineStepStatus::Done)
        ->and($this->step->attempts)->toBe(2);
});

it('keeps a replaced file that another asset still uses', function (): void {
    storeExampleAlignments($this->video);
    $shared = 'shared/legacy.srt';
    Storage::disk('local')->put($shared, 'legacy');
    Asset::factory()->for($this->video)->create(['type' => AssetType::Caption, 'scene_key' => null, 'path' => $shared, 'meta' => []]);
    Asset::factory()->create(['type' => AssetType::Caption, 'scene_key' => null, 'path' => $shared, 'meta' => []]);

    BuildCaptions::dispatchSync($this->video->id);

    expect(Storage::disk('local')->get($shared))->toBe('legacy')
        ->and(captionAssets($this->video))->toHaveCount(3);
});

it('uses the newest alignment of a scene', function (): void {
    [$first, $second] = AlignmentFixtures::exampleScenes();
    storeAlignment($this->video, 's001', AlignmentFixtures::file('s001', 'Outdated narration.'), now()->subHour()->toDateTimeString());
    storeAlignment($this->video, 's001', $first);
    storeAlignment($this->video, 's002', $second);

    BuildCaptions::dispatchSync($this->video->id);

    expect(Storage::disk('local')->get("videos/{$this->video->id}/captions/captions.srt"))->toBe(AlignmentFixtures::EXAMPLE_SRT);
});

it('marks the captions as estimated when a scene has no timings', function (): void {
    [$first] = AlignmentFixtures::exampleScenes();
    storeAlignment($this->video, 's001', $first);
    storeAlignment($this->video, 's002', AlignmentFixtures::file('s002', 'No timings here.', durationMs: 1_000, timedAs: null));

    BuildCaptions::dispatchSync($this->video->id);

    expect(captionAssets($this->video)->pluck('meta.estimated')->all())->toBe([true, true, true])
        ->and($this->step->refresh()->status)->toBe(PipelineStepStatus::Done);
});

it('fails the step when a scene has no alignment', function (): void {
    [$first] = AlignmentFixtures::exampleScenes();
    storeAlignment($this->video, 's001', $first);

    BuildCaptions::dispatchSync($this->video->id);

    $step = $this->step->refresh();
    expect($step->status)->toBe(PipelineStepStatus::Failed)
        ->and($step->error)->toBe('A cena «s002» não tem arquivo de alinhamento: gere o áudio da cena antes das legendas.')
        ->and($step->finished_at)->not->toBeNull()
        ->and(captionAssets($this->video))->toBeEmpty()
        ->and(Storage::disk('local')->exists("videos/{$this->video->id}/captions/captions.srt"))->toBeFalse();
});

it('fails the step when the alignment file is missing, invalid or of another scene', function (Closure $store, string $error): void {
    [$first] = AlignmentFixtures::exampleScenes();
    storeAlignment($this->video, 's001', $first);
    $store($this->video);

    BuildCaptions::dispatchSync($this->video->id);

    expect($this->step->refresh()->status)->toBe(PipelineStepStatus::Failed)
        ->and($this->step->error)->toBe($error)
        ->and(captionAssets($this->video))->toBeEmpty();
})->with([
    'missing file' => [function (Video $video): void {
        $asset = storeAlignment($video, 's002', AlignmentFixtures::file('s002', 'Hi.'));
        Storage::disk('local')->delete($asset->path);
    }, 'O arquivo de alinhamento da cena «s002» não está no disco: refaça o áudio da cena.'],
    'version 2' => [function (Video $video): void {
        storeAlignment($video, 's002', ['version' => 2] + AlignmentFixtures::file('s002', 'Hi.'));
    }, 'O arquivo de alinhamento da cena «s002» é inválido (versão «2» não suportada (esperada 1)): refaça o áudio da cena.'],
    'not JSON' => [function (Video $video): void {
        storeAlignment($video, 's002', '{broken');
    }, 'O arquivo de alinhamento da cena «s002» é inválido (o arquivo não é um JSON válido): refaça o áudio da cena.'],
    'other scene' => [function (Video $video): void {
        storeAlignment($video, 's002', AlignmentFixtures::file('s009', 'Hi.'));
    }, 'O arquivo de alinhamento da cena «s002» pertence à cena «s009»: refaça o áudio da cena.'],
]);

it('keeps the previous captions when it fails', function (): void {
    $previous = Asset::factory()->for($this->video)->create(['type' => AssetType::Caption, 'scene_key' => null, 'meta' => []]);

    BuildCaptions::dispatchSync($this->video->id);

    expect($this->step->refresh()->status)->toBe(PipelineStepStatus::Failed)
        ->and(captionAssets($this->video)->pluck('id')->all())->toBe([$previous->id]);
});

it('creates the captions step when the video has none', function (): void {
    $video = captionsVideo($this->channel, [['scene_id' => 's001', 'section' => 'Intro']]);
    storeAlignment($video, 's001', AlignmentFixtures::exampleScenes()[0]);

    BuildCaptions::dispatchSync($video->id);

    $steps = $video->steps()->where('step', PipelineStepName::Captions)->get();
    expect($steps)->toHaveCount(1)
        ->and($steps->first()?->status)->toBe(PipelineStepStatus::Done)
        ->and(captionAssets($video)->pluck('pipeline_step_id')->unique()->all())->toBe([$steps->first()?->id]);
});

it('marks the step failed when the job fails for an unexpected reason', function (): void {
    $this->step->update(['status' => PipelineStepStatus::Running]);

    (new BuildCaptions($this->video->id))->failed(new RuntimeException('disk full'));

    expect($this->step->refresh()->status)->toBe(PipelineStepStatus::Failed)
        ->and($this->step->error)->toBe('Falha inesperada ao gerar as legendas; veja o job com falha no Horizon e tente de novo.');
});

it('leaves a done step alone when a late failure arrives', function (): void {
    $this->step->update(['status' => PipelineStepStatus::Done]);

    (new BuildCaptions($this->video->id))->failed(new RuntimeException('late'));

    expect($this->step->refresh()->status)->toBe(PipelineStepStatus::Done);
});

it('is queued once per video on the default queue', function (): void {
    Queue::fake();

    BuildCaptions::dispatch($this->video->id);
    BuildCaptions::dispatch($this->video->id);
    BuildCaptions::dispatch(captionsVideo($this->channel, [['scene_id' => 's001', 'section' => 'Intro']])->id);

    Queue::assertPushedOn('default', BuildCaptions::class);
    Queue::assertPushed(BuildCaptions::class, 2);
    Queue::assertPushed(BuildCaptions::class, fn (BuildCaptions $job): bool => $job->uniqueId() === $this->video->id);
});

it('builds the captions without a step when called directly', function (): void {
    storeExampleAlignments($this->video);

    $assets = app(VideoCaptions::class)->build($this->video);

    expect($assets)->toHaveCount(3)
        ->and(array_map(fn (Asset $asset): ?string => $asset->pipeline_step_id, $assets))->toBe([null, null, null]);
});
