<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use App\Domain\Animations\Claude\AnthropicUsage;

/**
 * What happened in one call of a pilot run, filled in as the attempt goes (call → page checks → lint → stills →
 * render). `errors` are the texts sent back to Claude in the next correction call.
 */
final class PilotAttempt
{
    public ?AnthropicUsage $usage = null;

    public ?string $costUsd = null;

    /** @var list<string> */
    public array $ledgerIds = [];

    public ?string $stopReason = null;

    /** The page extracted from the answer (null when the answer had none). */
    public ?string $html = null;

    /** @var list<array{rule: string, message: string, line?: int}>|null null when not run */
    public ?array $staticErrors = null;

    /** @var array{ok: bool, errors: list<array{rule: string, message: string, line?: int}>, warnings: list<array{rule: string, message: string, line?: int}>}|null */
    public ?array $lint = null;

    public ?string $compositionDir = null;

    /** @var list<string>|null stills, relative to the `local` disk */
    public ?array $snapshots = null;

    /** @var array{id: string, ok: bool, output?: string, seconds?: float, duration_ms?: int|null, size_bytes?: int|null, error?: string}|null */
    public ?array $render = null;

    /** @var list<string> */
    public array $errors = [];

    public float $seconds = 0.0;

    public function __construct(
        public readonly int $number,
        public readonly string $kind,
        public readonly string $estimateUsd,
        public readonly AnthropicUsage $estimatedUsage,
    ) {}

    public function succeeded(): bool
    {
        return $this->errors === [] && ($this->render['ok'] ?? false) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'attempt' => $this->number,
            'kind' => $this->kind,
            'estimate_usd' => $this->estimateUsd,
            'estimated_usage' => $this->estimatedUsage->toArray(),
            'usage' => $this->usage?->toArray(),
            'cost_usd' => $this->costUsd,
            'cost_ledger_ids' => $this->ledgerIds,
            'stop_reason' => $this->stopReason,
            'html_bytes' => $this->html === null ? null : strlen($this->html),
            'static_checks' => $this->staticErrors === null ? null : ['ok' => $this->staticErrors === [], 'errors' => $this->staticErrors],
            'lint' => $this->lint,
            'snapshots' => $this->snapshots,
            'render' => $this->render,
            'errors' => $this->errors,
            'seconds' => round($this->seconds, 1),
            'ok' => $this->succeeded(),
        ];
    }
}
