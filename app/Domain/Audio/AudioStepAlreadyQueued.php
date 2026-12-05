<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use RuntimeException;

/**
 * «Refazer áudio» / «Tentar de novo» refused because a job for the scene is already queued or waiting a retry
 * (T09b L2). The message is pt_BR, for a panel notification.
 */
final class AudioStepAlreadyQueued extends RuntimeException
{
    public static function forScene(string $sceneKey): self
    {
        return new self(sprintf('A cena %s já está na fila ou aguardando nova tentativa: nada foi enfileirado de novo.', $sceneKey));
    }
}
