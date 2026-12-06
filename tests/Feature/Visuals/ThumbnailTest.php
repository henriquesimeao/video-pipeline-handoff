<?php

declare(strict_types=1);

use App\Domain\Audio\PauseReason;
use App\Domain\Production\VideoProduction;
use App\Domain\Render\HyperFramesTemplates;
use App\Domain\Scripts\ScriptChecksum;
use App\Domain\Thumbnails\InvalidThumbnail;
use App\Domain\Thumbnails\ThumbnailArtGenerator;
use App\Domain\Thumbnails\ThumbnailAssets;
use App\Domain\Thumbnails\ThumbnailBusy;
use App\Domain\Thumbnails\ThumbnailCompositor;
use App\Domain\Thumbnails\ThumbnailImage;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Thumbnails\ThumbnailRefused;
use App\Domain\Thumbnails\ThumbnailScript;
use App\Domain\Thumbnails\ThumbnailTooLarge;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\ScenePromptBuilder;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Jobs\Thumbnails\ComposeThumbnail;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Asset;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use Database\Factories\ScriptRevisionFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RenderFakes;
use Tests\Support\ThumbnailFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-t15');
    $this->prices = VisualFakes::prices();
    RenderFakes::configure();
    RenderFakes::fakeService();
    Bus::fake();
});

/**
 * A producing long video of the contract example whose `seo.thumbnail` and topic are `$thumbnail` / `$topic`.
 *
 * @param  array<string, mixed>|null  $thumbnail  `seo.thumbnail` (null removes it)
 * @param  array<string, mixed>  $channel
 */
function thumbVideo(?array $thumbnail = ['text' => 'CABLE SNAPS?', 'concept' => 'Snapped cable over an elevator car'], array $channel = [], ?Channel $on = null): Video
{
    $channel = $on ?? Channel::factory()->create($channel);
    $script = Script::factory()->create(['channel_id' => $channel->getKey(), 'title' => 'Why elevators almost never fall']);
    $payload = ScriptRevisionFactory::payloadFor($script);
    $payload['title'] = 'Why elevators almost never fall';
    $payload['topic']['theme'] = 'How elevators work';
    // Checksums are unique across revisions: several videos of one channel need distinct payloads.
    $payload['notes'] = 'T15 '.$script->getKey();
    unset($payload['seo']['thumbnail']);
    if ($thumbnail !== null) {
        $payload['seo']['thumbnail'] = $thumbnail;
    }

    $revision = ScriptRevision::factory()->create(['script_id' => $script->getKey(), 'payload' => $payload, 'checksum' => ScriptChecksum::forPayload($payload)]);

    return VisualFakes::video($revision);
}

function thumbnails(): ThumbnailProduction
{
    return app(ThumbnailProduction::class);
}

function thumbStep(Video $video): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Thumbnail)->sole();
}

function runArt(PipelineStep $step, bool $force = false): GenerateThumbnailArt
{
    $job = (new GenerateThumbnailArt((string) $step->getKey(), $force))->withFakeQueueInteractions();
    $job->job->attempts = 1;
    $job->handle(app(ThumbnailArtGenerator::class));

    return $job;
}

function runCompose(PipelineStep $step, ?string $text = null, string $runId = 'run-a'): ComposeThumbnail
{
    $job = (new ComposeThumbnail((string) $step->getKey(), $text, $runId))->withFakeQueueInteractions();
    $job->handle(app(ThumbnailCompositor::class));

    if (! $job->job->isReleased()) {
        ThumbnailFakes::composeEnded((string) $step->getKey());
    }

    return $job;
}

/**
 * @param  (Closure(Request, array<string, mixed>): mixed)|null  $respond
 * @param  (Closure(array<string, mixed>): string)|null  $png
 */
function fakeSnapshots(?Closure $respond = null, ?Closure $png = null): void
{
    ThumbnailFakes::snapshots($respond, $png);
}

/**
 * @return list<array<string, mixed>>
 */
function snapshotRequests(): array
{
    return ThumbnailFakes::bodies();
}

/**
 * The video's thumbnail step with its art generated (Gemini fake) and, with `$compose`, its three options.
 */
function thumbReady(Video $video, bool $compose = true, string $runId = 'run-a'): PipelineStep
{
    VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(VisualFakes::png(32, 18), VisualFakes::usage()));
    fakeSnapshots();
    $step = thumbnails()->start($video);
    runArt($step);

    if ($compose) {
        runCompose($step, runId: $runId);
    }

    return $step->refresh();
}

/**
 * A PNG of random pixels (does not compress): about 2.7 MB at 1280×720.
 */
function noisyPng(int $width = 1280, int $height = 720): string
{
    $image = imagecreatetruecolor($width, $height);
    mt_srand(15);
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
        }
    }
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

