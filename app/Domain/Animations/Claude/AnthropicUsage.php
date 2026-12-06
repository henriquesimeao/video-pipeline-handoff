<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

/**
 * Tokens of one Messages API call, as the response's `usage` reports them (Opus 5.5 thinking is inside
 * `output_tokens`). The cache fields are 0 when the answer has none.
 *
 * Cache tokens are priced as input ({@see billedInputTokens()}): the pilot sends no `cache_control`, so the API should
 * report none, and `provider_prices` has no cache prices. If prompt caching is ever turned on, cache writes cost more
 * and cache reads less than input: add their prices and record them apart before relying on these numbers.
 */
final readonly class AnthropicUsage
{
    public function __construct(
        public int $inputTokens,
        public int $outputTokens,
        public int $cacheCreationInputTokens = 0,
        public int $cacheReadInputTokens = 0,
    ) {}

    /**
     * Input tokens billed at the input price: the plain ones plus the cache fields (no cache prices exist, and the
     * pilot sends no `cache_control`, so these are normally 0).
     */
    public function billedInputTokens(): int
    {
        return $this->inputTokens + $this->cacheCreationInputTokens + $this->cacheReadInputTokens;
    }

    public function plus(self $other): self
    {
        return new self(
            $this->inputTokens + $other->inputTokens,
            $this->outputTokens + $other->outputTokens,
            $this->cacheCreationInputTokens + $other->cacheCreationInputTokens,
            $this->cacheReadInputTokens + $other->cacheReadInputTokens,
        );
    }

    /**
     * @return array{input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int}
     */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'cache_creation_input_tokens' => $this->cacheCreationInputTokens,
            'cache_read_input_tokens' => $this->cacheReadInputTokens,
        ];
    }
}
