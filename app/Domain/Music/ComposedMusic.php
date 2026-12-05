<?php

declare(strict_types=1);

namespace App\Domain\Music;

/**
 * Audio returned by `POST /v1/music`: the file bytes, their MIME type and the `request-id` header (nullable).
 */
final readonly class ComposedMusic
{
    public function __construct(
        public string $bytes,
        public string $mime,
        public ?string $requestId,
    ) {}
}