describe('prompt and text', function (): void {
    it('builds the art prompt from the concept, the title and the channel style', function (): void {
        $video = thumbVideo(channel: ['style' => ['visual' => ['image_style' => 'bold flat vector art']]]);
        $prompt = ThumbnailScript::for($video)->prompt();

        expect($prompt->text)->toBe('Snapped cable over an elevator car. Background art for a YouTube thumbnail about "Why elevators almost never fall": '
            .'one clear focal subject, bold composition, strong contrast, empty area for a headline, no text, no letters, no labels, no logos, '
            .'no watermark. Style: bold flat vector art')
            ->and($prompt->aspectRatio)->toBe('16:9')
            ->and($prompt->size)->toBe('1K')
            ->and($prompt->sceneId)->toBe('thumbnail')
            ->and($prompt->channelId)->toBe($video->resolveChannel()->getKey());
    });

    it('uses «{title} — {topic}» without a concept, and the default style', function (): void {
        $prompt = ThumbnailScript::for(thumbVideo(['text' => 'X']))->prompt();

        expect($prompt->text)->toStartWith('Why elevators almost never fall — How elevators work. Background art for a YouTube thumbnail about "Why elevators almost never fall": ')
            ->and($prompt->text)->toEndWith('. Style: clean editorial illustration, soft light');
    });

    it('writes seo.thumbnail.text, else the title', function (): void {
        expect(ThumbnailScript::for(thumbVideo())->defaultText())->toBe('CABLE SNAPS?')
            ->and(ThumbnailScript::for(thumbVideo())->defaultTextSource())->toBe('seo')
            ->and(ThumbnailScript::for(thumbVideo(null))->defaultText())->toBe('Why elevators almost never fall')
            ->and(ThumbnailScript::for(thumbVideo(null))->defaultTextSource())->toBe('title');
    });

    it('limits only the edited text to 40 characters', function (): void {
        expect(ThumbnailProduction::validText('  Freio   de segurança  '))->toBe('Freio de segurança')
            ->and(fn () => ThumbnailProduction::validText(str_repeat('a', 41)))->toThrow(ThumbnailRefused::class, 'no máximo 40')
            ->and(fn () => ThumbnailProduction::validText('   '))->toThrow(ThumbnailRefused::class, 'vazio');
    });
});

describe('«Produzir» and the step', function (): void {
    it('creates one thumbnail step with the art estimate and queues its art, also in test mode', function (bool $testMode): void {
        $video = thumbVideo();
        $video->forceFill(['test_mode' => $testMode])->save();

        $step = thumbnails()->start($video);

        expect($step->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->scene_key)->toBeNull()
            ->and($step->estimated_cost_usd)->toBe(VisualFakes::ESTIMATE_1K)
            ->and(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeTrue()
            ->and(thumbnails()->start($video)->getKey())->toBe($step->getKey());
        Bus::assertDispatchedTimes(GenerateThumbnailArt::class, 1);
        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => $job->queue === 'visual' && ! $job->force);
    })->with(['production' => false, 'test mode' => true]);

    it('plans the art at no cost when an art of the same channel and prompt is on disk', function (): void {
        $first = thumbVideo();
        thumbReady($first, compose: false);
        $second = thumbVideo(on: $first->resolveChannel());

        expect(thumbnails()->plan($second)->reused)->toBeTrue()
            ->and(thumbnails()->plan($second)->estimatedCostUsd)->toBe('0.0000')
            ->and(thumbnails()->plan(thumbVideo())->reused)->toBeFalse();
    });
});

