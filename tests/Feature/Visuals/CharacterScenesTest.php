<?php

declare(strict_types=1);

use App\Domain\Audio\PauseReason;
use App\Domain\Characters\CharacterImages;
use App\Domain\Production\VideoProduction;
use App\Domain\Render\ScenePlanner;
use App\Domain\Visuals\CharacterChoice;
use App\Domain\Visuals\CharacterClipChooser;
use App\Domain\Visuals\CharacterPromptBuilder;
use App\Domain\Visuals\CharacterScene;
use App\Domain\Visuals\CharacterVisuals;
use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Domain\Visuals\Gemini\GeminiInvalidRequest;
use App\Domain\Visuals\Gemini\InputImage;
use App\Domain\Visuals\SceneImageGenerator;
use App\Domain\Visuals\SceneImageMarkers;
use App\Domain\Visuals\ScenePlan;
use App\Domain\Visuals\ScenePromptBuilder;
use App\Domain\Visuals\VisualProduction;
use App\Domain\Visuals\VisualScript;
use App\Enums\CharacterImageRole;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Filament\Resources\Scripts\Actions\ProduceAction;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Models\Channel;
use App\Models\Character;
use App\Models\CharacterClip;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\User;
use App\Models\Video;
use Illuminate\Bus\PendingBatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AudioFakes;
use Tests\Support\CharacterFixtures;
use Tests\Support\ClipFakes;
use Tests\Support\MusicFakes;
use Tests\Support\RenderFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-characters');
    VisualFakes::prices();
    RenderFakes::configure();
});

/** Estimate of a character image: 1120 image + 900 thinking + (100 + 2 × 1120) input tokens. */
const T18A_CHARACTER_ESTIMATE = '0.0439';

function t18aVisuals(): VisualProduction
{
    return app(VisualProduction::class);
}

function t18aReady(array $attributes = []): Character
{
    return CharacterFixtures::readyReferenceCharacter(['name' => 'Professor Cogwick', ...$attributes]);
}

function t18aStep(Video $video, string $sceneId): PipelineStep
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->where('scene_key', $sceneId)->sole();
}

/**
 * @return list<string|null>
 */
function t18aStepScenes(Video $video): array
{
    return PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)
        ->orderBy('scene_key')->pluck('scene_key')->all();
}

function t18aRunJob(PipelineStep $step, bool $force = false): void
{
    $job = (new GenerateSceneImage((string) $step->getKey(), $force))->withFakeQueueInteractions();
    $job->handle(app(SceneImageGenerator::class));
}

/**
 * The Gemini requests for character images (the ones with inline reference images).
 *
 * @return list<Request>
 */
function t18aCharacterRequests(): array
{
    return array_values(array_filter(VisualFakes::requests(), static fn (Request $request): bool => is_array($request['input'])));
}

/**
 * A producing long video of the example on a channel of `$character`, with the audio of every scene when `$audio`.
 *
 * @param  array<string, mixed>  $channel
 */
function t18aVideo(?Character $character, bool $audio = true, array $channel = []): Video
{
    $video = VisualFakes::video(ClipFakes::revision($character, $channel));

    if ($audio) {
        ClipFakes::audio($video);
    }

    return $video;
}

