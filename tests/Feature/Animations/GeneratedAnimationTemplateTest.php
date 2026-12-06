<?php

declare(strict_types=1);

use App\Domain\Render\ScenePlanException;
use App\Domain\Render\ScenePlanner;
use App\Enums\Renderer;
use App\Models\Script;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RenderFakes;
use Tests\Support\ScriptFixtures;

/**
 * The example with scene s002 turned into a `generated_animation` scene.
 *
 * @param  array<string, mixed>  $params
 */
function generatedAnimationScript(array $params): string
{
    return ScriptFixtures::mutated(function (array $payload) use ($params): array {
        $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'generated_animation', 'params' => $params];

        return $payload;
    });
}

describe('generated_animation scenes (decision 110)', function (): void {
    it('imports a scene with a brief and a layout, like any template', function (): void {
        ScriptFixtures::exampleChannel();

        $result = importScript(generatedAnimationScript(['brief' => 'Otis on an open platform as the rope is cut.', 'layout' => 'right']));

        expect(issueCodes($result))->toBe([])
            ->and($result->ok)->toBeTrue()
            ->and(Script::query()->count())->toBe(1);
    });

    it('refuses params outside the template schema', function (array $params): void {
        ScriptFixtures::exampleChannel();

        $result = importScript(generatedAnimationScript($params));

        expect(issueCodes($result))->toContain('invalid_template_params')
            ->and(Script::query()->count())->toBe(0);
    })->with([
        'no brief' => [['layout' => 'full']],
        'short brief' => [['brief' => 'too short']],
        'long brief' => [['brief' => str_repeat('x', 1501)]],
        'unknown layout' => [['brief' => 'Otis on an open platform as the rope is cut.', 'layout' => 'left']],
        'extra key' => [['brief' => 'Otis on an open platform as the rope is cut.', 'speed' => 2]],
    ]);

    it('cannot be planned for a render until the pipeline step exists, whatever the engine', function (Renderer $engine): void {
        Http::preventStrayRequests();
        Storage::fake('local');
        RenderFakes::configure();
        RenderFakes::fakeService();

        $video = RenderFakes::readyVideo(payload: function (array $payload): array {
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'generated_animation', 'params' => ['brief' => 'Otis on an open platform as the rope is cut.']];

            return $payload;
        });

        expect(fn () => app(ScenePlanner::class)->plan($video, engine: $engine))
            ->toThrow(ScenePlanException::class, 'Cenas «generated_animation» ainda são só do piloto (`pipeline:animation-pilot`)');
    })->with([Renderer::HyperFrames, Renderer::Remotion]);
});
