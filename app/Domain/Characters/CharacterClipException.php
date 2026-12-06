<?php

declare(strict_types=1);

namespace App\Domain\Characters;

use RuntimeException;

/**
 * A clip cannot be added, probed or changed (pt_BR message, shown in the panel and the import command).
 */
final class CharacterClipException extends RuntimeException
{
    public static function empty(): self
    {
        return new self('O arquivo está vazio.');
    }

    public static function tooLarge(int $bytes): self
    {
        return new self(sprintf(
            'O clipe tem %s MB; o máximo é %d MB.',
            number_format($bytes / 1_048_576, 1, ',', '.'),
            intdiv(CharacterClips::MAX_BYTES, 1_048_576),
        ));
    }

    public static function unsupported(string $name): self
    {
        return new self(sprintf('«%s» não é um vídeo MP4, MOV ou WebM.', $name));
    }

    public static function notReference(): self
    {
        return new self('Só personagens por referências têm banco de clipes.');
    }

    /**
     * @param  list<string>  $codes
     * @param  list<string>  $known
     */
    public static function unknownCodes(array $codes, array $known): self
    {
        return new self(sprintf(
            'Código(s) que o personagem não tem: %s. Códigos do personagem: %s.',
            implode(', ', $codes),
            $known === [] ? 'nenhum' : implode(', ', $known),
        ));
    }

    public static function invalidMedia(string $detail): self
    {
        return new self('O arquivo não tem vídeo legível (o renderer não encontrou uma faixa de vídeo): '.$detail);
    }

    public static function probeFailed(string $detail): self
    {
        return new self('Não foi possível ler o clipe no renderer (o serviço está no ar?): '.$detail);
    }

    /**
     * The renderer kept answering «ocupado» (503 `busy`, every probe slot taken) after the retries.
     */
    public static function probeBusy(): self
    {
        return new self(sprintf(
            'O renderer está ocupado lendo outros vídeos e não atendeu a leitura do clipe depois de %d tentativas extras: tente de novo em instantes.',
            CharacterClips::PROBE_BUSY_RETRIES,
        ));
    }

    public static function notWritten(): self
    {
        return new self('Não foi possível gravar o clipe no disco.');
    }

    public static function changed(string $name): self
    {
        return new self(sprintf('O arquivo %s mudou durante a importação; rode de novo.', $name));
    }
}
