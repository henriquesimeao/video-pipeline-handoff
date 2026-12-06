<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer as RendererName;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The render steps of a video (decisions 92, 102): one per scene (`scene_key` = scene id) and one without scene for the
 * assembly, as `render` (the official render, with the video's engine) or `render_compare` (the comparison, with the
 * other engine, {@see engineFor()}). Steps are never deleted and recreated (assets point to them): «Renderizar de
 * novo» resets them.
 *
 * While a step's job polls the render service, the submitted job (id, output, frames, `submitted_at`…) is kept in the
 * cache ({@see stateKey()}) and its last progress too ({@see progressKey()}); a lost entry only makes the next poll
 * submit again with the same id, which the service answers with the current status. The last submitted job is also
 * kept apart ({@see lastKey()}), past a failure of the step, so «Renderizar de novo» can attach to a job the service
 * is still running instead of queueing a second one (there is no cancel endpoint).
 *
 * Deadlines (T14f M2): a job fails after {@see maxWaitSeconds()} of running in the service (from the service's
 * `started_at`) or after {@see maxQueueWaitSeconds()} queued in the service (from the submit). When the service cannot
 * be reached at all, the step fails once it has been running here for longer than both together
 * ({@see pastHardDeadline()}). The queue keeps a job until {@see retryUntilSeconds()} after its dispatch.
 */
final class RenderSteps
{
    /** Step names of a render: the official one and the comparison with the other engine (decision 102). */
    public const array NAMES = [PipelineStepName::Render, PipelineStepName::RenderCompare];

    public const int DEFAULT_POLL_SECONDS = 10;

    public const int DEFAULT_MAX_WAIT_SECONDS = 7_200;

    public const int DEFAULT_MAX_QUEUE_WAIT_SECONDS = 21_600;

    /** Wait before polling again after a retryable error (service restarting, connection refused). */
    public const int ERROR_POLL_SECONDS = 30;

    public static function pollSeconds(): int
    {
        $seconds = config('pipeline.render.poll_seconds');

        return is_int($seconds) && $seconds >= 1 ? $seconds : self::DEFAULT_POLL_SECONDS;
    }

    /**
     * Wait before repeating a call the service refused with 503 `busy` and a `Retry-After` (T18g): that many seconds,
     * at least 1 and at most {@see ERROR_POLL_SECONDS}.
     */
    public static function busySeconds(int $retryAfterSeconds): int
    {
        return max(1, min($retryAfterSeconds, self::ERROR_POLL_SECONDS));
    }

    public static function maxWaitSeconds(): int
    {
        $seconds = config('pipeline.render.max_wait_seconds');

        return is_int($seconds) && $seconds >= 60 ? $seconds : self::DEFAULT_MAX_WAIT_SECONDS;
    }

    public static function maxQueueWaitSeconds(): int
    {
        $seconds = config('pipeline.render.max_queue_wait_seconds');

        return is_int($seconds) && $seconds >= 60 ? $seconds : self::DEFAULT_MAX_QUEUE_WAIT_SECONDS;
    }

    /**
     * How long the queue keeps a render job after its dispatch (both deadlines plus half an hour of margin).
     */
    public static function retryUntilSeconds(): int
    {
        return self::maxQueueWaitSeconds() + self::maxWaitSeconds() + 1_800;
    }

    /**
     * Lifetime of the unique lock and of the cached states (longer than {@see retryUntilSeconds()}).
     */
    public static function jobLifetimeSeconds(): int
    {
        return self::maxQueueWaitSeconds() + self::maxWaitSeconds() + 3_600;
    }

    public static function stateKey(PipelineStep|string $step): string
    {
        return 'render-state:'.self::id($step);
    }

    public static function progressKey(PipelineStep|string $step): string
    {
        return 'render-progress:'.self::id($step);
    }

    public static function lastKey(PipelineStep|string $step): string
    {
        return 'render-last:'.self::id($step);
    }

    /**
     * Progress of a running step, 0–1, as last read from the service; null when unknown.
     */
    public static function progress(PipelineStep $step): ?float
    {
        $progress = Cache::get(self::progressKey($step));

        return is_float($progress) || is_int($progress) ? max(0.0, min(1.0, (float) $progress)) : null;
    }

    public static function putProgress(PipelineStep $step, float $progress): void
    {
        Cache::put(self::progressKey($step), $progress, self::jobLifetimeSeconds());
    }

