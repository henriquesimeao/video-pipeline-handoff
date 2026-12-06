<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Characters\CharacterImages;
use App\Enums\CharacterImageRole;
use App\Http\Controllers\CharacterImageMediaController;
use Database\Factories\CharacterImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reference image of a `reference` character (decision 100), stored as `disk` + `path`
 * (`characters/<character_id>/<role>-<ulid>.<ext>`). `sha256` is unique per character. At most one image per role is
 * `approved` ({@see CharacterImages::approve()}); the others are history and never used.
 *
 * Write through {@see CharacterImages}, which keeps the files and these rules in step.
 *
 * @property CharacterImageRole $role
 * @property bool $approved
 * @property int $width
 * @property int $height
 * @property-read string $url panel URL of the image (never the disk path)
 */
#[Fillable([
    'character_id',
    'role',
    'disk',
    'path',
    'width',
    'height',
    'mime',
    'sha256',
    'approved',
    'label',
])]
final class CharacterImage extends Model
{
    /** @use HasFactory<CharacterImageFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Character, $this>
     */
    public function character(): BelongsTo
    {
        // Images of a soft-deleted character stay (decision 29).
        return $this->belongsTo(Character::class)->withTrashed();
    }

    /**
     * @return Attribute<string, never>
     */
    protected function url(): Attribute
    {
        return Attribute::get(fn (): string => CharacterImageMediaController::url($this));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => CharacterImageRole::class,
            'approved' => 'boolean',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }
}
