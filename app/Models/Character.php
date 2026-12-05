<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CharacterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Optional channel character: layered sprites animated with Rhubarb Lip Sync (decision 6).
 *
 * The sprite layers live in the folder `sprite_path` on the filesystem disk `sprite_disk`.
 *
 * `poses` shape:
 * `{"poses": ["neutral", "pointing", ...], "mouths": ["A", "B", "C", "D", "E", "F", "G", "H", "X"]}`
 * - `poses`: pose names a script may use in `scenes[].character.pose` (`^[a-z0-9_]+$`).
 * - `mouths`: Rhubarb mouth shapes drawn for this character (subset of {@see self::RHUBARB_MOUTHS}).
 */
#[Fillable([
    'name',
    'bible',
    'sprite_disk',
    'sprite_path',
    'poses',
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

    /**
     * @return HasMany<Channel, $this>
     */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'poses' => 'array',
        ];
    }
}
