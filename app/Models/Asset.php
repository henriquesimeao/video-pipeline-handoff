<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssetType;
use Database\Factories\AssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file produced for a video, stored as `disk` + `path`. `checksum` is the sha256 of the file; `input_hash` is the
 * sha256 of the inputs that produced it (audio: scene id, narration, delivery, voice, model, settings), used to
 * reuse the file when nothing changed (decision 56). `meta` holds duration, dimensions, etc.
 *
 * @property AssetType $type
 */
#[Fillable([
    'video_id',
    'pipeline_step_id',
    'type',
    'scene_key',
    'disk',
    'path',
    'meta',
    'checksum',
    'input_hash',
])]
final class Asset extends Model
{
    /** @use HasFactory<AssetFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<Video, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    /**
     * @return BelongsTo<PipelineStep, $this>
     */
    public function pipelineStep(): BelongsTo
    {
        return $this->belongsTo(PipelineStep::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AssetType::class,
            'meta' => 'array',
        ];
    }
}
