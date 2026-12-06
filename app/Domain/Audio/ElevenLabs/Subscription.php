<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use Carbon\CarbonImmutable;

/**
 * Account usage from `GET /v1/user/subscription` (decision 61: the real quota is the account's, including
 * usage outside this system). Credits = characters for TTS.
 */
final readonly class Subscription
{
    /**
     * Tiers that can generate `pcm_44100` (Pro and above; decision 66), lower case. Any other tier, or none, cannot.
     * Same list as the voice spike (`VoiceSpikeCommand` uses {@see canProducePcm44100()}).
     *
     * @var list<string>
     */
    public const array PCM_44100_TIERS = ['pro', 'scale', 'business', 'growing_business', 'enterprise'];

    /**
     * @param  int|'unlimited'|null  $maxCreditLimitExtension
     */
    public function __construct(
        public int $characterCount,
        public int $characterLimit,
        public ?CarbonImmutable $resetsAt,
        public ?string $tier,
        public ?string $status,
        public bool $canExtendCharacterLimit,
        public int|string|null $maxCreditLimitExtension,
    ) {}

    /**
     * @throws ElevenLabsServerError when `character_count` or `character_limit` is missing
     */
    public static function fromApi(mixed $data): self
    {
        $count = is_array($data) ? ($data['character_count'] ?? null) : null;
        $limit = is_array($data) ? ($data['character_limit'] ?? null) : null;

        if (! is_array($data) || ! is_int($count) || ! is_int($limit)) {
            throw ElevenLabsServerError::withoutStatus('invalid_response', 'subscription without character_count/character_limit.');
        }

        $reset = $data['next_character_count_reset_unix'] ?? null;
        $extension = $data['max_credit_limit_extension'] ?? null;

        return new self(
            characterCount: $count,
            characterLimit: $limit,
            resetsAt: is_int($reset) ? CarbonImmutable::createFromTimestampUTC($reset) : null,
            tier: is_string($data['tier'] ?? null) ? $data['tier'] : null,
            status: is_string($data['status'] ?? null) ? $data['status'] : null,
            canExtendCharacterLimit: ($data['can_extend_character_limit'] ?? false) === true,
            maxCreditLimitExtension: is_int($extension) || $extension === 'unlimited' ? $extension : null,
        );
    }

    /**
     * Credits left in the current cycle (never negative).
     */
    public function remaining(): int
    {
        return max(0, $this->characterLimit - $this->characterCount);
    }

    /**
     * Whether the plan can use the ElevenLabs Music API (paid plans only; decisions 74 and 93): any known tier
     * except `free`. An unknown tier counts as not allowed.
     */
    public function canComposeMusic(): bool
    {
        $tier = strtolower(trim((string) $this->tier));

        return $tier !== '' && $tier !== 'free';
    }

    /**
     * Whether the plan can produce the production format `pcm_44100` (decisions 53 and 66).
     */
    public function canProducePcm44100(): bool
    {
        return in_array(strtolower((string) $this->tier), self::PCM_44100_TIERS, true);
    }
}
