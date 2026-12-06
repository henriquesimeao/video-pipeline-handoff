<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

/**
 * Claude Messages API for the animation pilot (decision 110). The implementation wraps the official SDK
 * ({@see SdkAnthropicClient}); tests bind a fake. The key is never an argument, never in a message.
 */
interface AnthropicClient
{
    public function hasApiKey(): bool;

    /**
     * One streamed call; returns when the whole answer arrived.
     *
     * @throws AnthropicFailure missing key, HTTP or connection error, refusal, answer cut at `max_tokens`, answer
     *                          without text (the last three carry the billed usage)
     */
    public function send(AnthropicRequest $request): AnthropicResponse;
}
