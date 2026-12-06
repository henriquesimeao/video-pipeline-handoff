<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Models\Channel;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The channel's brand as HyperFrames variables (T14c; shared by the scenes and the thumbnail, T15): the colours
 * (`style.colors.primary|background|text`, `#rrggbb`) and fonts (`style.fonts.heading|body`), `fade_color` (= the
 * background) and the logo (`style.logo`: a path on disk `local`, or `{disk, path}`), copied into a composition as
 * `media/logo.<ext>`. An invalid colour or font falls back to the template default; an unusable logo is an error.
 */
final class ChannelBrand
{
    /** Template defaults (renderer/templates/hyperframes/README.md). */
    public const array DEFAULT_COLORS = ['primary' => '#1e40af', 'background' => '#0f172a', 'text' => '#f8fafc'];

    public const string DEFAULT_FONT = 'Inter';

    public const array LOGO_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'svg'];

    private const string COLOR_PATTERN = '/^#[0-9a-f]{6}$/';

    private const string FONT_PATTERN = '/^[A-Za-z0-9 _-]{1,64}$/';

    /**
     * Channel colours, fonts and logo.
     *
     * @return array{variables: array<string, string>, media: array<string, array{disk: string, path: string, checksum: string}>}
     *
     * @throws ScenePlanException when `style.logo` is set but is not a readable image on a configured disk
     */
    public static function of(Channel $channel): array
    {
        $style = $channel->getAttribute('style');
        $style = is_array($style) ? $style : [];
        $colors = is_array($style['colors'] ?? null) ? $style['colors'] : [];
        $fonts = is_array($style['fonts'] ?? null) ? $style['fonts'] : [];

        $variables = [];
        foreach (self::DEFAULT_COLORS as $name => $default) {
            $value = is_string($colors[$name] ?? null) ? strtolower(trim($colors[$name])) : '';
            $variables['color_'.$name] = preg_match(self::COLOR_PATTERN, $value) === 1 ? $value : $default;
        }
        $variables['fade_color'] = $variables['color_background'];

        foreach (['heading', 'body'] as $name) {
            $value = is_string($fonts[$name] ?? null) ? trim($fonts[$name]) : '';
            $variables['font_'.$name] = preg_match(self::FONT_PATTERN, $value) === 1 ? $value : self::DEFAULT_FONT;
        }

        $media = [];
        $logo = self::logo($style['logo'] ?? null);
        if ($logo !== null) {
            [$target, $file] = $logo;
            $variables['logo'] = $target;
            $media[$target] = $file;
        }

        return ['variables' => $variables, 'media' => $media];
    }

    /**
     * `style.logo`: null/empty → no logo; a relative path on disk `local`, or `{disk?, path}`.
     *
     * @return array{0: string, 1: array{disk: string, path: string, checksum: string}}|null
     *
     * @throws ScenePlanException
     */
    private static function logo(mixed $logo): ?array
    {
        [$disk, $path] = match (true) {
            is_string($logo) => ['local', trim($logo)],
            is_array($logo) => [is_string($logo['disk'] ?? null) && $logo['disk'] !== '' ? $logo['disk'] : 'local', is_string($logo['path'] ?? null) ? trim($logo['path']) : ''],
            default => ['local', ''],
        };

        if ($path === '') {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (str_starts_with($path, '/') || str_contains($path, '\\') || in_array('..', explode('/', $path), true)
            || ! in_array($extension, self::LOGO_EXTENSIONS, true) || config("filesystems.disks.{$disk}") === null) {
            throw ScenePlanException::logo(sprintf('«%s» não é um arquivo de imagem válido (%s) num disco configurado.', $path, implode(', ', self::LOGO_EXTENSIONS)));
        }

        if (! self::exists($disk, $path)) {
            throw ScenePlanException::logo(sprintf('o arquivo «%s» não está no disco «%s».', $path, $disk));
        }

        $stream = Storage::disk($disk)->readStream($path);
        $checksum = null;
        if (is_resource($stream)) {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            $checksum = hash_final($context);
            fclose($stream);
        }

        if ($checksum === null) {
            throw ScenePlanException::logo(sprintf('o arquivo «%s» não pôde ser lido.', $path));
        }

        return ['media/logo.'.$extension, ['disk' => $disk, 'path' => $path, 'checksum' => $checksum]];
    }

    private static function exists(string $disk, string $path): bool
    {
        try {
            return Storage::disk($disk)->exists($path);
        } catch (Throwable) {
            return false;
        }
    }
}
