<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\Subscription;
use App\Domain\Costs\ProviderQuota;
use App\Domain\Costs\QuotaCheck;

/**
 * ElevenLabs credits a paused video needs to resume (decision 60): the credits of its scenes paused for the quota
 * plus the credits of the audio calls running now. `quota` is null when the account could not be read or did not
 * say when the cycle resets (no approval possible then); `check` is null with it.
 */
final readonly class QuotaNeed
{
    public function __construct(
        public ?Subscription $subscription,
        public ?ProviderQuota $quota,
        public int $credits,
        public ?QuotaCheck $check,
    ) {}

    public function shortfall(): int
    {
        return $this->check->shortfall ?? 0;
    }
}
