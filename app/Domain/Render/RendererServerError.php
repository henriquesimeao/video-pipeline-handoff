<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * HTTP 5xx (e.g. `snapshot_failed`), a connection error (`status` null, code `connection_failed`) or an answer
 * that cannot be read (code `invalid_response`). Retryable.
 */
final class RendererServerError extends RendererException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
