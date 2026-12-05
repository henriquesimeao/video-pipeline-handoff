<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Jobs\Audio\GenerateSceneAudio;
use Illuminate\Support\Facades\Cache;

/**
 * Cache markers of the audio queue (T09b L1, L2, M5), so the panel and {@see AudioProduction} know what is already
 * on its way and never queue a step twice:
 *
 * - **queued** (per step): set atomically when a job for the step is queued ({@see claim()}), kept while the job waits
 *   for a retry or for a busy lock, removed when the job leaves the step `done`, `paused` or `failed`. A step with a
 *   marker is never queued again; «Refazer áudio» and «Tentar de novo» say so instead of queueing a job that would be
 *   dropped. The marker expires after {@see QUEUED_TTL_SECONDS} so a job removed by hand from the queue does not block
 *   the step forever.
 * - **chain** (per video): set while a chain of a stitching model runs (decision 51), removed by its last job, so a
 *   video never has two chains at once.
 * - **force** (per step): «Refazer áudio» asked for a new generation (no reuse). It survives a failed attempt, so
 *   «Tentar de novo» generates again, and is consumed once the new files are attached to the video.
 *
 * {@see GenerateSceneAudio} is not `ShouldBeUnique`: its unique lock would silently drop a dispatch made while the
 * lock was still held. These markers plus the in-flight guard of {@see SceneAudioGenerator} replace it.
 */
final class AudioStepMarkers
{
    /** Longest wait of a queued step (long chains wait their turn). */
    public const int QUEUED_TTL_SECONDS = 86_400;

    public const int CHAIN_TTL_SECONDS = 86_400;

    /** «Refazer áudio» intent kept for «Tentar de novo» (7 days). */
    public const int FORCE_TTL_SECONDS = 604_800;

    /**
     * Marks the step queued; false when it already was (nothing changed).
     */
    public function claim(string $stepId): bool
    {
        return Cache::add(self::queuedKey($stepId), now()->getTimestamp(), self::QUEUED_TTL_SECONDS);
    }

    public function isQueued(string $stepId): bool
    {
        return Cache::has(self::queuedKey($stepId));
    }

    /**
     * Keeps the marker while the job waits to run again (retry or busy lock).
     */
    public function keep(string $stepId): void
    {
        Cache::put(self::queuedKey($stepId), now()->getTimestamp(), self::QUEUED_TTL_SECONDS);
    }

    public function release(string $stepId): void
    {
        Cache::forget(self::queuedKey($stepId));
    }

    /**
     * Marks a chain of the video as running; false when one already is.
     */
    public function claimChain(string $videoId, string $token): bool
    {
        return Cache::add(self::chainKey($videoId), $token, self::CHAIN_TTL_SECONDS);
    }

    public function chainRunning(string $videoId): bool
    {
        return Cache::has(self::chainKey($videoId));
    }

    /**
     * Ends the video's chain, only when `$token` is the running one.
     */
    public function endChain(string $videoId, string $token): void
    {
        if (Cache::get(self::chainKey($videoId)) === $token) {
            Cache::forget(self::chainKey($videoId));
        }
    }

    public function requestForce(string $stepId): void
    {
        Cache::put(self::forceKey($stepId), true, self::FORCE_TTL_SECONDS);
    }

    public function forceRequested(string $stepId): bool
    {
        return Cache::has(self::forceKey($stepId));
    }

    public function consumeForce(string $stepId): void
    {
        Cache::forget(self::forceKey($stepId));
    }

    public static function queuedKey(string $stepId): string
    {
        return "audio-step-queued:{$stepId}";
    }

    public static function chainKey(string $videoId): string
    {
        return "audio-chain:{$videoId}";
    }

    public static function forceKey(string $stepId): string
    {
        return "audio-step-force:{$stepId}";
    }
}
