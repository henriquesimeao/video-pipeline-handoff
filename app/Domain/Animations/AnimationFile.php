<?php

declare(strict_types=1);

namespace App\Domain\Animations;

use App\Enums\AnimationFormat;
use ZipArchive;

/**
 * A Lottie animation read from a file (decision 107): plain Lottie JSON (`.json`) or dotLottie (`.lottie`, a zip with
 * `manifest.json` and one animation). The format comes from the content (a zip starts with `PK\x03\x04`), not from
 * the file name.
 *
 * Both dotLottie layouts are read: v1 (`manifest.json`, `animations/<id>.json`, images in `images/`) and v2
 * (`manifest.json`, `a/<id>.json`, images in `i/`). A dotLottie holds exactly one animation.
 *
 * What is read from the animation JSON: `fr` (frame rate, > 0 and at most {@see MAX_FPS}), `ip` and `op` (first and
 * last frame, `op > ip`), `w` and `h` (> 0) and `layers` (a list). `frames` = `op − ip`, rounded to a whole number, at
 * least 1 and at most {@see MAX_FRAMES}; `fps` is `fr` rounded to 3 decimals (the column's precision).
 *
 * Refused, with a pt_BR {@see AnimationFileException}:
 * - a file over {@see MAX_BYTES} (5 MB), and the animation JSON inside a dotLottie over the same 5 MB;
 * - a dotLottie with more than {@see MAX_ENTRIES} entries, more than {@see MAX_UNCOMPRESSED_BYTES} (20 MB)
 *   uncompressed, an entry path with `..`, an absolute path or a backslash, no `manifest.json`, no animation, or
 *   more than one animation (manifest entries or animation files);
 *   the entries are never extracted and the declared sizes are not trusted (every read is bounded);
 * - external assets: an `assets[].p` that is not an embedded `data:` URI (or whose `e` flag says it is not embedded),
 *   so the animation never needs a file or a URL at render time. The exception is a dotLottie asset flagged `e: 0`
 *   whose `p` names an image entry that is in the zip, under the image folder of its layout: it travels inside the
 *   file, so it is self-contained;
 * - remote fonts: a `fonts.list[]` entry with a `fPath` or an `fOrigin` other than `n`;
 * - expressions: any `"x"` key holding a string (the player would run JavaScript).
 *
 * Duplicate keys in the JSON are not detected: `json_decode` keeps the last one. Accepted risk (single owner,
 * decision 65): the file is the owner's own upload and the checks above read the same decoded value the planner does.
 *
 * Reads nothing outside the file it is given and writes nothing.
 */
