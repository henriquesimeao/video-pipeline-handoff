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
use Illuminate\Pipeline\Pipeline;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AlignmentFixtures;
use Tests\Support\FlakyDisk;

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

/**
 * Contents of the caption file of the given format (srt, vtt, words).
 */
function captionFile(Video $video, string $format): ?string
{
    $asset = captionAssets($video)->first(fn (Asset $asset): bool => ($asset->meta['format'] ?? null) === $format);

    return $asset === null ? null : Storage::disk('local')->get($asset->path);
}

/**
 * Asserts every given asset still has its file, with the stored checksum.
 *
 * @param  Collection<int, Asset>  $assets
 */
function expectFilesMatchChecksums(Collection $assets): void
{
    foreach ($assets as $asset) {
        expect(Storage::disk('local')->exists($asset->path))->toBeTrue()
            ->and(hash('sha256', (string) Storage::disk('local')->get($asset->path)))->toBe($asset->checksum);
    }
}

/**
 * Runs a job through its middleware, like the worker does.
 */
function runThroughMiddleware(BuildCaptions $job): void
{
    (new Pipeline(app()))
        ->send($job)
        ->through($job->middleware())
        ->then(fn (BuildCaptions $job) => app()->call([$job, 'handle']));
}

it('writes the SRT, VTT and words files of a run in a folder of its own', function (): void {
    storeExampleAlignments($this->video);

    BuildCaptions::dispatchSync($this->video->id);

    $assets = captionAssets($this->video);
    $folders = $assets->map(fn (Asset $asset): string => dirname($asset->path))->unique()->values();
    expect($folders)->toHaveCount(1)
        ->and($folders[0])->toMatch('#^videos/'.$this->video->id.'/captions/[0-9A-HJKMNP-TV-Z]{26}$#')
        ->and($assets->map(fn (Asset $asset): string => basename($asset->path))->all())->toBe(['captions.srt', 'captions.vtt', 'words.json'])
        ->and(captionFile($this->video, 'srt'))->toBe(AlignmentFixtures::EXAMPLE_SRT)
        ->and(captionFile($this->video, 'vtt'))->toBe(AlignmentFixtures::EXAMPLE_VTT);

    $words = json_decode((string) captionFile($this->video, 'words'), true);
    expect($words['version'])->toBe(1)
        ->and($words['language'])->toBe('en-US')
        ->and($words['words'])->toHaveCount(20)
        ->and($words['words'][0])->toBe(['scene_id' => 's001', 'text' => 'Ever', 'start_ms' => 500, 'end_ms' => 700])
        ->and($words['words'][7])->toBe(['scene_id' => 's002', 'text' => 'In', 'start_ms' => 3_550, 'end_ms' => 3_650]);

    expect($assets->pluck('meta')->all())->toBeJsonEquivalentTo([
        ['format' => 'srt', 'language' => 'en-US', 'cues' => 3, 'estimated' => false],
        ['format' => 'vtt', 'language' => 'en-US', 'cues' => 3, 'estimated' => false],
        ['format' => 'words', 'language' => 'en-US', 'words' => 20, 'estimated' => false],
    ]);

    foreach ($assets as $asset) {
        expect($asset->disk)->toBe('local')
            ->and($asset->scene_key)->toBeNull()
            ->and($asset->pipeline_step_id)->toBe($this->step->id);
    }

    expectFilesMatchChecksums($assets);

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
    expect(captionFile($this->video, 'vtt'))->toContain("00:00:03.850 --> 00:00:07.100\nIn 1854, a mechanic named Elisha");
});

