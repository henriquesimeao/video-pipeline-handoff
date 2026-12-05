<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What {@see CountingSchemaParser} parsed: the root URI of each schema object, one entry per parse.
 */
final class ParseCounter
{
    /** @var list<string> */
    public array $roots = [];

    /**
     * Parses of schema objects outside the script contract (whose `$id` is `urn:video-pipeline:…`).
     */
    public function templateParses(): int
    {
        return count(array_filter($this->roots, fn (string $root): bool => ! str_starts_with($root, 'urn:video-pipeline:')));
    }
}
