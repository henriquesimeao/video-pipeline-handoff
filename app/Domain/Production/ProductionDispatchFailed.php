<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Models\Video;
use RuntimeException;
use Throwable;

/**
 * «Produzir» created the video, but the queue refused a push after the commit (T14d M1). The steps that did not reach
 * the queue are `failed` with {@see VideoProduction::QUEUE_UNAVAILABLE}; «Retomar» or «Tentar de novo» on the video
 * page queues them once the queue is back. The message is pt_BR and never carries the queue error (it is logged).
 */
final class ProductionDispatchFailed extends RuntimeException
{
    public function __construct(public readonly Video $video, public readonly int $failedSteps, Throwable $previous)
    {
        parent::__construct(sprintf(
            'O vídeo foi criado, mas a fila não aceitou os jobs: %d etapa(s) ficaram como falha («Fila indisponível»). '
            .'Quando a fila voltar, use «Retomar» na tela do vídeo (ou «Tentar de novo» em cada etapa).',
            $failedSteps,
        ), 0, $previous);
    }
}
