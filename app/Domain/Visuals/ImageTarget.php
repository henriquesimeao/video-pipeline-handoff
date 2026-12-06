<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Models\Channel;

/**
 * What a step's image is generated from and where it goes: the channel (costs, reuse scope), the prompt and the slot.
 */
final readonly class ImageTarget
{
    public function __construct(
        public Channel $channel,
        public ImagePrompt $prompt,
        public ImageSlot $slot,
    ) {}
}
