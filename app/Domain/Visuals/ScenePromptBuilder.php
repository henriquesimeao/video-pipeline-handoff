<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeminiImageClient;
use App\Enums\VideoKind;
use App\Models\Channel;

/**
 * Builds the image prompt of a script scene (decisions 72, 76, 77, 89):
 * - `ai_image` and `ai_video` (an animated image in the MVP): the scene's `visual.prompt` + `style.visual.image_style`
 *   (default {@see DEFAULT_IMAGE_STYLE});
 * - `stock` (no stock library in the MVP): `"Photograph: {query}"` + `style.visual.photo_style`
 *   (default {@see DEFAULT_PHOTO_STYLE});
 * - `template` with template `labeled_diagram` (decision 89): a technical illustration without text, from
 *   `visual.params.diagram` and `highlight` (humanised, {@see humanise()}) and the script's topic, + the channel's
 *   `image_style` — see {@see diagram()}; the template writes the title and the highlight over it;
 * - other templates, `character` or anything else: null (no image).
 *
 * Final text: `"<base>. Style: <style>. no text, no letters, no logos, no watermark"` (diagrams:
 * `"<diagram sentence>, no text, no letters, no labels, no logos, no watermark. Style: <style>"`). Whitespace and
 * control characters are collapsed; a channel style longer than {@see MAX_STYLE_LENGTH} characters is cut. The aspect
 * ratio follows the video kind: long 16:9, short 9:16. Model and size come from `config('pipeline.visuals')`.
 */
final class ScenePromptBuilder
{
    public const string DEFAULT_IMAGE_STYLE = 'clean editorial illustration, soft light';

    public const string DEFAULT_PHOTO_STYLE = 'realistic documentary photograph';

    public const string SUFFIX = 'no text, no letters, no logos, no watermark';

    public const string DIAGRAM_SUFFIX = 'no text, no letters, no labels, no logos, no watermark';

    public const string DEFAULT_SIZE = '1K';

    public const int MAX_STYLE_LENGTH = 500;

    /** Scene `visual.type` values that get an image. */
    public const array IMAGE_TYPES = ['ai_image', 'ai_video', 'stock'];

    /** Template whose scenes get an AI illustration (decision 89). */
    public const string DIAGRAM_TEMPLATE = 'labeled_diagram';

    /**
     * @param  array<array-key, mixed>  $scene  one entry of the payload's `scenes[]`
     * @param  string|null  $topic  what the video is about (payload `topic.theme`, else its title); used by diagrams
     */
    public static function for(array $scene, Channel $channel, VideoKind $kind = VideoKind::Long, ?string $topic = null): ?ImagePrompt
    {
        if (! self::needsImage($scene)) {
            return null;
        }

        /** @var array{scene_id: string, visual: array{type: string, prompt?: mixed, query?: mixed, params?: mixed}} $scene */
        $sceneId = $scene['scene_id'];
        $visual = $scene['visual'];
        $type = $visual['type'];

        if ($type === 'template') {
            return self::diagram($sceneId, $visual, $channel, $kind, $topic);
        }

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
     * Whether the scene asks for an image, whatever its prompt: `visual.type` `ai_image`, `ai_video` or `stock`, or a
     * `template` scene of template `labeled_diagram` (decision 89). {@see for()} still returns null for such a scene
     * when its `prompt`/`query` (or the diagram's `params.diagram`) is empty.
     *
     * @param  array<array-key, mixed>  $scene
     */
    public static function needsImage(array $scene): bool
    {
        $sceneId = $scene['scene_id'] ?? null;
        $visual = $scene['visual'] ?? null;

        if (! is_string($sceneId) || $sceneId === '' || ! is_array($visual)) {
            return false;
        }

        $type = $visual['type'] ?? null;

        return in_array($type, self::IMAGE_TYPES, true)
            || ($type === 'template' && ($visual['template'] ?? null) === self::DIAGRAM_TEMPLATE);
    }

    /**
     * `snake_case` key → words with a capital first letter (`safety_brake` → `Safety brake`); `''` for a non-string.
     */
    public static function humanise(mixed $key): string
    {
        $words = self::clean(is_string($key) ? str_replace('_', ' ', $key) : null);

        return $words === '' ? '' : mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);
    }

    /**
     * Prompt of a `labeled_diagram` scene (decision 89): «Technical cutaway illustration of {diagram} for an explainer
     * video about {topic}, clearly showing the {highlight}, clean editorial style, soft light, no text, …» + the
     * channel's `image_style`. Null when `params.diagram` is empty. `sourceType` is `template`.
     *
     * @param  array<array-key, mixed>  $visual
     */
    private static function diagram(string $sceneId, array $visual, Channel $channel, VideoKind $kind, ?string $topic): ?ImagePrompt
    {
        $params = is_array($visual['params'] ?? null) ? $visual['params'] : [];
        $diagram = self::humanise($params['diagram'] ?? null);

        if ($diagram === '') {
            return null;
        }

        $highlight = self::humanise($params['highlight'] ?? null);
        $topic = self::clean($topic);

        $sentence = 'Technical cutaway illustration of '.$diagram
            .($topic === '' ? '' : ' for an explainer video about '.rtrim($topic, ' .'))
            .($highlight === '' ? '' : ', clearly showing the '.$highlight)
            .', clean editorial style, soft light, '.self::DIAGRAM_SUFFIX;
        $style = self::channelStyle($channel, 'image_style', self::DEFAULT_IMAGE_STYLE);

        return new ImagePrompt(
            sceneId: $sceneId,
            sourceType: 'template',
            basePrompt: $diagram,
            text: $sentence.'. Style: '.rtrim($style, ' .'),
            aspectRatio: self::aspectRatio($kind),
            size: self::size(),
            model: self::model(),
            channelId: (string) $channel->getKey(),
        );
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

    /**
     * The channel's `style.visual.image_style` (cleaned, at most {@see MAX_STYLE_LENGTH} characters), else
     * {@see DEFAULT_IMAGE_STYLE}. Also used by the thumbnail art (T15).
     */
    public static function imageStyle(Channel $channel): string
    {
        return self::channelStyle($channel, 'image_style', self::DEFAULT_IMAGE_STYLE);
    }

    private static function channelStyle(Channel $channel, string $key, string $default): string
    {
        $style = $channel->getAttribute('style');
        $visual = is_array($style) ? ($style['visual'] ?? null) : null;
        $value = self::clean(is_array($visual) ? ($visual[$key] ?? null) : null);

        return $value === '' ? $default : mb_substr($value, 0, self::MAX_STYLE_LENGTH);
    }

    /**
     * One line of prompt text: whitespace and control/format characters collapsed to single spaces, trimmed; `''` for
     * a non-string.
     */
    public static function clean(mixed $text): string
    {
        if (! is_string($text)) {
            return '';
        }

        return trim((string) preg_replace('/[\s\p{Cc}\p{Cf}]+/u', ' ', $text));
    }
}
