<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use App\Domain\Animations\Claude\AnthropicUsage;
use App\Domain\Costs\CostMath;

/**
 * The result of {@see AnimationPilot::run()}: every attempt in order, and the run's folder on the `local` disk.
 * `stopped` explains why the run ended before the last allowed attempt without a success (refusal, an HTTP error, the
 * renderer unreachable…); null otherwise.
 */
final readonly class PilotRun
{
    /**
     * @param  list<PilotAttempt>  $attempts
     */
    public function __construct(
        public string $runId,
        public string $runDir,
        public string $model,
        public string $effort,
        public array $attempts,
        public ?string $stopped = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->successful() !== null;
    }

    public function successful(): ?PilotAttempt
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt->succeeded()) {
                return $attempt;
            }
        }

        return null;
    }

    /**
     * The attempt whose page is kept: the successful one, else the last one that produced a page.
     */
    public function keptAttempt(): ?PilotAttempt
    {
        $kept = $this->successful();

        foreach (array_reverse($this->attempts) as $attempt) {
            $kept ??= $attempt->html !== null ? $attempt : null;
        }

        return $kept;
    }

    public function usage(): AnthropicUsage
    {
        $total = new AnthropicUsage(0, 0);

        foreach ($this->attempts as $attempt) {
            if ($attempt->usage !== null) {
                $total = $total->plus($attempt->usage);
            }
        }

        return $total;
    }

    public function costUsd(): string
    {
        return CostMath::add('0', ...array_values(array_filter(array_map(static fn (PilotAttempt $attempt): ?string => $attempt->costUsd, $this->attempts), is_string(...))));
    }
}