describe('art (GenerateThumbnailArt)', function (): void {
    it('generates the art with Gemini, records the real tokens and queues the composition', function (): void {
        $video = thumbVideo();
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(VisualFakes::png(32, 18), VisualFakes::usage()));
        $step = thumbnails()->start($video);

        runArt($step);

        $art = app(ThumbnailAssets::class)->art($video);
        $request = VisualFakes::requests()[0];
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($request['input'])->toBe(ThumbnailScript::for($video)->prompt()->text)
            ->and($request['response_format']['aspect_ratio'])->toBe('16:9')
            ->and($request['response_format']['image_size'])->toBe('1K')
            ->and($art?->type)->toBe(AssetType::Thumbnail)
            ->and($art?->scene_key)->toBeNull()
            ->and($art?->path)->toStartWith("thumbnails/{$video->getKey()}/art/")
            ->and($art?->meta['kind'])->toBe('art')
            ->and($art?->meta['cost_ledger_ids'])->toHaveCount(3)
            ->and($art?->input_hash)->toBe(ThumbnailScript::for($video)->prompt()->inputHash())
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->pluck('provider_price_id')->sort()->values()->all())
            ->toBe(collect($this->prices)->map(fn (ProviderPrice $price): string => (string) $price->getKey())->sort()->values()->all())
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->pluck('units')->map(fn (mixed $u): int => (int) $u)->sort()->values()->all())
            ->toBe([34, 900, 1120])
            ->and(SceneImageMarkers::isQueued((string) $step->getKey()))->toBeFalse();
        Bus::assertDispatched(ComposeThumbnail::class, fn (ComposeThumbnail $job): bool => $job->stepId === $step->getKey() && $job->text === null && $job->queue === 'render');
    });

    it('reuses the art of another video of the channel without calling Gemini', function (): void {
        $first = thumbVideo();
        thumbReady($first, compose: false);
        $second = thumbVideo(on: $first->resolveChannel());
        $calls = count(VisualFakes::requests());

        $step = thumbnails()->start($second);
        runArt($step);

        $art = app(ThumbnailAssets::class)->art($second);
        expect(count(VisualFakes::requests()))->toBe($calls)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($step->estimated_cost_usd)->toBe('0.0000')
            ->and($art?->path)->toBe(app(ThumbnailAssets::class)->art($first)?->path)
            ->and($art?->meta['reused_from_asset_id'])->toBe(app(ThumbnailAssets::class)->art($first)?->getKey())
            ->and(CostLedger::query()->where('video_id', $second->getKey())->count())->toBe(0);
    });

    it('pauses for the budget and resumes after «Aprovar novo teto»', function (): void {
        $video = thumbVideo(channel: ['budget_long_usd' => '0.01']);
        VisualFakes::fakeApi();
        $step = thumbnails()->start($video);

        runArt($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Paused)
            ->and(PauseReason::of($step->error))->toBe(PauseReason::Budget)
            ->and($video->refresh()->status)->toBe(VideoStatus::PausedBudget)
            ->and(VisualFakes::requests())->toBe([])
            ->and(app(VideoProduction::class)->isPausedFor($video, PauseReason::Budget))->toBeTrue();

        Bus::fake();
        app(VideoProduction::class)->approveBudget($video, app(VideoProduction::class)->suggestedLimit($video), User::factory()->create());

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => $job->stepId === $step->getKey());
    });

    it('fails the step with a pt_BR reason when Gemini refuses', function (): void {
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::refusal('No.'));
        $step = thumbnails()->start(thumbVideo());

        runArt($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('A Gemini recusou gerar a arte da thumbnail: «No.»');
        Bus::assertNotDispatched(ComposeThumbnail::class);
    });
});