describe('character scene steps at «Produzir» (decision 104)', function (): void {
    it('creates a visual step for every character scene of a ready reference character, in video order', function (): void {
        Bus::fake();
        $video = t18aVideo(t18aReady(), audio: false);

        // Only the three image scenes are queued: the character scenes wait for the audio.
        expect(t18aVisuals()->start($video))->toBe(3);

        $s001 = t18aStep($video, 's001');
        expect(t18aStepScenes($video))->toBe(['s001', 's003', 's004', 's005', 's006'])
            ->and($s001->status)->toBe(PipelineStepStatus::Pending)
            ->and($s001->estimated_cost_usd)->toBe(T18A_CHARACTER_ESTIMATE)
            ->and(t18aVisuals()->stepsWaitingForAudio($video))->toEqualCanonicalizing([$s001->getKey(), t18aStep($video, 's006')->getKey()])
            ->and(array_map(fn (PipelineStep $step): ?string => $step->scene_key, app(VideoProduction::class)->stuckSteps($video)))->toBe([]);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [
            t18aStep($video, 's003')->getKey(), t18aStep($video, 's004')->getKey(), t18aStep($video, 's005')->getKey(),
        ]);
    });

    it('queues the character scenes when every scene has its audio (VideoAudioCompleted)', function (): void {
        Bus::fake();
        $video = t18aVideo(t18aReady(), audio: false);
        t18aVisuals()->start($video);
        ClipFakes::audio($video);

        event(new VideoAudioCompleted($video));

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->pluck('stepId')->all() === [
            t18aStep($video, 's001')->getKey(), t18aStep($video, 's006')->getKey(),
        ]);
        expect(t18aVisuals()->stepsWaitingForAudio($video))->toBe([]);
    });

    it('creates no character step without a ready reference character, or for a hidden character', function (Closure $character, Closure $payload, array $expected): void {
        Bus::fake();
        $video = VisualFakes::video(ClipFakes::revision($character(), payload: $payload));

        t18aVisuals()->start($video);

        expect(t18aStepScenes($video))->toBe($expected);
    })->with([
        'no character' => [fn (): ?Character => null, fn (array $data): array => $data, ['s003', 's004', 's005']],
        'sprites character' => [fn (): Character => Character::factory()->create(), fn (array $data): array => $data, ['s003', 's004', 's005']],
        'reference without approved images' => [fn (): Character => Character::factory()->reference()->create(), fn (array $data): array => $data, ['s003', 's004', 's005']],
        'soft-deleted reference' => [fn (): Character => tap(t18aReady())->delete(), fn (array $data): array => $data, ['s003', 's004', 's005']],
        'hidden character on s001' => [fn (): Character => t18aReady(), function (array $data): array {
            $data['scenes'][0]['character'] = ['visible' => false, 'pose' => 'E1'];

            return $data;
        }, ['s003', 's004', 's005', 's006']],
    ]);

    it('plans a bank clip from the narration estimate before any audio (no cost, counted as reused)', function (): void {
        $character = t18aReady();
        // s001 has 25 words: 10 s estimated, a slot of about 10.4 s; a 9 s clip covers it within 1.25×.
        $clip = ClipFakes::clip($character, ['E1', 'G1'], 9_000);
        $draft = app(VideoProduction::class)->draft(ClipFakes::revision($character));

        $plans = collect(t18aVisuals()->plan($draft))->keyBy(fn (ScenePlan $plan): string => $plan->sceneId());

        expect($plans->keys()->all())->toBe(['s001', 's003', 's004', 's005', 's006'])
            ->and($plans['s001']->usesClip())->toBeTrue()
            ->and($plans['s001']->clipId)->toBe($clip->getKey())
            ->and($plans['s001']->reused)->toBeTrue()
            ->and($plans['s001']->estimatedCostUsd)->toBe('0.0000')
            ->and($plans['s006']->usesClip())->toBeFalse()
            ->and($plans['s006']->character)->toBeTrue()
            ->and($plans['s006']->estimatedCostUsd)->toBe(T18A_CHARACTER_ESTIMATE);
    });

    it('«Produzir» creates the character steps and the modal counts them with the images', function (): void {
        Bus::fake();
        Event::fake([VideoAudioCompleted::class]);
        config()->set('services.elevenlabs.key', 'sk_test_t18a');
        AudioFakes::price();
        MusicFakes::price();
        AudioFakes::fakeApi();
        $character = t18aReady();
        ClipFakes::clip($character, ['E1', 'G1'], 9_000);
        $revision = ClipFakes::revision($character);

        $summary = app(VideoProduction::class)->plan($revision);
        $html = (string) ProduceAction::summary($summary);
        $video = app(VideoProduction::class)->start($revision);

        expect($summary->characterSceneCount())->toBe(2)
            ->and($summary->characterClipCount())->toBe(1)
            ->and($summary->sceneImageCount())->toBe(3)
            // 3 scene images + 2 character scenes + the thumbnail art; the clip counts as reused.
            ->and($summary->imageCount())->toBe(6)
            ->and($summary->reusedImages())->toBe(1)
            ->and($html)->toContain('Cenas do personagem (decisão 104)')
            ->and($html)->toContain('2 (1 com clipe do banco, sem custo (estimado; pode virar imagem (~US$ 0,0439)); 1 com imagem a partir das referências)')
            ->and(t18aStepScenes($video))->toBe(['s001', 's003', 's004', 's005', 's006'])
            ->and(t18aStep($video, 's001')->estimated_cost_usd)->toBe('0.0000')
            ->and(t18aStep($video, 's006')->estimated_cost_usd)->toBe(T18A_CHARACTER_ESTIMATE);
    });
});

