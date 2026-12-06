<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use App\Enums\VideoKind;
use App\Models\Channel;
use App\Models\Character;

/**
 * The character scenes of a script and their reference image prompt (decision 104).
 *
 * A scene is a character scene when its `visual.type` is `character` and its `character.visible` is not `false`
 * (the contract's default is `true`), and the channel's character is a `reference` character that is ready (approved
 * sheet and set). Other channels, `sprites` characters and hidden characters keep `narrator_card` (no step).
 *
 * Prompt (sent after the sheet and the set, in that order, as inline image parts):
 * «Medium shot of {name}, exactly the same character as the first reference image (face, glasses, moustache, clothes,
 * proportions), inside the setting of the second reference image. {descriptions of the scene's codes}. Scene context:
 * {section} — {on_screen_text}. Calm, deliberate, he does not speak, mouth closed. No text, no letters, no logos, no
 * watermark. Style: {channel image_style}». Missing parts are left out (no codes: no descriptions; no section and no
 * on-screen text: no context). Same model, size and thinking as the scene images; aspect of the video kind (16:9 for
 * the long video). `sourceType` is `character`.
 *
 * The character's `prompt_suffix` is deliberately NOT appended to these still images (T18f L10): it is written for
 * video clips (sound, camera movement) and is used only for clips (T18c spike, T18d).
 */
final class CharacterPromptBuilder
{
    public const string SOURCE_TYPE = 'character';

    public const string SUFFIX = 'Calm, deliberate, he does not speak, mouth closed. No text, no letters, no logos, no watermark';

    /**
     * Whether the payload scene is a character scene (before checking the channel's character).
     *
     * @param  array<array-key, mixed>  $scene
     */
    public static function isCharacterScene(array $scene): bool
    {
        $visual = is_array($scene['visual'] ?? null) ? $scene['visual'] : [];
        $character = is_array($scene['character'] ?? null) ? $scene['character'] : [];

        return is_string($scene['scene_id'] ?? null) && $scene['scene_id'] !== ''
            && ($visual['type'] ?? null) === 'character'
            && ($character['visible'] ?? true) !== false;
    }

    /**
     * The channel's character when it can draw character scenes: a `reference` character, not soft-deleted, with an
     * approved sheet and set. Null otherwise (the scenes stay `narrator_card`).
     */
    public static function readyCharacter(Channel $channel): ?Character
    {
        if ($channel->character_id === null) {
            return null;
        }

        $character = Character::query()->with('images')->find($channel->character_id);

        return $character !== null && $character->kind === CharacterKind::Reference && $character->isReady() ? $character : null;
    }

    /**
     * Codes of the scene that the character has (`character.pose` then `character.emotion`, case-insensitive), in
     * upper case.
     *
     * @param  array<array-key, mixed>  $scene
     * @return list<string>
     */
    public static function codes(array $scene, Character $character): array
    {
        $known = array_map(strtoupper(...), $character->expressionCodes());
        $values = is_array($scene['character'] ?? null) ? $scene['character'] : [];
        $codes = [];

        foreach (['pose', 'emotion'] as $key) {
            $value = is_string($values[$key] ?? null) ? strtoupper(trim($values[$key])) : '';

            if ($value !== '' && in_array($value, $known, true) && ! in_array($value, $codes, true)) {
                $codes[] = $value;
            }
        }

        return $codes;
    }

    /**
     * @param  array<array-key, mixed>  $scene  one entry of the payload's `scenes[]` (a character scene)
     */
    public static function for(array $scene, int $index, Character $character, Channel $channel, VideoKind $kind = VideoKind::Long): CharacterScene
    {
        /** @var string $sceneId */
        $sceneId = $scene['scene_id'];
        $codes = self::codes($scene, $character);
        $upper = [];
        foreach ($character->expressionDescriptions() as $code => $text) {
            $upper[strtoupper($code)] = $text;
        }

        $descriptions = array_values(array_filter(array_map(
            static fn (string $code): string => rtrim(ScenePromptBuilder::clean($upper[$code] ?? ''), ' .'),
            $codes,
        ), static fn (string $text): bool => $text !== ''));

        $section = rtrim(ScenePromptBuilder::clean($scene['section'] ?? null), ' .');
        $onScreen = rtrim(ScenePromptBuilder::clean($scene['on_screen_text'] ?? null), ' .');
        $context = implode(' — ', array_filter([$section, $onScreen], static fn (string $part): bool => $part !== ''));
        $name = ScenePromptBuilder::clean($character->name);

        $sentences = [
            'Medium shot of '.$name.', exactly the same character as the first reference image (face, glasses, moustache, clothes, proportions), inside the setting of the second reference image',
            ...($descriptions === [] ? [] : [implode('. ', $descriptions)]),
            ...($context === '' ? [] : ['Scene context: '.$context]),
            self::SUFFIX,
            'Style: '.rtrim(ScenePromptBuilder::imageStyle($channel), ' .'),
        ];

        return new CharacterScene(
            sceneId: $sceneId,
            index: $index,
            codes: $codes,
            prompt: new ImagePrompt(
                sceneId: $sceneId,
                sourceType: self::SOURCE_TYPE,
                basePrompt: $descriptions === [] ? $name : implode('. ', $descriptions),
                text: implode('. ', $sentences),
                aspectRatio: ScenePromptBuilder::aspectRatio($kind),
                size: ScenePromptBuilder::size(),
                model: ScenePromptBuilder::model(),
                channelId: (string) $channel->getKey(),
                references: self::references($character, [CharacterImageRole::Sheet, CharacterImageRole::Set]),
            ),
        );
    }

    /**
     * The character's approved images of the given roles as inline references, in the order of `$roles` (a role
     * without an approved image is left out). Shared by the character scenes (sheet, set) and the thumbnail art
     * (sheet, 16:9 portrait, set; decision 105).
     *
     * @param  list<CharacterImageRole>  $roles
     * @return list<ImageReference>
     */
    public static function references(Character $character, array $roles): array
    {
        $references = [];

        foreach ($roles as $role) {
            $image = $character->approvedImage($role);

            if ($image !== null) {
                $references[] = new ImageReference($role->label(), $image->disk, $image->path, $image->sha256, $image->mime);
            }
        }

        return $references;
    }
}