describe('composition (ComposeThumbnail)', function (): void {
    it('writes one composition and takes one snapshot per layout with the variables, for free', function (): void {
        $video = thumbVideo(channel: ['style' => ['colors' => ['primary' => '#F59E0B']]]);
        $step = thumbReady($video, compose: false);
        $ledger = CostLedger::query()->count();

        $job = runCompose($step);

        $requests = snapshotRequests();
        $dir = $requests[0]['composition_dir'];
        expect($requests)->toHaveCount(3)
            ->and(array_map(fn (array $r): string => $r['variables']['layout'], $requests))->toBe(['left', 'bottom', 'center'])
            ->and(array_values(array_unique(array_map(fn (array $r): string => $r['composition_dir'], $requests))))->toBe([$dir])
            ->and($dir)->toMatch('#^thumbnails/'.$video->getKey().'/[0-9a-f]{64}/composition$#')
            ->and($requests[0]['at'])->toBe([0.5])
            ->and($requests[0]['variables'])->toBe([
                'art' => 'media/art.png', 'text' => 'CABLE SNAPS?', 'color_primary' => '#f59e0b', 'color_background' => '#0f172a',
                'color_text' => '#f8fafc', 'font_heading' => 'Inter', 'layout' => 'left',
            ])
            ->and(RenderFakes::filesUnder($dir))->toBe(['_shared/scene.css', '_shared/scene.js', 'index.html', 'media/art.png'])
            ->and((string) Storage::disk('local')->get("{$dir}/index.html"))->toContain('data-duration="1"');

        $options = app(ThumbnailAssets::class)->options($video);
        expect($options)->toHaveCount(3)
            ->and(array_map(fn (Asset $o): string => $o->meta['layout'], $options))->toBe(['left', 'bottom', 'center'])
            ->and($options[0]->meta)->toMatchArray(['kind' => 'option', 'text' => 'CABLE SNAPS?', 'text_source' => 'seo', 'mime' => 'image/png', 'width' => 1280, 'height' => 720])
            ->and($options[0]->meta['art_asset_id'])->toBe(app(ThumbnailAssets::class)->art($video)?->getKey())
            ->and($options[0]->path)->toEndWith('-left.png')
            ->and(Storage::disk('local')->exists($options[0]->path))->toBeTrue()
            ->and($options[0]->checksum)->toBe(hash('sha256', (string) Storage::disk('local')->get($options[0]->path)))
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($video->refresh()->thumbnail_asset_id)->toBeNull()
            ->and(CostLedger::query()->count())->toBe($ledger)
            ->and(RenderFakes::filesUnder("thumbnails/{$video->getKey()}/runs"))->toBe([]);
        $job->assertNotReleased();
    });

    it('copies the channel logo and sends it as a variable', function (): void {
        Storage::disk('local')->put('channels/logo.png', VisualFakes::png(8, 8));
        $video = thumbVideo(channel: ['style' => ['logo' => 'channels/logo.png']]);

        runCompose(thumbReady($video, compose: false));

        $request = snapshotRequests()[0];
        expect($request['variables']['logo'])->toBe('media/logo.png')
            ->and(Storage::disk('local')->exists($request['composition_dir'].'/media/logo.png'))->toBeTrue();
    });

    it('waits for Retry-After when every snapshot slot is busy (503), then finishes', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        $busy = true;
        fakeSnapshots(function (Request $request, array $body) use (&$busy): mixed {
            return $busy && $body['variables']['layout'] === 'bottom'
                ? Http::response(['error' => ['code' => 'busy', 'message' => 'retry later']], 503, ['Retry-After' => '7'])
                : null;
        });

        runCompose($step)->assertReleased(7);
        expect(app(ThumbnailAssets::class)->options($video))->toBe([])
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done);

        $busy = false;
        runCompose($step)->assertNotReleased();

        // The left snapshot of the first run was kept: 1 + 1 (busy) + 2.
        expect(snapshotRequests())->toHaveCount(4)
            ->and(app(ThumbnailAssets::class)->options($video))->toHaveCount(3);
    });

    it('keeps a PNG up to 2 MB and converts a bigger one to JPEG', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        $big = noisyPng();
        expect(strlen($big))->toBeGreaterThan(ThumbnailImage::MAX_BYTES);
        fakeSnapshots(png: fn (array $body): string => $body['variables']['layout'] === 'center' ? $big : VisualFakes::png(1280, 720));

        runCompose($step);

        [$left, , $center] = app(ThumbnailAssets::class)->options($video);
        expect($left->meta['mime'])->toBe('image/png')
            ->and($center->meta['mime'])->toBe('image/jpeg')
            ->and($center->path)->toEndWith('-center.jpg')
            ->and($center->meta['bytes'])->toBeLessThanOrEqual(ThumbnailImage::MAX_BYTES)
            ->and(getimagesizefromstring((string) Storage::disk('local')->get($center->path))['mime'] ?? null)->toBe('image/jpeg');
    });

    it('fails when even the JPEG is too big, and refuses anything that is not a 1280×720 PNG', function (): void {
        expect(ThumbnailImage::MAX_BYTES)->toBe(2_000_000)
            ->and(fn () => ThumbnailImage::fit(noisyPng(), maxBytes: 10_000))->toThrow(ThumbnailTooLarge::class, 'Thumbnail acima de 2 MB')
            ->and(fn () => ThumbnailImage::fit(VisualFakes::jpeg()))->toThrow(InvalidThumbnail::class)
            ->and(fn () => ThumbnailImage::fit(VisualFakes::png(1280, 721)))->toThrow(InvalidThumbnail::class, 'Thumbnail com tamanho inesperado: 1280×721')
            ->and(fn () => ThumbnailImage::fit(VisualFakes::png(128, 72)))->toThrow(InvalidThumbnail::class, 'Thumbnail com tamanho inesperado: 128×72')
            ->and(ThumbnailImage::fit(VisualFakes::png(1280, 720))->mime)->toBe('image/png');
    });

    it('fails the step with the renderer error when a snapshot is refused', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        fakeSnapshots(fn (): mixed => Http::response(['error' => ['code' => 'snapshot_failed', 'message' => 'chrome died', 'log_tail' => ['boom']]], 422));

        runCompose($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('Thumbnail: o renderer recusou o pedido')
            ->and($step->error)->toContain('boom')
            ->and(app(ThumbnailAssets::class)->options($video))->toBe([]);
    });

    it('replaces the previous options, deletes their files and keeps the chosen layout', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, runId: 'run-a');
        $old = app(ThumbnailAssets::class)->options($video);
        thumbnails()->choose($video, (string) $old[1]->getKey());

        runCompose($step, 'NOVO TEXTO', 'run-b');

        $new = app(ThumbnailAssets::class)->options($video);
        expect($new)->toHaveCount(3)
            ->and(array_map(fn (Asset $o): string => $o->getKey(), $new))->not->toContain($old[0]->getKey())
            ->and(Asset::query()->whereKey(array_map(fn (Asset $o): string => $o->getKey(), $old))->count())->toBe(0)
            ->and(collect($old)->filter(fn (Asset $o): bool => Storage::disk('local')->exists($o->path))->all())->toBe([])
            ->and($video->refresh()->thumbnail_asset_id)->toBe($new[1]->getKey())
            ->and($new[1]->meta['layout'])->toBe('bottom')
            ->and($new[0]->meta['text'])->toBe('NOVO TEXTO')
            ->and($new[0]->meta['text_source'])->toBe('edited');

        // A later composition (e.g. after «Refazer arte») keeps the edited text.
        runCompose($step, null, 'run-c');
        expect(app(ThumbnailAssets::class)->options($video)[0]->meta['text'])->toBe('NOVO TEXTO');
    });

    it('composes nothing while the art is being made again', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        $step->forceFill(['status' => PipelineStepStatus::Pending])->save();

        runCompose($step)->assertNotReleased();

        expect(snapshotRequests())->toBe([])
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Pending);
    });

    it('declares every variable it sends in the real template', function (): void {
        $real = base_path('renderer/templates/hyperframes');
        if (! is_file("{$real}/thumbnail/landscape/index.html")) {
            $this->markTestSkipped('The HyperFrames templates folder is not there.');
        }
        config()->set('services.renderer.templates_path', $real);
        Storage::disk('local')->put('channels/logo.png', VisualFakes::png(8, 8));
        $video = thumbVideo(channel: ['style' => ['logo' => 'channels/logo.png']]);

        runCompose(thumbReady($video, compose: false));

        $html = (string) file_get_contents("{$real}/thumbnail/landscape/index.html");
        preg_match("/data-composition-variables='(.*?)'/s", $html, $match);
        $declared = array_column(json_decode($match[1], true, flags: JSON_THROW_ON_ERROR), 'id');
        $request = snapshotRequests()[0];
        $written = (string) Storage::disk('local')->get($request['composition_dir'].'/index.html');

        expect(array_values(array_diff(array_keys($request['variables']), $declared)))->toBe([])
            ->and(preg_match_all('/\bdata-duration="[^"]*"/', $written))->toBe(1)
            ->and($written)->toContain('data-width="1280" data-height="720" data-duration="1"')
            ->and(app(HyperFramesTemplates::class)->has('thumbnail'))->toBeTrue();
    });
});

