<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Animations\Claude\AnthropicClient;
use App\Domain\Animations\Claude\AnthropicFailure;
use App\Domain\Animations\Claude\AnthropicRequest;
use App\Domain\Animations\Claude\AnthropicResponse;
use Closure;
use LogicException;

/**
 * A scripted {@see AnthropicClient} ({@see AnthropicFakes::client()}): each call takes the next answer and keeps the
 * request. Never calls the API.
 */
final class ScriptedAnthropicClient implements AnthropicClient
{
    /** @var list<AnthropicRequest> */
    public array $requests = [];

    /**
     * @param  list<string|AnthropicResponse|AnthropicFailure|Closure(AnthropicRequest): (AnthropicResponse|AnthropicFailure)>  $answers
     */
    public function __construct(private array $answers, private readonly bool $hasKey = true) {}

    public function hasApiKey(): bool
    {
        return $this->hasKey;
    }

    public function send(AnthropicRequest $request): AnthropicResponse
    {
        $this->requests[] = $request;
        $answer = array_shift($this->answers) ?? throw new LogicException('No scripted answer left for call '.count($this->requests).'.');

        if ($answer instanceof Closure) {
            $answer = $answer($request);
        }

        if ($answer instanceof AnthropicFailure) {
            throw $answer;
        }

        return is_string($answer) ? AnthropicFakes::response($answer) : $answer;
    }
}
