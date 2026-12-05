<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ProviderQuotaApproval;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: 10 000 extra ElevenLabs credits for a cycle that resets in 10 days.
 *
 * @extends Factory<ProviderQuotaApproval>
 */
final class ProviderQuotaApprovalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => 'elevenlabs',
            'cycle_resets_at' => now()->addDays(10)->startOfSecond(),
            'extra_units' => 10_000,
            'approved_by' => User::factory(),
            'approved_at' => now(),
            'note' => null,
        ];
    }

    public function forCycle(string $provider, CarbonInterface $resetsAt): static
    {
        return $this->state([
            'provider' => $provider,
            'cycle_resets_at' => $resetsAt->copy()->utc()->startOfSecond(),
        ]);
    }
}
