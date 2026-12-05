<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * HTTP 404: unknown render id (or endpoint). Not retryable.
 */
final class RenderNotFound extends RendererException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
