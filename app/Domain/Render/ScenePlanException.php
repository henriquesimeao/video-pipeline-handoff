<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\Renderer as RendererName;
use RuntimeException;

/**
 * The video's scenes cannot be planned for the render (pt_BR message, shown in the panel and on the step): a scene
 * without audio or image, a template without a HyperFrames implementation, a template with a bad `data-duration`…
 *
 * `retryable` is true only when the cause may go away by itself (the renderer did not tell the version of the engine):
 * a job waits and tries again instead of failing the step.
 */
final class ScenePlanException extends RuntimeException
{
    public bool $retryable = false;

    public static function missingAudio(string $sceneId): self
    {
        return new self(sprintf('A cena %s ainda não tem áudio: o render precisa da duração real de cada cena.', $sceneId));
    }

    public static function missingVisual(string $sceneId): self
    {
        return new self(sprintf('A cena %s não tem imagem gerada (etapa de imagens): gere a imagem antes de renderizar.', $sceneId));
    }

    /**
     * A `labeled_diagram` scene of a video produced before its illustrations existed (no `visual` step for it).
     */
    public static function missingDiagramStep(string $sceneId): self
    {
        return new self(sprintf(
            'A cena %s (diagrama) não tem etapa de imagem neste vídeo, produzido antes das ilustrações de diagrama: produza o vídeo de novo.',
            $sceneId,
        ));
    }

    public static function unknownTemplate(string $key, RendererName $engine = RendererName::HyperFrames): self
    {
        return new self(sprintf('Template sem implementação no %s: %s', $engine->label(), $key));
    }

    public static function noScenes(): self
    {
        return new self('Esta revisão não tem cenas para renderizar.');
    }

    public static function shortScene(string $sceneId): self
    {
        return new self(sprintf('A cena %s ficou com menos de um quadro no vídeo (áudio curto demais): refaça o áudio dela.', $sceneId));
    }

    public static function shortsNotYet(): self
    {
        return new self('O render de Shorts chega na Fase 5: por enquanto só o vídeo longo é renderizado.');
    }

    public static function logo(string $reason): self
    {
        return new self('Logo do canal: '.$reason.' Corrija «logo» no estilo do canal (Cadastros → Canais).');
    }

    public static function rendererUnavailable(RendererName $engine = RendererName::HyperFrames): self
    {
        $exception = new self($engine === RendererName::HyperFrames
            ? 'O renderer não informou a versão do HyperFrames (serviço fora do ar?): suba o serviço com «docker compose up -d renderer».'
            : sprintf('O renderer não informou a versão do %s (serviço fora do ar, ou imagem sem esse motor?): reconstrua e suba o serviço com «docker compose up -d --build renderer».', $engine->label()));
        $exception->retryable = true;

        return $exception;
    }

    /**
     * The renderer did not send `clip_fit` (an image older than T18g, or the service is down): a `character_clip` scene
     * cannot be hashed. Other templates are not affected.
     */
    public static function clipFitUnavailable(string $sceneId): self
    {
        $exception = new self(sprintf(
            'O renderer não informou como ajusta os clipes de personagem (clip_fit no /health): a cena %s não pode ser planejada. Reconstrua e suba o serviço com «docker compose up -d --build renderer».',
            $sceneId,
        ));
        $exception->retryable = true;

        return $exception;
    }

    /**
     * The `lottie` template exists only in HyperFrames (decision 107): a Remotion video with a `lottie` scene cannot be
     * planned.
     */
    public static function lottieOnlyInHyperFrames(): self
    {
        return new self('Template sem implementação no Remotion: lottie. O template «lottie» existe só no HyperFrames; escolha o HyperFrames como renderizador deste vídeo.');
    }

    /**
     * A `generated_animation` scene (decision 110): the page is written by `pipeline:animation-pilot` for now; the
     * pipeline step that writes it for a video (etapa 2) does not exist yet, so such a video cannot be rendered.
     */
    public static function generatedAnimationPilotOnly(): self
    {
        return new self('Cenas «generated_animation» ainda são só do piloto (`pipeline:animation-pilot`)');
    }

    /**
     * The animation the `lottie` scene names is gone (deleted after the import) or its file is missing.
     */
    public static function missingAnimation(string $sceneId, string $key): self
    {
        return new self(sprintf(
            'A cena %s usa a animação «%s», que não existe mais na biblioteca (excluída?) ou perdeu o arquivo: restaure-a em Cadastros → Animações.',
            $sceneId,
            $key,
        ));
    }

    /**
     * The renderer did not send `dotlottie` (an image older than T22b, or the service is down): a `lottie` scene cannot
     * be hashed. Other templates are not affected.
     */
    public static function dotlottieUnavailable(string $sceneId): self
    {
        $exception = new self(sprintf(
            'O renderer não informou a versão do player dotLottie (dotlottie no /health): a cena %s não pode ser planejada. Reconstrua e suba o serviço com «docker compose up -d --build renderer».',
            $sceneId,
        ));
        $exception->retryable = true;

        return $exception;
    }
}
