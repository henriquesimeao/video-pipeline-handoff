<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Scripts\ScriptChecksum;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Events\VideoAudioCompleted;
use App\Jobs\Audio\GenerateSceneAudio;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Completion of a video's audio: when every `audio` step is `done`, joins the scene WAVs into
 * `videos/<video_id>/narration.wav` with the pause rule ({@see ScriptScenes::pauseBeforeMs()}), sets
 * `videos.duration_ms` = sum of the scene durations + pauses, and dispatches {@see VideoAudioCompleted} (after the
 * lock is released). The video status is not changed.
 *
 * Runs once per set of scene assets: the narration asset (`audio`, `scene_key` null) stores in `input_hash` the
 * fingerprint of what it was built from (scene ids, asset ids and file checksums in order, and the pauses). Concurrent
 * last jobs serialise on a lock per video and the second one finds the same fingerprint; redoing a scene creates new
 * assets, so completion runs again.
 *
 * A failure here is never blamed on a scene (T09b L3): a missing scene file or any error while building is logged
 * and kept as the video's completion problem ({@see problem()}, shown on the video page) until a later completion
 * succeeds. Only a busy lock is thrown, so the job can try again later.
 */
final readonly class NarrationAssembler
{
    /** Longer than building a 40-minute narration (streamed, a few seconds). */
    private const int LOCK_SECONDS = 600;

    /** Part of the audio job's time budget ({@see GenerateSceneAudio}). */
    public const int LOCK_WAIT_SECONDS = 20;

    private const int PROBLEM_TTL_SECONDS = 2_592_000;

    public function __construct(private SceneAudioAssets $assets) {}

    public static function lockKey(string $videoId): string
    {
        return "audio-completion:{$videoId}";
    }

    public static function problemKey(string $videoId): string
    {
        return "audio-completion-problem:{$videoId}";
    }

    /**
     * @return bool whether the narration was built (and the event dispatched) by this call
     *
     * @throws LockTimeoutException when another completion of the video holds the lock for too long
     */
    public function completeIfReady(Video $video): bool
    {
        $built = Cache::lock(self::lockKey((string) $video->getKey()), self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, function () use ($video): bool {
                try {
                    return $this->complete($video);
                } catch (Throwable $exception) {
                    Log::error('Building the full narration failed.', [
                        'video_id' => $video->getKey(),
                        'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
                    $this->recordProblem($video, sprintf(
                        'A narração completa não foi montada (%s): %s Use «Refazer áudio» numa cena para tentar de novo.',
                        class_basename($exception),
                        mb_strimwidth(trim($exception->getMessage()), 0, 300, '…'),
                    ));

                    return false;
                }
            });

        if ($built) {
            VideoAudioCompleted::dispatch($video->refresh());
        }

        return $built;
    }

    /**
     * Why the video's narration could not be built, in pt_BR; null when there is no problem.
     */
    public function problem(Video $video): ?string
    {
        $problem = Cache::get(self::problemKey((string) $video->getKey()));

        return is_string($problem) && $problem !== '' ? $problem : null;
    }

    public function recordProblem(Video $video, string $message): void
    {
        Cache::put(self::problemKey((string) $video->getKey()), $message, self::PROBLEM_TTL_SECONDS);
    }

    private function clearProblem(Video $video): void
    {
        Cache::forget(self::problemKey((string) $video->getKey()));
    }

    private function complete(Video $video): bool
    {
        $steps = PipelineStep::query()
            ->where('video_id', $video->getKey())
            ->where('step', PipelineStepName::Audio)
            ->get();

        if ($steps->isEmpty() || $steps->contains(fn (PipelineStep $step): bool => $step->status !== PipelineStepStatus::Done)) {
            return false;
        }

        $script = AudioScript::for(ScriptRevision::query()->findOrFail($video->script_revision_id));
        $style = $script->style();
        $disk = SceneAudioFiles::disk();

        $paths = [];
        $pauses = [];
        $fingerprint = [];
        $durationMs = 0;
        $sampleRate = null;

        foreach ($script->scenes->scenes as $scene) {
            $audio = $this->assets->latest($video, $scene->sceneId, AssetType::Audio);

            if ($audio === null || ! $disk->exists($audio->path)) {
                Log::warning('Audio steps are done but a scene audio file is missing; narration not built.', [
                    'video_id' => $video->getKey(),
                    'scene_id' => $scene->sceneId,
                ]);
                $this->recordProblem($video, sprintf(
                    'Todas as cenas têm áudio, mas o arquivo da cena %s não está no disco: a narração completa não foi montada. '
                    .'Use «Refazer áudio» nessa cena.',
                    $scene->sceneId,
                ));

                return false;
            }

            $meta = SceneAudioAssets::meta($audio);
            $pause = $script->scenes->pauseBeforeMs($scene, $style);
            $sceneMs = $meta['duration_ms'] ?? null;
            $sampleRate ??= is_int($meta['sample_rate'] ?? null) ? $meta['sample_rate'] : null;

            $paths[] = $disk->path($audio->path);
            $pauses[] = $pause;
            $fingerprint[] = [$scene->sceneId, (string) $audio->getKey(), $audio->checksum, $pause];
            $durationMs += $pause + (is_int($sceneMs) ? $sceneMs : 0);
        }

        if ($paths === []) {
            return false;
        }

        $inputHash = ScriptChecksum::forPayload(['narration' => $fingerprint]);
        $narrationPath = SceneAudioFiles::narrationPath((string) $video->getKey());

        $current = $this->narration($video);
        if ($current !== null && $current->input_hash === $inputHash && $disk->exists($current->path)) {
            $this->clearProblem($video);

            return false;
        }

        // Never rewritten in place (T14f H1): Wav::concatToFile() writes a temporary file next to it and renames it
        // into place, so a reader (the assembly, the player) never sees a half-written narration, and a failure
        // keeps the previous one intact.
        Wav::concatToFile($paths, $pauses, $disk->path($narrationPath));
        $checksum = (string) hash_file('sha256', $disk->path($narrationPath));

        DB::transaction(function () use ($video, $narrationPath, $checksum, $inputHash, $durationMs, $paths, $sampleRate): void {
            Asset::query()
                ->where('video_id', $video->getKey())
                ->where('type', AssetType::Audio)
                ->whereNull('scene_key')
                ->get()
                ->each(fn (Asset $asset): ?bool => $asset->delete());

            Asset::query()->create([
                'video_id' => $video->getKey(),
                'pipeline_step_id' => null,
                'type' => AssetType::Audio,
                'scene_key' => null,
                'disk' => SceneAudioFiles::DISK,
                'path' => $narrationPath,
                'meta' => [
                    'duration_ms' => $durationMs,
                    'sample_rate' => $sampleRate ?? TtsResult::SAMPLE_RATE,
                    'scene_count' => count($paths),
                ],
                'checksum' => $checksum,
                'input_hash' => $inputHash,
            ]);

            $video->forceFill(['duration_ms' => $durationMs])->save();
        });

        $this->clearProblem($video);

        return true;
    }

    /**
     * The video's full-narration asset (`audio` with `scene_key` null), if built.
     */
    public function narration(Video $video): ?Asset
    {
        return Asset::query()
            ->where('video_id', $video->getKey())
            ->where('type', AssetType::Audio)
            ->whereNull('scene_key')
            ->latest('created_at')
            ->first();
    }
}
