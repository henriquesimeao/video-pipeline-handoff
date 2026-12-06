<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use Illuminate\Support\Facades\Cache;

/**
 * Per-step state of the scene image jobs, kept in the cache (default store; Redis in the stack):
 *
 * - **queued** ({@see QUEUED_TTL_SECONDS}): a job for the step is in the queue, running, or waiting a retry. Taken
 *   atomically with `Cache::add()` before dispatching, refreshed when the job releases itself, removed when the job
 *   ends. {@see VisualProduction} never queues a step that has it. It only avoids duplicate queue entries: the
 *   single paid call per step is guaranteed by the atomic claim in {@see SceneImageGenerator}, not by this marker
 *   (nor by `ShouldBeUnique`, which batches skip). If the marker outlives a lost job, the step is queued again only
 *   after the TTL.
 * - **redo** ({@see REDO_TTL_SECONDS}): «Refazer imagem» was asked; reuse is skipped until a new image is stored,
 *   so a retry or a resume after a redo still generates a new image.
 * - **unreadable**: how many paid answers of the current generation could not be used (M1: at most one retry).
 */
final class SceneImageMarkers
{
    /** Covers a long batch backlog plus the retry waits; refreshed on every release. */
    public const int QUEUED_TTL_SECONDS = 43_200;

    public const int REDO_TTL_SECONDS = 604_800;

    public const int UNREADABLE_TTL_SECONDS = 86_400;

    /**
     * Takes the queued marker; false when the step already has one (a job is queued, running or waiting a retry).
     */
    public static function markQueued(string $stepId): bool
    {
        return Cache::add(self::queuedKey($stepId), now()->getTimestamp(), self::QUEUED_TTL_SECONDS);
    }

    public static function isQueued(string $stepId): bool
    {
        return Cache::has(self::queuedKey($stepId));
    }

    /**
     * Extends the queued marker while the job waits (release).
     */
    public static function refreshQueued(string $stepId): void
    {
        Cache::put(self::queuedKey($stepId), now()->getTimestamp(), self::QUEUED_TTL_SECONDS);
    }

    public static function clearQueued(string $stepId): void
    {
        Cache::forget(self::queuedKey($stepId));
    }

    public static function markRedo(string $stepId): void
    {
        Cache::put(self::redoKey($stepId), now()->getTimestamp(), self::REDO_TTL_SECONDS);
    }

    public static function hasRedo(string $stepId): bool
    {
        return Cache::has(self::redoKey($stepId));
    }

    public static function clearRedo(string $stepId): void
    {
        Cache::forget(self::redoKey($stepId));
    }

    /**
     * «Usar imagem» on a character scene (decision 104): the step draws the image from the character's references
     * instead of a bank clip, until an image is stored (then the asset's `meta.manual` keeps the choice).
     */
    public static function markUseImage(string $stepId): void
    {
        Cache::put(self::useImageKey($stepId), now()->getTimestamp(), self::REDO_TTL_SECONDS);
    }

    public static function hasUseImage(string $stepId): bool
    {
        return Cache::has(self::useImageKey($stepId));
    }

    public static function clearUseImage(string $stepId): void
    {
        Cache::forget(self::useImageKey($stepId));
    }

    private static function useImageKey(string $stepId): string
    {
        return "visual:use-image:{$stepId}";
    }

    /**
     * Counts one more unusable paid answer for the step and returns the new count.
     */
    public static function addUnreadable(string $stepId): int
    {
        $key = self::unreadableKey($stepId);
        Cache::add($key, 0, self::UNREADABLE_TTL_SECONDS);
        $count = Cache::increment($key);

        return is_int($count) ? $count : 1;
    }

    public static function clearUnreadable(string $stepId): void
    {
        Cache::forget(self::unreadableKey($stepId));
    }

    private static function queuedKey(string $stepId): string
    {
        return "visual:queued:{$stepId}";
    }

    private static function redoKey(string $stepId): string
    {
        return "visual:redo:{$stepId}";
    }

    private static function unreadableKey(string $stepId): string
    {
        return "visual:unreadable:{$stepId}";
    }
}
