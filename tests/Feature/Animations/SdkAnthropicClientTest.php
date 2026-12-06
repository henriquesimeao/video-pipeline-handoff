<?php

declare(strict_types=1);

use App\Domain\Animations\Claude\AnthropicClient;
use App\Domain\Animations\Claude\AnthropicFailure;
use App\Domain\Animations\Claude\AnthropicRequest;
use App\Domain\Animations\Claude\SdkAnthropicClient;
use Psr\Http\Message\RequestInterface;
use Tests\Support\AnthropicFakes;
use Tests\Support\RecordingTransport;

beforeEach(function (): void {
    config()->set('services.anthropic.key', AnthropicFakes::KEY);
    config()->set('services.anthropic.base_url', 'https://api.anthropic.test');
});

function sdkRequest(): AnthropicRequest
{
    return new AnthropicRequest('claude-opus-5-5', 'high', 32_000, 'System rules.', 'The scene.');
}

/**
 * @return array<string, mixed>
 */
function sentBody(RecordingTransport $transport): array
{
    $request = $transport->requests[0];
    $request->getBody()->rewind();

    return json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
}

describe('SdkAnthropicClient', function (): void {
    it('streams one call with the model, effort, system and user message, and no thinking or temperature', function (): void {
        $transport = AnthropicFakes::transport(fn (RequestInterface $request) => AnthropicFakes::stream("```html\n<p>ok</p>\n```"));

        $response = (new SdkAnthropicClient($transport))->send(sdkRequest());
        $body = sentBody($transport);
        $request = $transport->requests[0];

        expect($transport->requests)->toHaveCount(1)
            ->and((string) $request->getUri())->toBe('https://api.anthropic.test/v1/messages')
            // SDK 1.17 sends the key as a bearer token.
            ->and($request->getHeaderLine('Authorization'))->toBe('Bearer '.AnthropicFakes::KEY)
            ->and($body['model'])->toBe('claude-opus-5-5')
            ->and($body['max_tokens'])->toBe(32_000)
            ->and($body['stream'])->toBeTrue()
            ->and($body['output_config'])->toBe(['effort' => 'high'])
            ->and($body['system'])->toBe('System rules.')
            ->and($body['messages'])->toBe([['role' => 'user', 'content' => 'The scene.']])
            ->and($body)->not->toHaveKey('thinking')
            ->and($body)->not->toHaveKey('temperature')
            // Only the text blocks: the thinking block (with a fence in it) is ignored.
            ->and($response->text)->toBe("```html\n<p>ok</p>\n```")
            ->and($response->stopReason)->toBe('end_turn')
            ->and($response->usage->inputTokens)->toBe(4_321)
            ->and($response->usage->outputTokens)->toBe(9_876)
            ->and($response->messageId)->toBe('msg_01');
    });

    it('turns a refusal into a failure that ends the run and carries the billed usage', function (): void {
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::stream('', 'refusal', 1_000, 40, ['type' => 'refusal', 'category' => null, 'explanation' => 'Not allowed.']));

        try {
            (new SdkAnthropicClient($transport))->send(sdkRequest());
            $this->fail('No failure.');
        } catch (AnthropicFailure $failure) {
            expect($failure->errorCode)->toBe(AnthropicFailure::REFUSAL)
                ->and($failure->endsRun())->toBeTrue()
                ->and($failure->usage?->inputTokens)->toBe(1_000)
                ->and($failure->usage?->outputTokens)->toBe(40)
                ->and($failure->getMessage())->toContain('O Claude recusou o pedido');
        }
    });

    it('turns an answer cut at max_tokens into a failure worth a correction, with the usage', function (): void {
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::stream("```html\n<html>…", 'max_tokens', 3_000, 32_000));

        try {
            (new SdkAnthropicClient($transport))->send(sdkRequest());
            $this->fail('No failure.');
        } catch (AnthropicFailure $failure) {
            expect($failure->errorCode)->toBe(AnthropicFailure::MAX_TOKENS)
                ->and($failure->endsRun())->toBeFalse()
                ->and($failure->usage?->outputTokens)->toBe(32_000)
                ->and($failure->getMessage())->toBe('A resposta do Claude foi cortada no limite de 32000 tokens de saída (stop_reason max_tokens): a página não chegou inteira.');
        }
    });

    it('turns an answer without text into a failure', function (): void {
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::stream('   ', 'end_turn'));

        expect(fn () => (new SdkAnthropicClient($transport))->send(sdkRequest()))
            ->toThrow(AnthropicFailure::class, 'O Claude respondeu sem texto (stop_reason end_turn).');
    });

    it('never puts the key in an HTTP failure, its string or its trace', function (): void {
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::error(401, 'authentication_error', 'invalid x-api-key '.AnthropicFakes::KEY));

        try {
            (new SdkAnthropicClient($transport))->send(sdkRequest());
            $this->fail('No failure.');
        } catch (AnthropicFailure $failure) {
            expect($failure->errorCode)->toBe(AnthropicFailure::HTTP)
                ->and($failure->status)->toBe(401)
                ->and($failure->endsRun())->toBeTrue()
                ->and($failure->getMessage())->toBe('Falha na API do Claude: HTTP 401 (authentication_error): invalid x-api-key [redacted].')
                ->and((string) $failure)->not->toContain(AnthropicFakes::KEY)
                ->and($failure->getTraceAsString())->not->toContain(AnthropicFakes::KEY)
                ->and($failure->getPrevious())->toBeNull();
        }
    });

    it('refuses to call without a key', function (): void {
        config()->set('services.anthropic.key', '');
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::stream('x'));
        $client = new SdkAnthropicClient($transport);

        expect($client->hasApiKey())->toBeFalse()
            ->and(fn () => $client->send(sdkRequest()))->toThrow(AnthropicFailure::class, 'ANTHROPIC_API_KEY não está configurada')
            ->and($transport->requests)->toBe([]);
    });

    it('is the container binding of the client', function (): void {
        expect(app(AnthropicClient::class))->toBeInstanceOf(SdkAnthropicClient::class);
    });

    it('handles an answer stopped at the context window like max_tokens', function (): void {
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::stream("```html\n<html>…", 'model_context_window_exceeded', 3_000, 20_000));

        try {
            (new SdkAnthropicClient($transport))->send(sdkRequest());
            $this->fail('No failure.');
        } catch (AnthropicFailure $failure) {
            expect($failure->errorCode)->toBe(AnthropicFailure::CONTEXT_WINDOW)
                ->and($failure->endsRun())->toBeFalse()
                ->and($failure->usage?->inputTokens)->toBe(3_000)
                ->and($failure->usage?->outputTokens)->toBe(20_000)
                ->and($failure->getMessage())->toContain('stop_reason model_context_window_exceeded');
        }
    });

    it('keeps the usage received so far when the stream breaks after message_start', function (array $events, string $code, int $output): void {
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::events($events));

        try {
            (new SdkAnthropicClient($transport))->send(sdkRequest());
            $this->fail('No failure.');
        } catch (AnthropicFailure $failure) {
            expect($failure->errorCode)->toBe($code)
                ->and($failure->usage?->inputTokens)->toBe(7_000)
                ->and($failure->usage?->outputTokens)->toBe($output)
                ->and((string) $failure)->not->toContain(AnthropicFakes::KEY);
        }
    })->with([
        'error event' => [[
            AnthropicFakes::messageStart(7_000),
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => '```html']],
            ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']],
        ], AnthropicFailure::HTTP, 1],
        'events out of order' => [[
            AnthropicFakes::messageStart(7_000),
            ['type' => 'message_delta', 'delta' => ['stop_reason' => null], 'usage' => ['output_tokens' => 2_500]],
            ['type' => 'content_block_delta', 'index' => 3, 'delta' => ['type' => 'text_delta', 'text' => 'x']],
        ], AnthropicFailure::INCOMPLETE, 2_500],
        'no stop reason' => [[
            AnthropicFakes::messageStart(7_000),
            ['type' => 'message_delta', 'delta' => ['stop_reason' => null], 'usage' => ['output_tokens' => 900]],
        ], AnthropicFailure::INCOMPLETE, 900],
    ]);

    it('reports no usage when the stream breaks before message_start', function (): void {
        $transport = AnthropicFakes::transport(fn () => AnthropicFakes::events([
            ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']],
        ]));

        try {
            (new SdkAnthropicClient($transport))->send(sdkRequest());
            $this->fail('No failure.');
        } catch (AnthropicFailure $failure) {
            expect($failure->errorCode)->toBe(AnthropicFailure::HTTP)
                ->and($failure->usage)->toBeNull();
        }
    });
});
