<?php

declare(strict_types=1);

use App\Domain\Seo\SeoBuilder;
use App\Domain\Seo\SeoUnavailable;
use App\Domain\Seo\VideoSeo;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Jobs\Seo\BuildSeo;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Tests\Support\AudioFakes;
use Tests\Support\MusicFakes;

/**
 * Audio assets of the example's scenes (newest wins), all of `$ms` unless given per scene.
 *
 * @param  array<string, int>  $perScene
 */
function storeSceneAudio(Video $video, int $ms = 15_000, array $perScene = []): void
{
    foreach (AudioFakes::EXAMPLE_SCENES as $sceneId) {
        Asset::factory()->audio($sceneId)->create([
            'video_id' => $video->getKey(),
            'meta' => ['duration_ms' => $perScene[$sceneId] ?? $ms],
        ]);
    }
}

function seoStepOf(Video $video): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Seo)->sole();
}

/**
 * The example's sections at 15 s per scene with the default pauses (700 ms on section change, 300 ms otherwise):
 * Intro 0, brake 15.7 s, counterweight 46.7 s, Outro 77.7 s.
 */
const EXAMPLE_CHAPTERS = "0:00 Intro\n0:15 The safety brake\n0:46 The counterweight\n1:17 Outro";

beforeEach(function (): void {
    $this->revision = AudioFakes::revision();
    $this->video = MusicFakes::video($this->revision);
    $this->payload = $this->revision->payload;
});

describe('builder', function (): void {
    it('keeps the script SEO as written and appends chapters timed from the audio', function (): void {
        storeSceneAudio($this->video);

        expect(app(SeoBuilder::class)->forVideo($this->video))->toBe([
            'title' => $this->payload['seo']['title'],
            'description' => $this->payload['seo']['description']."\n\n".EXAMPLE_CHAPTERS,
            'tags' => $this->payload['seo']['tags'],
        ]);
    });

    it('uses the channel pauses and the newest audio of each scene', function (): void {
        $channel = $this->video->resolveChannel();
        $channel->forceFill(['style' => ['audio' => ['pause_section_change_ms' => 5_000, 'pause_between_scenes_ms' => 0]]])->save();
        storeSceneAudio($this->video, 1_000);
        // The scenes redone later are longer (newest asset wins).
        $this->travel(1)->seconds();
        storeSceneAudio($this->video, 20_000);

        // Intro 0; brake 20 + 5 = 25 s; counterweight 25 + 40 + 5 = 70 s; Outro 70 + 40 + 5 = 115 s.
        expect(app(SeoBuilder::class)->forVideo($this->video)['description'])
            ->toEndWith("\n\n0:00 Intro\n0:25 The safety brake\n1:10 The counterweight\n1:55 Outro");
    });

    it('applies the YouTube rules on the real durations', function (): void {
        // Outro lasts 5 s: merged into the counterweight chapter.
        storeSceneAudio($this->video, perScene: ['s006' => 5_000]);

        expect(app(SeoBuilder::class)->forVideo($this->video)['description'])
            ->toEndWith("\n\n0:00 Intro\n0:15 The safety brake\n0:46 The counterweight");
    });

    it('leaves the description alone when fewer than 3 chapters remain', function (): void {
        storeSceneAudio($this->video, 2_000);

        expect(app(SeoBuilder::class)->forVideo($this->video)['description'])->toBe($this->payload['seo']['description']);
    });

    it('falls back to the script title without seo in the payload', function (): void {
        $payload = $this->payload;
        unset($payload['seo']);
        $revision = $this->revision->replicate()->fill(['revision' => 2, 'payload' => $payload, 'checksum' => str_repeat('c', 64)]);
        $revision->save();
        $video = MusicFakes::video($revision);
        storeSceneAudio($video);

        expect(app(SeoBuilder::class)->forVideo($video))->toBe([
            'title' => $payload['title'],
            'description' => EXAMPLE_CHAPTERS,
            'tags' => [],
        ]);
    });

    it('refuses to build before every scene has audio', function (): void {
        storeSceneAudio($this->video);
        Asset::query()->where('video_id', $this->video->getKey())->where('scene_key', 's004')->delete();

        app(SeoBuilder::class)->forVideo($this->video);
    })->throws(SeoUnavailable::class, 'A cena s004 ainda não tem áudio com duração');
});

