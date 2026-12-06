<?php

declare(strict_types=1);

use App\Domain\Visuals\ScenePromptBuilder;
use App\Domain\Visuals\VisualProduction;
use App\Domain\Visuals\VisualScript;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoKind;
use App\Models\Channel;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-diagram');
    VisualFakes::price();
});

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function diagramScene(array $params = ['diagram' => 'safety_brake', 'highlight' => 'rail_teeth'], string $template = 'labeled_diagram'): array
{
    return ['scene_id' => 's003', 'visual' => ['type' => 'template', 'template' => $template, 'params' => $params]];
}

it('builds the technical illustration prompt of a labeled_diagram scene (decision 89)', function (): void {
    $prompt = ScenePromptBuilder::for(diagramScene(), Channel::factory()->make(), VideoKind::Long, 'How elevators work');

    expect($prompt?->text)->toBe('Technical cutaway illustration of Safety brake for an explainer video about How elevators work, '
        .'clearly showing the Rail teeth, clean editorial style, soft light, no text, no letters, no labels, no logos, no watermark. '
        .'Style: clean editorial illustration, soft light')
        ->and($prompt?->sourceType)->toBe('template')
        ->and($prompt?->basePrompt)->toBe('Safety brake')
        ->and($prompt?->aspectRatio)->toBe('16:9');
});

it('appends the channel image style, uses 9:16 for Shorts and drops a missing highlight', function (): void {
    $channel = Channel::factory()->make(['style' => ['visual' => ['image_style' => 'flat vector art, pastel colors']]]);

    $prompt = ScenePromptBuilder::for(diagramScene(['diagram' => 'counterweight']), $channel, VideoKind::Short, 'How elevators work');

    expect($prompt?->text)->toBe('Technical cutaway illustration of Counterweight for an explainer video about How elevators work, '
        .'clean editorial style, soft light, no text, no letters, no labels, no logos, no watermark. Style: flat vector art, pastel colors')
        ->and($prompt?->aspectRatio)->toBe('9:16');
});

it('humanises snake_case keys', function (mixed $key, string $expected): void {
    expect(ScenePromptBuilder::humanise($key))->toBe($expected);
})->with([
    ['safety_brake', 'Safety brake'],
    ['rail_teeth', 'Rail teeth'],
    ['counterweight', 'Counterweight'],
    ['a__b', 'A b'],
    [null, ''],
    [42, ''],
]);

it('gives other templates no image and needs the diagram param', function (): void {
    $channel = Channel::factory()->make();

    expect(ScenePromptBuilder::needsImage(diagramScene(template: 'timeline')))->toBeFalse()
        ->and(ScenePromptBuilder::for(diagramScene(template: 'timeline'), $channel))->toBeNull()
        ->and(ScenePromptBuilder::needsImage(diagramScene(['diagram' => ''])))->toBeTrue()
        ->and(ScenePromptBuilder::for(diagramScene(['diagram' => '']), $channel))->toBeNull();
});

it('uses the topic theme of the script, else its title', function (): void {
    $withTheme = VisualFakes::revision(visuals: ['s003' => diagramScene()['visual'], 's004' => ['type' => 'character']]);
    $script = VisualScript::for(VisualFakes::video($withTheme));

    expect($script->prompt('s003')?->text)->toContain('for an explainer video about How elevators work,');
});

it('creates a visual step for each diagram scene and generates it like an ai_image', function (): void {
    VisualFakes::fakeApi();
    $revision = VisualFakes::revision(visuals: [
        's003' => diagramScene()['visual'],
        's004' => ['type' => 'template', 'template' => 'labeled_diagram', 'params' => ['diagram' => 'counterweight', 'highlight' => 'counterweight']],
    ]);
    $video = VisualFakes::video($revision);

    app(VisualProduction::class)->start($video);

    $steps = PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Visual)->orderBy('scene_key')->get();
    expect($steps->pluck('scene_key')->all())->toBe(['s003', 's004', 's005'])
        ->and($steps->pluck('status')->unique()->all())->toBe([PipelineStepStatus::Done])
        ->and(VisualFakes::requests()[0]['input'])->toStartWith('Technical cutaway illustration of Safety brake');
});

it('fails the step of a diagram scene without diagram, saying which field is missing', function (): void {
    Bus::fake();
    $revision = VisualFakes::revision(visuals: ['s003' => ['type' => 'template', 'template' => 'labeled_diagram', 'params' => ['diagram' => '']]]);
    $video = VisualFakes::video($revision);

    app(VisualProduction::class)->start($video);

    $step = PipelineStep::query()->where('video_id', $video->getKey())->where('scene_key', 's003')->sole();
    expect($step->status)->toBe(PipelineStepStatus::Failed)
        ->and($step->error)->toBe('A cena s003 (template) está sem «visual.params.diagram» no roteiro: corrija o roteiro e importe uma nova revisão.');
});

it('keeps the example\'s diagram scenes in the long video plan', function (): void {
    Bus::fake();
    $video = Video::factory()->producing()->create();

    $plans = app(VisualProduction::class)->plan($video);

    expect(array_map(fn ($plan): string => $plan->sceneId(), $plans))->toBe(['s003', 's004', 's005']);
});
