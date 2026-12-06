<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

/**
 * A problem with a generated page: the rule it breaks (stable, English, as the renderer names them) and a message.
 * Messages are in English: they go back to Claude in the correction call, and are printed as they are.
 */
final readonly class PageIssue
{
    public function __construct(
        public string $rule,
        public string $message,
        public ?int $line = null,
    ) {}

    public function __toString(): string
    {
        return sprintf('[%s]%s %s', $this->rule, $this->line !== null ? " line {$this->line}:" : '', $this->message);
    }

    /**
     * @return array{rule: string, message: string, line?: int}
     */
    public function toArray(): array
    {
        return array_filter(['rule' => $this->rule, 'message' => $this->message, 'line' => $this->line], static fn (mixed $value): bool => $value !== null);
    }
}
