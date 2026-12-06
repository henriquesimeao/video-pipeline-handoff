<?php

declare(strict_types=1);

namespace App\Domain\Animations\Claude;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Anthropic\Messages\Message;
use Anthropic\Messages\StopReason;
use Anthropic\Messages\TextBlock;
use Anthropic\Messages\Usage;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * {@see AnthropicClient} over the official SDK (`anthropic-ai/sdk`, decision 110): one streamed `messages` call
 * (`createStream`, events folded with the SDK's {@see MessageAccumulator}), so a long page never hits an idle
 * timeout; the final message is read only once the stream ended. A stream that breaks after `message_start` (an
 * `error` event, a dropped connection, events out of order) fails with the usage received so far, so the billed
 * tokens are still recorded.
 *
 * Reads `config('services.anthropic')` when built. The key is passed to the SDK explicitly (it never falls back to
 * the environment or a profile) and lives only in the SDK client: it is never a method argument here, never logged,
 * and SDK exceptions are rethrown as {@see AnthropicFailure} without the original (whose request holds the key
 * header), with any text from the API redacted. The HTTP transport is a Guzzle client with
 * `services.anthropic.timeout` (the SDK leaves timeouts to the transport); tests pass their own PSR-18 transport.
 *
 * The SDK retries 429/5xx itself (2 times, before any answer starts); a failed call is never repeated here.
 */
final class SdkAnthropicClient implements AnthropicClient
{
    private readonly ?string $apiKey;

    private readonly string $baseUrl;

    private readonly int $timeoutSeconds;

    private ?Client $client = null;

    public function __construct(private readonly ?ClientInterface $transporter = null)
    {
        $key = config('services.anthropic.key');
        $baseUrl = config('services.anthropic.base_url');
        $timeout = config('services.anthropic.timeout');

        $this->apiKey = is_string($key) && trim($key) !== '' ? trim($key) : null;
        $this->baseUrl = is_string($baseUrl) && $baseUrl !== '' ? rtrim($baseUrl, '/') : 'https://api.anthropic.com';
        $this->timeoutSeconds = is_int($timeout) && $timeout > 0 ? $timeout : 900;
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey !== null;
    }

    public function send(AnthropicRequest $request): AnthropicResponse
    {
        $client = $this->client();
        $accumulator = MessageAccumulator::forMessages();

        try {
            $stream = $client->messages->createStream(
                maxTokens: $request->maxTokens,
                messages: [['role' => 'user', 'content' => $request->user]],
                model: $request->model,
                outputConfig: ['effort' => $request->effort],
                system: $request->system,
            );

            foreach ($stream as $event) {
                $accumulator->accumulate($event);
            }

            $message = $accumulator->message();
        } catch (APIStatusException $exception) {
            throw $this->httpFailure($exception, self::partialUsage($accumulator));
        } catch (APITimeoutException) {
            throw AnthropicFailure::connection(timedOut: true, usage: self::partialUsage($accumulator));
        } catch (APIConnectionException) {
            throw AnthropicFailure::connection(timedOut: false, usage: self::partialUsage($accumulator));
        } catch (AnthropicFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            // A broken stream (e.g. events out of order, or no `message_start` at all): no usable answer, but the
            // tokens reported so far were billed.
            throw AnthropicFailure::incomplete(self::partialUsage($accumulator));
        }

        if (! $message instanceof Message) {
            throw AnthropicFailure::incomplete(self::partialUsage($accumulator));
        }

        return self::response($message, $request->maxTokens, $this->redact(...));
    }

    /**
     * The usage the stream reported before it broke: null when no `message_start` arrived (nothing was billed as far
     * as the answer tells). Input tokens come with `message_start`; output tokens with each `message_delta`.
     */
    private static function partialUsage(MessageAccumulator $accumulator): ?AnthropicUsage
    {
        try {
            $message = $accumulator->message();
        } catch (Throwable) {
            return null;
        }

        return $message instanceof Message ? self::usage($message->usage ?? null) : null;
    }

    /**
     * The answer of a finished stream, or the failure its stop reason means.
     *
     * @param  callable(string): string  $redact
     *
     * @throws AnthropicFailure
     */
    private static function response(Message $message, int $maxTokens, callable $redact): AnthropicResponse
    {
        $usage = self::usage($message->usage ?? null);
        $stopReason = $message->stopReason ?? null;

        $texts = [];
        foreach ($message->content ?? [] as $block) {
            if ($block instanceof TextBlock) {
                $texts[] = $block->text;
            }
        }
        $text = implode('', $texts);

        return match ($stopReason) {
            StopReason::REFUSAL->value => throw AnthropicFailure::refusal($usage, $redact((string) ($message->stopDetails->explanation ?? ''))),
            StopReason::MAX_TOKENS->value => throw AnthropicFailure::maxTokens($usage, $maxTokens),
            StopReason::MODEL_CONTEXT_WINDOW_EXCEEDED->value => throw AnthropicFailure::contextWindow($usage),
            null => throw AnthropicFailure::incomplete($usage),
            default => trim($text) === ''
                ? throw AnthropicFailure::noText($usage, $stopReason)
                : new AnthropicResponse($text, $stopReason, $usage, $message->id ?? null, $message->model ?? null),
        };
    }

    private static function usage(?Usage $usage): AnthropicUsage
    {
        if ($usage === null) {
            return new AnthropicUsage(0, 0);
        }

        return new AnthropicUsage(
            inputTokens: max(0, $usage->inputTokens ?? 0),
            outputTokens: max(0, $usage->outputTokens ?? 0),
            cacheCreationInputTokens: max(0, $usage->cacheCreationInputTokens ?? 0),
            cacheReadInputTokens: max(0, $usage->cacheReadInputTokens ?? 0),
        );
    }

    /**
     * @throws AnthropicFailure when the key is missing
     */
    private function client(): Client
    {
        if ($this->apiKey === null) {
            throw AnthropicFailure::missingKey();
        }

        return $this->client ??= new Client(
            apiKey: $this->apiKey,
            baseUrl: $this->baseUrl,
            requestOptions: ['transporter' => $this->transporter ?? new GuzzleClient([
                'timeout' => $this->timeoutSeconds,
                'connect_timeout' => 15,
            ])],
            openTelemetry: false,
        );
    }

    private function httpFailure(APIStatusException $exception, ?AnthropicUsage $usage): AnthropicFailure
    {
        $body = $exception->body;
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $type = is_string($error['type'] ?? null) ? $this->redact($error['type']) : null;
        $message = is_string($error['message'] ?? null) ? $this->redact($error['message']) : null;

        return AnthropicFailure::http((int) $exception->status, $type, $message, $usage);
    }

    /**
     * The key never appears in a text taken from an API answer. Takes the text, never the key.
     */
    private function redact(string $text): string
    {
        return $this->apiKey === null ? $text : str_replace($this->apiKey, '[redacted]', $text);
    }
}