describe('owner actions', function (): void {
    it('«Escolher» sets the video thumbnail, only to one of its options', function (): void {
        $video = thumbVideo();
        thumbReady($video);
        $options = app(ThumbnailAssets::class)->options($video);

        thumbnails()->choose($video, (string) $options[2]->getKey());

        expect($video->refresh()->thumbnail_asset_id)->toBe($options[2]->getKey())
            ->and($video->thumbnail?->getKey())->toBe($options[2]->getKey())
            ->and(fn () => thumbnails()->choose($video, (string) app(ThumbnailAssets::class)->art($video)?->getKey()))->toThrow(ThumbnailRefused::class);
    });

    it('«Editar texto» recomposes only: no Gemini request, no cost', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video);
        $calls = count(VisualFakes::requests());
        $ledger = CostLedger::query()->count();
        Bus::fake();

        thumbnails()->editText($step, '  Freio   secreto ');

        Bus::assertDispatched(ComposeThumbnail::class, fn (ComposeThumbnail $job): bool => $job->text === 'Freio secreto');
        Bus::assertNotDispatched(GenerateThumbnailArt::class);
        expect(count(VisualFakes::requests()))->toBe($calls)
            ->and(CostLedger::query()->count())->toBe($ledger)
            ->and(fn () => thumbnails()->editText($step, str_repeat('x', 41)))->toThrow(ThumbnailRefused::class);
    });

    it('«Refazer arte» generates a new art (no reuse) and composes again', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video);
        $oldArt = app(ThumbnailAssets::class)->art($video);
        Bus::fake();

        thumbnails()->redoArt($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Pending)
            ->and($step->estimated_cost_usd)->toBe(VisualFakes::ESTIMATE_1K)
            ->and(SceneImageMarkers::hasRedo((string) $step->getKey()))->toBeTrue();
        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => $job->force);

        runArt($step, force: true);

        $newArt = app(ThumbnailAssets::class)->art($video);
        expect(VisualFakes::requests())->toHaveCount(2)
            ->and($newArt?->getKey())->not->toBe($oldArt?->getKey())
            ->and(Storage::disk('local')->exists((string) $oldArt?->path))->toBeFalse()
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(6);
        Bus::assertDispatched(ComposeThumbnail::class);
    });

    it('refuses the actions while the art job is queued', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video);
        SceneImageMarkers::markQueued((string) $step->getKey());

        expect(thumbnails()->isBusy($step))->toBeTrue()
            ->and(fn () => thumbnails()->redoArt($step))->toThrow(ThumbnailBusy::class)
            ->and(fn () => thumbnails()->editText($step, 'Oi'))->toThrow(ThumbnailBusy::class)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done);
    });

    it('«Tentar de novo» after a failed composition reuses the art and composes again', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        fakeSnapshots(fn (): mixed => Http::response(['error' => ['code' => 'snapshot_failed', 'message' => 'x']], 422));
        runCompose($step);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed);
        Bus::fake();

        thumbnails()->retry($step);
        runArt($step);

        expect(VisualFakes::requests())->toHaveCount(1)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3);
        Bus::assertDispatched(ComposeThumbnail::class);
    });
});

