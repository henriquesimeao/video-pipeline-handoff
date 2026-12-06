<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The `render` steps of a video (decision 92): one per scene (`scene_key` = scene id) and one without scene for the
 * assembly. Steps are never deleted and recreated (assets point to them): «Renderizar de novo» resets them.
 *
 * While a step's job polls the render service, the submitted job (id, output, frames…) is kept in the cache
 * ({@see stateKey()}) and its last progress too ({@see progressKey()}); a lost entry only makes the next poll submit
 * again with the same id, which the service answers with the current status.
 */
final class RenderSteps
{
    public const int DEFAULT_POLL_SECONDS = 10;

    public const int DEFAULT_MAX_WAIT_SECONDS = 7_200;

    /** Wait before polling again after a retryable error (service restarting, connection refused). */
    public const int ERROR_POLL_SECONDS = 30;

    public static function pollSeconds(): int
    {
        $seconds = config('pipeline.render.poll_seconds');

        return is_int($seconds) && $seconds >= 1 ? $seconds : self::DEFAULT_POLL_SECONDS;
    }

    public static function maxWaitSeconds(): int
    {
        $seconds = config('pipeline.render.max_wait_seconds');

        return is_int($seconds) && $seconds >= 60 ? $seconds : self::DEFAULT_MAX_WAIT_SECONDS;
    }

    public static function stateKey(PipelineStep|string $step): string
    {
        return 'render-state:'.($step instanceof PipelineStep ? (string) $step->getKey() : $step);
    }

    public static function progressKey(PipelineStep|string $step): string
    {
        return 'render-progress:'.($step instanceof PipelineStep ? (string) $step->getKey() : $step);
    }

    /**
     * Progress of a running step, 0–1, as last read from the service; null when unknown.
     */
    public static function progress(PipelineStep $step): ?float
    {
        $progress = Cache::get(self::progressKey($step));

        return is_float($progress) || is_int($progress) ? max(0.0, min(1.0, (float) $progress)) : null;
    }

    public static function forgetState(PipelineStep|string $step): void
    {
        Cache::forget(self::stateKey($step));
        Cache::forget(self::progressKey($step));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function putState(PipelineStep $step, array $state): void
    {
        Cache::put(self::stateKey($step), $state, self::maxWaitSeconds() + 3_600);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function state(PipelineStep $step): ?array
    {
        $state = Cache::get(self::stateKey($step));

        /** @var array<string, mixed>|null */
        return is_array($state) ? $state : null;
    }

    /**
     * The video's scene render steps (any order).
     *
     * @return list<PipelineStep>
     */
    public static function sceneSteps(Video $video): array
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Render)
            ->whereNotNull('scene_key')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * The video's assembly step (`render` without scene), if it was created.
     */
    public static function assemblyStep(Video $video): ?PipelineStep
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Render)
            ->whereNull('scene_key')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * `pending` → `running` (attempts + 1, `started_at` now), only when still `pending`.
     *
     * @return bool whether this call claimed the step
     */
    public static function claim(PipelineStep $step): bool
    {
        $claimed = PipelineStep::query()
            ->whereKey($step->getKey())
            ->where('status', PipelineStepStatus::Pending->value)
            ->update([
                'status' => PipelineStepStatus::Running->value,
                'attempts' => DB::raw('attempts + 1'),
                'error' => null,
                'started_at' => now(),
                'finished_at' => null,
                'updated_at' => now(),
            ]);

        $step->refresh();

        return $claimed === 1;
    }

    /**
     * Whether the step has been running for longer than {@see maxWaitSeconds()}.
     */
    public static function timedOut(PipelineStep $step): bool
    {
        $startedAt = $step->getAttribute('started_at');

        return $startedAt instanceof \DateTimeInterface
            && CarbonImmutable::instance($startedAt)->addSeconds(self::maxWaitSeconds())->lt(CarbonImmutable::now());
    }

    /**
     * Final failure of the step (the video stays as it is; «Renderizar de novo» resets it).
     */
    public static function fail(PipelineStep $step, string $message): void
    {
        $step->forceFill([
            'status' => PipelineStepStatus::Failed,
            'error' => $message,
            'finished_at' => now(),
        ])->save();

        self::forgetState($step);
    }

    /**
     * Render id of a scene: `scene-<input_hash>` on the first attempt of the step, `scene-<input_hash>-a<n>` on the
     * next ones — the service keeps a failed job under its id, so a new attempt needs a new id.
     */
    public static function sceneRenderId(string $inputHash, int $attempts): string
    {
        return 'scene-'.$inputHash.($attempts > 1 ? '-a'.$attempts : '');
    }

    /**
     * Assembly id of a video: one per attempt of its assembly step.
     */
    public static function assemblyId(Video $video, int $attempts): string
    {
        return 'final-'.$video->getKey().'-'.max(1, $attempts);
    }
}