describe('bank clip path', function (): void {
    it('points the scene to the matching bank clip, without cost and without calling Gemini', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        $s001Clip = ClipFakes::clip($character, ['G1', 'E1', 'E2'], 2_000, label: 'C01');
        $s006Clip = ClipFakes::clip($character, ['e2'], 1_500, label: 'C06');
        $video = t18aVideo($character);

        t18aVisuals()->start($video);

        $asset = ClipFakes::visualOf($video, 's001');
        $step = t18aStep($video, 's001');
        $channelId = (string) Channel::query()->sole()->getKey();
        expect($step->status)->toBe(PipelineStepStatus::Done)
            ->and($step->estimated_cost_usd)->toBe('0.0000')
            ->and($asset?->disk)->toBe('local')
            ->and($asset?->path)->toBe($s001Clip->path)
            ->and($asset?->checksum)->toBe($s001Clip->sha256)
            ->and($asset?->pipeline_step_id)->toBe($step->getKey())
            ->and($asset?->input_hash)->toBe(CharacterClipChooser::clipHash($channelId, 's001', $s001Clip))
            ->and($asset?->meta)->toMatchArray([
                'kind' => 'clip',
                'clip_id' => $s001Clip->getKey(),
                'codes' => ['G1', 'E1', 'E2'],
                'duration_ms' => 2_000,
                'frames' => 48,
                'fps' => 24,
                'slot_ms' => 867,
                'manual' => false,
                'source_type' => 'character',
            ])
            ->and(ClipFakes::visualOf($video, 's006')?->path)->toBe($s006Clip->path)
            ->and(CostLedger::query()->whereIn('pipeline_step_id', [$step->getKey(), t18aStep($video, 's006')->getKey()])->count())->toBe(0)
            ->and(VisualFakes::requests())->toHaveCount(3)
            ->and(t18aCharacterRequests())->toBe([]);
    });

    it('keeps the bank file when the scene moves to another clip', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        $first = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $other = ClipFakes::clip($character, [], 3_000);
        $video = t18aVideo($character);
        t18aVisuals()->start($video);

        app(CharacterVisuals::class)->chooseClip(t18aStep($video, 's001'), $other);

        expect(ClipFakes::visualOf($video, 's001')?->path)->toBe($other->path)
            ->and(Storage::disk('local')->exists($first->path))->toBeTrue();
    });
});

