<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\ImmutableRecordException;
use Database\Factories\ScriptRevisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One imported version of a script, with the full JSON payload. Immutable: once created it can never be
 * updated or deleted through Eloquent (each import creates a new revision).
 *
 * `warnings` holds the import warnings (decision 35), or null when there were none.
 */
#[Fillable([
    'script_id',
    'revision',
    'schema_version',
    'payload',
    'checksum',
    'imported_at',
    'warnings',
])]
final class ScriptRevision extends Model
{
    /** @use HasFactory<ScriptRevisionFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Script, $this>
     */
    public function script(): BelongsTo
    {
        return $this->belongsTo(Script::class);
    }

    /**
     * Videos produced from this revision (the long video and its Shorts, possibly more than once).
     *
     * @return HasMany<Video, $this>
     */
    public function videos(): HasMany
    {
        return $this->hasMany(Video::class);
    }

    protected static function booted(): void
    {
        self::updating(static function (self $revision): never {
            throw ImmutableRecordException::cannotUpdate($revision);
        });

        self::deleting(static function (self $revision): never {
            throw ImmutableRecordException::cannotDelete($revision);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'payload' => 'array',
            'imported_at' => 'datetime',
            'warnings' => 'array',
        ];
    }
}
