<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CharacterImageRole;
use App\Enums\CharacterKind;
use Database\Factories\CharacterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Optional channel character, of one of two kinds (`kind`, decision 100):
 *
 * - `sprites` (decision 6): layered sprites animated with Rhubarb Lip Sync. The layers live in the folder
 *   `sprite_path` on the filesystem disk `sprite_disk`. `poses` shape:
 *   `{"poses": ["neutral", "pointing", ...], "mouths": ["A", "B", "C", "D", "E", "F", "G", "H", "X"]}`
 *   - `poses`: pose names a script may use in `scenes[].character.pose` (`^[a-z0-9_]+$`);
 *   - `mouths`: Rhubarb mouth shapes drawn for this character (subset of {@see self::RHUBARB_MOUTHS}).
 * - `reference`: approved reference images ({@see CharacterImage}: sheet, set, optional portraits), the `bible` in
 *   markdown, `expressions` shaped `[{"code": "E1", "description": "…"}, …]` (code `^[A-Z][0-9]{1,2}$`, unique;
 *   description 1–300 characters; `scenes[].character.pose`/`.emotion` reference the codes) and `prompt_suffix`, the
 *   standard English ending of generation prompts.
 *
 * The columns of the other kind are kept when the kind changes (they are only hidden in the panel). Soft-deleting a
 * character keeps its images (decision 29).
 *
 * @property CharacterKind $kind
 */
#[Fillable([
    'name',
    'kind',
    'bible',
    'sprite_disk',
    'sprite_path',
    'poses',
    'expressions',
    'prompt_suffix',
])]
final class Character extends Model
{
    /** @use HasFactory<CharacterFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * Mouth shapes produced by Rhubarb Lip Sync (A–F basic, G–H extended, X idle).
     *
     * @var list<string>
     */
    public const array RHUBARB_MOUTHS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'X'];

    /** Format of an expression or gesture code (E1, G12…). */
    public const string EXPRESSION_CODE_PATTERN = '/^[A-Z][0-9]{1,2}$/';

    public const int EXPRESSION_DESCRIPTION_MAX = 300;

    /**
     * Largest `bible`, in bytes (UTF-8), for the panel and `pipeline:character-import`. The column is `mediumtext`
     * (16 MB); the cap keeps the panel request well below Livewire's payload limit.
     */
    public const int MAX_BIBLE_BYTES = 512 * 1024;

    /**
     * The pt_BR error for a bible of `$bytes` bytes over {@see MAX_BIBLE_BYTES}, or null when it fits.
     */
    public static function bibleSizeError(int $bytes): ?string
    {
        if ($bytes <= self::MAX_BIBLE_BYTES) {
            return null;
        }

        return sprintf(
            'A bíblia tem %s KB; o máximo é %d KB.',
            number_format(ceil($bytes / 1024), 0, ',', '.'),
            intdiv(self::MAX_BIBLE_BYTES, 1024),
        );
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kind' => 'sprites',
    ];

    /**
     * @return HasMany<Channel, $this>
     */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }

    /**
     * @return HasMany<CharacterImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(CharacterImage::class);
    }

    /**
     * The clip bank of a `reference` character (decision 104).
     *
     * @return HasMany<CharacterClip, $this>
     */
    public function clips(): HasMany
    {
        return $this->hasMany(CharacterClip::class);
    }

    /**
     * The approved image of a role, or null. Uses the loaded `images` relation when there is one.
     */
    public function approvedImage(CharacterImageRole $role): ?CharacterImage
    {
        if ($this->relationLoaded('images')) {
            return $this->images->first(
                fn (CharacterImage $image): bool => $image->approved && $image->role === $role,
            );
        }

        return $this->images()->where('role', $role->value)->where('approved', true)->first();
    }

    /**
     * Whether the character can be used: `sprites` with its sprite folder and at least one pose (what the panel
     * requires); `reference` with an approved sheet and an approved set.
     */
    public function isReady(): bool
    {
        if ($this->kind === CharacterKind::Reference) {
            return $this->approvedImage(CharacterImageRole::Sheet) !== null
                && $this->approvedImage(CharacterImageRole::Set) !== null;
        }

        $poses = data_get($this->poses, 'poses');

        return filled($this->sprite_disk) && filled($this->sprite_path) && is_array($poses) && $poses !== [];
    }

    /**
     * Codes of the expressions and gestures (`reference` characters), in order.
     *
     * @return list<string>
     */
    public function expressionCodes(): array
    {
        return array_keys($this->expressionDescriptions());
    }

    /**
     * Description of each expression or gesture, by code. Malformed entries are skipped.
     *
     * @return array<string, string>
     */
    public function expressionDescriptions(): array
    {
        /** @var mixed $expressions */
        $expressions = $this->getAttribute('expressions');
        $descriptions = [];

        foreach (is_array($expressions) ? $expressions : [] as $expression) {
            $code = is_array($expression) ? ($expression['code'] ?? null) : null;

            if (is_string($code) && $code !== '' && ! array_key_exists($code, $descriptions)) {
                $descriptions[$code] = is_string($expression['description'] ?? null) ? $expression['description'] : '';
            }
        }

        return $descriptions;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CharacterKind::class,
            'poses' => 'array',
            'expressions' => 'array',
        ];
    }
}