final readonly class AnimationFile
{
    /** Largest file of the library. */
    public const int MAX_BYTES = 5_242_880;

    /** Largest dotLottie, summed over its entries once uncompressed. */
    public const int MAX_UNCOMPRESSED_BYTES = 20_971_520;

    public const int MAX_ENTRIES = 50;

    public const int MAX_FRAMES = 36_000;

    public const int MAX_FPS = 240;

    public const int MAX_DIMENSION = 100_000;

    private const int MANIFEST_MAX_BYTES = 1_048_576;

    /** dotLottie v2: animations in `a/`, images in `i/`. */
    private const string V2_ANIMATIONS = 'a/';

    private const string V2_IMAGES = 'i/';

    /** dotLottie v1: animations in `animations/`, images in `images/`. */
    private const string V1_IMAGES = 'images/';

    private const string ZIP_SIGNATURE = "PK\x03\x04";

    /**
     * @param  string  $contents  the bytes of the file, as checked (store these, not the upload again)
     */
    public function __construct(
        public AnimationFormat $format,
        public int $frames,
        public float $fps,
        public int $width,
        public int $height,
        public int $bytes,
        public string $sha256,
        public string $contents,
    ) {}

    /**
     * @throws AnimationFileException
     */
    public static function read(string $path): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw AnimationFileException::unreadable();
        }

        $size = filesize($path);
        if ($size === false) {
            throw AnimationFileException::unreadable();
        }

        if ($size > self::MAX_BYTES) {
            throw AnimationFileException::tooBig($size, self::MAX_BYTES);
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw AnimationFileException::unreadable();
        }

        if ($contents === '') {
            throw AnimationFileException::notLottie('o arquivo está vazio');
        }

        $images = null;

        if (str_starts_with($contents, self::ZIP_SIGNATURE)) {
            $format = AnimationFormat::Lottie;
            [$json, $images] = self::animationOf($path);
        } else {
            $format = AnimationFormat::Json;
            // A UTF-8 BOM (some editors) is not part of the JSON.
            $json = str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;
        }

        $animation = self::decode($json);
        [$frames, $fps, $width, $height] = self::properties($animation);

        self::assertSelfContained($animation, $images);

        return new self($format, $frames, $fps, $width, $height, strlen($contents), hash('sha256', $contents), $contents);
    }

    /**
     * The animation JSON inside a dotLottie and the image entries that travel with it: the one animation of the
     * zip (v1 `animations/<id>.json`, v2 `a/<id>.json`; more than one is refused), and the entries under the image
     * folder of that layout (v1 `images/`, v2 `i/`).
     *
     * @return array{0: string, 1: array{prefix: string, entries: array<string, true>}}
     *
     * @throws AnimationFileException
     */
    private static function animationOf(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw AnimationFileException::badArchive('o arquivo não é um zip legível');
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw AnimationFileException::badArchive(sprintf('tem %d entradas; o máximo é %d', $zip->numFiles, self::MAX_ENTRIES));
            }

            $names = [];
            $total = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw AnimationFileException::badArchive('uma entrada não pôde ser lida');
                }

                $name = $stat['name'];
                if (! self::isSafeEntryName($name)) {
                    throw AnimationFileException::badArchive(sprintf('o caminho «%s» não é permitido', self::printable($name)));
                }

                $total += $stat['size'];
                if ($total > self::MAX_UNCOMPRESSED_BYTES) {
                    throw AnimationFileException::badArchive(sprintf(
                        'o conteúdo descompactado passa de %d MB',
                        intdiv(self::MAX_UNCOMPRESSED_BYTES, 1_048_576),
                    ));
                }

                $names[$index] = $name;
            }

            $manifestIndex = array_search('manifest.json', $names, true);
            if ($manifestIndex === false) {
                throw AnimationFileException::badArchive('falta o manifest.json');
            }

            $manifest = json_decode(self::entry($zip, (int) $manifestIndex, self::MANIFEST_MAX_BYTES), true);
            if (! is_array($manifest)) {
                throw AnimationFileException::badArchive('o manifest.json não é um JSON válido');
            }

            $animationIndex = self::animationIndex($manifest, $names);
            $name = $names[$animationIndex];
            $images = str_starts_with($name, self::V2_ANIMATIONS) ? self::V2_IMAGES : self::V1_IMAGES;

            $entries = [];
            foreach ($names as $entryName) {
                if (str_starts_with($entryName, $images) && ! str_ends_with($entryName, '/')) {
                    $entries[$entryName] = true;
                }
            }

            // The animation JSON is held to the same 5 MB as a plain `.json` (the zip may be much bigger).
            return [self::entry($zip, $animationIndex, self::MAX_BYTES), ['prefix' => $images, 'entries' => $entries]];
        } finally {
            $zip->close();
        }
    }

    /**
     * Index of the zip's only animation: the first of the manifest when it exists, else the only `animations/*.json`
     * (v1) or `a/*.json` (v2). Refuses a dotLottie that holds more than one animation, or none.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<int, string>  $names  entry index → name
     *
     * @throws AnimationFileException
     */
    private static function animationIndex(array $manifest, array $names): int
    {
        $animations = $manifest['animations'] ?? null;

        if (is_array($animations) && count($animations) > 1) {
            throw AnimationFileException::badArchive('o manifest lista mais de uma animação; envie um dotLottie com uma só animação');
        }

        $files = [];
        foreach ($names as $index => $name) {
            if (preg_match('#^(?:animations|a)/[^/]+\.json$#', $name) === 1) {
                $files[$index] = $name;
            }
        }

        if (count($files) > 1) {
            throw AnimationFileException::badArchive(sprintf('o arquivo tem %d animações; envie um dotLottie com uma só animação', count($files)));
        }

        if ($files === []) {
            throw AnimationFileException::badArchive('não há nenhuma animação em animations/ (v1) nem em a/ (v2)');
        }

        return array_key_first($files);
    }

    /**
     * An entry's bytes, read at most `$limit` bytes (the declared size of a zip entry is not trusted).
     *
     * @throws AnimationFileException
     */
    private static function entry(ZipArchive $zip, int $index, int $limit): string
    {
        $bytes = $zip->getFromIndex($index, $limit + 1);

        if ($bytes === false) {
            throw AnimationFileException::badArchive('uma entrada não pôde ser descompactada');
        }

        if (strlen($bytes) > $limit) {
            throw AnimationFileException::badArchive(sprintf('uma entrada passa de %d MB descompactada', max(1, intdiv($limit, 1_048_576))));
        }

        return $bytes;
    }

    private static function isSafeEntryName(string $name): bool
    {
        return $name !== ''
            && ! str_contains($name, "\0")
            && ! str_contains($name, '\\')
            && ! str_starts_with($name, '/')
            && preg_match('#^[A-Za-z]:#', $name) !== 1
            && preg_match('#(^|/)\.\.(/|$)#', $name) !== 1;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws AnimationFileException
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true);

        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw AnimationFileException::notLottie('o conteúdo não é um objeto JSON');
        }

        return $data;
    }

    /**
     * `frames`, `fps`, `width` and `height` from `fr`, `ip`, `op`, `w`, `h` and `layers`.
     *
     * @param  array<array-key, mixed>  $animation
     * @return array{0: int, 1: float, 2: int, 3: int}
     *
     * @throws AnimationFileException
     */
    private static function properties(array $animation): array
    {
        $fr = self::number($animation['fr'] ?? null);
        $ip = self::number($animation['ip'] ?? null);
        $op = self::number($animation['op'] ?? null);
        $width = self::number($animation['w'] ?? null);
        $height = self::number($animation['h'] ?? null);

        if ($fr === null || $fr <= 0 || $fr > self::MAX_FPS) {
            throw AnimationFileException::notLottie(sprintf('«fr» (quadros por segundo) deve ser um número entre 0 e %d', self::MAX_FPS));
        }

        if ($ip === null || $op === null || $op <= $ip) {
            throw AnimationFileException::notLottie('«ip» e «op» (primeiro e último quadro) devem ser números, com «op» maior que «ip»');
        }

        $frames = (int) round($op - $ip);
        if ($frames < 1 || $frames > self::MAX_FRAMES) {
            throw AnimationFileException::notLottie(sprintf('a animação tem %s quadros; o permitido é de 1 a %s', number_format($op - $ip, 0, ',', '.'), number_format(self::MAX_FRAMES, 0, ',', '.')));
        }

        if ($width === null || $height === null || $width <= 0 || $height <= 0 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw AnimationFileException::notLottie('«w» e «h» (largura e altura) devem ser números positivos');
        }

        if (! is_array($animation['layers'] ?? null) || ($animation['layers'] !== [] && ! array_is_list($animation['layers']))) {
            throw AnimationFileException::notLottie('falta a lista «layers»');
        }

        return [$frames, round($fr, 3), (int) round($width), (int) round($height)];
    }

    /**
     * External assets, remote fonts and expressions are refused (the animation must play from this file alone,
     * without script).
     *
     * @param  array<array-key, mixed>  $animation
     * @param  array{prefix: string, entries: array<string, true>}|null  $images  the image entries of a dotLottie
     *
     * @throws AnimationFileException
     */
    private static function assertSelfContained(array $animation, ?array $images): void
    {
        $assets = $animation['assets'] ?? [];

        foreach (is_array($assets) ? $assets : [] as $asset) {
            if (! is_array($asset)) {
                continue;
            }

            $source = $asset['p'] ?? null;
            if (! is_string($source) || $source === '') {
                continue;
            }

            $embedded = str_starts_with($source, 'data:') && (! array_key_exists('e', $asset) || (int) $asset['e'] === 1);
            if ($embedded || self::isImageInsideArchive($asset, $source, $images)) {
                continue;
            }

            throw AnimationFileException::unsupported(sprintf(
                'o recurso «%s» é um arquivo externo; só imagens embutidas (data URI) ou que estejam dentro do próprio dotLottie são aceitas',
                self::printable(is_string($asset['id'] ?? null) ? $asset['id'] : mb_strimwidth($source, 0, 40, '…')),
            ));
        }

        $fonts = is_array($animation['fonts'] ?? null) ? ($animation['fonts']['list'] ?? []) : [];

        foreach (is_array($fonts) ? $fonts : [] as $font) {
            if (! is_array($font)) {
                continue;
            }

            $path = $font['fPath'] ?? null;
            $origin = $font['fOrigin'] ?? null;

            if ((is_string($path) && $path !== '') || ($origin !== null && $origin !== 'n')) {
                throw AnimationFileException::unsupported(sprintf(
                    'a fonte «%s» é carregada de fora do arquivo; use uma fonte local ou converta o texto em formas',
                    self::printable(is_string($font['fName'] ?? null) ? $font['fName'] : 'sem nome'),
                ));
            }
        }

        // Iterative walk: a Lottie of 5 MB may be deeply nested.
        $pending = [$animation];

        while ($pending !== []) {
            $node = array_pop($pending);

            foreach ($node as $key => $value) {
                if ($key === 'x' && is_string($value)) {
                    throw AnimationFileException::unsupported('contém expressões (JavaScript); exporte a animação sem expressões');
                }

                if (is_array($value)) {
                    $pending[] = $value;
                }
            }
        }
    }

    /**
     * An asset flagged `e: 0` whose `p` is an image that is in the dotLottie, under its image folder.
     *
     * @param  array<array-key, mixed>  $asset
     * @param  array{prefix: string, entries: array<string, true>}|null  $images
     */
    private static function isImageInsideArchive(array $asset, string $source, ?array $images): bool
    {
        if ($images === null || ! array_key_exists('e', $asset) || $asset['e'] !== 0) {
            return false;
        }

        $name = $images['prefix'].$source;

        return self::isSafeEntryName($name)
            && ! str_ends_with($name, '/')
            && isset($images['entries'][$name]);
    }

    private static function number(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) ? (float) $value : null;
    }

    private static function printable(string $text): string
    {
        return mb_strimwidth((string) preg_replace('/\p{C}/u', '?', $text), 0, 80, '…');
    }
}
