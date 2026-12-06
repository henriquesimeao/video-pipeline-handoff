<?php

declare(strict_types=1);

use App\Domain\Animations\AnimationFile;
use App\Domain\Animations\AnimationFileException;
use App\Enums\AnimationFormat;
use Tests\Support\AnimationFakes;

/**
 * The message of the exception `AnimationFile::read()` throws for the file.
 */
function animationRefusal(string $path): string
{
    try {
        AnimationFile::read($path);
    } catch (AnimationFileException $exception) {
        return $exception->getMessage();
    }

    throw new RuntimeException('The file was accepted.');
}

describe('Lottie JSON', function (): void {
    it('reads the frames, frame rate, canvas size and checksum', function (): void {
        $json = AnimationFakes::json(['fr' => 24, 'ip' => 10, 'op' => 58, 'w' => 800, 'h' => 600]);

        $file = AnimationFile::read(AnimationFakes::file($json));

        expect($file->format)->toBe(AnimationFormat::Json)
            ->and($file->frames)->toBe(48)
            ->and($file->fps)->toBe(24.0)
            ->and($file->width)->toBe(800)
            ->and($file->height)->toBe(600)
            ->and($file->bytes)->toBe(strlen($json))
            ->and($file->sha256)->toBe(hash('sha256', $json))
            ->and($file->contents)->toBe($json);
    });

    it('keeps the frame rate to 3 decimals and rounds a fractional length', function (): void {
        $file = AnimationFile::read(AnimationFakes::file(AnimationFakes::json(['fr' => 29.97002997, 'ip' => 0, 'op' => 59.9999])));

        expect($file->fps)->toBe(29.97)
            ->and($file->frames)->toBe(60);
    });

    it('ignores a UTF-8 byte order mark', function (): void {
        $file = AnimationFile::read(AnimationFakes::file("\xEF\xBB\xBF".AnimationFakes::json()));

        expect($file->frames)->toBe(60);
    });

    it('accepts embedded images and keyframe handles with numeric x', function (): void {
        $json = AnimationFakes::json([
            'assets' => [
                ['id' => 'image_0', 'w' => 4, 'h' => 4, 'u' => '', 'p' => 'data:image/png;base64,AAAA', 'e' => 1],
                ['id' => 'image_1', 'w' => 4, 'h' => 4, 'p' => 'data:image/png;base64,BBBB'],
                ['id' => 'comp_0', 'layers' => []],
            ],
            'layers' => [['ty' => 4, 'ks' => ['p' => ['a' => 1, 'k' => [['i' => ['x' => [0.5], 'y' => [1]], 'o' => ['x' => 0.1, 'y' => 0]]]]]]],
        ]);

        expect(AnimationFile::read(AnimationFakes::file($json))->frames)->toBe(60);
    });

    it('accepts the largest file the library takes', function (): void {
        $padding = str_repeat('a', AnimationFile::MAX_BYTES - strlen(AnimationFakes::json(['nm' => ''])));
        $json = AnimationFakes::json(['nm' => $padding]);

        expect(strlen($json))->toBe(AnimationFile::MAX_BYTES)
            ->and(AnimationFile::read(AnimationFakes::file($json))->bytes)->toBe(AnimationFile::MAX_BYTES);
    });

    it('refuses a file over 5 MB before parsing it', function (): void {
        expect(animationRefusal(AnimationFakes::file(str_repeat('a', AnimationFile::MAX_BYTES + 1))))
            ->toContain('o máximo é 5 MB');
    });

    it('refuses what is not a Lottie animation', function (string $contents, string $reason): void {
        expect(animationRefusal(AnimationFakes::file($contents)))->toContain($reason);
    })->with([
        'empty file' => ['', 'está vazio'],
        'not JSON' => ['<svg></svg>', 'não é um objeto JSON'],
        'a JSON list' => ['[1, 2, 3]', 'não é um objeto JSON'],
        'a JSON string' => ['"lottie"', 'não é um objeto JSON'],
        'no frame rate' => [AnimationFakes::json(['fr' => null]), '«fr»'],
        'zero frame rate' => [AnimationFakes::json(['fr' => 0]), '«fr»'],
        'negative frame rate' => [AnimationFakes::json(['fr' => -30]), '«fr»'],
        'frame rate over 240' => [AnimationFakes::json(['fr' => 241]), '«fr»'],
        'text frame rate' => [AnimationFakes::json(['fr' => '30']), '«fr»'],
        'no first frame' => [AnimationFakes::json(['ip' => null]), '«ip» e «op»'],
        'no last frame' => [AnimationFakes::json(['op' => null]), '«ip» e «op»'],
        'last frame equal to the first' => [AnimationFakes::json(['ip' => 5, 'op' => 5]), '«ip» e «op»'],
        'last frame before the first' => [AnimationFakes::json(['ip' => 60, 'op' => 0]), '«ip» e «op»'],
        'less than one frame' => [AnimationFakes::json(['ip' => 0, 'op' => 0.4]), 'quadros'],
        'more than 36000 frames' => [AnimationFakes::json(['op' => 36_001]), 'quadros'],
        'no width' => [AnimationFakes::json(['w' => null]), '«w» e «h»'],
        'zero height' => [AnimationFakes::json(['h' => 0]), '«w» e «h»'],
        'huge width' => [AnimationFakes::json(['w' => 100_001]), '«w» e «h»'],
        'no layers' => [AnimationFakes::json(['layers' => null]), '«layers»'],
        'layers as an object' => [AnimationFakes::json(['layers' => ['a' => []]]), '«layers»'],
    ]);

    it('accepts exactly 36000 frames', function (): void {
        expect(AnimationFile::read(AnimationFakes::file(AnimationFakes::json(['op' => 36_000])))->frames)->toBe(36_000);
    });

    it('refuses an unreadable path', function (): void {
        expect(animationRefusal(sys_get_temp_dir().'/t22a-does-not-exist.json'))->toContain('Não foi possível ler');
    });

    it('refuses external assets', function (array $asset): void {
        $json = AnimationFakes::json(['assets' => [$asset]]);

        expect(animationRefusal(AnimationFakes::file($json)))->toContain('arquivo externo');
    })->with([
        'file next to the animation' => [['id' => 'image_0', 'u' => 'images/', 'p' => 'img_0.png', 'e' => 0]],
        'file without the embedded flag' => [['id' => 'image_1', 'u' => '', 'p' => 'img_1.png']],
        'a URL' => [['id' => 'image_2', 'u' => 'https://example.com/', 'p' => 'img.png', 'e' => 0]],
        'embedded flag on a path' => [['id' => 'image_3', 'p' => 'img_3.png', 'e' => 1]],
        'a data URI flagged as not embedded' => [['id' => 'image_4', 'p' => 'data:image/png;base64,AAAA', 'e' => 0]],
    ]);

    it('refuses expressions anywhere in the animation', function (): void {
        $json = AnimationFakes::json([
            'layers' => [['ty' => 4, 'ks' => ['r' => ['a' => 0, 'k' => 0, 'x' => 'var $bm_rt = time * 360;']]]],
        ]);

        expect(animationRefusal(AnimationFakes::file($json)))->toContain('expressões');
    });

    it('refuses an expression deep inside a precomposition asset', function (): void {
        $json = AnimationFakes::json([
            'assets' => [['id' => 'comp_0', 'layers' => [['ty' => 4, 'ks' => ['o' => ['x' => 'wiggle(2, 30)']]]]]],
        ]);

        expect(animationRefusal(AnimationFakes::file($json)))->toContain('expressões');
    });
});

