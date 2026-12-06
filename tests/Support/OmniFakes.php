<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\ProviderPrice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A fake Gemini Omni API and prices for the clip spike tests (T18c). Never calls the real API.
 */
final class OmniFakes
{
    public const string BASE = 'https://generativelanguage.googleapis.com';

    public const string INTERACTIONS = self::BASE.'/v1beta/interactions';

    public const string MODEL = 'gemini-omni-1.2-flash';

    /**
     * Bytes that look like an MP4 (an `ftyp` box) followed by padding.
     */
    public static function mp4(int $bytes = 4096): string
    {
        $head = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2";

        return $head.str_repeat("\x00", max(0, $bytes - strlen($head)));
    }

    /**
     * A `usage` object shaped like the interactions API.
     *
     * @return array<string, mixed>
     */
    public static function usage(int $input = 2600, int $video = 46336, int $text = 0, int $thought = 300): array
    {
        $modalities = [['modality' => 'video', 'tokens' => $video]];
        if ($text > 0) {
            $modalities[] = ['modality' => 'text', 'tokens' => $text];
        }

        return [
            'total_input_tokens' => $input,
            'total_output_tokens' => $video + $text,
            'output_tokens_by_modality' => $modalities,
            'total_thought_tokens' => $thought,
            'total_tokens' => $input + $video + $text + $thought,
        ];
    }

    /**
     * The REST answer with the video inline.
     *
     * @param  array<string, mixed>|null  $usage
     * @return array<string, mixed>
     */
    public static function inline(?string $bytes = null, ?array $usage = null, string $id = 'v1_interaction-1'): array
    {
        $answer = [
            'id' => $id,
            'status' => 'completed',
            'model' => self::MODEL,
            'object' => 'interaction',
            'steps' => [
                ['type' => 'user_input', 'content' => [['type' => 'text', 'text' => 'prompt']]],
                ['type' => 'thought', 'content' => [['type' => 'thought', 'text' => 'planning the shot']]],
                ['type' => 'model_output', 'content' => [
                    ['type' => 'video', 'mime_type' => 'video/mp4', 'data' => base64_encode($bytes ?? self::mp4())],
                ]],
            ],
        ];

        if ($usage !== null) {
            $answer['usage'] = $usage;
        }

        return $answer;
    }

    /**
     * The REST answer of a `delivery: uri` request.
     *
     * @param  array<string, mixed>|null  $usage
     * @return array<string, mixed>
     */
    public static function uri(string $fileId = 'abc123', ?string $host = null, ?array $usage = null): array
    {
        $answer = [
            'id' => 'v1_interaction-uri',
            'status' => 'completed',
            'steps' => [
                ['type' => 'model_output', 'content' => [
                    ['type' => 'video', 'mime_type' => 'video/mp4', 'uri' => ($host ?? self::BASE)."/v1beta/files/{$fileId}:download?alt=media"],
                ]],
            ],
        ];

        if ($usage !== null) {
            $answer['usage'] = $usage;
        }

        return $answer;
    }

    /**
     * A 200 answer without a video, only text (a refusal).
     *
     * @param  array<string, mixed>|null  $usage
     * @return array<string, mixed>
     */
    public static function refusal(string $text, ?array $usage = null): array
    {
        $answer = [
            'id' => 'v1_refused',
            'status' => 'completed',
            'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $text]]]],
        ];

        if ($usage !== null) {
            $answer['usage'] = $usage;
        }

        return $answer;
    }

    /**
     * The three Omni token prices.
     */
    public static function prices(string $validFrom = '2026-12-01'): void
    {
        foreach (['input' => '1.500000', 'output-video' => '12.000000', 'output-text' => '9.000000'] as $suffix => $price) {
            ProviderPrice::factory()->create([
                'provider' => 'google',
                'sku' => self::MODEL."-{$suffix}",
                'unit_type' => '1M tokens',
                'unit_price_usd' => $price,
                'valid_from' => $validFrom,
            ]);
        }
    }

    /**
     * Fakes the interactions endpoint with `$answer` (a response or a closure returning one).
     */
    public static function fakeInteraction(mixed $answer): void
    {
        Http::fake([self::INTERACTIONS => $answer]);
    }

    /**
     * Requests sent to the interactions endpoint.
     *
     * @return list<Request>
     */
    public static function interactionRequests(): array
    {
        return array_values(array_map(
            fn (array $pair): Request => $pair[0],
            Http::recorded(fn (Request $request): bool => $request->url() === self::INTERACTIONS)->all(),
        ));
    }
}
