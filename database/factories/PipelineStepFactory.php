<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a pending `import` step without estimate.
 *
 * @extends Factory<PipelineStep>
 */
final class PipelineStepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'video_id' => Video::factory(),
            'step' => PipelineStepName::Import,
            'scene_key' => null,
            'status' => PipelineStepStatus::Pending,
            'attempts' => 0,
            'estimated_cost_usd' => null,
            'error' => null,
            'started_at' => null,
            'finished_at' => null,
        ];
    }

    public function step(PipelineStepName $step, ?string $sceneKey = null): static
    {
        return $this->state(['step' => $step, 'scene_key' => $sceneKey]);
    }

    /**
     * Audio of one scene (e.g. `s001`), or of the whole video when no scene is given.
     */
    public function audio(?string $sceneKey = null): static
    {
        return $this->step(PipelineStepName::Audio, $sceneKey);
    }

    public function status(PipelineStepStatus $status): static
    {
        return $this->state(['status' => $status]);
    }

    public function pending(): static
    {
        return $this->status(PipelineStepStatus::Pending);
    }

    public function running(): static
    {
        return $this->status(PipelineStepStatus::Running)->state(['started_at' => now(), 'attempts' => 1]);
    }

    public function done(): static
    {
        return $this->status(PipelineStepStatus::Done)
            ->state(['started_at' => now()->subMinute(), 'finished_at' => now(), 'attempts' => 1]);
    }

    public function failed(string $error = 'Falha simulada.'): static
    {
        return $this->status(PipelineStepStatus::Failed)
            ->state(['error' => $error, 'started_at' => now()->subMinute(), 'finished_at' => now(), 'attempts' => 1]);
    }

    public function paused(): static
    {
        return $this->status(PipelineStepStatus::Paused);
    }

    /**
     * Cost estimated before the step runs, in USD (decimal string, up to 4 decimals).
     */
    public function estimated(string $usd): static
    {
        return $this->state(['estimated_cost_usd' => $usd]);
    }
}
