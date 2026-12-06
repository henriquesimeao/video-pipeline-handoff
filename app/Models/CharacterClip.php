<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Characters\CharacterClips;
use App\Enums\CharacterClipSource;
use App\Http\Controllers\CharacterClipMediaController;
use Database\Factories\CharacterClipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A clip of a `reference` character's bank (decision 104), stored as `disk` + `path`
 * (`characters/<character_id>/clips/<ulid>.<ext>`). `sha256` is unique per character. `codes` are expression/gesture
 * codes of the character (`["G1", "E2"]`, may be empty); a `reusable` clip enters the automatic choice of the
 * character scenes. Duration, frames, size and fps come from the render service's `/probe` (the app image has no
 * FFmpeg). `meta` holds the probe's codec / pixel format / audio flag and, for generated clips, the cost ids.
 *
 * Write through {@see CharacterClips}, which keeps the files and these rules in step.
 *
 * @property CharacterClipSource $source
 * @property list<string> $codes
 * @property bool $reusable
 * @property int $duration_ms
 * @property int $frames
 * @property int $width
 * @property int $height
 * @property string $fps decimal with 3 places
 * @property-read string $url panel URL of the clip (never the disk path)
 */
#[Fillable([
    'character_id',
    'disk',
    'path',
    'duration_ms',
    'frames',
    'width',
    'height',
    'fps',
    'sha256',
    'codes',
    'label',
    'reusable',
    'source',
    'prompt',
    'meta',
])]
final class CharacterClip extends Model
{
    /** @use HasFactory<CharacterClipFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Character, $this>
     */
    public function character(): BelongsTo
    {
        // Clips of a soft-deleted character stay (decision 29).
        return $this->belongsTo(Character::class)->withTrashed();
    }

    /**
     * Codes in upper case, without repeats (the stored list may come from older rows).
     *
     * @return list<string>
     */
    public function normalisedCodes(): array
    {
        /** @var mixed $codes */
        $codes = $this->getAttribute('codes');

        return array_values(array_unique(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            array_filter(is_array($codes) ? $codes : [], is_string(...)),
        )));
    }

    /**
     * Frame rate as a number (the column keeps 3 decimals).
     */
    public function fpsValue(): float
    {
        return (float) $this->getAttribute('fps');
    }

    /**
     * How long the clip plays, in ms, from its video frames and frame rate (`frames / fps`), 0 when either is not
     * positive. This is the length the render service fits to a scene (the 1.25× rule of decision 104 is applied to
     * it, with the same `frames` and `fps` the render request carries); `duration_ms` is the container's duration
     * (a Matroska/WebM file counts the audio tail there) and is only for display.
     */
    public function playbackMs(): float
    {
        $fps = $this->fpsValue();

        return $this->frames < 1 || $fps <= 0 ? 0.0 : $this->frames * 1000 / $fps;
    }

    /**
     * @return Attribute<string, never>
     */
    protected function url(): Attribute
    {
        return Attribute::get(fn (): string => CharacterClipMediaController::url($this));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => CharacterClipSource::class,
            'codes' => 'array',
            'meta' => 'array',
            'reusable' => 'boolean',
            'duration_ms' => 'integer',
            'frames' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'fps' => 'decimal:3',
        ];
    }
}
