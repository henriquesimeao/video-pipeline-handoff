<?php

declare(strict_types=1);

use App\Domain\Seo\ChapterBuilder;
use App\Domain\Seo\SeoBuilder;
use App\Domain\Seo\SeoUnavailable;
use App\Domain\Seo\SeoWarning;
use App\Domain\Seo\VideoSeo;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Jobs\Seo\BuildSeo;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
 * New audio (30 s per scene, one second later so it is the newest) and a new build.
 */
function rebuildWithLongerAudio(Video $video): void
{
    Carbon::setTestNow(now()->addSecond());
    storeSceneAudio($video, 30_000);
    BuildSeo::dispatchSync($video->getKey());
}

/**
 * A video of a new revision of `$revision` whose `seo` keys are replaced by `$seo`, with audio for every scene.
 *
 * @param  array<string, mixed>  $seo
 */
function videoWithSeo(ScriptRevision $revision, array $seo): Video
{
    $payload = $revision->payload;
    $payload['seo'] = [...$payload['seo'], ...$seo];
    $copy = $revision->replicate()->fill([
        'revision' => $revision->revision + 1,
        'payload' => $payload,
        'checksum' => hash('sha256', (string) json_encode($seo)),
    ]);
    $copy->save();
    $video = MusicFakes::video($copy);
    storeSceneAudio($video);

    return $video;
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
    })->throws(SeoUnavailable::class, 'Aguardando o áudio: a cena s004 ainda não tem áudio com duração');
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
            'chapters_block' => EXAMPLE_CHAPTERS,
            'warnings' => [],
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
            'chapters_block' => "0:00 Intro\n0:30 The safety brake\n1:31 The counterweight\n2:32 Outro",
            'warnings' => [],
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
            ->and($this->video->seo['title'])->toBe('Mine')
            ->and($this->video->seo['chapters_block'])->toBe(EXAMPLE_CHAPTERS);
    });

    it('waits for the audio without failing the job when a scene has no audio', function (): void {
        storeSceneAudio($this->video);
        Asset::query()->where('video_id', $this->video->getKey())->where('scene_key', 's002')->where('type', AssetType::Audio)->delete();

        BuildSeo::dispatchSync($this->video->getKey());

        expect(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Pending)
            ->and(seoStepOf($this->video)->error)->toBe('Aguardando o áudio: a cena s002 ainda não tem áudio com duração, e os capítulos dependem do áudio de todas as cenas.')
            ->and($this->video->refresh()->seo)->toBeNull()
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    });

    it('waits while an audio step is not done, then builds when dispatched again', function (): void {
        storeSceneAudio($this->video);
        $audio = PipelineStep::factory()->audio('s003')->running()->create(['video_id' => $this->video->getKey()]);

        BuildSeo::dispatchSync($this->video->getKey());

        expect(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Pending)
            ->and(seoStepOf($this->video)->error)->toStartWith('Aguardando o áudio: 1 cena(s) ainda em produção.')
            ->and($this->video->refresh()->seo)->toBeNull()
            ->and(DB::table('failed_jobs')->count())->toBe(0);

        $audio->forceFill(['status' => PipelineStepStatus::Done])->save();
        BuildSeo::dispatchSync($this->video->getKey());

        expect(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Done)
            ->and(seoStepOf($this->video)->error)->toBeNull()
            ->and($this->video->refresh()->seo['chapters_block'])->toBe(EXAMPLE_CHAPTERS);
    });

    it('fails the step, without a failed job, when the revision has no scenes', function (): void {
        $revision = $this->revision->replicate()->fill(['revision' => 2, 'payload' => [...$this->payload, 'scenes' => []], 'checksum' => str_repeat('d', 64)]);
        $revision->save();
        $video = MusicFakes::video($revision);

        BuildSeo::dispatchSync($video->getKey());

        expect(seoStepOf($video)->status)->toBe(PipelineStepStatus::Failed)
            ->and(seoStepOf($video)->error)->toBe('A revisão deste vídeo não tem cenas: não há como montar os capítulos.')
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    });

    it('does nothing for a video that does not exist', function (): void {
        BuildSeo::dispatchSync('019af3c2-0000-7000-8000-000000000000');

        expect(PipelineStep::query()->where('step', PipelineStepName::Seo)->count())->toBe(0);
    });

    it('is released, untouched, while another build of the same video runs', function (): void {
        storeSceneAudio($this->video);
        $job = (new BuildSeo($this->video->getKey()))->withFakeQueueInteractions();
        $middleware = $job->middleware()[0];
        $lock = Cache::lock($middleware->getLockKey($job), 60);
        $lock->get();

        try {
            $middleware->handle($job, fn (BuildSeo $job) => $job->handle(app(VideoSeo::class)));
        } finally {
            $lock->release();
        }

        $job->assertReleased(delay: BuildSeo::RELEASE_AFTER_SECONDS);
        expect(PipelineStep::query()->where('step', PipelineStepName::Seo)->count())->toBe(0)
            ->and($this->video->refresh()->seo)->toBeNull();

        $middleware->handle($job, fn (BuildSeo $job) => $job->handle(app(VideoSeo::class)));
        expect(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Done);
    });

    it('marks the step failed when the job fails for good, and keeps a done step', function (): void {
        $step = PipelineStep::factory()->step(PipelineStepName::Seo)->running()->create(['video_id' => $this->video->getKey()]);

        (new BuildSeo($this->video->getKey()))->failed(new RuntimeException('boom'));

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toBe('Falha inesperada ao montar o SEO; veja o job com falha no Horizon e tente de novo.');

        $step->forceFill(['status' => PipelineStepStatus::Done, 'error' => null])->save();
        (new BuildSeo($this->video->getKey()))->failed(new RuntimeException('late'));

        expect($step->refresh()->status)->toBe(PipelineStepStatus::Done);
    });

    it('is unique per video', function (): void {
        expect((new BuildSeo('video-1'))->uniqueId())->toBe('video-1');
    });
});

