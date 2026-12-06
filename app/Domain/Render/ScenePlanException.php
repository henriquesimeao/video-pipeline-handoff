<?php

declare(strict_types=1);

namespace App\Domain\Render;

use RuntimeException;

/**
 * The video's scenes cannot be planned for the render (pt_BR message, shown in the panel and on the step): a scene
 * without audio or image, a template without a HyperFrames implementation, a template with a bad `data-duration`…
 */
final class ScenePlanException extends RuntimeException
{
    public static function missingAudio(string $sceneId): self
    {
        return new self(sprintf('A cena %s ainda não tem áudio: o render precisa da duração real de cada cena.', $sceneId));
    }

    public static function missingVisual(string $sceneId): self
    {
        return new self(sprintf('A cena %s não tem imagem gerada (etapa de imagens): gere a imagem antes de renderizar.', $sceneId));
    }

    public static function unknownTemplate(string $key): self
    {
        return new self(sprintf('Template sem implementação no HyperFrames: %s', $key));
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
}
