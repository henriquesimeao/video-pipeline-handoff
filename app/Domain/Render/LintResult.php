<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * Answer of `POST /lint` (T23b): the page shape checks of a `generated_animation` composition plus `hyperframes
 * lint`, run by the service on a staged copy. `ok` is the service's verdict; `errors` and `warnings` are
 * `{rule, message, line?}` (a warning given as a plain string becomes `{rule: "lint", message}`).
 */
final readonly class LintResult
{
    /**
     * @param  list<array{rule: string, message: string, line?: int}>  $errors
     * @param  list<array{rule: string, message: string, line?: int}>  $warnings
     */
    public function __construct(
        public bool $ok,
        public array $errors,
        public array $warnings,
    ) {}

    /**
     * @throws RendererServerError when the answer is not an object with a boolean `ok`
     */
    public static function fromApi(mixed $data): self
    {
        if (! is_array($data) || ! is_bool($data['ok'] ?? null)) {
            throw RendererServerError::withoutStatus('invalid_response', 'lint answer without a boolean ok.');
        }

        $errors = self::issues($data['errors'] ?? []);

        return new self($data['ok'] && $errors === [], $errors, self::issues($data['warnings'] ?? []));
    }

    /**
     * @return list<array{rule: string, message: string, line?: int}>
     */
    private static function issues(mixed $items): array
    {
        $issues = [];

        foreach (is_array($items) ? $items : [] as $item) {
            if (is_string($item) && trim($item) !== '') {
                $issues[] = ['rule' => 'lint', 'message' => $item];
            } elseif (is_array($item) && is_string($item['message'] ?? null)) {
                $issue = ['rule' => is_string($item['rule'] ?? null) && $item['rule'] !== '' ? $item['rule'] : 'lint', 'message' => $item['message']];
                if (is_int($item['line'] ?? null)) {
                    $issue['line'] = $item['line'];
                }
                $issues[] = $issue;
            }
        }

        return $issues;
    }
}