describe('reference image path', function (): void {
    it('sends the approved sheet and set as inline images, in that order, with the character prompt', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        $video = t18aVideo($character);

        t18aVisuals()->start($video);

        $requests = t18aCharacterRequests();
        $s001 = collect($requests)->first(fn (Request $request): bool => str_contains((string) end($request->data()['input'])['text'], 'Scene context: Intro'));
        $input = $s001?->data()['input'] ?? [];
        $sheet = $character->approvedImage(CharacterImageRole::Sheet);
        $set = $character->approvedImage(CharacterImageRole::Set);

        expect($requests)->toHaveCount(2)
            ->and($input)->toHaveCount(3)
            ->and($input[0]['type'])->toBe('image')
            ->and($input[0]['mime_type'])->toBe('image/png')
            ->and(base64_decode($input[0]['data']))->toBe(Storage::disk('local')->get((string) $sheet?->path))
            ->and($input[1]['type'])->toBe('image')
            ->and(base64_decode($input[1]['data']))->toBe(Storage::disk('local')->get((string) $set?->path))
            ->and($input[2])->toBe(['type' => 'text', 'text' => 'Medium shot of Professor Cogwick, exactly the same character as the first reference image '
                .'(face, glasses, moustache, clothes, proportions), inside the setting of the second reference image. '
                .'Atento, olhando o objeto de perto. Aponta com o indicador para uma peça. Scene context: Intro. '
                .'Calm, deliberate, he does not speak, mouth closed. No text, no letters, no logos, no watermark. '
                .'Style: clean editorial illustration, soft light'])
            ->and($s001?->data()['response_format'])->toBe(['type' => 'image', 'mime_type' => 'image/jpeg', 'aspect_ratio' => '16:9', 'image_size' => '1K']);
    });

    it('stores the image with its cost by tokens, including the reference images in the input estimate', function (): void {
        VisualFakes::fakeApi();
        $video = t18aVideo(t18aReady());

        t18aVisuals()->start($video);

        $step = t18aStep($video, 's001');
        $asset = ClipFakes::visualOf($video, 's001');
        $ledger = CostLedger::query()->where('pipeline_step_id', $step->getKey())->get()->keyBy('operation');
        $rows = CostLedger::query()->where('pipeline_step_id', $step->getKey())->orderBy('cost_usd')->get();

        expect($step->status)->toBe(PipelineStepStatus::Done)
            ->and($asset?->path)->toMatch('#^images/[0-9a-f]{64}/[0-9a-z]{26}\.png$#')
            ->and($asset?->meta)->toMatchArray(['kind' => 'image', 'manual' => false, 'source_type' => 'character', 'aspect_ratio' => '16:9'])
            ->and($asset?->meta['usage']['input_tokens'] ?? null)->toBe(2_340)
            ->and($asset?->meta['cost_ledger_ids'] ?? [])->toHaveCount(3)
            ->and($rows->pluck('units')->map(fn (string $units): int => (int) $units)->sort()->values()->all())->toBe([900, 1_120, 2_340])
            ->and($ledger->keys()->all())->toBe(['image']);
    });

    it('puts both reference sha256s in the hash, and keeps the hash of a plain scene image (golden value)', function (): void {
        config()->set('pipeline.visuals.model', 'gemini-nano-banana-2.1');
        config()->set('pipeline.visuals.image_size', '1K');
        config()->set('pipeline.visuals.thinking_level', 'minimal');
        $character = t18aReady();
        $video = t18aVideo($character, audio: false);
        $before = VisualScript::for($video)->characterScene('s001')?->prompt;

        // A new approved set changes the hash of every character image.
        $images = app(CharacterImages::class);
        $images->approve($images->add($character, CharacterImageRole::Set, CharacterFixtures::png(seed: 9)));
        $after = VisualScript::for($video)->characterScene('s001')?->prompt;

        $channel = Channel::factory()->make(['style' => ['visual' => ['image_style' => 'bold flat vector art']]]);
        $channel->forceFill(['id' => '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b']);
        $plain = ScenePromptBuilder::for(['scene_id' => 's003', 'visual' => ['type' => 'ai_image', 'prompt' => 'A steel cable wound on a drum']], $channel);

        expect(array_map(fn ($reference): string => $reference->sha256, $before?->references ?? []))->toBe([
            $character->approvedImage(CharacterImageRole::Sheet)?->sha256,
            hash('sha256', CharacterFixtures::png(seed: 2)),
        ])
            ->and($after?->inputHash())->not->toBe($before?->inputHash())
            ->and($after?->text)->toBe($before?->text)
            ->and($plain?->references)->toBe([])
            // The value on `main` before T18a (ThumbnailTest golden).
            ->and($plain?->inputHash())->toBe('5e5b89249b25de728ae58cb5f506983f17b1d262c87ede48e3b051feb9d2598d');
    });

    it('reuses the image of another video of the channel, without a new request', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        $revision = ClipFakes::revision($character);
        $first = VisualFakes::video($revision);
        ClipFakes::audio($first);
        t18aVisuals()->start($first);
        $second = VisualFakes::video($revision);
        ClipFakes::audio($second);

        t18aVisuals()->start($second);

        expect(t18aCharacterRequests())->toHaveCount(2)
            ->and(ClipFakes::visualOf($second, 's001')?->path)->toBe(ClipFakes::visualOf($first, 's001')?->path)
            ->and(ClipFakes::visualOf($second, 's001')?->meta['reused_from_asset_id'] ?? null)->toBe(ClipFakes::visualOf($first, 's001')?->getKey())
            ->and(ClipFakes::visualOf($second, 's001')?->meta['kind'] ?? null)->toBe('image')
            ->and(t18aStep($second, 's001')->status)->toBe(PipelineStepStatus::Done);
    });

    it('pauses for the budget like a scene image, and the approval resumes it', function (): void {
        VisualFakes::fakeApi();
        $video = t18aVideo(t18aReady(), channel: ['budget_long_usd' => '0.05']);

        t18aVisuals()->start($video);

        $paused = app(VideoProduction::class)->pausedSteps($video, PauseReason::Budget);
        expect(collect($paused)->pluck('scene_key')->all())->toContain('s001')
            ->and(t18aStep($video, 's001')->status)->toBe(PipelineStepStatus::Paused)
            ->and($video->refresh()->status)->toBe(VideoStatus::PausedBudget);

        app(VideoProduction::class)->approveBudget($video, '5.00', User::factory()->create());

        expect(t18aStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and(ClipFakes::visualOf($video, 's001')?->meta['kind'] ?? null)->toBe('image');
    });

    it('fails with a clear reason when an approved reference file is gone', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        Storage::disk('local')->delete((string) $character->approvedImage(CharacterImageRole::Set)?->path);
        $video = t18aVideo($character);

        t18aVisuals()->start($video);

        expect(t18aStep($video, 's001')->status)->toBe(PipelineStepStatus::Failed)
            ->and(t18aStep($video, 's001')->error)->toContain('A imagem de referência «Cenário» do personagem não está no disco ou mudou')
            ->and(t18aCharacterRequests())->toBe([]);
    });
});

