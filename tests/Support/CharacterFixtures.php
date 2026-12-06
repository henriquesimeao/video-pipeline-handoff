<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Models\Character;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Small generated images (GD) and character folders for the reference-character tests (decision 100).
 * Never reads `docs/personagem/`.
 */
final class CharacterFixtures
{
    private const string FOLDER_PREFIX = 'character-fixture-';

    /**
     * Removes every folder created by {@see cogwickFolder()}.
     */
    public static function removeFolders(): void
    {
        foreach (glob(sys_get_temp_dir().'/'.self::FOLDER_PREFIX.'*', GLOB_ONLYDIR) ?: [] as $directory) {
            File::deleteDirectory($directory);
        }
    }

    /**
     * A PNG of the given size; `$seed` changes a pixel, so different seeds give different bytes.
     */
    public static function png(int $width = 32, int $height = 18, int $seed = 0): string
    {
        return self::encode($width, $height, $seed, fn (\GdImage $image): bool => imagepng($image));
    }

    public static function jpeg(int $width = 32, int $height = 18, int $seed = 0): string
    {
        return self::encode($width, $height, $seed, fn (\GdImage $image): bool => imagejpeg($image, null, 90));
    }

    /**
     * A 1×1 lossless WebP (the GD of the image is built without WebP support).
     */
    public static function webp(): string
    {
        return (string) base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==');
    }

    /**
     * A `reference` character with an approved sheet and set (files on the faked `local` disk).
     */
    public static function readyReferenceCharacter(array $attributes = []): Character
    {
        $character = Character::factory()->reference()->create($attributes);
        $images = app(CharacterImages::class);

        $images->approve($images->add($character, CharacterImageRole::Sheet, self::png(seed: 1), 'folha 1'));
        $images->approve($images->add($character, CharacterImageRole::Set, self::png(seed: 2), 'oficina 1'));

        return $character->refresh();
    }

    public static function bible(): string
    {
        return <<<'MD'
            # Professor Teste: bíblia do personagem

            ## 1. Quem ele é

            Inventor calmo. <script>alert(1)</script>

            | Clipe | Vaga | Clipes de 8 s | Cena | Banco |
            |---|---|---|---|---|
            | C01 | 22,0 s | 3 | Segura o cabo (E1) | não |

            ## 5. Expressões e gestos permitidos

            | Código | Expressão ou gesto |
            |---|---|
            | E1 | Atento, olhando o objeto de perto, por cima dos óculos |
            | E2 | Sobrancelha levantada, meio sorriso sob o bigode |
            | G1 | Aponta com o indicador para uma peça |

            ## 7. Prompts

            ### 7.1 Folha de personagem

            ```
            Character turnaround sheet of one original character.
            ```

            ### 7.4 Final padrão de todo prompt de clipe (Veo)

            Colar no fim de cada prompt de clipe:

            ```
            Same character, same workshop and same props as the reference images.
            No text, no logos.
            ```

            ## 8. Outros

            ```
            Not the suffix.
            ```
            MD;
    }

    /**
     * A temporary folder mirroring the Cogwick names: approved sheet and set with their `-1` duplicates, `-2`
     * alternatives, both portraits, the bible, plus a dot file and an unrecognised file. Returns the absolute path.
     *
     * @param  array<string, string|null>  $override  file name => bytes (null removes the file)
     */
    public static function cogwickFolder(array $override = []): string
    {
        $sheet = self::png(32, 18, 10);
        $set = self::png(32, 18, 20);

        $files = [
            'cogwick-folha-APROVADA.png' => $sheet,
            'cogwick-folha-1.png' => $sheet,
            'cogwick-folha-2.png' => self::png(32, 18, 11),
            'cogwick-oficina-APROVADA.png' => $set,
            'cogwick-oficina-1.png' => $set,
            'cogwick-oficina-2.png' => self::png(32, 18, 21),
            'cogwick-retrato-1x1.png' => self::png(24, 24, 30),
            'cogwick-retrato-16x9.jpg' => self::jpeg(32, 18, 31),
            'biblia-cogwick.md' => self::bible(),
            '.DS_Store' => 'x',
            'notas.txt' => 'nada',
            ...$override,
        ];

        $directory = sys_get_temp_dir().'/'.self::FOLDER_PREFIX.Str::lower((string) Str::ulid());
        File::ensureDirectoryExists($directory);

        foreach ($files as $name => $bytes) {
            if ($bytes !== null) {
                file_put_contents("{$directory}/{$name}", $bytes);
            }
        }

        return $directory;
    }

    /**
     * @param  callable(\GdImage): bool  $write
     */
    private static function encode(int $width, int $height, int $seed, callable $write): string
    {
        $image = imagecreatetruecolor($width, $height);

        if ($image === false) {
            throw new RuntimeException('GD could not create the image.');
        }

        imagefill($image, 0, 0, (int) imagecolorallocate($image, 30, 106, 114));
        imagesetpixel($image, $seed % $width, intdiv($seed, $width) % $height, (int) imagecolorallocate($image, 255, $seed % 256, 0));

        ob_start();
        $write($image);

        return (string) ob_get_clean();
    }
}
