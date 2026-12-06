<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Animations\Claude\AnthropicFailure;
use App\Domain\Animations\Claude\AnthropicRequest;
use App\Domain\Animations\Claude\AnthropicResponse;
use App\Domain\Animations\Claude\AnthropicUsage;
use App\Domain\Animations\Pilot\GeneratedPage;
use Closure;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Fakes for the animation pilot (T23a): a scripted {@see AnthropicClient}, a PSR-18 transport for the real SDK
 * client (never reaches the network), Messages API stream bodies, and a page with the required shape.
 */
final class AnthropicFakes
{
    public const string KEY = 'sk-ant-test-key-t23a-0123456789';

    /**
     * A scripted client: each call takes the next item (an answer text, an {@see AnthropicResponse}, an
     * {@see AnthropicFailure}, or a closure receiving the request).
     *
     * @param  list<string|AnthropicResponse|AnthropicFailure|Closure(AnthropicRequest): (AnthropicResponse|AnthropicFailure)>  $answers
     */
    public static function client(array $answers, bool $hasKey = true): ScriptedAnthropicClient
    {
        return new ScriptedAnthropicClient($answers, $hasKey);
    }

    public static function response(string $text, int $input = 5_000, int $output = 12_000, string $stopReason = 'end_turn'): AnthropicResponse
    {
        return new AnthropicResponse($text, $stopReason, new AnthropicUsage($input, $output), 'msg_test', 'claude-opus-5-5');
    }

    /**
     * An answer holding the page in one ```html block.
     */
    public static function answer(?string $page = null): string
    {
        return "Here is the scene.\n\n```html\n".($page ?? self::page())."\n```\n";
    }

    /**
     * A page with the required shape (GSAP + SVG), optionally changed.
     */
    public static function page(string $body = '<svg id="art" class="layer" width="1920" height="1080"><circle id="dot" cx="960" cy="540" r="80"></circle></svg>', string $script = "tl.to('#dot', { attr: { r: 160 }, duration: 1 }, 1.2);"): string
    {
        $csp = GeneratedPage::CSP_META;
        $guard = GeneratedPage::GUARD_SCRIPT;

        return <<<HTML
        <!DOCTYPE html>
        <html lang="en" data-composition-variables='[{"id":"duration_s","type":"number","label":"Scene length (s)","default":5}]'>
        <head>
        {$csp}
        {$guard}
        <meta charset="utf-8">
        <style>
          @import url("_shared/scene.css");
          html, body, #root { width: 1920px; height: 1080px; }
        </style>
        </head>
        <body>
          <div id="root" data-composition-id="generated_animation" data-width="1920" data-height="1080" data-duration="5">
            {$body}
            <div id="lower-third" class="layer lower-third"></div>
            <div id="fade" class="layer fade"></div>
          </div>
          <script src="_vendor/gsap.min.js"></script>
          <script src="_shared/scene.js"></script>
          <script>
            (function () {
              var kit = window.SceneKit;
              var scene = kit.common(window.__hyperframes.getVariables());
              kit.brand(kit.byId('root'), scene);
              var tl = kit.timeline(scene);
              {$script}
              kit.lowerThird(tl, scene);
              kit.finish(tl, scene);
              window.__timelines = window.__timelines || {};
              window.__timelines['generated_animation'] = tl;
            })();
          </script>
        </body>
        </html>
        HTML;
    }

    /**
     * A PSR-18 transport answering every request with `$respond` and keeping the requests.
     *
     * @param  Closure(RequestInterface): ResponseInterface  $respond
     */
    public static function transport(Closure $respond): RecordingTransport
    {
        return new RecordingTransport($respond);
    }

    /**
     * A Messages API stream: a thinking block, then the text in two deltas, then the stop reason and usage.
     *
     * @param  array<string, mixed>  $stopDetails
     */
    public static function stream(string $text, string $stopReason = 'end_turn', int $input = 4_321, int $output = 9_876, array $stopDetails = []): ResponseInterface
    {
        $half = intdiv(strlen($text), 2);
        $events = [
            ['type' => 'message_start', 'message' => [
                'id' => 'msg_01', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [],
                'stop_reason' => null, 'stop_sequence' => null,
                'usage' => ['input_tokens' => $input, 'output_tokens' => 1, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
            ]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Planning the page with ```html inside thoughts.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => substr($text, 0, $half)]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => substr($text, $half)]],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_delta', 'delta' => array_filter(['stop_reason' => $stopReason, 'stop_sequence' => null, 'stop_details' => $stopDetails === [] ? null : $stopDetails], static fn (mixed $value): bool => $value !== null), 'usage' => ['output_tokens' => $output]],
            ['type' => 'message_stop'],
        ];

        return self::events($events);
    }

    /**
     * A Messages API stream of the given events (each `['type' => …, …]`, an `error` event included).
     *
     * @param  list<array<string, mixed>>  $events
     */
    public static function events(array $events): ResponseInterface
    {
        $body = '';
        foreach ($events as $event) {
            $body .= 'event: '.$event['type']."\n".'data: '.json_encode($event, JSON_THROW_ON_ERROR)."\n\n";
        }

        return new Response(200, ['Content-Type' => 'text/event-stream', 'request-id' => 'req_test'], $body);
    }

    /**
     * The `message_start` event of a stream, reporting `$input` input tokens.
     *
     * @return array<string, mixed>
     */
    public static function messageStart(int $input): array
    {
        return ['type' => 'message_start', 'message' => [
            'id' => 'msg_01', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null,
            'usage' => ['input_tokens' => $input, 'output_tokens' => 1, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ]];
    }

    /**
     * An API error answer.
     */
    public static function error(int $status, string $type, string $message): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json', 'request-id' => 'req_error'], json_encode([
            'type' => 'error',
            'error' => ['type' => $type, 'message' => $message],
        ], JSON_THROW_ON_ERROR));
    }
}