it('replaces the previous caption assets and is idempotent', function (): void {
    storeExampleAlignments($this->video);
    $directory = VideoCaptions::directory($this->video);
    // Captions of the first layout (T10), straight in the captions folder.
    Storage::disk('local')->put("{$directory}/captions.srt", 'stale');
    $legacy = Asset::factory()->for($this->video)->create([
        'type' => AssetType::Caption, 'scene_key' => null, 'path' => "{$directory}/captions.srt", 'meta' => ['format' => 'srt'],
    ]);

    BuildCaptions::dispatchSync($this->video->id);
    $firstRun = captionAssets($this->video);
    $firstContents = $firstRun->map(fn (Asset $asset): ?string => Storage::disk('local')->get($asset->path))->all();

    BuildCaptions::dispatchSync($this->video->id);
    $secondRun = captionAssets($this->video);

    expect(Asset::query()->whereKey($legacy->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists("{$directory}/captions.srt"))->toBeFalse()
        ->and($secondRun)->toHaveCount(3)
        ->and($secondRun->pluck('id')->intersect($firstRun->pluck('id')))->toBeEmpty()
        ->and($secondRun->pluck('checksum')->all())->toBe($firstRun->pluck('checksum')->all())
        ->and($secondRun->map(fn (Asset $asset): ?string => Storage::disk('local')->get($asset->path))->all())->toBe($firstContents)
        // The first run's folder is gone; only the current one is left.
        ->and(Storage::disk('local')->directories($directory))->toBe([dirname($secondRun->first()->path)])
        ->and($this->step->refresh()->status)->toBe(PipelineStepStatus::Done)
        ->and($this->step->attempts)->toBe(2);
});

it('removes older unreferenced run folders and keeps newer and referenced ones', function (): void {
    storeExampleAlignments($this->video);
    $directory = VideoCaptions::directory($this->video);
    $disk = Storage::disk('local');
    $crashed = "{$directory}/01ARZ3NDEKTSV4RRFFQ69G5FAV";   // an older run that died before the swap
    $shared = "{$directory}/01ARZ3NDEKTSV4RRFFQ69G5FAW";    // older, but another asset still points into it
    $newer = "{$directory}/7ZZZZZZZZZZZZZZZZZZZZZZZZZ";     // a newer run, maybe still writing
    $disk->put("{$crashed}/captions.srt", 'half');
    $disk->put("{$shared}/captions.srt", 'shared');
    $disk->put("{$newer}/captions.srt", 'newer');
    Asset::factory()->create(['type' => AssetType::Caption, 'scene_key' => null, 'path' => "{$shared}/captions.srt", 'meta' => []]);

    BuildCaptions::dispatchSync($this->video->id);

    expect($disk->exists($crashed))->toBeFalse()
        ->and($disk->get("{$shared}/captions.srt"))->toBe('shared')
        ->and($disk->get("{$newer}/captions.srt"))->toBe('newer');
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

it('keeps the previous captions intact when writing a file fails', function (string $failingFile, bool $truncate): void {
    storeExampleAlignments($this->video);
    BuildCaptions::dispatchSync($this->video->id);
    $previous = captionAssets($this->video);
    $previousFolder = dirname($previous->first()->path);

    $disk = FlakyDisk::wrap('local', function (string $path, string $contents, Closure $write) use ($failingFile, $truncate): bool {
        if (basename($path) !== $failingFile) {
            return $write($contents);
        }

        // A truncated file is "written" (true) but shorter; otherwise the disk reports false, as `local` does.
        return $truncate ? $write(substr($contents, 0, 10)) : false;
    });

    BuildCaptions::dispatchSync($this->video->id);

    $step = $this->step->refresh();
    expect($step->status)->toBe(PipelineStepStatus::Failed)
        ->and($step->error)->toBe("Não foi possível gravar o arquivo de legendas «{$failingFile}» no disco; as legendas anteriores foram mantidas. Verifique o espaço em disco e tente de novo.")
        ->and(captionAssets($this->video)->pluck('id')->all())->toBe($previous->pluck('id')->all())
        // The failed run's folder (with the files written before the failure) is removed.
        ->and($disk->directories(VideoCaptions::directory($this->video)))->toBe([$previousFolder]);

    expectFilesMatchChecksums(captionAssets($this->video));
})->with([
    'put() returns false on the first file' => ['captions.srt', false],
    'put() returns false after the first write' => ['captions.vtt', false],
    'the written file is truncated' => ['words.json', true],
]);

it('keeps the previous captions intact when the swap transaction fails', function (): void {
    storeExampleAlignments($this->video);
    BuildCaptions::dispatchSync($this->video->id);
    $previous = captionAssets($this->video);
    $created = 0;
    Asset::creating(function (Asset $asset) use (&$created): void {
        if ($asset->type === AssetType::Caption && ++$created === 2) {
            throw new RuntimeException('database went away');
        }
    });

    expect(fn () => BuildCaptions::dispatchSync($this->video->id))->toThrow(RuntimeException::class, 'database went away');

    expect($this->step->refresh()->status)->toBe(PipelineStepStatus::Failed)
        ->and(captionAssets($this->video)->pluck('id')->all())->toBe($previous->pluck('id')->all())
        ->and(Storage::disk('local')->directories(VideoCaptions::directory($this->video)))->toBe([dirname($previous->first()->path)]);

    expectFilesMatchChecksums(captionAssets($this->video));
});

it('discards a stale run: it never marks the step done after a newer run started', function (): void {
    storeExampleAlignments($this->video);
    $previous = Asset::factory()->for($this->video)->create(['type' => AssetType::Caption, 'scene_key' => null, 'meta' => []]);
    $step = $this->step;

    FlakyDisk::wrap('local', function (string $path, string $contents, Closure $write) use ($step): bool {
        if (basename($path) === 'captions.srt') {
            // A newer run takes the step while this one is writing.
            PipelineStep::query()->whereKey($step->id)->increment('attempts');
        }

        return $write($contents);
    });

    BuildCaptions::dispatchSync($this->video->id);

    $step->refresh();
    expect($step->status)->toBe(PipelineStepStatus::Running)
        ->and($step->attempts)->toBe(2)
        ->and($step->finished_at)->toBeNull()
        ->and(captionAssets($this->video)->pluck('id')->all())->toBe([$previous->id])
        ->and(Storage::disk('local')->directories(VideoCaptions::directory($this->video)))->toBe([]);
});

it('does not mark the step failed when a stale run fails', function (): void {
    storeExampleAlignments($this->video);
    $step = $this->step;

    FlakyDisk::wrap('local', function (string $path, string $contents, Closure $write) use ($step): bool {
        PipelineStep::query()->whereKey($step->id)->increment('attempts');

        return false;
    });

    BuildCaptions::dispatchSync($this->video->id);

    expect($step->refresh()->status)->toBe(PipelineStepStatus::Running)
        ->and($step->error)->toBeNull();
});

it('uses the newest alignment of a scene', function (): void {
    [$first, $second] = AlignmentFixtures::exampleScenes();
    storeAlignment($this->video, 's001', AlignmentFixtures::file('s001', 'Outdated narration.'), now()->subHour()->toDateTimeString());
    storeAlignment($this->video, 's001', $first);
    storeAlignment($this->video, 's002', $second);

    BuildCaptions::dispatchSync($this->video->id);

    expect(captionFile($this->video, 'srt'))->toBe(AlignmentFixtures::EXAMPLE_SRT);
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
        ->and(Storage::disk('local')->exists(VideoCaptions::directory($this->video)))->toBeFalse();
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
    'non-finite time' => [function (Video $video): void {
        $json = AlignmentFixtures::json(AlignmentFixtures::file('s002', 'Hi.'));
        storeAlignment($video, 's002', str_replace('"character_start_times_seconds":[0,', '"character_start_times_seconds":[1e400,', $json));
    }, 'O arquivo de alinhamento da cena «s002» é inválido (o campo «alignment.character_start_times_seconds» é inválido): refaça o áudio da cena.'],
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

it('times out before Redis hands the job to another worker, and keeps the unique lock 10 minutes', function (): void {
    $job = new BuildCaptions($this->video->id);

    expect($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'))
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->uniqueFor)->toBe(600);
});

it('does not lose a rebuild dispatched while another build runs', function (): void {
    storeExampleAlignments($this->video);
    $job = (new BuildCaptions($this->video->id))->withFakeQueueInteractions();
    $lock = Cache::lock((new WithoutOverlapping("captions:{$this->video->id}"))->getLockKey($job), 120);
    expect($lock->get())->toBeTrue(); // the running build

    runThroughMiddleware($job);

    // Released, not failed, and retried by time for longer than the running build can hold the lock.
    $job->assertReleased(BuildCaptions::RELEASE_AFTER_SECONDS)->assertNotFailed();
    expect($this->step->refresh()->status)->toBe(PipelineStepStatus::Pending)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThanOrEqual(
            now()->addSeconds(BuildCaptions::LOCK_EXPIRES_AFTER_SECONDS + $job->timeout)->getTimestamp(),
        );

    $lock->release();
    $retry = (new BuildCaptions($this->video->id))->withFakeQueueInteractions();
    runThroughMiddleware($retry);

    $retry->assertNotReleased()->assertNotFailed();
    expect($this->step->refresh()->status)->toBe(PipelineStepStatus::Done)
        ->and(captionAssets($this->video))->toHaveCount(3);
});

it('builds the captions without a step when called directly', function (): void {
    storeExampleAlignments($this->video);

    $assets = app(VideoCaptions::class)->build($this->video);

    expect($assets)->toHaveCount(3)
        ->and(array_map(fn (Asset $asset): ?string => $asset->pipeline_step_id, $assets))->toBe([null, null, null]);
});

it('builds the captions of a 40-minute narration fast and in little memory', function (): void {
    $scenes = array_map(fn (int $n): array => ['scene_id' => sprintf('s%03d', $n), 'section' => 'Part '.intdiv($n - 1, 20)], range(1, 200));
    $video = captionsVideo($this->channel, $scenes);
    $sentence = 'Every day millions of people step into a metal box hanging on steel cables, and almost nobody wonders why it never falls.';

    foreach ($scenes as $index => ['scene_id' => $sceneId, 'section' => $section]) {
        // ~30 words and ~12 s per scene: 200 scenes ≈ 6 000 words and 40 minutes.
        $narration = "Scene {$index}: {$sentence} {$sentence}";
        storeAlignment($video, $sceneId, AlignmentFixtures::file($sceneId, $narration, section: $section, prefix: '[calm] ', msPerChar: 48));
    }

    memory_reset_peak_usage();
    $memoryBefore = memory_get_usage();
    $started = hrtime(true);

    $assets = app(VideoCaptions::class)->build($video);

    $seconds = (hrtime(true) - $started) / 1e9;
    $megabytes = (memory_get_peak_usage() - $memoryBefore) / 1_048_576;
    $words = collect($assets)->firstWhere(fn (Asset $asset): bool => $asset->meta['format'] === 'words');

    expect($words?->meta['words'])->toBeGreaterThanOrEqual(6_000)
        ->and($seconds)->toBeLessThan(3.0)
        ->and($megabytes)->toBeLessThan(64.0);
});
