<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use Illuminate\Container\Attributes\Scoped;

/**
 * The panel's reading of the ElevenLabs subscription for the current request (decision 61, T09b M6): every panel
 * read in one request (widget, video page, «Produzir», approvals) shares it, so a page makes at most one call.
 *
 * Scoped: the container drops it after each request and before each queued job, so it never outlives a request.
 * Holds data only (not the client), so a config change between requests is always seen.
 */
#[Scoped]
final class SubscriptionMemo
{
    private ?Subscription $subscription = null;

    private ?int $readAt = null;

    private bool $failed = false;

    /**
     * The memoised reading when it is at most `$maxAgeSeconds` old.
     */
    public function get(int $maxAgeSeconds, int $now): ?Subscription
    {
        return $this->subscription !== null && $this->readAt !== null && $this->readAt >= $now - $maxAgeSeconds
            ? $this->subscription
            : null;
    }

    public function put(Subscription $subscription, int $readAt): void
    {
        $this->subscription = $subscription;
        $this->readAt = $readAt;
        $this->failed = false;
    }

    /**
     * Whether a read already failed in this request (the panel does not try again).
     */
    public function failed(): bool
    {
        return $this->failed;
    }

    public function markFailed(): void
    {
        $this->failed = true;
    }

    public function forget(): void
    {
        $this->subscription = null;
        $this->readAt = null;
        $this->failed = false;
    }
}
