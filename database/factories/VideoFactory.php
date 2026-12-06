<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Renderer;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;
use App\Models\ScriptRevision;
use App\Models\Video;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the long video of a new revision, in draft.
 *
 * @extends Factory<Video>
 */
final class VideoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'script_revision_id' => ScriptRevision::factory(),
            'kind' => VideoKind::Long,
            'short_key' => null,
            'renderer' => Renderer::HyperFrames,
            'test_mode' => false,
            'status' => VideoStatus::Draft,
            'duration_ms' => null,
            'youtube_video_id' => null,
            'published_at' => null,
        ];
    }

    public function long(): static
    {
        return $this->state(['kind' => VideoKind::Long, 'short_key' => null]);
    }

    /**
     * A Short of the revision, identified by its `short_id` in the script (e.g. `sh01`).
     */
    public function short(string $shortKey = 'sh01'): static
    {
        return $this->state(['kind' => VideoKind::Short, 'short_key' => $shortKey]);
    }

    public function status(VideoStatus $status): static
    {
        return $this->state(['status' => $status]);
    }

    public function producing(): static
    {
        return $this->status(VideoStatus::Producing);
    }

    public function pausedBudget(): static
    {
        return $this->status(VideoStatus::PausedBudget);
    }

    /**
     * A test video (decision 93): narration at 24 kHz, never uploaded.
     */
    public function testMode(): static
    {
        return $this->state(['test_mode' => true]);
    }
}
