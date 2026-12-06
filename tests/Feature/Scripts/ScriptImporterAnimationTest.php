<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportResult;
use App\Enums\Renderer;
use App\Models\Animation;
use App\Models\Channel;
use App\Models\Script;
use App\Models\Template;
use Tests\Support\ScriptFixtures;

/**
 * The example with scene s002 turned into a `lottie` scene.
 *
 * @param  array<string, mixed>  $params
 */
function lottieScript(array $params): string
{
    return ScriptFixtures::mutated(function (array $payload) use ($params): array {
        $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'lottie', 'params' => $params === [] ? new stdClass : $params];

        return $payload;
    });
}

/**
 * Codes of the Remotion warning among the warnings of the import.
 *
 * @return list<string>
 */
function lottieWarningCodes(ImportResult $result): array
{
    return array_values(array_filter(
        array_map(fn ($issue): string => $issue->code, $result->warnings),
        fn (string $code): bool => $code === 'lottie_scene_needs_hyperframes',
    ));
}

describe('lottie scenes (decision 107)', function (): void {
    it('imports a scene whose animation is global', function (): void {
        ScriptFixtures::exampleChannel();
        Animation::factory()->create(['key' => 'gears']);

        $result = importScript(lottieScript(['animation' => 'gears']));

        expect(issueCodes($result))->toBe([])
            ->and($result->ok)->toBeTrue()
            ->and(Script::query()->count())->toBe(1);
    });

    it('imports a scene whose animation belongs to the channel, with the layout', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        Animation::factory()->for($channel)->create(['key' => 'gears']);

        $result = importScript(lottieScript(['animation' => 'gears', 'layout' => 'right']));

        expect(issueCodes($result))->toBe([]);
    });

    it('imports when the channel animation overrides a global one', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        Animation::factory()->create(['key' => 'gears']);
        Animation::factory()->for($channel)->create(['key' => 'gears']);

        expect(issueCodes(importScript(lottieScript(['animation' => 'gears']))))->toBe([]);
    });

    it('blocks an animation that does not exist, with the path and the scene', function (): void {
        ScriptFixtures::exampleChannel();

        $result = importScript(lottieScript(['animation' => 'gears']));

        expect($result->ok)->toBeFalse()
            ->and(issueCodes($result))->toBe(['unknown_animation'])
            ->and($result->errors[0]->path)->toBe('/scenes/1/visual/params/animation')
            ->and($result->errors[0]->sceneId)->toBe('s002')
            ->and($result->errors[0]->message)->toBe('Animação «gears» não existe para o canal «Canal Exemplo» nem entre as globais.')
            ->and(Script::query()->count())->toBe(0);
    });

    it('blocks the animation of another channel', function (): void {
        ScriptFixtures::exampleChannel();
        Animation::factory()->for(Channel::factory()->create())->create(['key' => 'gears']);

        expect(issueCodes(importScript(lottieScript(['animation' => 'gears']))))->toBe(['unknown_animation']);
    });

    it('blocks a soft-deleted animation', function (): void {
        ScriptFixtures::exampleChannel();
        Animation::factory()->create(['key' => 'gears'])->delete();

        expect(issueCodes(importScript(lottieScript(['animation' => 'gears']))))->toBe(['unknown_animation']);
    });

    it('reports each scene that names a missing animation, once per scene', function (): void {
        ScriptFixtures::exampleChannel();
        Animation::factory()->create(['key' => 'gears']);

        $json = ScriptFixtures::mutated(function (array $payload): array {
            foreach ([1, 2, 3] as $index) {
                $payload['scenes'][$index]['visual'] = ['type' => 'template', 'template' => 'lottie', 'params' => ['animation' => $index === 2 ? 'gears' : 'missing']];
            }

            return $payload;
        });

        $result = importScript($json);

        expect(issueCodes($result))->toBe(['unknown_animation', 'unknown_animation'])
            ->and(array_map(fn ($issue) => $issue->sceneId, $result->errors))->toBe(['s002', 's004']);
    });

    it('reports the template params first and no unknown animation for a scene that already failed', function (): void {
        ScriptFixtures::exampleChannel();

        $result = importScript(lottieScript(['animation' => 'Not A Key']));

        expect(issueCodes($result))->toBe(['invalid_template_params']);
    });

    it('requires the animation param', function (): void {
        ScriptFixtures::exampleChannel();

        expect(issueCodes(importScript(lottieScript([]))))->toBe(['invalid_template_params']);
    });

    it('rejects an unknown layout and extra params', function (array $params): void {
        ScriptFixtures::exampleChannel();
        Animation::factory()->create(['key' => 'gears']);

        expect(issueCodes(importScript(lottieScript($params))))->toBe(['invalid_template_params']);
    })->with([
        'layout' => [['animation' => 'gears', 'layout' => 'left']],
        'extra param' => [['animation' => 'gears', 'speed' => 2]],
        'animation too long' => [['animation' => str_repeat('a', 65)]],
    ]);

    it('does not look animations up for other templates', function (): void {
        ScriptFixtures::exampleChannel();

        $result = importScript(ScriptFixtures::exampleJson());

        expect(issueCodes($result))->toBe([]);
    });

    it('blocks a lottie scene without params.animation when the channel template does not require it', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        Template::factory()->for($channel)->create([
            'key' => 'lottie',
            'params_schema' => ['type' => 'object', 'properties' => ['animation' => ['type' => 'string']]],
        ]);

        $result = importScript(lottieScript([]));

        expect($result->ok)->toBeFalse()
            ->and(issueCodes($result))->toBe(['unknown_animation'])
            ->and($result->errors[0]->path)->toBe('/scenes/1/visual/params/animation')
            ->and($result->errors[0]->sceneId)->toBe('s002')
            ->and($result->errors[0]->message)->toBe('A cena «lottie» não informa a animação (params.animation).')
            ->and(Script::query()->count())->toBe(0);
    });
});