describe('manual choices', function (): void {
    it('«Trocar clipe» stores a manual clip, even a non-matching one, that survives a later run', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        $matching = ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $other = ClipFakes::clip($character, [], 500, reusable: false);
        $video = t18aVideo($character);
        t18aVisuals()->start($video);
        $step = t18aStep($video, 's001');

        app(CharacterVisuals::class)->chooseClip($step, $other);

        expect(ClipFakes::visualOf($video, 's001')?->meta)->toMatchArray(['clip_id' => $other->getKey(), 'manual' => true]);

        // The step runs again (e.g. «Tentar de novo» after a failure): the manual choice wins over the matching clip.
        $step->forceFill(['status' => PipelineStepStatus::Failed])->save();
        t18aVisuals()->retry($step);

        expect(t18aStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and(ClipFakes::visualOf($video, 's001')?->meta['clip_id'] ?? null)->toBe($other->getKey())
            ->and($matching->getKey())->not->toBe($other->getKey());
    });

    it('«Trocar clipe» refuses a clip of another character and a step that is not a character scene', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        $foreign = ClipFakes::clip(Character::factory()->reference()->create());
        $video = t18aVideo($character);
        t18aVisuals()->start($video);

        expect(fn () => app(CharacterVisuals::class)->chooseClip(t18aStep($video, 's001'), $foreign))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(CharacterVisuals::class)->chooseClip(t18aStep($video, 's003'), $foreign))->toThrow(InvalidArgumentException::class);
    });

    it('«Usar imagem» draws the image from the references and keeps it on later runs', function (): void {
        VisualFakes::fakeApi();
        $character = t18aReady();
        ClipFakes::clip($character, ['E1', 'G1'], 2_000);
        ClipFakes::clip($character, ['E2'], 2_000);
        $video = t18aVideo($character);
        t18aVisuals()->start($video);
        $step = t18aStep($video, 's001');
        expect(ClipFakes::visualOf($video, 's001')?->meta['kind'] ?? null)->toBe('clip');

        expect(t18aVisuals()->useImage($step))->toBeTrue();

        $asset = ClipFakes::visualOf($video, 's001');
        expect(t18aStep($video, 's001')->status)->toBe(PipelineStepStatus::Done)
            ->and($asset?->meta)->toMatchArray(['kind' => 'image', 'manual' => true])
            ->and(t18aCharacterRequests())->toHaveCount(1)
            ->and(SceneImageMarkers::hasUseImage((string) $step->getKey()))->toBeFalse();

        $step->refresh()->forceFill(['status' => PipelineStepStatus::Failed])->save();
        t18aVisuals()->retry($step);

        expect(ClipFakes::visualOf($video, 's001')?->meta['kind'] ?? null)->toBe('image')
            ->and(t18aCharacterRequests())->toHaveCount(1);
    });

    it('«Refazer imagem» on a character image generates a new one (no reuse) and keeps the automatic mode', function (): void {
        VisualFakes::fakeApi();
        $video = t18aVideo(t18aReady());
        t18aVisuals()->start($video);
        $old = ClipFakes::visualOf($video, 's001');

        expect(t18aVisuals()->redoEstimate(t18aStep($video, 's001')))->toBe(T18A_CHARACTER_ESTIMATE)
            ->and(t18aVisuals()->redo(t18aStep($video, 's001')))->toBeTrue();

        $new = ClipFakes::visualOf($video, 's001');
        expect(t18aCharacterRequests())->toHaveCount(3)
            ->and($new?->getKey())->not->toBe($old?->getKey())
            // T18f L3: only «Usar imagem» and «Trocar clipe» are manual choices.
            ->and($new?->meta)->toMatchArray(['kind' => 'image', 'manual' => false]);
    });
});

