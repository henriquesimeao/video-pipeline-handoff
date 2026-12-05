<?php

declare(strict_types=1);

namespace App\Domain\Captions;

use InvalidArgumentException;

/**
 * A scene alignment file (T09 §1) that cannot be read: not JSON, unsupported `version`, or a field with the wrong
 * shape. The message is in English (logs); {@see self::$reason} is the pt_BR text shown in the panel.
 */
final class InvalidSceneAlignment extends InvalidArgumentException
{
    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function notJson(string $error): self
    {
        return new self("Alignment file is not valid JSON: {$error}.", 'o arquivo não é um JSON válido');
    }

    public static function unsupportedVersion(mixed $version): self
    {
        $shown = is_scalar($version) ? (string) $version : get_debug_type($version);

        return new self(
            "Unsupported alignment file version \"{$shown}\" (expected 1).",
            "versão «{$shown}» não suportada (esperada 1)",
        );
    }

    public static function invalidField(string $field, string $expected): self
    {
        return new self(
            "Alignment file field \"{$field}\" must be {$expected}.",
            "o campo «{$field}» é inválido",
        );
    }
}
