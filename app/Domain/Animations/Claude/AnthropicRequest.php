<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

/**
 * One single-turn Messages API call: a system prompt and one user message. No `thinking` parameter (Opus 5.5 always
 * thinks) and no temperature; `effort` goes in `output_config`.
 */
final readonly class AnthropicRequest
{
    public function __construct(
        public string $model,
        public string $effort,
        public int $maxTokens,
        public string $system,
        public string $user,
    ) {}
}