describe('clip chooser', function (): void {
    /**
     * Character scenes for the chooser (index = position in the script).
     *
     * @param  array<string, array{int, list<string>}>  $scenes  scene id → [index, codes]
     * @return list<CharacterScene>
     */
    function t18aScenes(array $scenes): array
    {
        $character = Character::factory()->reference()->make(['name' => 'X']);
        $channel = Channel::factory()->make();
        $channel->forceFill(['id' => '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b']);
        $list = [];

        foreach ($scenes as $sceneId => [$index, $codes]) {
            $scene = CharacterPromptBuilder::for(['scene_id' => $sceneId, 'visual' => ['type' => 'character']], $index, $character, $channel);
            $list[] = new CharacterScene($sceneId, $index, $codes, $scene->prompt);
        }

        return $list;
    }

    function t18aClipRow(string $id, int $durationMs, array $codes = [], bool $reusable = true): CharacterClip
    {
        $clip = CharacterClip::factory()->make(['duration_ms' => $durationMs, 'frames' => intdiv($durationMs * 24, 1000), 'codes' => $codes, 'reusable' => $reusable, 'sha256' => hash('sha256', $id)]);
        $clip->forceFill(['id' => $id]);

        return $clip;
    }

    /**
     * @param  array<string, CharacterChoice>  $choices
     * @return array<string, string|null> scene id → clip id (null: image)
     */
    function t18aPicked(array $choices): array
    {
        return array_map(fn (CharacterChoice $choice): ?string => $choice->clip?->getKey(), $choices);
    }

    it('needs every code of the scene, case-insensitive; a scene without codes takes any clip', function (): void {
        $choices = CharacterClipChooser::choose('ch', t18aScenes(['s001' => [0, ['E1', 'G1']], 's004' => [3, []]]), ['s001' => 1_000, 's004' => 1_000], [
            t18aClipRow('a', 1_000, ['E1']),
            t18aClipRow('b', 2_000, ['g1', 'e1', 'E2']),
        ], []);

        expect(t18aPicked($choices))->toBe(['s001' => 'b', 's004' => 'a'])
            ->and($choices['s001']->kind)->toBe(CharacterChoice::KIND_CLIP)
            ->and($choices['s001']->manual)->toBeFalse();
    });

    it('accepts a clip down to slot / 1.25 and never a non-reusable one', function (): void {
        $scenes = t18aScenes(['s001' => [0, []]]);

        expect(t18aPicked(CharacterClipChooser::choose('ch', $scenes, ['s001' => 10_000], [t18aClipRow('a', 8_000)], [])))->toBe(['s001' => 'a'])
            ->and(t18aPicked(CharacterClipChooser::choose('ch', $scenes, ['s001' => 10_000], [t18aClipRow('a', 7_999)], [])))->toBe(['s001' => null])
            ->and(t18aPicked(CharacterClipChooser::choose('ch', $scenes, ['s001' => 1_000], [t18aClipRow('a', 9_000, reusable: false)], [])))->toBe(['s001' => null]);
    });

    it('prefers a clip not used by the adjacent scene, then the shortest, then the lowest id', function (): void {
        $scenes = t18aScenes(['s005' => [4, []], 's006' => [5, []], 's009' => [8, []]]);
        $slots = ['s005' => 1_000, 's006' => 1_000, 's009' => 1_000];

        expect(t18aPicked(CharacterClipChooser::choose('ch', $scenes, $slots, [t18aClipRow('b', 3_000), t18aClipRow('a', 2_000), t18aClipRow('c', 2_000)], [])))
            // s005: shortest, lowest id → a; s006 (next to s005) avoids a → c; s009 is not adjacent → a again.
            ->toBe(['s005' => 'a', 's006' => 'c', 's009' => 'a'])
            // Only one clip: the adjacent scene still uses it.
            ->and(t18aPicked(CharacterClipChooser::choose('ch', $scenes, $slots, [t18aClipRow('a', 2_000)], [])))
            ->toBe(['s005' => 'a', 's006' => 'a', 's009' => 'a']);
    });

    it('is the same whatever the order of the clips, and avoids the manual clip of the next scene', function (): void {
        $scenes = t18aScenes(['s005' => [4, []], 's006' => [5, []]]);
        $slots = ['s005' => 1_000, 's006' => 1_000];
        $clips = [t18aClipRow('a', 2_000), t18aClipRow('b', 2_000)];

        expect(t18aPicked(CharacterClipChooser::choose('ch', $scenes, $slots, $clips, [])))
            ->toBe(t18aPicked(CharacterClipChooser::choose('ch', $scenes, $slots, array_reverse($clips), [])))
            ->and(t18aPicked(CharacterClipChooser::choose('ch', $scenes, $slots, $clips, ['s006' => 'a'])))->toBe(['s005' => 'b', 's006' => 'a']);
    });

    it('lets a manual choice win: any clip, the image, or the automatic one when the clip left the bank', function (): void {
        $scenes = t18aScenes(['s001' => [0, ['E1']]]);
        $clips = [t18aClipRow('a', 9_000, ['E1']), t18aClipRow('z', 100, [], false)];

        $manualClip = CharacterClipChooser::choose('ch', $scenes, ['s001' => 9_000], $clips, ['s001' => 'z']);
        $manualImage = CharacterClipChooser::choose('ch', $scenes, ['s001' => 9_000], $clips, ['s001' => null]);
        $gone = CharacterClipChooser::choose('ch', $scenes, ['s001' => 9_000], $clips, ['s001' => 'deleted']);

        expect(t18aPicked($manualClip))->toBe(['s001' => 'z'])
            ->and($manualClip['s001']->manual)->toBeTrue()
            ->and($manualClip['s001']->inputHash)->toBe(CharacterClipChooser::clipHash('ch', 's001', $clips[1]))
            ->and(t18aPicked($manualImage))->toBe(['s001' => null])
            ->and($manualImage['s001']->manual)->toBeTrue()
            ->and($manualImage['s001']->inputHash)->toBe($scenes[0]->prompt->inputHash())
            ->and(t18aPicked($gone))->toBe(['s001' => 'a'])
            ->and($gone['s001']->manual)->toBeFalse();
    });
});