describe('owner edits (chapters block)', function (): void {
    beforeEach(function (): void {
        storeSceneAudio($this->video);
        BuildSeo::dispatchSync($this->video->getKey());
    });

    it('leaves a changed block alone and warns that the chapters are out of date', function (string $description): void {
        app(VideoSeo::class)->edit($this->video, 'Mine', $description, []);

        rebuildWithLongerAudio($this->video);

        expect($this->video->refresh()->seo['description'])->toBe($description)
            ->and($this->video->seo['chapters_block'])->toBe(EXAMPLE_CHAPTERS)
            ->and($this->video->seo['warnings'])->toBe([SeoWarning::CHAPTERS_OUT_OF_DATE])
            ->and(seoStepOf($this->video)->status)->toBe(PipelineStepStatus::Done);
    })->with([
        'title renamed' => ["Intro text.\n\n".str_replace('The counterweight', 'Counterweights!', EXAMPLE_CHAPTERS)],
        'block removed' => ['Intro text only.'],
        'text appended to a chapter line' => ["Intro text.\n\n".EXAMPLE_CHAPTERS.' (my favourite)'],
        'text prepended to the first line' => ['Intro text. '.EXAMPLE_CHAPTERS],
        'block duplicated' => [EXAMPLE_CHAPTERS."\n\nAgain:\n\n".EXAMPLE_CHAPTERS],
    ]);

    it('warns on the edit itself when the block is gone', function (): void {
        $seo = app(VideoSeo::class)->edit($this->video, 'Mine', 'No chapters here.', []);

        expect($seo['warnings'])->toBe([SeoWarning::CHAPTERS_OUT_OF_DATE])
            ->and($seo['chapters_block'])->toBe(EXAMPLE_CHAPTERS);
    });

    it('refreshes again once the owner puts the exact block back', function (): void {
        app(VideoSeo::class)->edit($this->video, 'Mine', 'Changed.', []);
        rebuildWithLongerAudio($this->video);
        app(VideoSeo::class)->edit($this->video, 'Mine', "Back.\n\n".EXAMPLE_CHAPTERS, []);

        BuildSeo::dispatchSync($this->video->getKey());

        $block = "0:00 Intro\n0:30 The safety brake\n1:31 The counterweight\n2:32 Outro";
        expect($this->video->refresh()->seo['description'])->toBe("Back.\n\n".$block)
            ->and($this->video->seo['chapters_block'])->toBe($block)
            ->and($this->video->seo['warnings'])->toBe([]);
    });

    it('keeps CRLF line breaks of the owner text when replacing the block', function (): void {
        $crlf = str_replace("\n", "\r\n", "Mine.\n\n".EXAMPLE_CHAPTERS."\n\nBye");
        app(VideoSeo::class)->edit($this->video, 'Mine', $crlf, []);

        rebuildWithLongerAudio($this->video);

        expect($this->video->refresh()->seo['description'])
            ->toBe("Mine.\r\n\r\n0:00 Intro\r\n0:30 The safety brake\r\n1:31 The counterweight\r\n2:32 Outro\r\n\r\nBye");
    });

    it('removes only the exact stored block when the new audio gives fewer than 3 chapters', function (): void {
        $text = "Watch until 1:17!\n\n".EXAMPLE_CHAPTERS."\n\nFollow the channel!";
        app(VideoSeo::class)->edit($this->video, 'Mine', $text, ['a']);

        $this->travel(1)->seconds();
        storeSceneAudio($this->video, 2_000);
        BuildSeo::dispatchSync($this->video->getKey());

        expect($this->video->refresh()->seo['description'])->toBe("Watch until 1:17!\n\nFollow the channel!")
            ->and($this->video->seo['chapters_block'])->toBe('')
            ->and($this->video->seo['warnings'])->toBe([])
            ->and($this->video->seo['title'])->toBe('Mine')
            ->and($this->video->seo['tags'])->toBe(['a']);
    });

    it('does not append to an owner description that has its own chapter list', function (): void {
        $this->video->forceFill(['seo' => null])->save();
        $own = "Mine.\n\n00:00 Start\n00:20 Middle\n01:00 End";
        app(VideoSeo::class)->edit($this->video, 'Mine', $own, []);

        BuildSeo::dispatchSync($this->video->getKey());

        expect($this->video->refresh()->seo['description'])->toBe($own)
            ->and($this->video->seo['chapters_block'])->toBe('')
            ->and($this->video->seo['warnings'])->toBe([SeoWarning::DESCRIPTION_HAS_CHAPTERS]);
    });
});

