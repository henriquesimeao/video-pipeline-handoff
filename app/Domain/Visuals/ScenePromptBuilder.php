<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Enums\VideoKind;
use App\Models\Channel;

/**
 * Builds the image prompt of a script scene (decisions 72, 76, 77):
 * - `ai_image` and `ai_video` (an animated image in the MVP): the scene's `visual.prompt` + `style.visual.image_style`
 *   (default {@see DEFAULT_IMAGE_STYLE});
 * - `stock` (no stock library in the MVP): `"Photograph: {query}"` + `style.visual.photo_style`
 *   (default {@see DEFAULT_PHOTO_STYLE});
 * - `template`, `character` or anything else: null (no image).
 *
 * Final text: `"<base>. Style: <style>. no text, no letters, no logos, no watermark"`. Whitespace and control
 * characters are collapsed; a channel style longer than {@see MAX_STYLE_LENGTH} characters is cut. The aspect ratio
 * follows the video kind: long 16:9, short 9:16. Model and size come from `config('pipeline.visuals')`.
 */
final class ScenePromptBuilder
{
    public const string DEFAULT_IMAGE_STYLE = 'clean editorial illustration, soft light';

    public const string DEFAULT_PHOTO_STYLE = 'realistic documentary photograph';

    public const string SUFFIX = 'no text, no letters, no logos, no watermark';

    public const string DEFAULT_SIZE = '1K';

    public const int MAX_STYLE_LENGTH = 500;

    /** Scene `visual.type` values that get an image. */
    public const array IMAGE_TYPES = ['ai_image', 'ai_video', 'stock'];

    /**
     * @param  array<array-key, mixed>  $scene  one entry of the payload's `scenes[]`
     */
    public static function for(array $scene, Channel $channel, VideoKind $kind = VideoKind::Long): ?ImagePrompt
    {
        if (! self::needsImage($scene)) {
            return null;
        }

        /** @var array{scene_id: string, visual: array{type: string, prompt?: mixed, query?: mixed}} $scene */
        $sceneId = $scene['scene_id'];
        $visual = $scene['visual'];
        $type = $visual['type'];

        $base = self::clean($type === 'stock' ? ($visual['query'] ?? null) : ($visual['prompt'] ?? null));
        if ($base === '') {
            return null;
        }

        $style = $type === 'stock'
            ? self::channelStyle($channel, 'photo_style', self::DEFAULT_PHOTO_STYLE)
            : self::channelStyle($channel, 'image_style', self::DEFAULT_IMAGE_STYLE);

        $subject = $type === 'stock' ? 'Photograph: '.$base : $base;
        $text = rtrim($subject, ' .').'. Style: '.rtrim($style, ' .').'. '.self::SUFFIX;

        return new ImagePrompt(
            sceneId: $sceneId,
            sourceType: $type,
            basePrompt: $base,
            text: $text,
            aspectRatio: self::aspectRatio($kind),
            size: self::size(),
            model: self::model(),
            channelId: (string) $channel->getKey(),
        );
    }

    /**
     * Whether the scene's `visual.type` asks for an image (`ai_image`, `ai_video`, `stock`), whatever its prompt.
     * {@see for()} still returns null for such a scene when its `prompt`/`query` is empty.
     *
     * @param  array<array-key, mixed>  $scene
     */
    public static function needsImage(array $scene): bool
    {
        $sceneId = $scene['scene_id'] ?? null;
        $visual = $scene['visual'] ?? null;

        return is_string($sceneId) && $sceneId !== ''
            && is_array($visual)
            && in_array($visual['type'] ?? null, self::IMAGE_TYPES, true);
    }

    public static function aspectRatio(VideoKind $kind): string
    {
        return $kind === VideoKind::Short ? '9:16' : '16:9';
    }

    public static function size(): string
    {
        $size = config('pipeline.visuals.image_size');

        return is_string($size) && in_array($size, GeminiImageClient::SIZES, true) ? $size : self::DEFAULT_SIZE;
    }

    public static function model(): string
    {
        $model = config('pipeline.visuals.model');

        return is_string($model) && $model !== '' ? $model : GeminiImageClient::DEFAULT_MODEL;
    }

    private static function channelStyle(Channel $channel, string $key, string $default): string
    {
        $style = $channel->getAttribute('style');
        $visual = is_array($style) ? ($style['visual'] ?? null) : null;
        $value = self::clean(is_array($visual) ? ($visual[$key] ?? null) : null);

        return $value === '' ? $default : mb_substr($value, 0, self::MAX_STYLE_LENGTH);
    }

    private static function clean(mixed $text): string
    {
        if (! is_string($text)) {
            return '';
        }

        return trim((string) preg_replace('/[\s\p{Cc}\p{Cf}]+/u', ' ', $text));
    }
}