describe('lottie scenes in a Remotion script (decision 107)', function (): void {
    it('warns when the channel renders with Remotion', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        $channel->update(['default_renderer' => Renderer::Remotion]);
        Animation::factory()->create(['key' => 'gears']);

        $result = importScript(lottieScript(['animation' => 'gears']));

        expect($result->ok)->toBeTrue()
            ->and(lottieWarningCodes($result))->toBe(['lottie_scene_needs_hyperframes']);

        $warning = collect($result->warnings)->firstWhere('code', 'lottie_scene_needs_hyperframes');

        expect($warning?->message)->toBe('Cenas «lottie» só renderizam no HyperFrames.')
            ->and($warning?->sceneId)->toBe('s002');
    });

    it('warns when the script asks for Remotion on a HyperFrames channel', function (): void {
        ScriptFixtures::exampleChannel();
        Animation::factory()->create(['key' => 'gears']);

        $json = ScriptFixtures::mutated(function (array $payload): array {
            $payload['renderer'] = 'remotion';
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'lottie', 'params' => ['animation' => 'gears']];

            return $payload;
        });

        expect(lottieWarningCodes(importScript($json)))->toBe(['lottie_scene_needs_hyperframes']);
    });

    it('does not warn when the script overrides a Remotion channel with HyperFrames', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        $channel->update(['default_renderer' => Renderer::Remotion]);
        Animation::factory()->create(['key' => 'gears']);

        $json = ScriptFixtures::mutated(function (array $payload): array {
            $payload['renderer'] = 'hyperframes';
            $payload['scenes'][1]['visual'] = ['type' => 'template', 'template' => 'lottie', 'params' => ['animation' => 'gears']];

            return $payload;
        });

        expect(lottieWarningCodes(importScript($json)))->toBe([]);
    });

    it('does not warn on a HyperFrames script, or on a Remotion script without lottie scenes', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        Animation::factory()->create(['key' => 'gears']);

        expect(lottieWarningCodes(importScript(lottieScript(['animation' => 'gears']))))->toBe([]);

        $channel->update(['default_renderer' => Renderer::Remotion]);

        expect(lottieWarningCodes(importScript(ScriptFixtures::mutated(fn (array $payload): array => [...$payload, 'title' => 'Another one']))))->toBe([]);
    });

    it('stores the warning on the revision', function (): void {
        $channel = ScriptFixtures::exampleChannel();
        $channel->update(['default_renderer' => Renderer::Remotion]);
        Animation::factory()->create(['key' => 'gears']);

        $result = importScript(lottieScript(['animation' => 'gears']));

        expect(collect($result->revision?->warnings)->pluck('code')->all())->toContain('lottie_scene_needs_hyperframes');
    });
});
