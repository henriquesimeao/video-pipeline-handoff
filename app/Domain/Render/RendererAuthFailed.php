<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * HTTP 401/403 (wrong token) or no `RENDERER_TOKEN` configured (`status` null, code `missing_token`). Not retryable.
 */
final class RendererAuthFailed extends RendererException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
