<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Costs\QuotaGate;
use App\Exceptions\ImmutableRecordException;
use Database\Factories\ProviderQuotaApprovalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Extra provider units (e.g. ElevenLabs credits) approved above the plan's quota for one billing cycle, identified
 * by `cycle_resets_at` (UTC, second precision). Valid for every video until the cycle resets (decision 60).
 * Written by {@see QuotaGate::approve()}. Immutable (decision 41).
 */
#[Fillable([
    'provider',
    'cycle_resets_at',
    'extra_units',
    'approved_by',
    'approved_at',
    'note',
])]
final class ProviderQuotaApproval extends Model
{
    /** @use HasFactory<ProviderQuotaApprovalFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    protected static function booted(): void
    {
        self::updating(static function (self $approval): never {
            throw ImmutableRecordException::cannotUpdate($approval);
        });

        self::deleting(static function (self $approval): never {
            throw ImmutableRecordException::cannotDelete($approval);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cycle_resets_at' => 'datetime',
            'extra_units' => 'integer',
            'approved_at' => 'datetime',
        ];
    }
}