describe('job', function (): void {
    it('writes videos.seo and marks the seo step done', function (): void {
        storeSceneAudio($this->video);

        BuildSeo::dispatchSync($this->video->getKey());

        $step = seoStepOf($this->video);
        expect($this->video->refresh()->seo)->toBeJsonEquivalentTo([
            'title' => $this->payload['seo']['title'],
            'description' => $this->payload['seo']['description']."\n\n".EXAMPLE_CHAPTERS,
            'tags' => $this->payload['seo']['tags'],
        ])
            ->and($step->status)->toBe(PipelineStepStatus::Done)
            ->and($step->attempts)->toBe(1)
            ->and($step->error)->toBeNull()
            ->and((new BuildSeo('x'))->queue)->toBe('default');
    });

    it('is idempotent and reuses the existing step', function (): void {
        storeSceneAudio($this->video);
        PipelineStep::factory()->step(PipelineStepName::Seo)->create(['video_id' => $this->video->getKey()]);

        BuildSeo::dispatchSync($this->video->getKey());
        $first = $this->video->refresh()->seo;
        BuildSeo::dispatchSync($this->video->getKey());

        expect($this->video->refresh()->seo)->toBe($first)
            ->and(seoStepOf($this->video)->attempts)->toBe(2)
            ->and(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Done);
    });

    it('refreshes the chapters after the audio changes', function (): void {
        storeSceneAudio($this->video);
        BuildSeo::dispatchSync($this->video->getKey());

        $this->travel(1)->seconds();
        storeSceneAudio($this->video, 30_000);
        BuildSeo::dispatchSync($this->video->getKey());

        expect($this->video->refresh()->seo['description'])
            ->toBe($this->payload['seo']['description']."\n\n0:00 Intro\n0:30 The safety brake\n1:31 The counterweight\n2:32 Outro");
    });

    it('never overwrites an owner edit: only the chapters block is refreshed', function (): void {
        storeSceneAudio($this->video);
        BuildSeo::dispatchSync($this->video->getKey());
        $edited = app(VideoSeo::class)->edit(
            $this->video,
            'My own title',
            "My own text.\n\n".EXAMPLE_CHAPTERS."\n\nFollow the channel!",
            ['mine'],
        );

        $this->travel(1)->seconds();
        storeSceneAudio($this->video, 30_000);
        BuildSeo::dispatchSync($this->video->getKey());

        expect($this->video->refresh()->seo)->toBeJsonEquivalentTo([
            'title' => 'My own title',
            'description' => "My own text.\n\n0:00 Intro\n0:30 The safety brake\n1:31 The counterweight\n2:32 Outro\n\nFollow the channel!",
            'tags' => ['mine'],
            'edited_at' => $edited['edited_at'],
        ])
            ->and(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Done);
    });

    it('appends chapters to an owner edit that has none', function (): void {
        storeSceneAudio($this->video);
        app(VideoSeo::class)->edit($this->video, 'Mine', 'Only my text.', []);

        BuildSeo::dispatchSync($this->video->getKey());
        BuildSeo::dispatchSync($this->video->getKey());

        expect($this->video->refresh()->seo['description'])->toBe("Only my text.\n\n".EXAMPLE_CHAPTERS)
            ->and($this->video->seo['title'])->toBe('Mine');
    });

    it('fails the step with a pt_BR message when a scene has no audio', function (): void {
        storeSceneAudio($this->video);
        Asset::query()->where('video_id', $this->video->getKey())->where('scene_key', 's002')->where('type', AssetType::Audio)->delete();

        BuildSeo::dispatchSync($this->video->getKey());

        expect(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Failed)
            ->and(seoStepOf($this->video)->error)->toBe('A cena s002 ainda não tem áudio com duração: os capítulos dependem do áudio de todas as cenas.')
            ->and($this->video->refresh()->seo)->toBeNull();
    });

    it('is unique per video', function (): void {
        expect((new BuildSeo('video-1'))->uniqueId())->toBe('video-1');
    });
});

it('refuses an empty title on an owner edit', function (): void {
    app(VideoSeo::class)->edit(Video::factory()->create(['script_revision_id' => ScriptRevision::factory()]), ' ', 'x', []);
})->throws(InvalidArgumentException::class);