describe('script description and YouTube limits', function (): void {
    it('does not append a second chapter list to a script description that has one', function (string $list): void {
        $video = videoWithSeo($this->revision, ['description' => "About elevators.\n\n".$list]);

        BuildSeo::dispatchSync($video->getKey());

        expect($video->refresh()->seo['description'])->toBe("About elevators.\n\n".$list)
            ->and($video->seo['chapters_block'])->toBe('')
            ->and($video->seo['warnings'])->toBe([SeoWarning::DESCRIPTION_HAS_CHAPTERS])
            ->and(app(SeoBuilder::class)->forVideo($video)['description'])->toBe("About elevators.\n\n".$list);
    })->with([
        '0:00' => ["0:00 Start\n0:30 Middle\n1:00 End"],
        '00:00' => ["00:00 Start\n00:30 Middle\n01:00 End"],
        'hours' => ["0:00:00 Start\n0:30:00 Middle\n1:00:00 End"],
    ]);

    it('still appends when the description only mentions a few timestamps', function (): void {
        $video = videoWithSeo($this->revision, ['description' => "0:00 is where it starts\n1:30 is fun\n\nAnd 2:00 too."]);

        BuildSeo::dispatchSync($video->getKey());

        expect($video->refresh()->seo['description'])->toEndWith("\n\n".EXAMPLE_CHAPTERS)
            ->and($video->seo['warnings'])->toBe([]);
    });

    it('stores warnings for the YouTube limits without truncating anything', function (): void {
        $description = str_repeat('é', 2_500).'!';
        $title = str_repeat('t', 101);
        $video = videoWithSeo($this->revision, ['title' => $title, 'description' => $description, 'tags' => array_fill(0, 35, 'long tag text')]);

        BuildSeo::dispatchSync($video->getKey());

        $seo = $video->refresh()->seo;
        expect($seo['title'])->toBe($title)
            ->and($seo['description'])->toBe($description."\n\n".EXAMPLE_CHAPTERS)
            ->and($seo['warnings'])->toBe([SeoWarning::TITLE_TOO_LONG, SeoWarning::DESCRIPTION_TOO_LONG, SeoWarning::TAGS_TOO_LONG])
            ->and(seoStepOf($video)->status)->toBe(PipelineStepStatus::Done);
    });

    it('warns about angle brackets in the title and description', function (): void {
        $video = videoWithSeo($this->revision, ['title' => 'A <b> title', 'description' => 'x > y']);

        BuildSeo::dispatchSync($video->getKey());

        expect($video->refresh()->seo['warnings'])->toBe([SeoWarning::TITLE_ANGLE_BRACKETS, SeoWarning::DESCRIPTION_ANGLE_BRACKETS]);
    });

    it('checks the limits again on an owner edit', function (): void {
        $seo = app(VideoSeo::class)->edit($this->video, str_repeat('é', 100), str_repeat('a', 5_001), []);

        expect($seo['warnings'])->toBe([SeoWarning::DESCRIPTION_TOO_LONG]);
    });
});

describe('chapters from the real audio', function (): void {
    it('keeps a scene without section in the chapter before it', function (): void {
        $payload = $this->payload;
        unset($payload['scenes'][2]['section']);
        $revision = $this->revision->replicate()->fill(['revision' => 2, 'payload' => $payload, 'checksum' => str_repeat('e', 64)]);
        $revision->save();
        $video = MusicFakes::video($revision);
        storeSceneAudio($video);

        // s003 has no section: 700 ms before it and after it (it differs from both neighbours).
        expect(ChapterBuilder::block(app(SeoBuilder::class)->chapters($video)))
            ->toBe("0:00 Intro\n0:15 The safety brake\n0:47 The counterweight\n1:18 Outro");
    });

    it('formats chapters past one hour from long audio', function (): void {
        storeSceneAudio($this->video, 900_000);

        expect(ChapterBuilder::block(app(SeoBuilder::class)->chapters($this->video)))
            ->toBe("0:00 Intro\n15:00 The safety brake\n45:01 The counterweight\n1:15:02 Outro");
    });
});

it('refuses an empty title on an owner edit', function (): void {
    app(VideoSeo::class)->edit(Video::factory()->create(['script_revision_id' => ScriptRevision::factory()]), ' ', 'x', []);
})->throws(InvalidArgumentException::class);