describe('upload, stuck steps and recovery', function (): void {
    it('needs a chosen thumbnail to upload', function (): void {
        $video = thumbVideo();
        thumbReady($video);
        expect($video->refresh()->canUpload())->toBeFalse();

        thumbnails()->choose($video, (string) app(ThumbnailAssets::class)->options($video)[0]->getKey());

        expect($video->refresh()->canUpload())->toBeTrue()
            ->and(Video::query()->whereKey($video->getKey())->first()?->kind)->toBe(VideoKind::Long);
    });

    it('queues again a pending thumbnail whose job was lost', function (): void {
        $video = thumbVideo();
        $step = thumbnails()->start($video);
        expect(app(VideoProduction::class)->stuckSteps($video))->toBe([]);
        SceneImageMarkers::clearQueued((string) $step->getKey());
        Bus::fake();

        expect(array_map(fn (PipelineStep $s): string => $s->getKey(), app(VideoProduction::class)->stuckSteps($video)))->toBe([$step->getKey()])
            ->and(app(VideoProduction::class)->requeueStuck($video))->toBe(1);
        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => $job->stepId === $step->getKey());
    });

    it('composes a done thumbnail that has an art but no options', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        // The composition queued by the art job was lost.
        ThumbnailFakes::composeEnded((string) $step->getKey());
        Bus::fake();

        expect(array_map(fn (PipelineStep $s): string => $s->getKey(), app(VideoProduction::class)->stuckSteps($video)))->toBe([$step->getKey()])
            ->and(app(VideoProduction::class)->requeueStuck($video))->toBe(1);
        Bus::assertDispatched(ComposeThumbnail::class, fn (ComposeThumbnail $job): bool => $job->stepId === $step->getKey());
        Bus::assertNotDispatched(GenerateThumbnailArt::class);
    });

    it('resumes a thumbnail paused by the budget through «Retomar» once the budget covers it', function (): void {
        $video = thumbVideo(channel: ['budget_long_usd' => '0.01']);
        VisualFakes::fakeApi();
        $step = thumbnails()->start($video);
        runArt($step);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Paused);
        $video->resolveChannel()->forceFill(['budget_long_usd' => '20.00'])->save();
        Bus::fake();

        $attempt = app(VideoProduction::class)->resumeWithoutApproval($video);

        expect($attempt->resumed)->toBeTrue()
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Pending);
        Bus::assertDispatched(GenerateThumbnailArt::class);
    });
});

/**
 * The video's composition folders (`thumbnails/<video_id>/<hash>`), by hash.
 *
 * @return list<string>
 */
function compositionHashes(Video $video): array
{
    return array_values(array_filter(
        array_map('basename', Storage::disk('local')->directories("thumbnails/{$video->getKey()}")),
        static fn (string $name): bool => preg_match('/^[0-9a-f]{64}$/', $name) === 1,
    ));
}

describe('T15b M1 — composition after «Refazer arte»', function (): void {
    it('counts a done step whose options were made from an older art as stuck, and «Retomar» composes it', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video);
        Bus::fake();
        thumbnails()->redoArt($step);
        runArt($step, force: true);
        // The composition queued by the art job was dropped (e.g. an older one still held the lock).
        ThumbnailFakes::composeEnded((string) $step->getKey());
        Bus::fake();

        $art = app(ThumbnailAssets::class)->usableArt($video);
        expect(app(ThumbnailAssets::class)->options($video))->toHaveCount(3)
            ->and(app(ThumbnailAssets::class)->options($video)[0]->meta['art_asset_id'])->not->toBe($art?->getKey())
            ->and(array_map(fn (PipelineStep $s): string => $s->getKey(), app(VideoProduction::class)->stuckSteps($video)))->toBe([$step->getKey()])
            ->and(app(VideoProduction::class)->requeueStuck($video))->toBe(1);
        Bus::assertDispatched(ComposeThumbnail::class, fn (ComposeThumbnail $job): bool => $job->stepId === $step->getKey());
        Bus::assertNotDispatched(GenerateThumbnailArt::class);
    });

    it('queues the composition when a redelivered art job finds the step done with options of another art', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video);
        Bus::fake();
        thumbnails()->redoArt($step);
        runArt($step, force: true);
        ThumbnailFakes::composeEnded((string) $step->getKey());
        Bus::fake();

        runArt($step);

        Bus::assertDispatchedTimes(ComposeThumbnail::class, 1);
        expect(VisualFakes::requests())->toHaveCount(2);

        // Options of the current art: a redelivered job does nothing.
        ThumbnailFakes::composeEnded((string) $step->getKey());
        runCompose($step, runId: 'run-new');
        Bus::fake();
        runArt($step);

        Bus::assertNotDispatched(ComposeThumbnail::class);
        expect(app(VideoProduction::class)->stuckSteps($video))->toBe([]);
    });
});

