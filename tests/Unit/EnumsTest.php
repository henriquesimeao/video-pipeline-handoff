<?php

declare(strict_types=1);

use App\Enums\Renderer;
use App\Enums\ScriptFormat;

it('labels renderers in pt_BR', function (Renderer $renderer, string $value, string $label): void {
    expect($renderer->value)->toBe($value)
        ->and($renderer->label())->toBe($label);
})->with([
    [Renderer::HyperFrames, 'hyperframes', 'HyperFrames'],
    [Renderer::Remotion, 'remotion', 'Remotion'],
]);

it('labels script formats in pt_BR', function (ScriptFormat $format, string $value, string $label): void {
    expect($format->value)->toBe($value)
        ->and($format->label())->toBe($label);
})->with([
    [ScriptFormat::Long, 'long', 'Longo'],
    [ScriptFormat::Short, 'short', 'Short'],
]);
