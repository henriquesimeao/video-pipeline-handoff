<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * The service refused the request (HTTP 400, 405, 413, 422: e.g. `path_escape`, `not_found` for a missing
 * composition, `invalid_value`), or the client refused it before sending (`status` null). Not retryable.
 */
final class RendererInvalidRequest extends RendererException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