describe('T15b L1 — edited text and concurrent actions', function (): void {
    it('keeps the edited text when its composition fails, and «Tentar de novo» composes with it', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video);
        Bus::fake();

        thumbnails()->editText($step, 'Freio secreto');
        expect(ThumbnailProduction::pendingText((string) $step->getKey()))->toBe('Freio secreto');

        fakeSnapshots(fn (): mixed => Http::response(['error' => ['code' => 'snapshot_failed', 'message' => 'x']], 422));
        runCompose($step, 'Freio secreto', 'run-edit');
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and(app(ThumbnailAssets::class)->options($video)[0]->meta['text'])->toBe('CABLE SNAPS?')
            ->and(ThumbnailProduction::pendingText((string) $step->getKey()))->toBe('Freio secreto');

        thumbnails()->retry($step);
        runArt($step);
        Bus::assertDispatched(ComposeThumbnail::class, fn (ComposeThumbnail $job): bool => $job->text === null);
        ThumbnailFakes::composeEnded((string) $step->getKey());
        fakeSnapshots();
        runCompose($step, null, 'run-retry');

        $options = app(ThumbnailAssets::class)->options($video);
        expect($options[0]->meta['text'])->toBe('Freio secreto')
            ->and($options[0]->meta['text_source'])->toBe('edited')
            ->and(array_unique(array_map(fn (array $r): string => $r['variables']['text'], array_slice(snapshotRequests(), -3))))->toBe(['Freio secreto'])
            ->and(ThumbnailProduction::pendingText((string) $step->getKey()))->toBeNull();
    });

    it('refuses an action while another one of the step holds its lock, and a second edit while the first is queued', function (): void {
        $step = thumbReady(thumbVideo());
        Bus::fake();
        $lock = Cache::lock("thumbnail:{$step->getKey()}", 10);
        $lock->get();

        expect(fn () => thumbnails()->editText($step, 'Um'))->toThrow(ThumbnailBusy::class)
            ->and(fn () => thumbnails()->redoArt($step))->toThrow(ThumbnailBusy::class)
            ->and(ThumbnailProduction::pendingText((string) $step->getKey()))->toBeNull();
        Bus::assertNothingDispatched();

        $lock->release();
        thumbnails()->editText($step, 'Um');

        expect(fn () => thumbnails()->editText($step, 'Dois'))->toThrow(ThumbnailBusy::class)
            ->and(ThumbnailProduction::pendingText((string) $step->getKey()))->toBe('Um');
        Bus::assertDispatchedTimes(ComposeThumbnail::class, 1);
    });
});

describe('T15b L2–L5 — estimate, size, cleanup, limit', function (): void {
    it('«Tentar de novo» estimates 0 when the art can be reused and a new art otherwise', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        $step->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'x'])->save();
        ThumbnailFakes::composeEnded((string) $step->getKey());

        thumbnails()->retry($step);
        expect($step->refresh()->estimated_cost_usd)->toBe('0.0000');

        SceneImageMarkers::clearQueued((string) $step->getKey());
        $step->forceFill(['status' => PipelineStepStatus::Failed])->save();
        Storage::disk('local')->delete((string) app(ThumbnailAssets::class)->art($video)?->path);

        thumbnails()->retry($step);
        expect($step->refresh()->estimated_cost_usd)->toBe(VisualFakes::ESTIMATE_1K);
    });

    it('fails the step when a snapshot is not 1280×720', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        fakeSnapshots(png: fn (): string => VisualFakes::png(128, 72));

        runCompose($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('Thumbnail com tamanho inesperado: 128×72')
            ->and(app(ThumbnailAssets::class)->options($video))->toBe([]);
    });

    it('fails the step through the job when even the JPEG is above the limit (ThumbnailTooLarge)', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        app()->instance(ThumbnailCompositor::class, app()->make(ThumbnailCompositor::class, ['maxBytes' => 10_000]));
        $noise = noisyPng();
        fakeSnapshots(png: fn (): string => $noise);

        runCompose($step)->assertNotReleased();

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('Thumbnail acima de 2 MB mesmo em JPEG qualidade 80')
            ->and(app(ThumbnailAssets::class)->options($video))->toBe([])
            ->and(RenderFakes::filesUnder("thumbnails/{$video->getKey()}/options"))->toBe([])
            ->and(snapshotRequests())->toHaveCount(1);
    });

    it('keeps only the current composition folder after the options are stored', function (): void {
        $video = thumbVideo();
        // Registered first (the first matching fake wins): the second art has other bytes, so its composition hash differs.
        VisualFakes::fakeApi(fn (Request $request, int $call): mixed => VisualFakes::outputImage($call === 1 ? VisualFakes::png(32, 18) : VisualFakes::png(48, 27), VisualFakes::usage()));
        $step = thumbReady($video);
        $first = compositionHashes($video);
        Bus::fake();
        thumbnails()->redoArt($step);
        runArt($step, force: true);
        ThumbnailFakes::composeEnded((string) $step->getKey());

        runCompose($step, runId: 'run-b');

        $current = compositionHashes($video);
        expect($first)->toHaveCount(1)
            ->and($current)->toHaveCount(1)
            ->and($current)->not->toBe($first)
            ->and(snapshotRequests()[3]['composition_dir'])->toBe("thumbnails/{$video->getKey()}/{$current[0]}/composition");
    });

    it('backs off three times on a renderer 5xx, then fails the step in pt_BR', function (): void {
        $video = thumbVideo();
        $step = thumbReady($video, compose: false);
        fakeSnapshots(fn (): mixed => Http::response(['error' => ['code' => 'internal', 'message' => 'chrome crashed']], 500));

        runCompose($step, runId: 'run-5xx')->assertReleased(10);
        runCompose($step, runId: 'run-5xx')->assertReleased(30);
        runCompose($step, runId: 'run-5xx')->assertReleased(60);
        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done);

        runCompose($step, runId: 'run-5xx')->assertNotReleased();

        expect(snapshotRequests())->toHaveCount(4)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toStartWith('Thumbnail: o renderer recusou o pedido (')
            ->and($step->error)->toContain('chrome crashed');
    });
});

