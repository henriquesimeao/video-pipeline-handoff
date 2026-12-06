<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

/**
 * A `character` scene of a video whose channel has a ready `reference` character (decision 104): it gets a `visual`
 * step that resolves to a clip of the character's bank or to an image drawn from the character's references.
 *
 * `index` is the scene's position in the revision's `scenes[]` (adjacency for the clip choice); `codes` are the
 * scene's `character.pose` / `character.emotion` that are expression/gesture codes of the character, in upper case
 * (values that are not codes are ignored, the importer warned about them); `prompt` is the reference image prompt
 * ({@see CharacterPromptBuilder}).
 */
final readonly class CharacterScene
{
    /**
     * @param  list<string>  $codes
     */
    public function __construct(
        public string $sceneId,
        public int $index,
        public array $codes,
        public ImagePrompt $prompt,
    ) {}
}
