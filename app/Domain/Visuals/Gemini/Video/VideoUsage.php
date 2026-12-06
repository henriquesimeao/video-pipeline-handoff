<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini\Video;

/**
 * Tokens billed for one Gemini Omni clip, split by price: input (prompt and reference images), video output (the
 * native audio is billed inside the video tokens) and text output (text and thinking together, priced the same).
 * `thoughtTokens` is the part of `textOutputTokens` that was thinking.
 *
 * Parsed defensively from the interaction's `usage` ({@see fromResponse()}), the same partly documented shape as
 * the image calls: `total_input_tokens`, `total_output_tokens`, `output_tokens_by_modality` (`[{modality,
 * tokens}]`), `total_thought_tokens`, `total_tokens`; counts may be integers or digit strings. Where the split is
 * not reported, the doubt goes to the dearer price: unknown modalities and output tokens beyond the reported parts
 * count as video, never as text.
 *
 * `estimated` is true when any number came from `config('pipeline.character')` instead of the response.
 * `rawShape` lists the fields present in `usage` (empty when there was none).
 */
final readonly class VideoUsage
{
    /** Output tokens per second of video by resolution, when the config has none. */
    public const array DEFAULT_TOKENS_PER_SECOND = ['360p' => 1931, '720p' => 5792, '1080p' => 8688];

    public const int DEFAULT_INPUT_TOKENS = 100;

    public const int DEFAULT_TOKENS_PER_REFERENCE_IMAGE = 1120;

    /** Modalities priced as text; every other output modality is priced as video. */
    private const array TEXT_MODALITIES = ['text'];

    /**
     * @param  list<string>  $rawShape
     */
    public function __construct(
        public int $inputTokens,
        public int $videoOutputTokens,
        public int $textOutputTokens,
        public int $thoughtTokens,
        public bool $estimated,
        public array $rawShape = [],
    ) {}

    /**
     * Estimate before calling, or when the response has no `usage`: `duration × tokens per second(resolution)`
     * video tokens and the estimated input (prompt + each reference image); no text.
     */
    public static function estimate(int $durationSeconds, string $resolution, int $referenceImages): self
    {
        return new self(
            inputTokens: self::estimatedInputTokens($referenceImages),
            videoOutputTokens: self::videoTokensFor($durationSeconds, $resolution),
            textOutputTokens: 0,
            thoughtTokens: 0,
            estimated: true,
        );
    }

    /**
     * Usage of a response; null when it has no `usage` object.
     *
     * - video tokens: the non-text modalities of `output_tokens_by_modality` when present; else 0 when the response
     *   has no video; else `total_output_tokens` less the text modalities (less thinking when it is inside); else the
     *   estimate (estimated);
     * - text tokens: the text modality + `total_thought_tokens`;
     * - output tokens beyond the reported parts count as video;
     * - thinking counts once: separate from `total_output_tokens` unless the numbers prove it is inside;
     * - input: `total_input_tokens`, else the estimate (estimated).
     *
     * @param  int  $videos  video blocks in the response
     */
    public static function fromResponse(mixed $usage, int $durationSeconds, string $resolution, int $referenceImages, int $videos): ?self
    {
        if (! is_array($usage) || $usage === [] || array_is_list($usage)) {
            return null;
        }

        $shape = array_map(strval(...), array_keys($usage));
        $estimated = false;

        $input = self::tokens($usage['total_input_tokens'] ?? null);
        $output = self::tokens($usage['total_output_tokens'] ?? null);
        $thought = self::tokens($usage['total_thought_tokens'] ?? null);
        $total = self::tokens($usage['total_tokens'] ?? null);

        $byModality = [];
        foreach (is_array($usage['output_tokens_by_modality'] ?? null) ? $usage['output_tokens_by_modality'] : [] as $entry) {
            $modality = is_array($entry) && is_string($entry['modality'] ?? null) ? strtolower(trim($entry['modality'])) : '';
            $tokens = is_array($entry) ? self::tokens($entry['tokens'] ?? $entry['token_count'] ?? null) : null;

            if ($modality === '' || $tokens === null) {
                continue;
            }

            $shape[] = "output_tokens_by_modality[{$modality}]";
            $byModality[$modality] = ($byModality[$modality] ?? 0) + $tokens;
        }

        $thoughtTokens = $thought ?? 0;
        $textByModality = array_sum(array_intersect_key($byModality, array_flip(self::TEXT_MODALITIES)));
        $videoByModality = array_diff_key($byModality, array_flip(self::TEXT_MODALITIES));
        $outputPool = $output === null ? null : $output - (self::thoughtInsideOutput($input, $output, $thoughtTokens, $total, $byModality) ? $thoughtTokens : 0);

        if ($videoByModality !== []) {
            $video = array_sum($videoByModality);
        } elseif ($videos === 0) {
            $video = 0;
        } elseif ($outputPool !== null) {
            $video = max(0, $outputPool - $textByModality);
        } else {
            $video = self::videoTokensFor($durationSeconds, $resolution);
            $estimated = true;
        }

        if ($outputPool !== null && $outputPool > $video + $textByModality) {
            $video = $outputPool - $textByModality;
        }

        if ($input === null) {
            $input = self::estimatedInputTokens($referenceImages);
            $estimated = true;
        }

        return new self($input, $video, $textByModality + $thoughtTokens, $thoughtTokens, $estimated, array_values(array_unique($shape)));
    }

    /**
     * Video output tokens of `$seconds` at `$resolution` (`config('pipeline.character.omni_video_tokens_per_second')`,
     * else the documented values; an unknown resolution uses 1080p, the dearest one documented).
     */
    public static function videoTokensFor(int $seconds, string $resolution): int
    {
        $configured = config('pipeline.character.omni_video_tokens_per_second');
        $value = is_array($configured) ? ($configured[$resolution] ?? null) : null;
        $perSecond = is_int($value) && $value > 0 ? $value : (self::DEFAULT_TOKENS_PER_SECOND[$resolution] ?? self::DEFAULT_TOKENS_PER_SECOND['1080p']);

        return max(0, $seconds) * $perSecond;
    }

    /**
     * Whether these numbers came from a response's `usage` (possibly completed by estimates).
     */
    public function isFromResponse(): bool
    {
        return $this->rawShape !== [];
    }

    /**
     * Whether the response reported output tokens: a refusal with them was billed.
     */
    public function hasOutputTokens(): bool
    {
        return $this->videoOutputTokens + $this->textOutputTokens > 0;
    }

    /**
     * @return array{input_tokens: int, video_output_tokens: int, text_output_tokens: int, thought_tokens: int, estimated: bool, raw_shape: list<string>}
     */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'video_output_tokens' => $this->videoOutputTokens,
            'text_output_tokens' => $this->textOutputTokens,
            'thought_tokens' => $this->thoughtTokens,
            'estimated' => $this->estimated,
            'raw_shape' => $this->rawShape,
        ];
    }

    private static function estimatedInputTokens(int $referenceImages): int
    {
        return self::configuredInt('omni_estimated_input_tokens', self::DEFAULT_INPUT_TOKENS)
            + max(0, $referenceImages) * self::configuredInt('omni_estimated_tokens_per_reference_image', self::DEFAULT_TOKENS_PER_REFERENCE_IMAGE);
    }

    /**
     * Whether `total_output_tokens` already includes the thinking tokens. Separate by default (input + output +
     * thought = total); included only when the numbers prove it: `total_tokens` = input + output, or, without
     * `total_tokens`, the output equals exactly the modalities plus the thinking.
     *
     * @param  array<string, int>  $byModality
     */
    private static function thoughtInsideOutput(?int $input, int $output, int $thought, ?int $total, array $byModality): bool
    {
        if ($thought === 0 || $output < $thought) {
            return false;
        }

        if ($total !== null && $input !== null) {
            return $total === $input + $output;
        }

        return $byModality !== [] && $output === array_sum($byModality) + $thought;
    }

    /**
     * A non-negative token count: an int, an integral float or a digit string; null otherwise.
     */
    private static function tokens(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_float($value) && is_finite($value) && $value >= 0 && floor($value) === $value && $value <= PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private static function configuredInt(string $key, int $default): int
    {
        $value = config("pipeline.character.{$key}");

        return is_int($value) && $value >= 0 ? $value : $default;
    }
}