describe('Gemini input images', function (): void {
    it('sends the input images before the text and refuses invalid ones before calling', function (): void {
        VisualFakes::fakeApi();
        $client = app(GeminiImageClient::class);

        $client->generate('A portrait', '16:9', inputImages: [new InputImage('image/png', 'sheet-bytes'), new InputImage('image/jpeg', 'set-bytes')]);
        $client->generate('Plain', '16:9');

        $requests = VisualFakes::requests();
        expect($requests[0]['input'])->toBe([
            ['type' => 'image', 'mime_type' => 'image/png', 'data' => base64_encode('sheet-bytes')],
            ['type' => 'image', 'mime_type' => 'image/jpeg', 'data' => base64_encode('set-bytes')],
            ['type' => 'text', 'text' => 'A portrait'],
        ])
            ->and($requests[1]['input'])->toBe('Plain')
            ->and(fn () => $client->generate('x', '16:9', inputImages: [new InputImage('image/gif', 'x')]))->toThrow(GeminiInvalidRequest::class)
            ->and(VisualFakes::requests())->toHaveCount(2);
    });
});

describe('slots', function (): void {
    it('measures each scene slot from the planned frames, and has none before the audio', function (): void {
        $video = t18aVideo(t18aReady(), audio: false);

        expect(app(CharacterVisuals::class)->slots($video))->toBeNull();

        ClipFakes::audio($video);

        expect(app(CharacterVisuals::class)->slots($video))->toBe([
            's001' => 867, 's002' => 1_000, 's003' => 1_000, 's004' => 1_000, 's005' => 1_000, 's006' => 1_833,
        ])->and(ScenePlanner::slotMs(app(ScenePlanner::class)->sceneTimings($video)['s006']))->toBe(1_833);
    });
});
