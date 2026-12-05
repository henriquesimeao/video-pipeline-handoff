<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use App\Domain\Costs\ProviderQuota;
use App\Domain\Costs\QuotaGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * The ElevenLabs account's credit usage (`GET /v1/user/subscription`), cached so the audio jobs (30 s) and the panel
 * (5 min) do not call the API on every check (decision 61: the quota is the account's, so it is read from the API).
 *
 * One cache entry holds the last reading and when it was taken; each caller says how old a reading it accepts.
 * Stored as scalars: the cache does not unserialize objects (`cache.serializable_classes` is false).
 * Failed readings are never cached.
 */
final readonly class ElevenLabsAccount
{
    public const string PROVIDER = 'elevenlabs';

    public const string CACHE_KEY = 'elevenlabs:subscription';

    /** Age accepted by the audio jobs before the quota check. */
    public const int JOB_MAX_AGE_SECONDS = 30;

    /** Age accepted by the panel (dashboard widget, video page, «Produzir» modal). */
    public const int PANEL_MAX_AGE_SECONDS = 300;

    public function __construct(private ElevenLabsClient $client) {}

    public function hasApiKey(): bool
    {
        return $this->client->hasApiKey();
    }

    /**
     * @throws ElevenLabsException when the reading is too old and the API call fails
     */
    public function subscription(int $maxAgeSeconds): Subscription
    {
        $cached = Cache::get(self::CACHE_KEY);
        $now = CarbonImmutable::now()->getTimestamp();

        if (is_array($cached) && is_int($cached['at'] ?? null) && $cached['at'] >= $now - $maxAgeSeconds) {
            $subscription = self::fromCache($cached);
            if ($subscription !== null) {
                return $subscription;
            }
        }

        $subscription = $this->client->subscription();
        Cache::put(self::CACHE_KEY, self::toCache($subscription, $now), self::PANEL_MAX_AGE_SECONDS);

        return $subscription;
    }

    /**
     * Same as {@see subscription()}, null instead of an exception (the panel shows "indisponível").
     */
    public function trySubscription(int $maxAgeSeconds = self::PANEL_MAX_AGE_SECONDS): ?Subscription
    {
        if (! $this->hasApiKey()) {
            return null;
        }

        try {
            return $this->subscription($maxAgeSeconds);
        } catch (ElevenLabsException) {
            return null;
        }
    }

    /**
     * Drops the cached reading (after credits were spent).
     */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * The reading as a quota for {@see QuotaGate}; null when ElevenLabs did not say when the cycle
     * resets (no cycle, so no approvals are possible).
     */
    public static function quota(Subscription $subscription): ?ProviderQuota
    {
        if ($subscription->resetsAt === null) {
            return null;
        }

        return new ProviderQuota(
            self::PROVIDER,
            max(0, $subscription->characterCount),
            max(0, $subscription->characterLimit),
            $subscription->resetsAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function toCache(Subscription $subscription, int $at): array
    {
        return [
            'at' => $at,
            'character_count' => $subscription->characterCount,
            'character_limit' => $subscription->characterLimit,
            'resets_at' => $subscription->resetsAt?->getTimestamp(),
            'tier' => $subscription->tier,
            'status' => $subscription->status,
            'can_extend_character_limit' => $subscription->canExtendCharacterLimit,
            'max_credit_limit_extension' => $subscription->maxCreditLimitExtension,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $cached
     */
    private static function fromCache(array $cached): ?Subscription
    {
        $count = $cached['character_count'] ?? null;
        $limit = $cached['character_limit'] ?? null;
        $resetsAt = $cached['resets_at'] ?? null;
        $extension = $cached['max_credit_limit_extension'] ?? null;

        if (! is_int($count) || ! is_int($limit)) {
            return null;
        }

        return new Subscription(
            characterCount: $count,
            characterLimit: $limit,
            resetsAt: is_int($resetsAt) ? CarbonImmutable::createFromTimestampUTC($resetsAt) : null,
            tier: is_string($cached['tier'] ?? null) ? $cached['tier'] : null,
            status: is_string($cached['status'] ?? null) ? $cached['status'] : null,
            canExtendCharacterLimit: ($cached['can_extend_character_limit'] ?? false) === true,
            maxCreditLimitExtension: is_int($extension) || $extension === 'unlimited' ? $extension : null,
        );
    }
}
