<?php

declare(strict_types=1);

use App\Filament\Resources\Characters\Pages\EditCharacter;
use App\Filament\Resources\Characters\RelationManagers\ClipsRelationManager;
use App\Http\Controllers\CharacterClipMediaController;
use App\Models\Character;
use App\Models\CharacterClip;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ClipFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    ClipFakes::fakeProbe();
});

/**
 * A fake MP4 upload whose bytes are `$content` (the reported MIME type is `video/mp4`).
 */
function t18aMp4(string $name, string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content)->mimeType('video/mp4');
}

describe('clips relation manager (decision 104)', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->create());
    });

    it('is shown only for reference characters', function (): void {
        expect(ClipsRelationManager::canViewForRecord(Character::factory()->reference()->create(), EditCharacter::class))->toBeTrue()
            ->and(ClipsRelationManager::canViewForRecord(Character::factory()->create(), EditCharacter::class))->toBeFalse();
    });

    it('uploads several clips with codes, deduplicating by content', function (): void {
        $character = Character::factory()->reference()->create();

        Livewire::test(ClipsRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('upload')->table(), [
                'files' => [
                    t18aMp4('C01-cabo.mp4', 'clip-1'),
                    t18aMp4('C02.mp4', 'clip-2'),
                    t18aMp4('C01-copia.mp4', 'clip-1'),
                ],
                'codes' => ['E1', 'G1'],
                'reusable' => true,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Clipes enviados');

        $clips = $character->clips()->orderBy('label')->get();

        expect($clips)->toHaveCount(2)
            ->and($clips->pluck('label')->all())->toBe(['C01-cabo', 'C02'])
            ->and($clips->pluck('codes')->unique()->values()->all())->toBe([['E1', 'G1']])
            ->and($clips->every(fn (CharacterClip $clip): bool => $clip->duration_ms === 8_000 && $clip->reusable))->toBeTrue()
            ->and(Storage::disk('local')->allFiles('characters/'.$character->getKey().'/clips'))->toHaveCount(2);
    });

    it('reports a refused clip and keeps the others', function (): void {
        ClipFakes::fakeProbe(fn (Request $request, int $number): mixed => $number === 1
            ? Http::response(['error' => ['code' => 'invalid_media', 'message' => 'no video stream']], 422)
            : Http::response(ClipFakes::probe()));
        $character = Character::factory()->reference()->create();

        Livewire::test(ClipsRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('upload')->table(), [
                'files' => [
                    t18aMp4('so-audio.mp4', 'audio-only'),
                    t18aMp4('bom.mp4', 'good'),
                ],
                'label' => 'lote',
            ])
            ->assertNotified('Envio com problemas');

        expect($character->clips()->pluck('label')->all())->toBe(['lote']);
    });

    it('lists the clips with the preview, codes and size, edits and deletes them', function (): void {
        $character = Character::factory()->reference()->create();
        $clip = ClipFakes::clip($character, ['E1'], 6_500, label: 'C05 pensa');

        Livewire::test(ClipsRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->assertCanSeeTableRecords([$clip])
            ->assertTableColumnFormattedStateSet('duration_ms', '6,5 s', $clip)
            ->assertSee($clip->url, false)
            ->callAction(TestAction::make('editClip')->table($clip), ['codes' => ['E2', 'G1'], 'label' => 'C05 ri', 'reusable' => false])
            ->assertHasNoActionErrors()
            ->assertNotified('Clipe alterado');

        expect($clip->refresh()->codes)->toBe(['E2', 'G1'])
            ->and($clip->label)->toBe('C05 ri')
            ->and($clip->reusable)->toBeFalse();

        Livewire::test(ClipsRelationManager::class, ['ownerRecord' => $character, 'pageClass' => EditCharacter::class])
            ->callAction(TestAction::make('deleteClip')->table($clip))
            ->assertNotified('Clipe excluído');

        expect($clip->fresh())->toBeNull()
            ->and(Storage::disk('local')->exists($clip->path))->toBeFalse();
    });
});

describe('clip media route', function (): void {
    it('needs the panel login', function (): void {
        $clip = ClipFakes::clip(Character::factory()->reference()->create());

        $this->get(CharacterClipMediaController::url($clip))->assertRedirect();
    });

    it('streams the clip as video with HTTP Range, never the disk path', function (): void {
        $this->actingAs(User::factory()->create());
        $clip = ClipFakes::clip(Character::factory()->reference()->create());

        expect(CharacterClipMediaController::url($clip))->not->toContain('characters/');

        $this->get(CharacterClipMediaController::url($clip))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $partial = $this->get(CharacterClipMediaController::url($clip), ['Range' => 'bytes=0-3']);
        $partial->assertStatus(206);
        expect($partial->headers->get('Content-Range'))->toStartWith('bytes 0-3/');
    });

    it('is a 404 for a missing file or another extension', function (): void {
        $this->actingAs(User::factory()->create());
        $character = Character::factory()->reference()->create();
        $missing = CharacterClip::factory()->create(['character_id' => $character->getKey()]);
        $other = CharacterClip::factory()->create(['character_id' => $character->getKey(), 'path' => 'characters/x/clips/a.gif']);
        Storage::disk('local')->put('characters/x/clips/a.gif', 'gif');

        $this->get(CharacterClipMediaController::url($missing))->assertNotFound();
        $this->get(CharacterClipMediaController::url($other))->assertNotFound();
    });
});
