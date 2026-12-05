<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Scripts\ScriptChecksum;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Models\Channel;
use App\Models\ProviderPrice;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;
use Closure;
use Database\Factories\ScriptRevisionFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Records and a fake Gemini API for the scene image tests (T12). Never calls the real API.
 *
 * The example revision is the contract example with s003 as `ai_image`, s004 as `ai_video` and s005 as `stock`
 * (as in the example); s001/s006 are `character` and s002 is `template`. Short `sh01` has s002 and s003.
 */
final class VisualFakes
{
    public const string URL = 'generativelanguage.googleapis.com/v1beta/interactions';

    public const string AI_IMAGE_PROMPT = 'A cross-section of an elevator safety brake';

    public const string AI_VIDEO_PROMPT = 'A counterweight sliding down a tall shaft';

    public const string STOCK_QUERY = 'elevator shaft cables machinery';

    /** Scenes that get an image, in order. */
    public const array IMAGE_SCENES = ['s003', 's004', 's005'];

    /** Default estimate of one 1K image: 1120 × 30/1M + 900 × 7.5/1M + 100 × 1.5/1M = 0.0336 + 0.0068 + 0.0002. */
    public const string ESTIMATE_1K = '0.0406';

    /**
     * The three token prices of the model (decision 88), keyed by part: `output_image`, `output_text`, `input`.
     *
     * @return array{output_image: ProviderPrice, output_text: ProviderPrice, input: ProviderPrice}
     */
    public static function prices(
        string $validFrom = '2026-12-01',
        string $imagePrice = '30.000000',
        string $textPrice = '7.500000',
        string $inputPrice = '1.500000',
        string $model = 'gemini-nano-banana-2.1',
    ): array {
        $create = static fn (string $suffix, string $price): ProviderPrice => ProviderPrice::factory()->create([
            'provider' => 'google',
            'sku' => "{$model}-{$suffix}",
            'unit_type' => '1M tokens',
            'unit_price_usd' => $price,
            'valid_from' => $validFrom,
        ]);

        return [
            'output_image' => $create('output-image', $imagePrice),
            'output_text' => $create('output-text', $textPrice),
            'input' => $create('input', $inputPrice),
        ];
    }

    /**
     * The three token prices; returns the image output price.
     */
    public static function price(string $validFrom = '2026-12-01', string $imagePrice = '30.000000'): ProviderPrice
    {
        return self::prices($validFrom, $imagePrice)['output_image'];
    }

    /**
     * A `usage` object as documented for the interactions API.
     *
     * @return array<string, mixed>
     */
    public static function usage(int $input = 34, int $image = 1120, int $text = 0, int $thought = 900): array
    {
        $modalities = [['modality' => 'image', 'tokens' => $image]];
        if ($text > 0) {
            $modalities[] = ['modality' => 'text', 'tokens' => $text];
        }

        return [
            'total_input_tokens' => $input,
            'total_output_tokens' => $image + $text,
            'output_tokens_by_modality' => $modalities,
            'total_thought_tokens' => $thought,
            'total_cached_tokens' => 0,
            'total_tokens' => $input + $image + $text + $thought,
        ];
    }

    /**
     * @param  array<string, mixed>  $channel  channel attributes
     * @param  array<string, array<string, mixed>>  $visuals  scene id → `visual` replacing the default one
     */
    public static function revision(array $channel = [], array $visuals = []): ScriptRevision
    {
        $channel = Channel::factory()->create($channel);
        $script = Script::factory()->create(['channel_id' => $channel->getKey(), 'title' => 'Why elevators almost never fall']);

        $payload = ScriptRevisionFactory::payloadFor($script);
        foreach ($payload['scenes'] as $index => $scene) {
            $payload['scenes'][$index]['visual'] = $visuals[$scene['scene_id']] ?? match ($scene['scene_id']) {
                's003' => ['type' => 'ai_image', 'prompt' => self::AI_IMAGE_PROMPT],
                's004' => ['type' => 'ai_video', 'prompt' => self::AI_VIDEO_PROMPT],
                default => $scene['visual'],
            };
        }

        return ScriptRevision::factory()->create([
            'script_id' => $script->getKey(),
            'payload' => $payload,
            'checksum' => ScriptChecksum::forPayload($payload),
        ]);
    }

