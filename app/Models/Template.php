<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\TemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Renderer-neutral visual template: a `key` plus the JSON Schema of its `params` (`params_schema`).
 * Each renderer adapter implements the template by `key`.
 *
 * `channel_id` null means a global template. A channel template with the same `key` overrides the global one
 * for that channel (decision 34). `key` is unique per channel and unique among globals; the database enforces
 * both (see the `global_key` generated column in the migration).
 */
#[Fillable([
    'channel_id',
    'key',
    'params_schema',
])]
#[Hidden(['global_key'])]
final class Template extends Model
{
    /** @use HasFactory<TemplateFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * Template used for `$key` on `$channel`: the channel's own template wins over the global one.
     * Soft-deleted templates never resolve.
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
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'params_schema' => 'array',
        ];
    }
}
