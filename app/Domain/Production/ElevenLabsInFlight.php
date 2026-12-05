<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Domain\Audio\AudioScript;
use App\Domain\Audio\SceneAudioGenerator;
use App\Domain\Music\MusicGenerator;
use App\Domain\Music\MusicTrack;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Jobs\Music\GenerateMusic;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * ElevenLabs credits of the calls in flight now, for the shared quota gate (decisions 60 and 80): scene audio and
 * background music spend the same account credits, so each gate counts the `running` steps of both kinds
 * ({@see total()}), under the same `quota:elevenlabs` lock.
 *
 * - audio: `running` `audio` steps younger than {@see SceneAudioGenerator::staleRunningSeconds()}, at the credits of
 *   their scene as computed now;
 * - music: `running` `music` steps younger than {@see GenerateMusic::STALE_RUNNING_SECONDS}, at the credits each was
 *   checked with ({@see MusicGenerator::runningCreditsKey()}), else its track's current credits.
 *
 * Depends on neither generator (both depend on it), so the container never meets a cycle.
 *
 * Accepted risk (T14d L4): for a moment a call can be counted twice. Once ElevenLabs answers, its credits are already
 * in the account's `character_count`, but the step stays `running` (counted here too) until the transaction that
 * records its cost marks it `done`; a subscription reading taken during that window sees both. The gate then asks
 * for more credits than needed and may pause a step early (until the next reading or «Retomar»); it never lets a
 * call through that the account cannot cover, so it never overspends.
 */
final readonly class ElevenLabsInFlight
{
    /**
     * Credits of every ElevenLabs call in flight (audio and music), except `$except`.
     */
    public function total(?PipelineStep $except = null): int
    {
        return $this->audio($except) + $this->music($except);
    }

    public function audio(?PipelineStep $except = null): int
    {
        return (int) $this->running(PipelineStepName::Audio, SceneAudioGenerator::staleRunningSeconds(), $except)
            ->sum(fn (PipelineStep $step): int => self::audioCredits($step));
    }

    public function music(?PipelineStep $except = null): int
    {
        return (int) $this->running(PipelineStepName::Music, GenerateMusic::STALE_RUNNING_SECONDS, $except)
            ->sum(function (PipelineStep $step): int {
                $stored = Cache::get(MusicGenerator::runningCreditsKey($step));

                return is_int($stored) && $stored >= 0 ? $stored : self::musicCredits($step);
            });
    }

    /**
     * Credits of the scene of an audio step, as {@see AudioScript::credits()} (0 when the scene is gone).
     */
    public static function audioCredits(PipelineStep $step): int
    {
        if ($step->scene_key === null) {
            return 0;
        }

        $video = Video::query()->find($step->video_id);
        $revision = $video === null ? null : ScriptRevision::query()->find($video->script_revision_id);
        if ($revision === null) {
            return 0;
        }

        $script = AudioScript::for($revision);
        $scene = $script->scenes->find($step->scene_key);

        return $scene === null ? 0 : $script->credits($scene);
    }

    /**
     * Credits of a music step's track (0 when its revision has no `music`).
     */
    public static function musicCredits(PipelineStep $step): int
    {
        $video = Video::query()->find($step->video_id);

        return $video === null ? 0 : (MusicTrack::for($video)?->credits() ?? 0);
    }

    /**
     * @return Collection<int, PipelineStep>
     */
    private function running(PipelineStepName $name, int $staleSeconds, ?PipelineStep $except): Collection
    {
        return PipelineStep::query()
            ->where('step', $name)
            ->where('status', PipelineStepStatus::Running)
            ->where('started_at', '>=', now()->subSeconds($staleSeconds))
            ->when($except !== null, fn (Builder $query): Builder => $query->whereKeyNot($except?->getKey()))
            ->get();
    }
}
