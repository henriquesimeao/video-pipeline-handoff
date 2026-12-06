<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * What «Renderizar» will do (the confirmation modal): every planned scene, the ones whose render is reused (an
 * existing scene render with the same input hash and its file on disk), and the estimates of time and disk space.
 *
 * Time: seconds of video of the scenes to render × `pipeline.render.seconds_per_video_second` (≈ 2, measured in
 * T14a); the assembly is a small part of it. Disk: the intermediate scene files at `scene_video_bitrate` plus the
 * delivery file at about 8.4 Mbit/s (8 Mbit/s video + 384 kbit/s audio, decision 75).
 */
final readonly class RenderPlan
{
    /** Delivery file rate in bit/s (decision 75). */
    public const int FINAL_BITS_PER_SECOND = 8_384_000;

    /**
     * @param  list<PlannedScene>  $scenes
     * @param  list<string>  $reusedSceneIds
     */
    public function __construct(
        public array $scenes,
        public array $reusedSceneIds,
        public int $fps,
    ) {}

    public function sceneCount(): int
    {
        return count($this->scenes);
    }

    public function reusedCount(): int
    {
        return count($this->reusedSceneIds);
    }

    public function toRenderCount(): int
    {
        return $this->sceneCount() - $this->reusedCount();
    }

    public function totalFrames(): int
    {
        return array_sum(array_map(static fn (PlannedScene $scene): int => $scene->frames(), $this->scenes));
    }

    /**
     * Length of the final video, in seconds.
     */
    public function videoSeconds(): float
    {
        return $this->totalFrames() / $this->fps;
    }

    /**
     * Seconds of video of the scenes that will be rendered (not reused).
     */
    public function secondsToRender(): float
    {
        $frames = 0;
        foreach ($this->scenes as $scene) {
            if (! in_array($scene->sceneId, $this->reusedSceneIds, true)) {
                $frames += $scene->frames();
            }
        }

        return $frames / $this->fps;
    }

    public function estimatedSeconds(): int
    {
        $factor = config('pipeline.render.seconds_per_video_second');
        $factor = is_int($factor) || is_float($factor) ? max(0.0, (float) $factor) : 2.0;

        return (int) ceil($this->secondsToRender() * $factor);
    }

    /**
     * Disk space the render will write: the new scene files and the delivery file.
     */
    public function estimatedDiskBytes(): int
    {
        return (int) ceil($this->secondsToRender() * self::sceneBitsPerSecond() / 8 + $this->videoSeconds() * self::FINAL_BITS_PER_SECOND / 8);
    }

    private static function sceneBitsPerSecond(): int
    {
        $bitrate = config('pipeline.render.scene_video_bitrate');

        if (is_string($bitrate) && preg_match('/^(\d+(?:\.\d+)?)([kKmM]?)$/', $bitrate, $match) === 1) {
            $multiplier = match (strtolower($match[2])) {
                'm' => 1_000_000,
                'k' => 1_000,
                default => 1,
            };

            return (int) round((float) $match[1] * $multiplier);
        }

        return 20_000_000;
    }
}
