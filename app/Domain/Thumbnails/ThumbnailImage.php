<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use GdImage;

/**
 * A composed thumbnail as YouTube takes it (decision 99): a {@see WIDTH}×{@see HEIGHT} PNG snapshot (any other size is
 * an {@see InvalidThumbnail}), kept when it is at most {@see MAX_BYTES} (2 000 000 bytes, YouTube's thumbnail limit);
 * otherwise converted with GD to JPEG quality 90, then 80. Still above the limit → {@see ThumbnailTooLarge}.
 */
final readonly class ThumbnailImage
{
    public const int MAX_BYTES = 2_000_000;

    public const int WIDTH = 1280;

    public const int HEIGHT = 720;

    public const array JPEG_QUALITIES = [90, 80];

    public const string MIME_PNG = 'image/png';

    public const string MIME_JPEG = 'image/jpeg';

    private function __construct(
        public string $bytes,
        public string $mime,
        public int $width,
        public int $height,
    ) {}

    /**
     * @param  string  $png  the snapshot's bytes
     * @param  int  $maxBytes  the limit (YouTube's by default)
     *
     * @throws ThumbnailTooLarge when even the JPEG at the lowest quality is above the limit
     * @throws InvalidThumbnail when the snapshot is not a readable PNG, or not {@see WIDTH}×{@see HEIGHT}
     */
    public static function fit(string $png, int $maxBytes = self::MAX_BYTES): self
    {
        $info = $png === '' ? false : @getimagesizefromstring($png);

        if ($info === false || $info['mime'] !== self::MIME_PNG || $info[0] < 1 || $info[1] < 1) {
            throw new InvalidThumbnail('O renderer devolveu uma thumbnail que não é um PNG legível.');
        }

        if ($info[0] !== self::WIDTH || $info[1] !== self::HEIGHT) {
            throw new InvalidThumbnail(sprintf('Thumbnail com tamanho inesperado: %d×%d', $info[0], $info[1]));
        }

        if (strlen($png) <= $maxBytes) {
            return new self($png, self::MIME_PNG, $info[0], $info[1]);
        }

        $image = @imagecreatefromstring($png);
        if (! $image instanceof GdImage) {
            throw new InvalidThumbnail('O renderer devolveu uma thumbnail que não é um PNG legível.');
        }

        foreach (self::JPEG_QUALITIES as $quality) {
            $jpeg = self::jpeg($image, $quality);

            if ($jpeg !== null && strlen($jpeg) <= $maxBytes) {
                return new self($jpeg, self::MIME_JPEG, $info[0], $info[1]);
            }
        }

        throw new ThumbnailTooLarge('Thumbnail acima de 2 MB mesmo em JPEG qualidade 80: simplifique a arte (use «Refazer arte»).');
    }

    public function extension(): string
    {
        return $this->mime === self::MIME_JPEG ? 'jpg' : 'png';
    }

    private static function jpeg(GdImage $image, int $quality): ?string
    {
        ob_start();
        $written = imagejpeg($image, null, $quality);
        $bytes = (string) ob_get_clean();

        return $written && $bytes !== '' ? $bytes : null;
    }
}
