<?php

declare(strict_types=1);

namespace App\Domain\Visuals\Gemini;

/**
 * Tokens billed for one Gemini image call (decision 88), split by price: input, image output and text output
 * (text and thinking together, priced the same). `thoughtTokens` is the part of `textOutputTokens` that was thinking.
 *
 * Parsed defensively from the response's `usage` ({@see fromResponse()}), whose shape is only partly documented:
 * `total_input_tokens`, `total_output_tokens`, `output_tokens_by_modality` (`[{modality, tokens}]`),
 * `total_thought_tokens`, `total_cached_tokens`, `total_tokens`. Token counts may be integers or digit strings
 * (protobuf JSON writes int64 as strings).
 *
 * `estimated` is true when any number came from `config('pipeline.visuals')` instead of the response (no `usage`,
 * or a part missing from it). `rawShape` lists the fields present in `usage` (empty when there was none), for the
 * spike and the asset meta.
 */
final readonly class GeminiUsage
{
    /** Output tokens of one image per size, when the config has none (decision 88). */
    public const array DEFAULT_IMAGE_TOKENS = ['1K' => 1120, '2K' => 1680, '4K' => 3780];

    public const int DEFAULT_THOUGHT_TOKENS = 900;

    public const int DEFAULT_INPUT_TOKENS = 100;

    /** Input tokens of one reference image sent with the prompt (decision 104), when the config has none. */
    public const int DEFAULT_INPUT_IMAGE_TOKENS = 1120;

    /**
     * @param  list<string>  $rawShape
     */
    public function __construct(
        public int $inputTokens,
        public int $imageOutputTokens,
        public int $textOutputTokens,
        public int $thoughtTokens,
        public bool $estimated,
        public array $rawShape = [],
    ) {}

    /**
     * Estimate of one image of `$size` before calling, or when the response has no `usage`: the configured image
     * tokens of the size, the estimated thinking tokens (all of the text output) and the estimated input tokens, plus
     * `estimated_input_image_tokens` per reference image sent with the prompt (`$inputImages`, decision 104).
     */
    public static function estimate(string $size, int $inputImages = 0): self
    {
        $thought = self::configuredInt('estimated_thought_tokens', self::DEFAULT_THOUGHT_TOKENS);

        return new self(
            inputTokens: self::configuredInt('estimated_input_tokens', self::DEFAULT_INPUT_TOKENS)
                + max(0, $inputImages) * self::configuredInt('estimated_input_image_tokens', self::DEFAULT_INPUT_IMAGE_TOKENS),
            imageOutputTokens: self::imageTokensFor($size),
            textOutputTokens: $thought,
            thoughtTokens: $thought,
            estimated: true,
        );
    }

    /**
     * Usage of a response; null when it has no `usage` object (the caller decides: estimate it, or record nothing
     * for a refusal).
     *
     * - image tokens: `output_tokens_by_modality[image]` when present; otherwise 0 when the response has no image;
     *   `total_output_tokens` (less thinking, when thinking is inside it) when the response has exactly one image
     *   and no text; otherwise the configured tokens of `$size` (estimated);
     * - text tokens: every non-image modality + `total_thought_tokens`, plus whatever `total_output_tokens` has
     *   beyond image + modalities (never lose tokens);
     * - thinking counts once: separate from `total_output_tokens` unless the numbers prove it is inside
     *   ({@see thoughtInsideOutput()});
     * - input: `total_input_tokens`, else the configured estimate (estimated);
     * - a response with an image but no output numbers at all gets the estimated thinking tokens (estimated).
     *
     * @param  int  $images  image blocks in the response
     * @param  bool  $hasText  whether the response has a text block
     */
    public static function fromResponse(mixed $usage, string $size, int $images, bool $hasText): ?self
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
        $textByModality = array_sum(array_diff_key($byModality, ['image' => true]));
        $outputPool = $output === null ? null : $output - (self::thoughtInsideOutput($input, $output, $thoughtTokens, $total, $byModality) ? $thoughtTokens : 0);

        if (array_key_exists('image', $byModality)) {
            $image = $byModality['image'];
        } elseif ($images === 0) {
            $image = 0;
        } elseif ($images === 1 && ! $hasText && $outputPool !== null) {
            $image = max(0, $outputPool - $textByModality);
        } else {
            $image = self::imageTokensFor($size);
            $estimated = true;
        }

        $text = $textByModality + $thoughtTokens;
        if ($outputPool !== null && $outputPool > $image + $textByModality) {
            $text += $outputPool - $image - $textByModality;
        }

        if ($images > 0 && $output === null && $byModality === [] && $thought === null) {
            $thoughtTokens = self::configuredInt('estimated_thought_tokens', self::DEFAULT_THOUGHT_TOKENS);
            $text = $thoughtTokens;
            $estimated = true;
        }

        if ($input === null) {
            $input = self::configuredInt('estimated_input_tokens', self::DEFAULT_INPUT_TOKENS);
            $estimated = true;
        }

        return new self($input, $image, $text, $thoughtTokens, $estimated, array_values(array_unique($shape)));
    }

    /**
     * Rebuilds the usage stored in an asset's meta ({@see toArray()}); null when it is not there or not readable.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        $input = self::tokens($data['input_tokens'] ?? null);
        $image = self::tokens($data['image_output_tokens'] ?? null);
        $text = self::tokens($data['text_output_tokens'] ?? null);
        $thought = self::tokens($data['thought_tokens'] ?? null);

        if ($input === null || $image === null || $text === null || $thought === null) {
            return null;
        }

        $shape = is_array($data['raw_shape'] ?? null) ? array_values(array_filter($data['raw_shape'], is_string(...))) : [];

        return new self($input, $image, $text, $thought, ($data['estimated'] ?? true) !== false, $shape);
    }

    /**
     * Output tokens of one image of `$size` (`config('pipeline.visuals.image_tokens')`, else the documented value).
     */
    public static function imageTokensFor(string $size): int
    {
        $configured = config('pipeline.visuals.image_tokens');
        $value = is_array($configured) ? ($configured[$size] ?? null) : null;

        if (is_int($value) && $value > 0) {
            return $value;
        }

        return self::DEFAULT_IMAGE_TOKENS[$size] ?? self::DEFAULT_IMAGE_TOKENS['1K'];
    }

    /**
     * Whether these numbers came from a response's `usage` (possibly completed by estimates), not only from config.
     */
    public function isFromResponse(): bool
    {
        return $this->rawShape !== [];
    }

    /**
     * Whether the response reported output tokens (image, text or thinking): a refusal with them was billed.
     */
    public function hasOutputTokens(): bool
    {
        return $this->imageOutputTokens + $this->textOutputTokens > 0;
    }

    /**
     * @return array{input_tokens: int, image_output_tokens: int, text_output_tokens: int, thought_tokens: int, estimated: bool, raw_shape: list<string>}
     */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'image_output_tokens' => $this->imageOutputTokens,
            'text_output_tokens' => $this->textOutputTokens,
            'thought_tokens' => $this->thoughtTokens,
            'estimated' => $this->estimated,
            'raw_shape' => $this->rawShape,
        ];
    }

    /**
     * Whether `total_output_tokens` already includes the thinking tokens. Separate by default (the API example:
     * input + output + thought = total); included only when the numbers prove it: `total_tokens` = input + output
     * (and not input + output + thought), or, without `total_tokens`, the output equals exactly the modalities plus
     * the thinking.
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
        $value = config("pipeline.visuals.{$key}");

        return is_int($value) && $value >= 0 ? $value : $default;
    }
}
