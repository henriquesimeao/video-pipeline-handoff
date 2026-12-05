<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use RuntimeException;

/**
 * «Editar SEO» submitted a form filled before the chapters block changed (new audio refreshed it meanwhile): nothing
 * was saved ({@see VideoSeo::edit()}, T14d L5). The message is pt_BR.
 */
final class SeoEditConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('O SEO foi atualizado enquanto você editava; reabra o formulário.');
    }
}
