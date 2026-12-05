<?php

declare(strict_types=1);

use App\Enums\ScriptFormat;
use App\Exceptions\ImmutableRecordException;
use App\Models\Script;
use App\Models\ScriptRevision;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

it('casts the script format', function (): void {
    $script = Script::factory()->create(['format' => 'short'])->refresh();

    expect($script->format)->toBe(ScriptFormat::Short)
        ->and($script->current_revision)->toBe(1);
});

it('rejects a duplicate revision number for the same script', function (): void {
    $script = Script::factory()->create();
    ScriptRevision::factory()->for($script)->create(['revision' => 1]);

    expect(fn () => ScriptRevision::factory()->for($script)->create(['revision' => 1]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('allows the same revision number in different scripts', function (): void {
    ScriptRevision::factory()->create(['revision' => 1]);
    ScriptRevision::factory()->create(['revision' => 1]);

    expect(ScriptRevision::query()->where('revision', 1)->count())->toBe(2);
});

it('rejects the same checksum in any script (decision 36)', function (): void {
    $checksum = hash('sha256', 'same canonical payload');
    ScriptRevision::factory()->create(['checksum' => $checksum]);

    expect(fn () => ScriptRevision::factory()->create(['checksum' => $checksum]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('refuses to delete a script that has revisions (FK restrict)', function (): void {
    $revision = ScriptRevision::factory()->create();

    expect(fn () => Script::query()->whereKey($revision->script_id)->delete())
        ->toThrow(QueryException::class);
});

it('refuses to update a revision', function (): void {
    $revision = ScriptRevision::factory()->create(['schema_version' => '1.0.0']);

    expect(fn () => $revision->update(['schema_version' => '1.1.0']))
        ->toThrow(ImmutableRecordException::class)
        ->and($revision->fresh()?->schema_version)->toBe('1.0.0');
});

it('refuses to delete a revision', function (): void {
    $revision = ScriptRevision::factory()->create();

    expect(fn () => $revision->delete())->toThrow(ImmutableRecordException::class)
        ->and(ScriptRevision::query()->whereKey($revision->getKey())->exists())->toBeTrue();
});

it('round-trips payload and warnings as arrays and casts imported_at', function (): void {
    $payload = ['schema_version' => '1.0.0', 'scenes' => [['scene_id' => 's001', 'narration' => 'Olá — "mundo"']]];
    $warnings = [['code' => 'duration_mismatch', 'message' => 'Duração estimada fora de ±20%.', 'path' => null]];

    $revision = ScriptRevision::factory()->create([
        'payload' => $payload,
        'warnings' => $warnings,
        'imported_at' => '2026-12-05 17:30:00',
    ])->refresh();

    expect($revision->payload)->toBeJsonEquivalentTo($payload)
        ->and($revision->warnings)->toBeJsonEquivalentTo($warnings)
        ->and($revision->revision)->toBe(1)
        ->and($revision->imported_at?->toDateTimeString())->toBe('2026-12-05 17:30:00')
        ->and($revision->checksum)->toMatch('/^[0-9a-f]{64}$/');
});

it('stores null warnings when there are none', function (): void {
    $revision = ScriptRevision::factory()->create(['warnings' => null])->refresh();

    expect($revision->warnings)->toBeNull();
});

it('lists revisions and finds the latest one', function (): void {
    $script = Script::factory()->create(['current_revision' => 3]);
    foreach ([2, 3, 1] as $number) {
        ScriptRevision::factory()->for($script)->create(['revision' => $number]);
    }
    $otherScript = Script::factory()->create();
    ScriptRevision::factory()->for($otherScript)->create(['revision' => 9]);

    $script->refresh();

    expect($script->revisions)->toHaveCount(3)
        ->and($script->latestRevision?->revision)->toBe(3)
        ->and($script->latestRevision?->script->is($script))->toBeTrue();
});
