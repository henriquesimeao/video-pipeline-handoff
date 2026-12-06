<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Production\ProductionDispatchFailed;
use App\Domain\Production\VideoProduction;
use App\Models\Video;
use RuntimeException;
use Throwable;

/**
 * «Renderizar» reset the render steps, but the queue refused a push (as {@see ProductionDispatchFailed}):
 * the steps not queued are `failed` with {@see VideoProduction::QUEUE_UNAVAILABLE}; «Retomar» queues them later.
 */
final class RenderDispatchFailed extends RuntimeException
{
    public function __construct(public readonly Video $video, public readonly int $failedSteps, Throwable $previous)
    {
        parent::__construct(sprintf(
            'A fila não aceitou os jobs de render: %d etapa(s) ficaram como falha («Fila indisponível»). '
            .'Quando a fila voltar, use «Retomar» na tela do vídeo.',
            $failedSteps,
        ), 0, $previous);
    }
}
