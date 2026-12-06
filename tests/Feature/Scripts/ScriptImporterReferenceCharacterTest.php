<?php

declare(strict_types=1);

use App\Domain\Scripts\ImportIssue;
use App\Models\Channel;
use App\Models\Character;
use Database\Seeders\TemplateSeeder;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CharacterFixtures;
use Tests\Support\ScriptFixtures;

beforeEach(function (): void {
    Storage::fake('local');
    (new TemplateSeeder)->run();
});

/**
 * The example channel (fixed id) with the given character.
 */
function exampleChannelWith(Character $character): Channel
{
    return Channel::factory()->withCharacter($character)->create([
        'id' => ScriptFixtures::EXAMPLE_CHANNEL_ID,
        'name' => 'Canal Exemplo',
        'language' => 'en-US',
    ]);
}

/**
 * The example with every character pose/emotion replaced by expression codes.
 *
 * @param  array<int, array<string, string>>  $characters  scene index => character object
 */
function exampleWithCharacters(array $characters): string
{
    return ScriptFixtures::mutated(function (array $script) use ($characters): array {
        foreach ($script['scenes'] as $index => $scene) {
            unset($script['scenes'][$index]['character']);
        }

        foreach ($characters as $index => $character) {
            $script['scenes'][$index]['character'] = $character;
        }

        return $script;
    });
}

/**
 * @return list<array{string, ?string, ?string}>
 */
function characterWarnings(array $warnings): array
{
    return array_values(array_map(
        fn (ImportIssue $issue): array => [$issue->code, $issue->path, $issue->sceneId],
        array_filter($warnings, fn (ImportIssue $issue): bool => $issue->code !== 'duration_mismatch'),
    ));
}

describe('reference character (decision 100)', function (): void {
    it('accepts expression codes in pose and emotion, case-insensitively', function (): void {
        exampleChannelWith(CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick']));

        $result = importScript(exampleWithCharacters([
            0 => ['pose' => 'e1', 'emotion' => 'E2'],
            2 => ['pose' => 'G1'],
            5 => ['visible' => false],
        ]));

        expect($result->ok)->toBeTrue()
            ->and(characterWarnings($result->warnings))->toBe([]);
    });

    it('warns for each pose or emotion that is not a code, listing the codes', function (): void {
        exampleChannelWith(CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick']));

        $result = importScript(exampleWithCharacters([
            0 => ['pose' => 'pointing', 'emotion' => 'curious'],
            3 => ['pose' => 'E1', 'emotion' => 'x9'],
        ]));

        expect($result->ok)->toBeTrue()
            ->and(characterWarnings($result->warnings))->toBe([
                ['unknown_pose', '/scenes/0/character/pose', 's001'],
                ['unknown_emotion', '/scenes/0/character/emotion', 's001'],
                ['unknown_emotion', '/scenes/3/character/emotion', 's004'],
            ])
            ->and($result->warnings[1]->message)
            ->toBe('Pose «pointing» não é um código de expressão ou gesto do personagem «Cogwick». Códigos disponíveis: E1, E2, G1.')
            ->and($result->warnings[3]->message)
            ->toBe('Emoção «x9» não é um código de expressão ou gesto do personagem «Cogwick». Códigos disponíveis: E1, E2, G1.')
            ->and($result->revision?->fresh()?->warnings[1]['code'] ?? null)->toBe('unknown_pose');
    });

    it('lists «(nenhum)» when the character has no expressions', function (): void {
        exampleChannelWith(CharacterFixtures::readyReferenceCharacter(['name' => 'Cogwick', 'expressions' => []]));

        $result = importScript(exampleWithCharacters([0 => ['pose' => 'E1']]));

        expect($result->warnings[1]->message)->toEndWith('Códigos disponíveis: (nenhum).');
    });

    it('warns once when the character has no approved sheet and set', function (): void {
        exampleChannelWith(Character::factory()->reference()->create(['name' => 'Cogwick']));

        $result = importScript(exampleWithCharacters([0 => ['pose' => 'E1']]));

        expect($result->ok)->toBeTrue()
            ->and(characterWarnings($result->warnings))->toBe([['character_not_ready', null, null]])
            ->and($result->warnings[1]->message)->toBe('O personagem Cogwick não tem folha e cenário aprovados.');
    });

    it('does not warn about character scenes (the channel has a character)', function (): void {
        exampleChannelWith(CharacterFixtures::readyReferenceCharacter());

        // Scenes s001 and s006 of the example have `visual.type: character`.
        $result = importScript(exampleWithCharacters([]));

        expect(characterWarnings($result->warnings))->toBe([]);
    });

    it('still warns only «character_deleted» when the reference character was soft-deleted', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter();
        exampleChannelWith($character);
        $character->delete();

        $result = importScript(ScriptFixtures::exampleJson());

        expect(characterWarnings($result->warnings))->toBe([['character_deleted', null, null]]);
    });
});

describe('sprites character (unchanged)', function (): void {
    it('checks poses against the sprite poses, case-sensitively, and ignores emotions', function (): void {
        exampleChannelWith(Character::factory()->withPoses(['pointing'])->create(['name' => 'Guia']));

        $result = importScript(exampleWithCharacters([
            0 => ['pose' => 'pointing', 'emotion' => 'anything'],
            2 => ['pose' => 'Pointing'],
        ]));

        expect(characterWarnings($result->warnings))->toBe([['unknown_pose', '/scenes/2/character/pose', 's003']])
            ->and($result->warnings[1]->message)->toBe('Pose «Pointing» não existe no personagem «Guia». Poses disponíveis: pointing.');
    });
});
