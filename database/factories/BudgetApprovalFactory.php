<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\BudgetApproval;
use App\Models\User;
use App\Models\Video;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BudgetApproval>
 */
final class BudgetApprovalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'video_id' => Video::factory(),
            'pipeline_step_id' => null,
            'budget_usd' => '20.00',
            'estimated_total_usd' => '25.0000',
            'approved_limit_usd' => '30.0000',
            'approved_by' => User::factory(),
            'approved_at' => now(),
            'note' => null,
        ];
    }

    public function limit(string $approvedLimitUsd): static
    {
        return $this->state(['approved_limit_usd' => $approvedLimitUsd]);
    }
}
