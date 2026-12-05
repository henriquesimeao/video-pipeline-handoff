<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Models\Asset;

/**
 * A scene's `audio` asset and its `alignment` asset.
 */
final readonly class SceneAssetPair
{
    public function __construct(
        public Asset $audio,
        public Asset $alignment,
    ) {}
}
