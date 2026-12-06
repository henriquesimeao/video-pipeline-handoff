<?php

declare(strict_types=1);

use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\Renderer;
use App\Enums\ScriptFormat;
use App\Enums\VideoKind;
use App\Enums\VideoStatus;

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

it('labels video kinds in pt_BR', function (VideoKind $kind, string $value, string $label): void {
    expect($kind->value)->toBe($value)
        ->and($kind->label())->toBe($label);
})->with([
    [VideoKind::Long, 'long', 'Longo'],
    [VideoKind::Short, 'short', 'Short'],
]);

it('labels video statuses in pt_BR', function (VideoStatus $status, string $value, string $label): void {
    expect($status->value)->toBe($value)
        ->and($status->label())->toBe($label);
})->with([
    [VideoStatus::Draft, 'draft', 'Rascunho'],
    [VideoStatus::Producing, 'producing', 'Em produção'],
    [VideoStatus::Review, 'review', 'Em revisão'],
    [VideoStatus::Approved, 'approved', 'Aprovado'],
    [VideoStatus::Published, 'published', 'Publicado'],
    [VideoStatus::Failed, 'failed', 'Falhou'],
    [VideoStatus::PausedBudget, 'paused_budget', 'Pausado (orçamento)'],
]);

it('labels pipeline steps in pt_BR', function (PipelineStepName $step, string $value, string $label): void {
    expect($step->value)->toBe($value)
        ->and($step->label())->toBe($label);
})->with([
    [PipelineStepName::Import, 'import', 'Importação'],
    [PipelineStepName::Audio, 'audio', 'Áudio'],
    [PipelineStepName::Alignment, 'alignment', 'Alinhamento'],
    [PipelineStepName::Lipsync, 'lipsync', 'Lip-sync'],
    [PipelineStepName::Visual, 'visual', 'Visuais'],
    [PipelineStepName::Captions, 'captions', 'Legendas'],
    [PipelineStepName::Thumbnail, 'thumbnail', 'Thumbnail'],
    [PipelineStepName::Seo, 'seo', 'SEO'],
    [PipelineStepName::Music, 'music', 'Trilha musical'],
    [PipelineStepName::Render, 'render', 'Renderização'],
    [PipelineStepName::RenderCompare, 'render_compare', 'Renderização (comparação)'],
    [PipelineStepName::Shorts, 'shorts', 'Shorts'],
    [PipelineStepName::Review, 'review', 'Revisão'],
    [PipelineStepName::Upload, 'upload', 'Upload'],
]);

it('labels pipeline step statuses in pt_BR', function (PipelineStepStatus $status, string $value, string $label): void {
    expect($status->value)->toBe($value)
        ->and($status->label())->toBe($label);
})->with([
    [PipelineStepStatus::Pending, 'pending', 'Pendente'],
    [PipelineStepStatus::Running, 'running', 'Em execução'],
    [PipelineStepStatus::Done, 'done', 'Concluída'],
    [PipelineStepStatus::Failed, 'failed', 'Falhou'],
    [PipelineStepStatus::Paused, 'paused', 'Pausada'],
]);

it('labels asset types in pt_BR', function (AssetType $type, string $value, string $label): void {
    expect($type->value)->toBe($value)
        ->and($type->label())->toBe($label);
})->with([
    [AssetType::Audio, 'audio', 'Áudio'],
    [AssetType::Alignment, 'alignment', 'Alinhamento'],
    [AssetType::Lipsync, 'lipsync', 'Lip-sync'],
    [AssetType::Visual, 'visual', 'Visual'],
    [AssetType::Caption, 'caption', 'Legenda'],
    [AssetType::Thumbnail, 'thumbnail', 'Thumbnail'],
    [AssetType::Music, 'music', 'Trilha musical'],
    [AssetType::Render, 'render', 'Vídeo renderizado'],
]);

it('has exactly the enum values of the data model', function (string $enum, array $values): void {
    /** @var class-string<BackedEnum> $enum */
    expect(array_map(fn (BackedEnum $case): string|int => $case->value, $enum::cases()))->toBe($values);
})->with([
    'video kind' => [VideoKind::class, ['long', 'short']],
    'video status' => [VideoStatus::class, ['draft', 'producing', 'review', 'approved', 'published', 'failed', 'paused_budget']],
    'pipeline step' => [PipelineStepName::class, [
        'import', 'audio', 'alignment', 'lipsync', 'visual', 'captions', 'thumbnail', 'seo', 'music', 'render', 'render_compare', 'shorts', 'review', 'upload',
    ]],
    'pipeline step status' => [PipelineStepStatus::class, ['pending', 'running', 'done', 'failed', 'paused']],
    'asset type' => [AssetType::class, ['audio', 'alignment', 'lipsync', 'visual', 'caption', 'thumbnail', 'music', 'render']],
]);