    /**
     * Forgets the polling state (the last submitted job is kept, see {@see lastSubmitted()}).
     */
    public static function forgetState(PipelineStep|string $step): void
    {
        Cache::forget(self::stateKey($step));
        Cache::forget(self::progressKey($step));
    }

    /**
     * Stores the polling state; the submitted job is also remembered as the step's last one.
     *
     * @param  array<string, mixed>  $state  at least `id`; `submitted_at` (unix time) is added when missing
     */
    public static function putState(PipelineStep $step, array $state): void
    {
        $state['submitted_at'] ??= CarbonImmutable::now()->getTimestamp();

        Cache::put(self::stateKey($step), $state, self::jobLifetimeSeconds());
        Cache::put(self::lastKey($step), $state, self::jobLifetimeSeconds());
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function state(PipelineStep $step): ?array
    {
        $state = Cache::get(self::stateKey($step));

        /** @var array<string, mixed>|null */
        return is_array($state) && is_string($state['id'] ?? null) ? $state : null;
    }

    /**
     * The last job submitted for the step (also after the step failed or was reset); null once it finished.
     *
     * @return array<string, mixed>|null
     */
    public static function lastSubmitted(PipelineStep $step): ?array
    {
        $state = Cache::get(self::lastKey($step));

        /** @var array<string, mixed>|null */
        return is_array($state) && is_string($state['id'] ?? null) ? $state : null;
    }

    public static function forgetLast(PipelineStep|string $step): void
    {
        Cache::forget(self::lastKey($step));
    }

    /**
     * The video's scene render steps (any order) of the official render (`render`) or of the comparison
     * (`render_compare`).
     *
     * @return list<PipelineStep>
     */
    public static function sceneSteps(Video $video, PipelineStepName $name = PipelineStepName::Render): array
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', $name)
            ->whereNotNull('scene_key')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * The video's assembly step (`render` or `render_compare` without scene), if it was created.
     */
    public static function assemblyStep(Video $video, PipelineStepName $name = PipelineStepName::Render): ?PipelineStep
    {
        return PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', $name)
            ->whereNull('scene_key')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * Whether the step is a render step: the official render or the comparison (decision 102).
     */
    public static function isRenderStep(PipelineStep $step): bool
    {
        return in_array($step->step, self::NAMES, true);
    }

    /**
     * Engine a render step renders with: the video's renderer for `render`, the other one for `render_compare`.
     */
    public static function engineFor(PipelineStep $step, Video $video): RendererName
    {
        return $step->step === PipelineStepName::RenderCompare ? $video->renderer->other() : $video->renderer;
    }

    /**
     * Engine of a submitted job's state (`engine`); HyperFrames for states written before T16.
     *
     * @param  array<string, mixed>  $state
     */
    public static function stateEngine(array $state): RendererName
    {
        $engine = $state['engine'] ?? null;

        return is_string($engine) ? (RendererName::tryFrom($engine) ?? RendererName::HyperFrames) : RendererName::HyperFrames;
    }

    /**
     * The polling state of a run of the step, when it was submitted with the engine the step expects now (T16c M1).
     * A state of another engine (the video's renderer changed while the job ran) is dropped: the caller plans the
     * scene again with the expected engine, and the job of the other engine is never stored as this step's.
     *
     * @return array<string, mixed>|null
     */
    public static function stateFor(PipelineStep $step, RendererName $expected): ?array
    {
        $state = self::state($step);

        if ($state !== null && self::stateEngine($state) !== $expected) {
            self::forgetState($step);
            self::forgetLast($step);

            return null;
        }

        return $state;
    }

    public static function engineKey(PipelineStep|string $step): string
    {
        return 'render-engine:'.self::id($step);
    }

    /**
     * Remembers the engine the step's current run uses (shown on the video page, T16c L3).
     */
    public static function rememberEngine(PipelineStep $step, RendererName $engine): void
    {
        Cache::put(self::engineKey($step), $engine->value, self::jobLifetimeSeconds());
    }

    /**
     * The engine the step last ran with: the remembered one, else the engine of the render asset it produced; null
     * when it never ran.
     */
    public static function lastEngine(PipelineStep $step): ?RendererName
    {
        $remembered = self::rememberedEngine($step);
        if ($remembered !== null) {
            return $remembered;
        }

        $asset = Asset::query()
            ->where('pipeline_step_id', $step->getKey())
            ->where('type', AssetType::Render)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $asset === null ? null : RenderAssets::engine($asset);
    }

    /**
     * The engine remembered for the step's last run ({@see rememberEngine()}), without looking at its assets.
     */
    public static function rememberedEngine(PipelineStep $step): ?RendererName
    {
        $engine = Cache::get(self::engineKey($step));

        return is_string($engine) ? RendererName::tryFrom($engine) : null;
    }

    /**
     * Seconds between two times (never negative); null when one is missing.
     */
    public static function secondsBetween(?DateTimeInterface $from, ?DateTimeInterface $to): ?float
    {
        if ($from === null || $to === null) {
            return null;
        }

        return round(max(0.0, ((float) $to->format('U.u')) - ((float) $from->format('U.u'))), 3);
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
     * Whether the step has been running here for longer than both deadlines together: the service never answered
     * with a status that could be timed (it was unreachable the whole time).
     */
    public static function pastHardDeadline(PipelineStep $step): bool
    {
        $startedAt = $step->getAttribute('started_at');

        return $startedAt instanceof DateTimeInterface
            && CarbonImmutable::instance($startedAt)->addSeconds(self::maxQueueWaitSeconds() + self::maxWaitSeconds())->lt(CarbonImmutable::now());
    }

    /**
     * Whether a job queued in the service since the state's `submitted_at` has waited too long to start.
     *
     * @param  array<string, mixed>  $state
     */
    public static function queueTimedOut(array $state): bool
    {
        $submittedAt = $state['submitted_at'] ?? null;

        return is_int($submittedAt) && $submittedAt + self::maxQueueWaitSeconds() < CarbonImmutable::now()->getTimestamp();
    }

    /**
     * Whether a job the service started at `$startedAt` has been running too long.
     */
    public static function runTimedOut(?DateTimeInterface $startedAt): bool
    {
        return $startedAt !== null && CarbonImmutable::instance($startedAt)->addSeconds(self::maxWaitSeconds())->lt(CarbonImmutable::now());
    }

    /**
     * Whether a job still in the service's queue (`$queued`) or running there has passed its deadline: the pt_BR
     * failure message, or null. Queued: {@see maxQueueWaitSeconds()} from the state's `submitted_at`. Running:
     * {@see maxWaitSeconds()} from the service's `started_at` (from `submitted_at` when the service did not send it).
     *
     * @param  array<string, mixed>  $state
     */
    public static function overdue(string $what, bool $queued, ?DateTimeInterface $startedAt, array $state): ?string
    {
        if ($queued) {
            return self::queueTimedOut($state) ? RenderErrorMessage::queueTimedOut($what, self::maxQueueWaitSeconds()) : null;
        }

        $submittedAt = $state['submitted_at'] ?? null;
        $startedAt ??= is_int($submittedAt) ? CarbonImmutable::createFromTimestamp($submittedAt) : null;

        return self::runTimedOut($startedAt) ? RenderErrorMessage::timedOut($what, self::maxWaitSeconds()) : null;
    }

    /**
     * Final failure of the step (the video stays as it is; «Renderizar de novo» resets it). The last submitted job
     * is kept: the service may still be running it.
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
     * Render id of a scene (T14f M4): `scene-<first 40 hex of the input hash>-<step id without dashes>-a<attempt>`, at
     * most 128 characters. One service job per step and attempt — never shared between videos (reuse across videos
     * goes through the asset hash lookup) — and a new attempt gets a new id, since the service keeps a failed job
     * under its id.
     */
    public static function sceneRenderId(string $inputHash, string $stepId, int $attempts): string
    {
        return sprintf('scene-%s-%s-a%d', substr($inputHash, 0, 40), str_replace('-', '', $stepId), max(1, $attempts));
    }

    /**
     * Assembly id of a video: one per attempt of its assembly step (`final-…` for the official render, `compare-…` for
     * the comparison: the service ids are idempotent, the two must never meet).
     */
    public static function assemblyId(Video $video, int $attempts, PipelineStepName $name = PipelineStepName::Render): string
    {
        return ($name === PipelineStepName::RenderCompare ? 'compare-' : 'final-').$video->getKey().'-'.max(1, $attempts);
    }

    private static function id(PipelineStep|string $step): string
    {
        return $step instanceof PipelineStep ? (string) $step->getKey() : $step;
    }
}
