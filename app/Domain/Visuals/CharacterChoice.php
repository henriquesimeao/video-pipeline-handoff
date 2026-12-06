<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Models\CharacterClip;

/**
 * What a character scene resolves to (decision 104): a clip of the character's bank (no cost) or an image drawn from
 * the character's references (Gemini). `manual` is the owner's choice in the panel («Trocar clipe», «Usar imagem»,
 * «Refazer imagem»), which survives later runs of the step. `slotMs` is the scene's length in the video (null when
 * unknown); `inputHash` is the hash of the choice (the clip, or the image prompt with both references). `fallback`
 * records why the choice is not the first-best one (L4): {@see FALLBACK_NO_NEUTRAL_CLIP}.
 */
final readonly class CharacterChoice
{
    public const string KIND_CLIP = 'clip';

    public const string KIND_IMAGE = 'image';

    /** A scene without valid codes would prefer a clip without codes (neutral), but the bank has none that fits. */
    public const string FALLBACK_NO_NEUTRAL_CLIP = 'no_neutral_clip';

    public function __construct(
        public string $sceneId,
        public string $kind,
        public ?CharacterClip $clip,
        public bool $manual,
        public ?int $slotMs,
        public string $inputHash,
        public ?string $fallback = null,
    ) {}

    public function isClip(): bool
    {
        return $this->kind === self::KIND_CLIP && $this->clip !== null;
    }
}
