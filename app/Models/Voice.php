<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\VoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Text-to-speech voice. Each voice belongs to at most one channel (decision 28).
 *
 * `settings` holds the provider's fixed voice settings, e.g.
 * `{"stability": 0.5, "similarity_boost": 0.75, "style": 0, "use_speaker_boost": true}`.
 */
#[Fillable([
    'name',
    'provider',
    'provider_voice_id',
    'model_id',
    'language',
    'settings',
    'pronunciation_dict',
])]
final class Voice extends Model
{
    /** @use HasFactory<VoiceFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * @return HasOne<Channel, $this>
     */
    public function channel(): HasOne
    {
        return $this->hasOne(Channel::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }
}