describe('T15b — art generation edge cases', function (): void {
    it('fails when the art price disappears after the call; «Tentar de novo» records it once without a new request', function (): void {
        $video = thumbVideo();
        $imagePrice = collect($this->prices)->first(fn (ProviderPrice $price): bool => str_ends_with($price->sku, '-output-image'));
        VisualFakes::fakeApi(function () use ($imagePrice): mixed {
            $imagePrice->delete();

            return VisualFakes::outputImage(VisualFakes::png(32, 18), VisualFakes::usage());
        });
        $step = thumbnails()->start($video);

        runArt($step);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('o custo não foi registrado')
            ->and(app(ThumbnailAssets::class)->usableArt($video))->not->toBeNull()
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(0);
        Bus::assertNotDispatched(ComposeThumbnail::class);

        $imagePrice->replicate()->save();
        thumbnails()->retry($step);
        runArt($step);
        runArt($step);

        expect(VisualFakes::requests())->toHaveCount(1)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3)
            ->and(app(ThumbnailAssets::class)->art($video)?->meta['cost_ledger_ids'])->toHaveCount(3);
        Bus::assertDispatched(ComposeThumbnail::class);
    });

    it('makes one Gemini request when two art jobs run for the same step', function (): void {
        $video = thumbVideo();
        $step = thumbnails()->start($video);
        $second = null;
        VisualFakes::fakeApi(function () use ($step, &$second): mixed {
            // Another delivery of the job while the first is calling Gemini.
            $second ??= runArt($step);

            return VisualFakes::outputImage(VisualFakes::png(32, 18), VisualFakes::usage());
        });

        runArt($step);

        expect(VisualFakes::requests())->toHaveCount(1)
            ->and($second)->toBeInstanceOf(GenerateThumbnailArt::class)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(3);
        $second->assertReleased();
    });

    it('still makes a new art after «Refazer arte» → budget pause → «Aprovar novo teto»', function (): void {
        $video = thumbVideo(channel: ['budget_long_usd' => '0.05']);
        $step = thumbReady($video);
        $oldArt = app(ThumbnailAssets::class)->art($video);
        Bus::fake();

        thumbnails()->redoArt($step);
        runArt($step, force: true);

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Paused)
            ->and(PauseReason::of($step->error))->toBe(PauseReason::Budget)
            ->and(VisualFakes::requests())->toHaveCount(1);

        app(VideoProduction::class)->approveBudget($video, app(VideoProduction::class)->suggestedLimit($video), User::factory()->create());
        Bus::assertDispatched(GenerateThumbnailArt::class, fn (GenerateThumbnailArt $job): bool => ! $job->force);

        runArt($step);

        expect(VisualFakes::requests())->toHaveCount(2)
            ->and($step->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and(app(ThumbnailAssets::class)->art($video)?->getKey())->not->toBe($oldArt?->getKey())
            ->and(SceneImageMarkers::hasRedo((string) $step->getKey()))->toBeFalse();
    });

    it('keeps the input hashes of a scene image and of the thumbnail art (golden values)', function (): void {
        config()->set('pipeline.visuals.model', 'gemini-nano-banana-2.1');
        config()->set('pipeline.visuals.image_size', '1K');
        config()->set('pipeline.visuals.thinking_level', 'minimal');
        $channel = Channel::factory()->make(['style' => ['visual' => ['image_style' => 'bold flat vector art']]]);
        $channel->forceFill(['id' => '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b']);

        $scene = ScenePromptBuilder::for(['scene_id' => 's003', 'visual' => ['type' => 'ai_image', 'prompt' => 'A steel cable wound on a drum']], $channel);
        $thumbnail = (new ThumbnailScript($channel, 'Why elevators almost never fall', 'How elevators work', 'Snapped cable over an elevator car', 'CABLE SNAPS?'))->prompt();

        expect($scene?->text)->toBe('A steel cable wound on a drum. Style: bold flat vector art. no text, no letters, no logos, no watermark')
            ->and($scene?->inputHash())->toBe('5e5b89249b25de728ae58cb5f506983f17b1d262c87ede48e3b051feb9d2598d')
            ->and($thumbnail->inputHash())->toBe('3e6985c953520efab647e9516729cc05905e805bbfef5cea2e138abc01aa3245');
    });
});
