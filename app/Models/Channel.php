<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Renderer;
use Database\Factories\ChannelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * YouTube channel. Owns the voice (fixed), the optional character, templates, default renderer and budgets.
 *
 * `style` holds colors, fonts and logo, e.g. `{"colors": {"primary": "#1e40af"}, "fonts": {"heading": "Inter"}, "logo": null}`.
 */
#[Fillable([
    'name',
    'slug',
    'language',
    'voice_id',
    'character_id',
    'default_renderer',
    'style',
    'bible',
    'youtube_channel_ref',
    'budget_long_usd',
    'budget_short_usd',
])]
final class Channel extends Model
{
    /** @use HasFactory<ChannelFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * @return BelongsTo<Voice, $this>
     */
    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }

    /**
     * @return BelongsTo<Character, $this>
     */
    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /**
     * Channel-specific templates (globals are not included; see {@see Template::resolveFor()}).
     *
     * @return HasMany<Template, $this>
     */
    public function templates(): HasMany
    {
        return $this->hasMany(Template::class);
    }

    /**
     * @return HasMany<Script, $this>
     */
    public function scripts(): HasMany
    {
        return $this->hasMany(Script::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'default_renderer' => Renderer::class,
            'style' => 'array',
            'budget_long_usd' => 'decimal:2',
            'budget_short_usd' => 'decimal:2',
        ];
    }
}
