<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ScriptFormat;
use Database\Factories\ScriptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Approved script. Its `id` is the `script_id` the skill sends back when importing a new revision.
 * The content lives in immutable {@see ScriptRevision} rows; `current_revision` is the latest number.
 *
 * @property ScriptFormat $format
 */
#[Fillable([
    'channel_id',
    'title',
    'format',
    'current_revision',
])]
final class Script extends Model
{
    /** @use HasFactory<ScriptFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * @return HasMany<ScriptRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(ScriptRevision::class);
    }

    /**
     * Revision with the highest `revision` number.
     *
     * @return HasOne<ScriptRevision, $this>
     */
    public function latestRevision(): HasOne
    {
        return $this->hasOne(ScriptRevision::class)->latestOfMany('revision');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => ScriptFormat::class,
            'current_revision' => 'integer',
        ];
    }
}
