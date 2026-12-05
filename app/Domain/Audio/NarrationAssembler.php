<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Scripts\ScriptChecksum;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Events\VideoAudioCompleted;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Completion of a video's audio: when every `audio` step is `done`, joins the scene WAVs into
 * `videos/<video_id>/narration.wav` with the pause rule ({@see ScriptScenes::pauseBeforeMs()}), sets
 * `videos.duration_ms` = sum of the scene durations + pauses, and dispatches {@see VideoAudioCompleted}.
 * The video status is not changed.
 *
 * Runs once per set of scene assets: the narration asset (`audio`, `scene_key` null) stores in `input_hash` the
 * fingerprint of what it was built from (scene ids, asset ids and file checksums in order, and the pauses). Concurrent
 * last jobs serialise on a lock per video and the second one finds the same fingerprint; redoing a scene creates new
 * assets, so completion runs again.
 */
final readonly class NarrationAssembler
{
    private const int LOCK_SECONDS = 600;

    private const int LOCK_WAIT_SECONDS = 120;

    public function __construct(private SceneAudioAssets $assets) {}

    public static function lockKey(string $videoId): string
    {
        return "audio-completion:{$videoId}";
    }

    /**
     * @return bool whether the narration was built (and the event dispatched) by this call
     */
    public function completeIfReady(Video $video): bool
    {
        return Cache::lock(self::lockKey((string) $video->getKey()), self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, fn (): bool => $this->complete($video));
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

        foreach ($script->scenes->scenes as $scene) {
            $audio = $this->assets->latest($video, $scene->sceneId, AssetType::Audio);

            if ($audio === null || ! $disk->exists($audio->path)) {
                Log::warning('Audio steps are done but a scene audio file is missing; narration not built.', [
                    'video_id' => $video->getKey(),
                    'scene_id' => $scene->sceneId,
                ]);

                return false;
            }

            $pause = $script->scenes->pauseBeforeMs($scene, $style);
            $sceneMs = SceneAudioAssets::meta($audio)['duration_ms'] ?? null;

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
            return false;
        }

        Wav::concatToFile($paths, $pauses, $disk->path($narrationPath));
        $checksum = (string) hash_file('sha256', $disk->path($narrationPath));

        DB::transaction(function () use ($video, $narrationPath, $checksum, $inputHash, $durationMs, $paths): void {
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
                    'sample_rate' => TtsResult::SAMPLE_RATE,
                    'scene_count' => count($paths),
                ],
                'checksum' => $checksum,
                'input_hash' => $inputHash,
            ]);

            $video->forceFill(['duration_ms' => $durationMs])->save();
        });

        VideoAudioCompleted::dispatch($video->refresh());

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
