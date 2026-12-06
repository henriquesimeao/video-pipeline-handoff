<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Animations\AnimationFile;
use App\Domain\Animations\AnimationInUseException;
use App\Domain\Animations\AnimationLibrary;
use App\Domain\Animations\AnimationReferences;
use App\Enums\AnimationFormat;
use App\Http\Controllers\AnimationMediaController;
use Database\Factories\AnimationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An animation of the library (decision 107, docs/data-model.md `animations`): a Lottie JSON or dotLottie file
 * (`animations/<id>.json|.lottie` on `disk`/`path`, at most 5 MB) played by the `lottie` template of the scenes whose
 * `visual.params.animation` is its `key`.
 *
 * `channel_id` null means a global animation; a channel animation with the same `key` replaces the global one for
 * that channel (decision 34, as for templates; {@see resolveFor()}). `key` is unique per channel and among globals
 * and a soft-deleted animation keeps its key reserved (decision 39); the database enforces both (`global_key`).
 *
 * `frames` (`op − ip`), `fps` (`fr`), `width` and `height` are read from the file by
 * {@see AnimationFile}; write through {@see AnimationLibrary}, which
 * keeps the file and these columns in step. `loopable` repeats the animation until the end of the scene.
 *
 * An animation used by a video that is not published yet cannot be deleted, have its file replaced or have its key
 * or channel changed ({@see AnimationReferences}, {@see AnimationInUseException}).
 *
 * @property AnimationFormat $format
 * @property int $frames
 * @property string $fps decimal with 3 places
 * @property int $width
 * @property int $height
 * @property int $size_bytes
 * @property bool $loopable
 * @property list<string>|null $tags
 * @property-read string $download_url panel URL of the file (never the disk path)
 */
#[Fillable([
    'channel_id',
    'key',
    'name',
    'disk',
    'path',
    'format',
    'frames',
    'fps',
    'width',
    'height',
    'sha256',
    'size_bytes',
    'loopable',
    'license',
    'source_url',
    'tags',
])]
#[Hidden(['global_key'])]
final class Animation extends Model
{
    /** @use HasFactory<AnimationFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /** Key of the template that plays an animation of the library (`visual.template`). */
    public const string TEMPLATE_KEY = 'lottie';

    /**
     * Animation used for `$key` on `$channel`: the channel's own animation wins over the global one. Soft-deleted
     * animations never resolve.
     */
    public static function resolveFor(Channel $channel, string $key): ?self
    {
        return self::query()
            ->where('key', $key)
            ->where(function (Builder $query) use ($channel): void {
                $query->where('channel_id', $channel->getKey())->orWhereNull('channel_id');
            })
            ->orderByRaw('`channel_id` is null')
            ->first();
    }

    /**
     * Frame rate as a number (the column keeps 3 decimals).
     */
    public function fpsValue(): float
    {
        return (float) $this->getAttribute('fps');
    }

    /**
     * How long the animation plays once, in seconds (`frames / fps`); 0 when the frame rate is not positive.
     */
    public function durationSeconds(): float
    {
        $fps = $this->fpsValue();

        return $fps <= 0 ? 0.0 : $this->frames / $fps;
    }

    /**
     * Soft deletes the animation, unless an unpublished video uses its key ({@see AnimationReferences}).
     *
     * @throws AnimationInUseException
     */
    public function delete(): ?bool
    {
        $this->assertNotInUse('delete');

        return parent::delete();
    }

    /**
     * Removes the row for good, under the same rule as {@see delete()}.
     *
     * @throws AnimationInUseException
     */
    public function forceDelete(): ?bool
    {
        $this->assertNotInUse('delete');

        return parent::forceDelete();
    }

    /**
     * The file cannot be replaced while an unpublished video uses the animation (its render would change).
     *
     * @throws AnimationInUseException
     */
    public function assertFileCanBeReplaced(): void
    {
        $this->assertNotInUse('replace');
    }

    /**
     * Changing the key or the channel of a stored animation is refused while an unpublished video uses it: the
     * scripts name the animation by its key, and the channel decides who sees it.
     */
    protected static function booted(): void
    {
        self::updating(static function (self $animation): void {
            if ($animation->isDirty(['key', 'channel_id'])) {
                $animation->assertNotInUse('change');
            }
        });
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        // The animation of a soft-deleted channel stays and is shown labelled (decision 44).
        return $this->belongsTo(Channel::class)->withTrashed();
    }

    /**
     * @param  'delete'|'replace'|'change'  $action
     *
     * @throws AnimationInUseException
     */
    private function assertNotInUse(string $action): void
    {
        $blocking = app(AnimationReferences::class)->blockingVideos($this);

        if ($blocking['titles'] === []) {
            return;
        }

        throw match ($action) {
            'delete' => AnimationInUseException::forDelete($this, $blocking['titles'], $blocking['more']),
            'replace' => AnimationInUseException::forReplace($this, $blocking['titles'], $blocking['more']),
            'change' => AnimationInUseException::forChange($this, $blocking['titles'], $blocking['more']),
        };
    }

    /**
     * @return Attribute<string, never>
     */
    protected function downloadUrl(): Attribute
    {
        return Attribute::get(fn (): string => AnimationMediaController::url($this));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => AnimationFormat::class,
            'frames' => 'integer',
            'fps' => 'decimal:3',
            'width' => 'integer',
            'height' => 'integer',
            'size_bytes' => 'integer',
            'loopable' => 'boolean',
            'tags' => 'array',
        ];
    }
}