    /**
     * A producing video of the revision (the long one, or the Short `$shortKey`).
     */
    public static function video(?ScriptRevision $revision = null, ?string $shortKey = null): Video
    {
        return Video::factory()->create([
            'script_revision_id' => ($revision ?? self::revision())->getKey(),
            'kind' => $shortKey === null ? VideoKind::Long : VideoKind::Short,
            'short_key' => $shortKey,
            'status' => VideoStatus::Producing,
        ]);
    }

    /**
     * A real PNG (GD) of the given size.
     */
    public static function png(int $width = 32, int $height = 18): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new RuntimeException('GD cannot create an image.');
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public static function jpeg(int $width = 18, int $height = 32): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new RuntimeException('GD cannot create an image.');
        }

        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /**
     * Response with the convenience `output_image` field (and `usage` when given).
     *
     * @param  array<string, mixed>|null  $usage
     */
    public static function outputImage(?string $bytes = null, ?array $usage = null): mixed
    {
        return Http::response([
            'id' => 'interaction-1',
            'output_image' => ['data' => base64_encode($bytes ?? self::png()), 'mime_type' => 'image/png'],
            ...($usage === null ? [] : ['usage' => $usage]),
        ]);
    }

    /**
     * Response with only the full `steps[]` shape.
     */
    public static function stepsImage(?string $bytes = null): mixed
    {
        return Http::response([
            'id' => 'interaction-1',
            'steps' => [
                ['type' => 'user_input', 'content' => [['type' => 'text', 'text' => 'prompt']]],
                ['type' => 'model_output', 'content' => [
                    ['type' => 'text', 'text' => 'Here is your image.'],
                    ['type' => 'image', 'data' => base64_encode($bytes ?? self::png()), 'mime_type' => 'image/png'],
                ]],
            ],
        ]);
    }

    /**
     * A 200 answer without an image, only the model's text (and `usage` when given).
     *
     * @param  array<string, mixed>|null  $usage
     */
    public static function refusal(string $text = 'I cannot generate images of real people.', ?array $usage = null): mixed
    {
        return Http::response([
            'id' => 'interaction-1',
            'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $text]]]],
            ...($usage === null ? [] : ['usage' => $usage]),
        ]);
    }

    /**
     * A PNG in the aspect ratio the request asked for (16:9 → 32×18, 9:16 → 18×32).
     */
    public static function pngFor(Request $request): string
    {
        return ($request['response_format']['aspect_ratio'] ?? '16:9') === '9:16' ? self::png(18, 32) : self::png();
    }

    /**
     * Fakes the interactions endpoint. Default: an `output_image` PNG in the requested aspect ratio for every call.
     *
     * @param  (Closure(Request, int): mixed)|null  $respond  receives the request and its 1-based number
     */
    public static function fakeApi(?Closure $respond = null): void
    {
        $count = 0;
        $respond ??= static fn (Request $request): mixed => self::outputImage(self::pngFor($request));

        Http::fake([
            self::URL => static function (Request $request) use (&$count, $respond): mixed {
                $count++;

                return $respond($request, $count);
            },
        ]);
    }

    /**
     * Interactions requests sent so far.
     *
     * @return list<Request>
     */
    public static function requests(): array
    {
        return array_values(array_map(
            static fn (array $pair): Request => $pair[0],
            array_filter(Http::recorded()->all(), static fn (array $pair): bool => str_contains($pair[0]->url(), '/v1beta/interactions')),
        ));
    }
}
