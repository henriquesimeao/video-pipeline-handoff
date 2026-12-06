<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use RuntimeException;

/**
 * A generated page (or the answer that should hold it) breaks the required shape ({@see GeneratedPage}).
 */
final class PageRejected extends RuntimeException
{
    /**
     * @param  list<PageIssue>  $issues
     */
    public function __construct(public readonly array $issues)
    {
        parent::__construct(implode("\n", array_map(static fn (PageIssue $issue): string => (string) $issue, $issues)));
    }
}
