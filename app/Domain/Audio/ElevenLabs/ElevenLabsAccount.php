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
 *
 * Two paths:
 * - jobs: {@see subscription()} — the cached reading or a call (10 s timeout inside the quota lock); failures throw
 *   and are never cached;
 * - panel: {@see trySubscription()} — never blocks a page for long (T09b M6): one reading per request
 *   ({@see SubscriptionMemo}), a 5 s timeout, and a failed call is remembered for 60 s (no call in that window,
 *   "indisponível" shown), so an outage costs at most one call per minute.
 */
final readonly class ElevenLabsAccount
{
    public const string PROVIDER = 'elevenlabs';

    public const string CACHE_KEY = 'elevenlabs:subscription';

    /** Set for {@see PANEL_FAILURE_SECONDS} after a failed panel read. */
    public const string FAILURE_CACHE_KEY = 'elevenlabs:subscription:failed';

    /** Age accepted by the audio jobs before the quota check. */
    public const int JOB_MAX_AGE_SECONDS = 30;

    /** HTTP timeout of the read the audio jobs make inside the quota lock. */
    public const int JOB_TIMEOUT_SECONDS = 10;

    /** Age accepted by the panel (dashboard widget, video page, «Produzir» modal). */
    public const int PANEL_MAX_AGE_SECONDS = 300;

    /** HTTP timeout of a panel read. */
    public const int PANEL_TIMEOUT_SECONDS = 5;

    /** How long the panel stops calling after a failed read. */
    public const int PANEL_FAILURE_SECONDS = 60;

    public function __construct(private ElevenLabsClient $client, private SubscriptionMemo $memo) {}

    public function hasApiKey(): bool
    {
        return $this->client->hasApiKey();
    }

    /**
     * @param  int|null  $timeoutSeconds  HTTP timeout when a call is needed (default: the client's 120 s)
     *
     * @throws ElevenLabsException when the reading is too old and the API call fails
     */
    public function subscription(int $maxAgeSeconds, ?int $timeoutSeconds = null): Subscription
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $cached = self::cached($maxAgeSeconds, $now);

        if ($cached !== null) {
            return $cached[0];
        }

        $subscription = $this->client->subscription($timeoutSeconds);
        Cache::put(self::CACHE_KEY, self::toCache($subscription, $now), self::PANEL_MAX_AGE_SECONDS);

        return $subscription;
    }

    /**
     * Panel read: null instead of an exception (the panel shows "indisponível"). At most one call per request, a
     * 5 s timeout, and no call for 60 s after a failure.
     */
    public function trySubscription(int $maxAgeSeconds = self::PANEL_MAX_AGE_SECONDS): ?Subscription
    {
        if (! $this->hasApiKey()) {
            return null;
        }

        $now = CarbonImmutable::now()->getTimestamp();
        $memoised = $this->memo->get($maxAgeSeconds, $now);
        if ($memoised !== null) {
            return $memoised;
        }

        $entry = self::cached($maxAgeSeconds, $now);
        if ($entry !== null) {
            $this->memo->put($entry[0], $entry[1]);

            return $entry[0];
        }

        if ($this->memo->failed() || Cache::has(self::FAILURE_CACHE_KEY)) {
            return null;
        }

        try {
            $subscription = $this->client->subscription(self::PANEL_TIMEOUT_SECONDS);
        } catch (ElevenLabsException) {
            $this->memo->markFailed();
            Cache::put(self::FAILURE_CACHE_KEY, true, self::PANEL_FAILURE_SECONDS);

            return null;
        }

        Cache::put(self::CACHE_KEY, self::toCache($subscription, $now), self::PANEL_MAX_AGE_SECONDS);
        $this->memo->put($subscription, $now);

        return $subscription;
    }

    /**
     * Drops the cached reading, the request's memo and the failure marker (after credits were spent or approved).
     */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget(self::FAILURE_CACHE_KEY);
        $this->memo->forget();
    }

    /**
     * The cached reading and when it was taken, when it is at most `$maxAgeSeconds` old.
     *
     * @return array{Subscription, int}|null
     */
    private static function cached(int $maxAgeSeconds, int $now): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (! is_array($cached) || ! is_int($cached['at'] ?? null) || $cached['at'] < $now - $maxAgeSeconds) {
            return null;
        }

        $subscription = self::fromCache($cached);

        return $subscription === null ? null : [$subscription, $cached['at']];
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
