<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Domain\Scripts\NarrationDuration;
use Tests\Support\ScriptFixtures;

/**
 * Words of all narrations of the example.
 */
function exampleWords(): int
{
    return array_sum(array_map(
        fn (array $scene): int => NarrationDuration::words($scene['narration']),
        ScriptFixtures::example()['scenes'],
    ));
}

describe('duration (decision 26)', function (): void {
    beforeEach(function (): void {
        ScriptFixtures::exampleChannel();
    });

    it('warns when the estimated narration is outside ±20% of the target', function (): void {
        $words = exampleWords();
        $estimated = NarrationDuration::format(NarrationDuration::estimatedSeconds($words));

        $result = importScript(ScriptFixtures::exampleJson());

        expect($result->ok)->toBeTrue()
            ->and(issueCodes($result, 'warnings'))->toBe(['duration_mismatch'])
            ->and($result->warnings[0]->path)->toBe('/target_duration_sec')
            ->and($result->warnings[0]->message)->toBe(
                "Duração estimada da narração ({$estimated}, {$words} palavras a 150 palavras/min) fora de ±20% da duração alvo (25:00).",
            );
    });

    it('does not warn inside the tolerance and warns just outside it', function (float $factor, bool $warns): void {
        $estimatedSeconds = exampleWords() * 60 / 150;
        $target = (int) round($estimatedSeconds / $factor);

        $result = importScript(ScriptFixtures::mutated(fn (array $s): array => [...$s, 'target_duration_sec' => $target]));

        expect($result->ok)->toBeTrue()
            ->and(in_array('duration_mismatch', issueCodes($result, 'warnings'), true))->toBe($warns);
    })->with([
        'on target' => [1.0, false],
        'estimate 15% above' => [1.15, false],
        'estimate 15% below' => [0.85, false],
        'estimate 30% above' => [1.3, true],
        'estimate 30% below' => [0.7, true],
    ]);
});

describe('character (decision 26)', function (): void {
    it('warns for each character scene on a channel without character and ignores poses', function (): void {
        ScriptFixtures::exampleChannel(poses: null);

        $result = importScript(ScriptFixtures::mutated(function (array $s): array {
            $s['scenes'][1]['character'] = ['pose' => 'not_a_pose'];

            return $s;
        }));

        $characterWarnings = array_values(array_filter(
            $result->warnings,
            fn (ImportIssue $issue): bool => $issue->code !== 'duration_mismatch',
        ));

        expect($result->ok)->toBeTrue()
            ->and(array_map(fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->sceneId], $characterWarnings))
            ->toBe([
                ['character_scene_without_character', '/scenes/0/visual/type', 's001'],
                ['character_scene_without_character', '/scenes/5/visual/type', 's006'],
            ])
            ->and($characterWarnings[0]->message)->toBe('Cena com visual «character», mas o canal «Canal Exemplo» não tem personagem.');
    });

    it('warns for each pose the channel character does not have', function (): void {
        ScriptFixtures::exampleChannel(poses: ['pointing', 'explaining', 'thinking']);

        $result = importScript(ScriptFixtures::mutated(function (array $s): array {
            $s['scenes'][4]['character'] = ['pose' => 'dancing'];

            return $s;
        }));

        $poseWarnings = array_values(array_filter($result->warnings, fn (ImportIssue $issue): bool => $issue->code === 'unknown_pose'));

        expect($result->ok)->toBeTrue()
            ->and(array_map(fn (ImportIssue $issue): array => [$issue->path, $issue->sceneId], $poseWarnings))->toBe([
                ['/scenes/4/character/pose', 's005'],
                ['/scenes/5/character/pose', 's006'],
            ])
            ->and($poseWarnings[1]->message)->toBe('Pose «waving» não existe no personagem «Guia». Poses disponíveis: pointing, explaining, thinking.');
    });

    it('stores the warnings on the revision (decision 35)', function (): void {
        ScriptFixtures::exampleChannel(poses: ['pointing']);

        $result = importScript(ScriptFixtures::exampleJson());

        expect($result->ok)->toBeTrue()
            ->and($result->revision?->fresh()?->warnings)
            ->toBeJsonEquivalentTo(array_map(fn (ImportIssue $issue): array => $issue->toArray(), $result->warnings))
            ->and(issueCodes($result, 'warnings'))->toBe(['duration_mismatch', 'unknown_pose', 'unknown_pose', 'unknown_pose'])
            ->and($result->revision?->fresh()?->warnings[1] ?? null)->toEqual([
                'code' => 'unknown_pose',
                'message' => 'Pose «explaining» não existe no personagem «Guia». Poses disponíveis: pointing.',
                'path' => '/scenes/2/character/pose',
                'scene_id' => 's003',
                'short_id' => null,
            ]);
    });

    it('warns once when the channel character was soft-deleted and skips the pose checks (review L2)', function (): void {
        $channel = ScriptFixtures::exampleChannel(poses: ['pointing']);
        $channel->character?->delete();

        $result = importScript(ScriptFixtures::mutated(function (array $s): array {
            $s['scenes'][4]['character'] = ['pose' => 'dancing'];

            return $s;
        }));

        expect($result->ok)->toBeTrue()
            ->and(issueCodes($result, 'warnings'))->toBe(['duration_mismatch', 'character_deleted'])
            ->and($result->warnings[1]->path)->toBeNull()
            ->and($result->warnings[1]->sceneId)->toBeNull()
            ->and($result->warnings[1]->message)->toBe(
                'O personagem «Guia» do canal foi excluído: cenas de personagem ficarão sem personagem até restaurá-lo ou trocar no canal.',
            )
            ->and($result->revision?->fresh()?->warnings[1]['code'] ?? null)->toBe('character_deleted');
    });

    it('does not also warn about character scenes when the character was soft-deleted', function (): void {
        $channel = ScriptFixtures::exampleChannel(poses: ['pointing']);
        $channel->character?->delete();

        // Scenes s001 and s006 of the example have `visual.type: character`.
        $result = importScript(ScriptFixtures::exampleJson());

        expect($result->ok)->toBeTrue()
            ->and(issueCodes($result, 'warnings'))->toBe(['duration_mismatch', 'character_deleted']);
    });
});
