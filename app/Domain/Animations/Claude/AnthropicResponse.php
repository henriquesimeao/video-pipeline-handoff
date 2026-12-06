<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

/**
 * A usable answer: the concatenated `text` blocks (thinking and other blocks are ignored), the stop reason
 * (`end_turn` or `stop_sequence`; refusals and truncations are {@see AnthropicFailure}), the usage and ids.
 */
final readonly class AnthropicResponse
{
    public function __construct(
        public string $text,
        public string $stopReason,
        public AnthropicUsage $usage,
        public ?string $messageId = null,
        public ?string $model = null,
    ) {}
}
