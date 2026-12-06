<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

/**
 * Keeps a reference image of a character scene within what Gemini takes inline (T18f L7): an image of up to
 * `pipeline.visuals.max_reference_image_bytes` (default 7 MB) is sent as it is; a bigger one is sent as a JPEG with its
 * longest side at most {@see LONGEST_SIDE} px (quality {@see QUALITY}; transparency over white). The downscale is part
 * of the image's input hash ({@see ImagePrompt::inputHash()}) together with the original sha256, so a change in these
 * settings never reuses an image made with other ones.
 *
 * Request budget: when the references of one request add up to more than `pipeline.visuals.max_reference_total_bytes`
 * (default 12 MB) every one of them is downscaled the same way, not only the big ones (see
 * {@see ImageGeneration}); the budget is part of the hash too.
 */
final class ReferenceImageFitter
{
    public const int LONGEST_SIDE = 1536;

    public const int QUALITY = 90;

    public const int DEFAULT_MAX_BYTES = 7_340_032;

    public const int DEFAULT_MAX_TOTAL_BYTES = 12_582_912;

    /**
     * Largest size in bytes sent as it is.
     */
    public static function maxBytes(): int
    {
        $configured = config('pipeline.visuals.max_reference_image_bytes');

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : self::DEFAULT_MAX_BYTES;
    }

    /**
     * Largest sum in bytes of all the reference images of one request (Gemini takes about 20 MB inline per request).
     * Above it every reference is downscaled; if the downscaled sum is still above it the request is not sent.
     */
    public static function maxTotalBytes(): int
    {
        $configured = config('pipeline.visuals.max_reference_total_bytes');

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : self::DEFAULT_MAX_TOTAL_BYTES;
    }

    /**
     * The downscale parameters, for the input hash.
     *
     * @return array{max_bytes: int, max_total_bytes: int, longest_side: int, quality: int}
     */
    public static function parameters(): array
    {
        return [
            'max_bytes' => self::maxBytes(),
            'max_total_bytes' => self::maxTotalBytes(),
            'longest_side' => self::LONGEST_SIDE,
            'quality' => self::QUALITY,
        ];
    }

    /**
     * @param  bool  $always  downscale even an image within {@see maxBytes()} (the request is over the total budget)
     * @return array{bytes: string, mime: string}|null the image to send; null when an image that must be downscaled cannot be decoded
     */
    public static function fit(string $bytes, string $mime, bool $always = false): ?array
    {
        if (! $always && strlen($bytes) <= self::maxBytes()) {
            return ['bytes' => $bytes, 'mime' => $mime];
        }

        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);

        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1.0, self::LONGEST_SIDE / max($width, $height, 1));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($target === false) {
            return null;
        }

        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        $written = imagejpeg($target, null, self::QUALITY);
        $jpeg = (string) ob_get_clean();

        return $written && $jpeg !== '' ? ['bytes' => $jpeg, 'mime' => 'image/jpeg'] : null;
    }
}