describe('dotLottie', function (): void {
    it('reads the animation named by the manifest', function (): void {
        $path = AnimationFakes::dotLottie(['fr' => 25, 'op' => 50, 'w' => 300, 'h' => 200]);
        $file = AnimationFile::read($path);

        expect($file->format)->toBe(AnimationFormat::Lottie)
            ->and($file->frames)->toBe(50)
            ->and($file->fps)->toBe(25.0)
            ->and($file->width)->toBe(300)
            ->and($file->height)->toBe(200)
            ->and($file->sha256)->toBe(hash_file('sha256', $path))
            ->and($file->bytes)->toBe(filesize($path))
            ->and($file->contents)->toBe((string) file_get_contents($path));
    });

    it('falls back to the only animations/*.json when the manifest names none that exists', function (): void {
        $path = AnimationFakes::dotLottie(['op' => 45], ['animations' => [['id' => 'missing']]], ['animations/notes.txt' => 'x']);

        expect(AnimationFile::read($path)->frames)->toBe(45);
    });

    it('refuses a zip that is not readable', function (): void {
        $path = AnimationFakes::file("PK\x03\x04 this is not really a zip");

        expect(animationRefusal($path))->toContain('dotLottie é inválido');
    });

    it('refuses a dotLottie without a manifest', function (): void {
        expect(animationRefusal(AnimationFakes::dotLottie(manifest: [])))->toContain('manifest.json');
    });

    it('refuses a manifest that is not JSON', function (): void {
        $path = AnimationFakes::dotLottie(manifest: [], entries: ['manifest.json' => 'not json']);

        expect(animationRefusal($path))->toContain('manifest.json não é um JSON');
    });

    it('refuses a dotLottie without an animation', function (): void {
        expect(animationRefusal(AnimationFakes::dotLottie(animationName: '')))->toContain('nenhuma animação');
    });

    it('refuses unsafe entry paths', function (string $name): void {
        $path = AnimationFakes::dotLottie(entries: [$name => '{}']);

        expect(animationRefusal($path))->toContain('não é permitido');
    })->with([
        'parent directory' => ['animations/../../evil.json'],
        'leading parent directory' => ['../evil.json'],
        'absolute path' => ['/etc/evil.json'],
        'backslash' => ['animations\\evil.json'],
        'drive letter' => ['C:evil.json'],
    ]);

    it('refuses more than 50 entries', function (): void {
        $entries = [];
        for ($index = 1; $index <= AnimationFile::MAX_ENTRIES - 1; $index++) {
            $entries["images/i{$index}.txt"] = 'x';
        }

        // manifest + animation + 49 = 51 entries.
        expect(animationRefusal(AnimationFakes::dotLottie(entries: $entries)))->toContain('entradas');
    });

    it('accepts exactly 50 entries', function (): void {
        $entries = [];
        for ($index = 1; $index <= AnimationFile::MAX_ENTRIES - 2; $index++) {
            $entries["images/i{$index}.txt"] = 'x';
        }

        expect(AnimationFile::read(AnimationFakes::dotLottie(entries: $entries))->frames)->toBe(60);
    });

    it('refuses more than 20 MB uncompressed, even when the zip is tiny', function (): void {
        $bomb = str_repeat("\0", 8 * 1_048_576);
        $path = AnimationFakes::dotLottie(entries: ['a.bin' => $bomb, 'b.bin' => $bomb, 'c.bin' => $bomb]);

        expect(filesize($path))->toBeLessThan(AnimationFile::MAX_BYTES)
            ->and(animationRefusal($path))->toContain('descompactado passa de 20 MB');
    });

    it('refuses external assets and expressions inside a dotLottie as in a JSON', function (): void {
        expect(animationRefusal(AnimationFakes::dotLottie(['assets' => [['id' => 'i', 'u' => 'images/', 'p' => 'a.png', 'e' => 0]]])))
            ->toContain('arquivo externo')
            ->and(animationRefusal(AnimationFakes::dotLottie(['layers' => [['ks' => ['x' => 'time']]]])))
            ->toContain('expressões');
    });

    it('refuses a dotLottie that holds more than one animation', function (array $manifest, array $entries, string $animationName): void {
        $path = AnimationFakes::dotLottie(['op' => 90], $manifest, $entries, $animationName);

        expect(animationRefusal($path))->toContain('dotLottie é inválido')->toContain('animaç');
    })->with([
        'v1: two animation files' => [
            ['animations' => [['id' => 'gear']]],
            ['animations/second.json' => AnimationFakes::json(['op' => 30])],
            'animations/gear.json',
        ],
        'v1: two manifest entries' => [
            ['animations' => [['id' => 'second'], ['id' => 'gear']]],
            [],
            'animations/gear.json',
        ],
        'v2: two animation files' => [
            ['version' => '2', 'animations' => [['id' => 'gear']]],
            ['a/second.json' => AnimationFakes::json(['op' => 30])],
            'a/gear.json',
        ],
        'v2: two manifest entries' => [
            ['version' => '2', 'animations' => [['id' => 'second'], ['id' => 'gear']]],
            [],
            'a/gear.json',
        ],
        'one animation of each layout' => [
            ['animations' => [['id' => 'gear']]],
            ['a/other.json' => AnimationFakes::json(['op' => 30])],
            'animations/gear.json',
        ],
    ]);

    it('reads the layout v2 (animations in a/)', function (): void {
        $path = AnimationFakes::dotLottie(
            ['op' => 75, 'fr' => 25],
            ['version' => '2', 'animations' => [['id' => 'gear']]],
            animationName: 'a/gear.json',
        );

        $file = AnimationFile::read($path);

        expect($file->format)->toBe(AnimationFormat::Lottie)
            ->and($file->frames)->toBe(75)
            ->and($file->fps)->toBe(25.0);
    });

    it('accepts an image that travels inside the dotLottie, in the image folder of its layout', function (string $animationName, string $folder): void {
        $animation = ['assets' => [['id' => 'image_0', 'w' => 4, 'h' => 4, 'u' => "/{$folder}", 'p' => 'img_0.png', 'e' => 0]]];
        $path = AnimationFakes::dotLottie($animation, entries: ["{$folder}img_0.png" => 'png-bytes'], animationName: $animationName);

        expect(AnimationFile::read($path)->frames)->toBe(60);
    })->with([
        'v1' => ['animations/gear.json', 'images/'],
        'v2' => ['a/gear.json', 'i/'],
    ]);

    it('refuses an asset that names an image the zip does not have, or one in the other layout folder', function (string $animationName, string $entry): void {
        $animation = ['assets' => [['id' => 'image_0', 'u' => '', 'p' => 'img_0.png', 'e' => 0]]];
        $entries = $entry === '' ? [] : [$entry => 'png-bytes'];

        expect(animationRefusal(AnimationFakes::dotLottie($animation, entries: $entries, animationName: $animationName)))
            ->toContain('arquivo externo');
    })->with([
        'v1 without the image' => ['animations/gear.json', ''],
        'v1 with the image in i/' => ['animations/gear.json', 'i/img_0.png'],
        'v2 with the image in images/' => ['a/gear.json', 'images/img_0.png'],
        'v1 with the image outside the folder' => ['animations/gear.json', 'img_0.png'],
    ]);

    it('refuses an image path that climbs out of the image folder, or an asset not flagged e: 0', function (array $asset): void {
        $path = AnimationFakes::dotLottie(['assets' => [$asset]], entries: ['images/img_0.png' => 'png-bytes', 'secret.png' => 'x']);

        expect(animationRefusal($path))->toContain('arquivo externo');
    })->with([
        'parent directory' => [['id' => 'i', 'p' => '../secret.png', 'e' => 0]],
        'absolute path' => [['id' => 'i', 'p' => '/secret.png', 'e' => 0]],
        'no embedded flag' => [['id' => 'i', 'p' => 'img_0.png']],
        'flagged embedded' => [['id' => 'i', 'p' => 'img_0.png', 'e' => 1]],
        'a URL' => [['id' => 'i', 'p' => 'https://example.com/img_0.png', 'e' => 0]],
    ]);

    it('refuses remote fonts but accepts local ones', function (array $font, bool $accepted): void {
        $path = AnimationFakes::file(AnimationFakes::json(['fonts' => ['list' => [$font]]]));

        if ($accepted) {
            expect(AnimationFile::read($path)->frames)->toBe(60);

            return;
        }

        expect(animationRefusal($path))->toContain('fonte');
    })->with([
        'no origin' => [['fName' => 'Inter-Bold', 'fFamily' => 'Inter'], true],
        'origin n' => [['fName' => 'Inter-Bold', 'fOrigin' => 'n', 'fPath' => ''], true],
        'a path' => [['fName' => 'Inter-Bold', 'fPath' => 'https://fonts.example.com/inter.css'], false],
        'origin u' => [['fName' => 'Inter-Bold', 'fOrigin' => 'u'], false],
        'origin p' => [['fName' => 'Inter-Bold', 'fOrigin' => 'p', 'fPath' => ''], false],
        'origin 3' => [['fName' => 'Inter-Bold', 'fOrigin' => 3], false],
    ]);

    it('refuses an animation entry over 5 MB, even when the zip stays under 20 MB', function (): void {
        // Many small objects: 20 MB once uncompressed, a few KB zipped.
        $json = '{"v":"5.7.0","fr":30,"ip":0,"op":60,"w":512,"h":512,"layers":[],"x0":['.implode(',', array_fill(0, 2_000_000, '{"a":1}')).']}';
        $path = AnimationFakes::dotLottie(entries: ['animations/gear.json' => $json]);

        // The helper writes a normal animation first; the entry above replaces it (same name, second write wins).
        expect(strlen($json))->toBeGreaterThan(AnimationFile::MAX_BYTES)
            ->and(filesize($path))->toBeLessThan(AnimationFile::MAX_BYTES)
            ->and(animationRefusal($path))->toContain('dotLottie é inválido')->toContain('passa de 5 MB');
    });

    it('accepts other big entries while the whole stays under 20 MB', function (): void {
        $path = AnimationFakes::dotLottie(entries: ['images/big.bin' => str_repeat("\0", 19 * 1_048_576)]);

        expect(AnimationFile::read($path)->frames)->toBe(60);
    });

    it('does not trust the declared size of an entry', function (): void {
        // A stored entry whose central directory and local header claim 10 bytes while the data is 6 MB.
        $json = AnimationFakes::json(['nm' => str_repeat('a', 6 * 1_048_576)]);
        $path = AnimationFakes::dotLottie(entries: ['animations/gear.json' => $json]);
        $bytes = (string) file_get_contents($path);

        $forged = AnimationFakes::file(declareSmallerSize($bytes, 'animations/gear.json', 10));

        // Whatever libzip does with the lie (error, or only the declared bytes), the file is not accepted.
        expect(animationRefusal($forged))->not->toBe('');
    });

    it('refuses a file over 5 MB', function (): void {
        $path = AnimationFakes::dotLottie(entries: ['a.bin' => random_bytes(AnimationFile::MAX_BYTES)]);

        expect(animationRefusal($path))->toContain('o máximo é 5 MB');
    });
});

/**
 * The zip bytes with the uncompressed size of one entry rewritten to `$size` in its local file header and in the
 * central directory (the entry keeps its real data).
 */
function declareSmallerSize(string $zip, string $entry, int $size): string
{
    $patched = $zip;

    // [signature, fixed header length, offset of the name length, offset of the uncompressed size]
    $headers = [
        ["PK\x03\x04", 30, 26, 22],
        ["PK\x01\x02", 46, 28, 24],
    ];

    foreach ($headers as [$signature, $fixed, $nameLengthOffset, $sizeOffset]) {
        $offset = 0;

        while (($offset = strpos($patched, $signature, $offset)) !== false) {
            $nameLength = unpack('v', substr($patched, $offset + $nameLengthOffset, 2))[1];

            if (substr($patched, $offset + $fixed, $nameLength) === $entry) {
                $patched = substr_replace($patched, pack('V', $size), $offset + $sizeOffset, 4);
            }

            $offset += 4;
        }
    }

    return $patched;
}
